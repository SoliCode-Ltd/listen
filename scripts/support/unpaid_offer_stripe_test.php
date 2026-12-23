<?php

/*
 * For the "Server deploy" workflow's unpaid-offer-test mode, on STAGING only: the
 * cancel dialog's offer for a renewal that did not go through (30% off what is owed,
 * paid now: App\Services\Billing\UnpaidRenewalOffers), run in the Stripe SANDBOX
 * through the app's own code, to prove Stripe takes exactly what the site sends.
 *
 * It pays only with test keys (sk_test_ / pk_test_): the keys in use when they are
 * test keys, or else sandbox keys kept beside them in .env, used for this run only
 * (.env and the site are not changed). With no test keys it does nothing at all. It
 * never prints a secret key. Refuses to run on the live site.
 *
 * A sandbox test clock makes a $22 monthly renewal fail, as a real one does: the
 * subscription is past due with its renewal invoice open. Then, step by step:
 *   A. the offer is worked out from Stripe: $22.00 owed, $6.60 off, $15.40 to pay
 *   B. a card declined again: the invoice is lowered once (a credit note sent to no
 *      one), nothing is charged, and the lower amount stays on the invoice
 *   C. a card whose bank asks the member to confirm: not paid, not lowered again
 *   D. a card that pays: $15.40 is charged, the invoice is paid, the subscription is on
 *   E. a press after it was paid: nothing more happens at Stripe
 *
 * The whole of it runs twice: for a member paying the plan's price, and for a member who
 * holds the plan's standing offer ("30% off every month": a $31.43 plan they pay $22.00
 * for), whose renewal carries that offer already and who must keep it afterwards.
 *
 * Staging keeps no trace: what the site writes is inside one database transaction
 * that is rolled back, and the test clock (with its customer and subscription) is
 * deleted at Stripe. The plans on sale are not touched: the renewal is on a sandbox
 * price made for the run. Needs mode migrate first.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/support/unpaid_offer_stripe_test.php
 */

use App\Models\BillingSubscription;
use App\Models\CancelOffer;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\UnpaidRenewalOffers;
use App\Services\BillingSyncService;
use App\Services\PlanAccessService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Cashier\Cashier;

ini_set('display_errors', 'stderr');

$root = getcwd();
if (! is_file($root.'/artisan')) {
    fwrite(STDERR, "Run this from the Laravel app root.\n");
    exit(1);
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// An error anywhere stops the check as FAILED (left to Laravel, it would be shown and the run would still pass).
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'The check stopped on an error: '.$e::class.' ('.basename($e->getFile()).':'.$e->getLine().', code '.$e->getCode().")\nFAILED\n");
    exit(1);
});

if (str_contains(strtolower((string) config('app.url')), 'listenai.studio')) {
    fwrite(STDERR, "This is the live site: the payment test runs on staging only.\n");
    exit(1);
}

$kind = fn (string $key, string $test, string $live): string => match (true) {
    $key === '' => 'MISSING',
    str_starts_with($key, $test) => 'test',
    str_starts_with($key, $live), str_starts_with($key, 'rk_live_') => 'LIVE',
    default => 'unknown',
};
$secret = $kind(trim((string) config('services.stripe.secret')), 'sk_test_', 'sk_live_');
$public = $kind(trim((string) config('services.stripe.key')), 'pk_test_', 'pk_live_');
$cashier = $kind(trim((string) config('cashier.secret')), 'sk_test_', 'sk_live_');
echo "== Stripe keys on this server ==\n";
echo "  secret key: {$secret}   publishable key: {$public}   the key payments use: {$cashier}\n";
if ($secret !== 'test' || $public !== 'test' || $cashier !== 'test') {
    // Sandbox keys kept beside the keys in use are used for this run only.
    $env = (string) @file_get_contents($root.'/.env');
    $find = function (string $prefix) use ($env): ?array {
        return preg_match('/^[ \t]*(#[ \t]*)?([A-Za-z0-9_]+)[ \t]*=[ \t]*["\']?('.$prefix.'[A-Za-z0-9]{16,})/m', $env, $m) === 1
            ? ['name' => $m[2], 'off' => $m[1] !== '', 'value' => $m[3]]
            : null;
    };
    $sk = $find('sk_test_');
    $pk = $find('pk_test_');
    echo '  sandbox secret key in .env: '.($sk ? $sk['name'].($sk['off'] ? ' (commented out)' : '') : 'none')."\n";
    if (! $sk || ! $pk) {
        fwrite(STDERR, "This server pays with keys that are not test keys, and holds no sandbox keys: no payment is made. Nothing was changed.\n");
        exit(1);
    }
    config(['cashier.secret' => $sk['value'], 'cashier.key' => $pk['value'], 'services.stripe.secret' => $sk['value'], 'services.stripe.key' => $pk['value']]);
    echo "  Using the sandbox keys for this run only.\n";
}
if (! str_starts_with((string) config('cashier.secret'), 'sk_test_')) {
    fwrite(STDERR, "The key payments would use is not a test key: stopping.\n");
    exit(1);
}
if (! CancelOffer::kindsReady()) {
    fwrite(STDERR, "The cancel offers table has no unpaid kind yet: run mode migrate first.\n");
    exit(1);
}
$creator = Plan::query()->where('slug', 'creator')->first();
if (! $creator) {
    fwrite(STDERR, "The Creator plan is needed.\n");
    exit(1);
}

// The offer is the live site's only (LiveServer): this run, with sandbox keys, acts as it.
config(['listen.live_actions' => true]);
// The billing sync would look for the sandbox price among the site's plans: left out.
$app->instance(BillingSyncService::class, new class extends BillingSyncService
{
    public function __construct() {}

    public function syncIfStale(User $user, bool $force = false): void {}
});

$stripe = Cashier::stripe();
$offers = app(UnpaidRenewalOffers::class);
$failed = 0;
$check = function (string $what, bool $ok, string $detail = '') use (&$failed): void {
    echo '  '.($ok ? 'passed' : 'FAILED').'  '.$what.($detail !== '' ? '  ['.$detail.']' : '')."\n";
    if (! $ok) {
        $failed++;
    }
};
$usd = fn (int $cents): string => '$'.number_format($cents / 100, 2);

// The whole test, once for a member paying the plan's price and once for a member who holds
// the plan's standing offer ("30% off every month": a $31.43 plan they pay $22.00 for).
$scenario = function (bool $standing) use ($stripe, $offers, $check, $usd, $creator, &$failed): void {
    $clock = null;
    $product = null;
    $coupon = null;
    $inTransaction = false;

    try {
        // ---------- a $22 monthly renewal that did not go through
        echo "\n== A renewal of ".($standing ? '$31.43 less the standing 30%: $22.00' : '$22.00')." that did not go through ==\n";
        $start = time();
        $clock = $stripe->testHelpers->testClocks->create(['frozen_time' => $start, 'name' => 'Staging unpaid offer test']);
        $product = $stripe->products->create(['name' => 'Staging unpaid offer test '.gmdate('Y-m-d H:i:s')]);
        $price = $stripe->prices->create(['product' => $product->id, 'currency' => 'usd', 'unit_amount' => $standing ? 3143 : 2200, 'recurring' => ['interval' => 'month']]);
        if ($standing) {
            // As the site makes a plan's standing offer: a share off, for good, named for its plan.
            $coupon = $stripe->coupons->create(['percent_off' => 30, 'duration' => 'forever', 'name' => 'Staging unpaid offer standing',
                'metadata' => ['listen_plan_id' => (string) $creator->id, 'listen_plan_slug' => 'creator']]);
        }
        $customer = $stripe->customers->create(['name' => 'Staging unpaid offer test', 'test_clock' => $clock->id]);
        $card = fn (string $test) => $stripe->paymentMethods->attach($test, ['customer' => $customer->id]);
        $useCard = function (object $pm) use ($stripe, $customer, &$sub): void {
            $stripe->customers->update($customer->id, ['invoice_settings' => ['default_payment_method' => $pm->id]]);
            $stripe->subscriptions->update($sub->id, ['default_payment_method' => $pm->id]);
        };
        $visa = $card('pm_card_visa');
        $stripe->customers->update($customer->id, ['invoice_settings' => ['default_payment_method' => $visa->id]]);
        // Billed in classic mode, as the live account bills.
        $sub = $stripe->subscriptions->create([
            'customer' => $customer->id, 'items' => [['price' => $price->id]], 'default_payment_method' => $visa->id,
            'billing_mode' => ['type' => 'classic'],
        ] + ($coupon ? ['discounts' => [['coupon' => $coupon->id]]] : []));
        $check('the first month is paid', (string) $sub->status === 'active', (string) $sub->status);

        // The card now fails. The clock moves to the renewal (Stripe drafts its invoice), then on
        // a few hours (Stripe finalises it and tries the card), as a real renewal goes.
        $useCard($card('pm_card_chargeCustomerFail'));
        $advance = function (int $to) use ($stripe, $clock): void {
            $stripe->testHelpers->testClocks->advance($clock->id, ['frozen_time' => $to]);
            for ($waited = 0; $waited < 120; $waited += 3) {
                sleep(3);
                if ((string) $stripe->testHelpers->testClocks->retrieve($clock->id)->status === 'ready') {
                    return;
                }
            }
        };
        $renewal = Carbon::createFromTimestamp($start)->addMonth();
        $advance($renewal->copy()->addMinutes(5)->getTimestamp());
        $advance($renewal->copy()->addHours(3)->getTimestamp());
        $sub = $stripe->subscriptions->retrieve($sub->id, ['expand' => ['latest_invoice']]);
        $invoice = $sub->latest_invoice;
        if ((string) ($invoice->status ?? '') === 'draft') {
            // Still a draft: finalised and tried now, as Stripe's own schedule would.
            $stripe->invoices->finalizeInvoice((string) $invoice->id, []);
            try {
                $stripe->invoices->pay((string) $invoice->id, []);
            } catch (Throwable) {
                // The failing card: expected.
            }
            $sub = $stripe->subscriptions->retrieve($sub->id, ['expand' => ['latest_invoice']]);
            $invoice = $sub->latest_invoice;
        }
        $check('Stripe has the subscription past due, its renewal open and unpaid',
            (string) $sub->status === 'past_due' && (string) ($invoice->status ?? '') === 'open' && (string) ($invoice->billing_reason ?? '') === 'subscription_cycle'
            && (int) ($invoice->amount_due ?? 0) === 2200, $sub->status.', '.($invoice->status ?? '?').', '.($invoice->billing_reason ?? '?'));
        if ((string) $sub->status !== 'past_due' || (string) ($invoice->status ?? '') !== 'open') {
            throw new RuntimeException('The sandbox renewal did not fail as a real one does: nothing more to test.');
        }
        $invoiceId = (string) $invoice->id;

        // The site's writes from here on are undone at the end (opened after the waits at
        // Stripe, so the database connection is not left idle).
        DB::reconnect();
        DB::beginTransaction();
        $inTransaction = true;

        // The member, in the grace days, on the site's Creator plan (as a failed renewal leaves it).
        $item = $sub->items->data[0];
        $user = User::withoutEvents(fn () => User::query()->create([
            'name' => 'Staging unpaid offer',
            'email' => 'staging-unpaid-offer-'.Str::lower(Str::random(8)).'@example.com',
            'password' => bcrypt(Str::random(40)),
        ]));
        User::withoutEvents(fn () => $user->forceFill(['stripe_id' => $customer->id, 'email_verified_at' => now(), 'subscription_status_checked_at' => now()])->save());
        $local = BillingSubscription::query()->create([
            'user_id' => $user->id, 'type' => 'default', 'stripe_id' => $sub->id,
            'stripe_status' => 'past_due', 'stripe_price' => $price->id, 'quantity' => 1,
        ]);
        $local->items()->create(['stripe_id' => $item->id, 'stripe_product' => $product->id, 'stripe_price' => $price->id, 'quantity' => 1]);
        Subscription::withoutEvents(fn () => app(PlanAccessService::class)->assignPlan($user, $creator, 'active', now()->addDays(20), now()->subDays(10)));
        Subscription::query()->where('user_id', $user->id)->latest('id')->first()
            ->forceFill(['billing_payment_state' => 'past_due', 'billing_grace_ends_at' => now()->addDays(5)])->save();

        // ---------- A. the offer
        echo "\nA. The offer, as the cancel dialog shows it\n";
        $terms = $offers->termsFor($user);
        $check('the member is offered it', $terms !== null);
        $check('$22.00 owed, $6.60 off, $15.40 to pay now', $terms && [$terms['due_cents'], $terms['off_cents'], $terms['pay_cents']] === [2200, 660, 1540],
            $terms ? $usd($terms['due_cents']).' - '.$usd($terms['off_cents']).' = '.$usd($terms['pay_cents']) : 'none');
        $check('on the renewal that failed', $terms && $terms['invoice_id'] === $invoiceId && ! $terms['retry']);
        $check('its payment page is Stripe\'s own', $terms && str_starts_with($terms['pay_url'], 'https://invoice.stripe.com/'));
        $offers->shown($user);

        // ---------- B. declined again
        echo "\nB. Pay, with the card declined again\n";
        $result = $offers->pay($user);
        $inv = $stripe->invoices->retrieve($invoiceId, []);
        $notes = $stripe->creditNotes->all(['invoice' => $invoiceId, 'limit' => 10])->data;
        $check('not paid, and the member is told so', ! $result['paid'] && (string) $inv->status === 'open' && (int) $inv->amount_paid === 0);
        $check('the invoice now asks for $15.40', (int) $inv->amount_due === 1540 && (int) $inv->pre_payment_credit_notes_amount === 660, $usd((int) $inv->amount_due));
        $note = $notes[0] ?? null;
        $check('one credit note of $6.60, its memo in plain words', count($notes) === 1 && (int) $note->amount === 660
            && (string) $note->memo === '30% off this renewal, to keep the plan.', count($notes).' note(s), '.$usd((int) ($note->amount ?? 0)).', "'.($note->memo ?? '').'"');
        $offer = CancelOffer::query()->unpaidOffers()->where('user_id', $user->id)->sole();
        $check('the offer is recorded as lowered, not yet taken', $offer->accepted_at !== null && $offer->paid_at === null
            && $offer->stripe_credit_note_id === (string) $note->id && $offer->outcome() === CancelOffer::OUTCOME_SEEN);
        $check('the page would still offer it, at the same $15.40, to try again', ($t = $offers->termsFor($user)) && $t['retry'] && $t['pay_cents'] === 1540);

        // ---------- C. the bank asks the member to confirm
        echo "\nC. Pay again, with a card whose bank asks the member to confirm\n";
        $useCard($card('pm_card_authenticationRequired'));
        $result = $offers->pay($user);
        $inv = $stripe->invoices->retrieve($invoiceId, []);
        $check('not paid', ! $result['paid'] && (string) $inv->status === 'open' && (int) $inv->amount_paid === 0, (string) $inv->status);
        $check('never lowered twice: still one credit note, still $15.40 asked',
            count($stripe->creditNotes->all(['invoice' => $invoiceId, 'limit' => 10])->data) === 1 && (int) $inv->amount_due === 1540);

        // ---------- D. a card that pays
        echo "\nD. Pay again, with a card that works\n";
        $useCard($card('pm_card_visa'));
        $result = $offers->pay($user);
        $inv = $stripe->invoices->retrieve($invoiceId, []);
        $check('paid', $result['paid'] && (string) $inv->status === 'paid');
        $check('the card was charged $15.40, not $22.00', (int) $inv->amount_paid === 1540, $usd((int) $inv->amount_paid));
        $check('Stripe has the subscription on again', (string) $stripe->subscriptions->retrieve($sub->id, [])->status === 'active');
        $check('the offer is recorded as taken', CancelOffer::query()->find($offer->id)?->outcome() === CancelOffer::OUTCOME_ACCEPTED);
        if ($standing) {
            $after = $stripe->subscriptions->retrieve($sub->id, ['expand' => ['discounts']]);
            $held = array_map(fn ($d) => (string) (is_object($d->source->coupon ?? null) ? $d->source->coupon->id : ($d->source->coupon ?? $d->coupon->id ?? '')), (array) ($after->discounts ?? []));
            $check('the standing offer is still on the subscription, alone', $held === [(string) $coupon->id], implode(', ', $held) ?: 'none');
            $next = $stripe->invoices->createPreview(['customer' => $customer->id, 'subscription' => $sub->id]);
            $check('the next renewal is their own $22.00 again', (int) $next->total === 2200, $usd((int) $next->total));
        }

        // ---------- E. pressed again
        echo "\nE. Pay pressed again, after it was paid\n";
        $before = count($stripe->creditNotes->all(['invoice' => $invoiceId, 'limit' => 10])->data);
        try {
            $offers->pay($user);
            $gone = false;
        } catch (DomainException) {
            $gone = true;
        }
        $check('the offer is gone, and nothing more happens at Stripe', $gone && count($stripe->creditNotes->all(['invoice' => $invoiceId, 'limit' => 10])->data) === $before);
    } catch (Throwable $e) {
        $failed++;
        fwrite(STDERR, "\nThe check stopped on an error: ".$e::class.': '.$e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().")\n");
    } finally {
        // Staging keeps nothing: the member and the offer written above are undone.
        if ($inTransaction) {
            DB::rollBack();
        }
        try {
            if ($clock) {
                // Deleting the clock deletes its customer and subscription.
                $stripe->testHelpers->testClocks->delete($clock->id);
            }
            if ($product) {
                $stripe->products->update($product->id, ['active' => false]);
            }
            if ($coupon) {
                $stripe->coupons->delete($coupon->id);
            }
        } catch (Throwable) {
            // Sandbox leftovers harm nothing.
        }
        echo "\nThe test member was undone on the site, and the sandbox test clock removed at Stripe.\n";
    }
};

echo "\n######## A member paying the plan's price ########\n";
$scenario(false);
echo "\n######## A member who holds the plan's standing offer (30% off every month) ########\n";
$scenario(true);

echo $failed === 0 ? "\nOK\n" : "\n{$failed} FAILED\n";
exit($failed === 0 ? 0 : 1);
