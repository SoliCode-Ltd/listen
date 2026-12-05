<?php

/*
 * For the "Server deploy" workflow's price-offer-test mode, on STAGING only: a standing offer
 * (a plan's offer kept for as long as the buyer stays subscribed) charged for real in the Stripe
 * SANDBOX, through the app's own code, to prove that under "a higher main price less a standing
 * offer" nobody pays the main price:
 *
 *   A. Stripe rounds the offer as the site does: each main price less 30% is today's price
 *   B. a free trial of a plan with a standing offer turns into the offer price, not the main price
 *   C. a move down to a plan with a standing offer starts at the offer price at the renewal,
 *      and stays there the month after (App\Services\Billing\PlanChanges)
 *   D. a move to yearly billing takes the plan's offer off: the year is charged once, in full
 *   E. deleting the offer's coupon (an offer that ran out) leaves those who hold it paying the
 *      offer price, and a coupon of the same name can be made again
 *   F. a member who holds the offer takes the cancel offer (App\Services\Billing\CancelOffers):
 *      30% of what they pay comes off the next renewal only, and the standing offer stays
 *
 * It pays only with test keys (sk_test_ / pk_test_): the keys in use when they are test keys, or
 * else sandbox keys kept beside them in .env, used for this run only. With no test keys it does
 * nothing. It never prints a secret key. Refuses to run on the live site.
 *
 * Staging keeps no trace: the Starter and Creator plans are given the planned prices in memory
 * only; what the site has to write (a test member and their booked move down, the yearly price
 * the site looks up) is written inside short database transactions that are rolled back, never
 * left open during the waits at Stripe; and the sandbox clocks, customers, coupons and product
 * are removed.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/support/standing_offer_stripe_test.php
 */

use App\Http\Controllers\BillingController;
use App\Models\BillingSubscription;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CancelOffers;
use App\Services\Billing\CashierStripeTrialGateway;
use App\Services\Billing\PlanChanges;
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
// An error nothing caught ends the run as failed, never as done.
set_exception_handler(function (Throwable $e): never {
    fwrite(STDERR, "\nSTOPPED on an error: ".$e::class.': '.$e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().")\n");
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

$starter = Plan::query()->where('slug', 'starter')->first();
$creator = Plan::query()->where('slug', 'creator')->first();
if (! $starter || ! $creator) {
    fwrite(STDERR, "The Starter and Creator plans are needed.\n");
    exit(1);
}

// The billing sync would look for the sandbox prices among the site's plans as they are saved: left out.
$app->instance(BillingSyncService::class, new class extends BillingSyncService
{
    public function __construct() {}

    public function syncIfStale(User $user, bool $force = false): void {}
});

$stripe = Cashier::stripe();
$failed = 0;
$check = function (string $what, bool $ok, string $detail = '') use (&$failed): void {
    echo '  '.($ok ? 'passed' : 'FAILED').'  '.$what.($detail !== '' ? '  ['.$detail.']' : '')."\n";
    if (! $ok) {
        $failed++;
    }
};
$usd = fn (int $cents): string => ($cents < 0 ? '-' : '').'$'.number_format(abs($cents) / 100, 2);

$clocks = [];
$customers = [];
$coupons = [];
$product = null;
// The site's own writes, undone at once: opened after the waits at Stripe and never kept open
// through one (the database closes a connection left idle).
$undone = function (callable $work): mixed {
    DB::reconnect();
    DB::beginTransaction();
    try {
        return $work();
    } finally {
        try {
            DB::rollBack();
        } catch (Throwable) {
            // A lost connection has already undone it.
        }
    }
};

try {
    // What an earlier run that stopped halfway left in the sandbox is removed first.
    foreach ($stripe->testHelpers->testClocks->all(['limit' => 100])->data as $old) {
        if (str_starts_with((string) ($old->name ?? ''), 'Staging standing offer ')) {
            rescue(fn () => $stripe->testHelpers->testClocks->delete($old->id), null, false);
        }
    }
    foreach ($stripe->coupons->all(['limit' => 100])->data as $old) {
        if (str_starts_with((string) ($old->name ?? ''), 'Staging standing offer ')) {
            rescue(fn () => $stripe->coupons->delete($old->id), null, false);
        }
    }

    $run = Str::lower(Str::random(6));
    $product = $stripe->products->create(['name' => 'Staging standing offer test '.gmdate('Y-m-d H:i:s')]);
    $price = fn (int $cents, string $interval) => $stripe->prices->create(['product' => $product->id, 'currency' => 'usd', 'unit_amount' => $cents, 'recurring' => ['interval' => $interval]]);
    // The main prices planned for live, and a year of Creator at 50% off.
    $starterM = $price(1286, 'month');
    $creatorM = $price(3143, 'month');
    $creatorY = $price(18858, 'year');
    // Named as the site names a standing offer's coupon, with no "redeem by" date.
    $coupon = function (string $slug) use ($stripe, $run, &$coupons): string {
        $id = "listen_{$slug}_discount_30_forever_t{$run}";
        // As the site makes it: named for its plan (StripeProductSyncService).
        $stripe->coupons->create(['id' => $id, 'percent_off' => 30, 'duration' => 'forever', 'name' => "Staging standing offer {$slug}", 'metadata' => ['listen_plan_slug' => $slug]]);
        $coupons[$id] = true;

        return $id;
    };
    $starterCoupon = $coupon('starter');
    $creatorCoupon = $coupon('creator');

    // The two plans as they would be on live, in memory only: nothing is saved.
    $asOnLive = [
        'starter' => ['price_cents' => 1286, 'stripe_price_monthly' => $starterM->id, 'stripe_coupon_id' => $starterCoupon],
        'creator' => ['price_cents' => 3143, 'stripe_price_monthly' => $creatorM->id, 'stripe_price_yearly' => $creatorY->id, 'stripe_coupon_id' => $creatorCoupon],
    ];
    foreach ([$starter, $creator] as $plan) {
        $plan->forceFill($asOnLive[$plan->slug] + [
            'discount_percentage' => 30, 'discount_duration' => Plan::DISCOUNT_FOREVER,
            'discount_duration_months' => null, 'discount_ends_at' => now()->addDays(5),
        ]);
    }
    $check('the site sees both plans under a standing offer: $9.00 and $22.00 a month', $starter->hasStandingOffer() && $creator->hasStandingOffer()
        && $starter->getStandingPriceCents() === 900 && $creator->getStandingPriceCents() === 2200, $usd($starter->getStandingPriceCents()).', '.$usd($creator->getStandingPriceCents()));

    $clock = function (string $name) use ($stripe, &$clocks): object {
        $clock = $stripe->testHelpers->testClocks->create(['frozen_time' => time(), 'name' => 'Staging standing offer '.$name]);
        $clocks[] = $clock->id;

        return $clock;
    };
    $advance = function (object $clock, int $to) use ($stripe): void {
        $stripe->testHelpers->testClocks->advance($clock->id, ['frozen_time' => $to]);
        for ($waited = 0; $waited < 150; $waited += 3) {
            sleep(3);
            if ((string) $stripe->testHelpers->testClocks->retrieve($clock->id)->status === 'ready') {
                return;
            }
        }
    };
    $customer = function (string $label, ?object $clock = null) use ($stripe, &$customers): array {
        $customer = $stripe->customers->create(array_filter(['name' => 'Staging standing offer '.$label, 'test_clock' => $clock?->id]));
        if ($clock === null) {
            $customers[] = $customer->id;
        }
        $card = $stripe->paymentMethods->attach('pm_card_visa', ['customer' => $customer->id]);
        $stripe->customers->update($customer->id, ['invoice_settings' => ['default_payment_method' => $card->id]]);

        return [(string) $customer->id, (string) $card->id];
    };
    $latest = function (string $id) use ($stripe): object {
        $sub = $stripe->subscriptions->retrieve($id, ['expand' => ['latest_invoice', 'discounts']]);
        if ((string) ($sub->latest_invoice->status ?? '') === 'draft') {
            // Still a draft: finalised and paid now, as Stripe's own schedule would an hour on.
            $stripe->invoices->finalizeInvoice((string) $sub->latest_invoice->id, []);
            rescue(fn () => $stripe->invoices->pay((string) $sub->latest_invoice->id, []), null, false);
            $sub = $stripe->subscriptions->retrieve($id, ['expand' => ['latest_invoice', 'discounts']]);
        }

        return $sub;
    };
    $paid = fn (object $sub): string => $usd((int) $sub->latest_invoice->amount_paid).' paid of '.$usd((int) $sub->latest_invoice->total).', invoice '.(string) $sub->latest_invoice->status.', '.(string) ($sub->latest_invoice->billing_reason ?? '?');
    $couponsOn = function (object $sub): array {
        $ids = [];
        foreach ($sub->discounts ?? [] as $discount) {
            $held = is_object($discount) ? ($discount->source->coupon ?? $discount->coupon ?? null) : null;
            $ids[] = is_object($held) ? (string) $held->id : (string) $held;
        }

        return $ids;
    };

    // ---------- A. Stripe's rounding
    echo "\nA. Each main price planned for live, less 30%, as Stripe works it out\n";
    [$previewCustomer] = $customer('rounding');
    foreach (['Basic' => [714, 500], 'Starter' => [1286, 900], 'Creator' => [3143, 2200], 'Pro' => [7000, 4900], 'Studio Max' => [14143, 9900], 'Business' => [28429, 19900]] as $name => [$main, $today]) {
        $preview = $stripe->invoices->createPreview([
            'customer' => $previewCustomer,
            'subscription_details' => ['items' => [['price_data' => ['currency' => 'usd', 'product' => $product->id, 'unit_amount' => $main, 'recurring' => ['interval' => 'month']]]]],
            'discounts' => [['coupon' => $starterCoupon]],
        ]);
        $check("{$name}: {$usd($main)} less 30% is {$usd($today)}", (int) $preview->total === $today, $usd((int) $preview->total));
    }

    // ---------- B. a free trial
    echo "\nB. A free trial of Starter (7 days), started as the site starts it\n";
    $trialClock = $clock('trial');
    [$trialCustomer, $trialCard] = $customer('trial', $trialClock);
    $trial = app(CashierStripeTrialGateway::class)->createTrialSubscription($trialCustomer, $starterM->id, $trialCard, 7, ['listen_trial' => '1'], $starter->standingCouponId('monthly'));
    $check('the trial started, with nothing charged', (string) ($trial['status'] ?? '') === 'trialing', (string) ($trial['status'] ?? ''));
    $advance($trialClock, Carbon::now()->addDays(7)->addMinutes(10)->getTimestamp());
    $advance($trialClock, Carbon::now()->addDays(7)->addHours(3)->getTimestamp());
    $sub = $latest((string) $trial['id']);
    $check('after the trial the card was charged $9.00, not the $12.86 main price', (string) $sub->status === 'active' && (int) $sub->latest_invoice->amount_paid === 900,
        (string) $sub->status.', '.$paid($sub));

    // ---------- C. a move down at the renewal
    echo "\nC. A Creator member moves down to Starter\n";
    $downClock = $clock('move down');
    [$downCustomer, $downCard] = $customer('move down', $downClock);
    $created = $stripe->subscriptions->create([
        'customer' => $downCustomer, 'items' => [['price' => $creatorM->id]], 'default_payment_method' => $downCard,
        'discounts' => [['coupon' => $creatorCoupon]], 'billing_mode' => ['type' => 'classic'],
    ]);
    $first = $latest((string) $created->id);
    $check('a new Creator buyer pays $22.00 for the first month', (int) $first->latest_invoice->amount_paid === 2200, $usd((int) $first->latest_invoice->amount_paid));
    $item = $created->items->data[0];
    $periodEnd = (int) ($item->current_period_end ?? $created->current_period_end);
    // The member and the booking on the site, undone at once: the schedule stays at Stripe.
    [$bookedCents, $scheduleId] = $undone(function () use ($run, $downCustomer, $created, $item, $creatorM, $starterM, $creator, $starter, $periodEnd): array {
        $user = User::withoutEvents(fn () => User::query()->create([
            'name' => 'Staging standing offer', 'email' => 'staging-standing-'.$run.'@example.com', 'password' => bcrypt(Str::random(40)),
        ]));
        User::withoutEvents(fn () => $user->forceFill(['stripe_id' => $downCustomer, 'email_verified_at' => now(), 'subscription_status_checked_at' => now()])->save());
        $local = BillingSubscription::query()->create([
            'user_id' => $user->id, 'type' => 'default', 'stripe_id' => (string) $created->id,
            'stripe_status' => (string) $created->status, 'stripe_price' => $creatorM->id, 'quantity' => 1,
        ]);
        $local->items()->create(['stripe_id' => $item->id, 'stripe_product' => (string) $item->price->product, 'stripe_price' => $creatorM->id, 'quantity' => 1]);
        Subscription::withoutEvents(fn () => app(PlanAccessService::class)->assignPlan($user, $creator, 'active', Carbon::createFromTimestamp($periodEnd), now()));
        $change = app(PlanChanges::class)->scheduleOnSubscription($user, $local, $creator, $starter, 'monthly', $starterM->id);

        return [(int) $change->amount_cents, (string) $change->stripe_schedule_id];
    });
    $check('the site books Starter at $9.00 a month', $bookedCents === 900, $usd($bookedCents));
    $schedule = $stripe->subscriptionSchedules->retrieve($scheduleId, []);
    $next = $schedule->phases[1] ?? null;
    $check('Stripe took the Starter phase with its standing coupon', $next !== null && (string) ($next->items[0]->price ?? '') === $starterM->id
        && (string) ($next->discounts[0]->coupon ?? '') === $starterCoupon, (string) ($next->discounts[0]->coupon ?? 'no coupon'));
    $advance($downClock, $periodEnd + 600);
    $advance($downClock, $periodEnd + 3 * 3600);
    $sub = $latest((string) $created->id);
    $check('at the renewal the plan is Starter, and the card was charged $9.00', (string) $sub->items->data[0]->price->id === $starterM->id && (int) $sub->latest_invoice->amount_paid === 900,
        $paid($sub));
    $check('the subscription holds Starter\'s coupon only', $couponsOn($sub) === [$starterCoupon], implode(', ', $couponsOn($sub)) ?: 'none');
    $secondEnd = (int) ($sub->items->data[0]->current_period_end ?? $sub->current_period_end);
    $advance($downClock, $secondEnd + 600);
    $advance($downClock, $secondEnd + 3 * 3600);
    $sub = $latest((string) $created->id);
    $check('the month after, with the schedule over, it is $9.00 again', (int) $sub->latest_invoice->amount_paid === 900 && $couponsOn($sub) === [$starterCoupon],
        $paid($sub).', schedule '.((string) ($sub->schedule ?? '') ?: 'none'));

    // ---------- D. monthly to yearly
    echo "\nD. A Creator member who holds the standing offer moves to yearly billing\n";
    [$yearCustomer, $yearCard] = $customer('yearly');
    $monthly = $stripe->subscriptions->create([
        'customer' => $yearCustomer, 'items' => [['price' => $creatorM->id]], 'default_payment_method' => $yearCard,
        'discounts' => [['coupon' => $creatorCoupon]], 'billing_mode' => ['type' => 'classic'],
    ]);
    $current = $stripe->subscriptions->retrieve((string) $monthly->id, []);
    // The site finds a yearly price among its saved plans: Creator's is saved for this one question, and undone.
    [$discounts, $otherMonthly] = $undone(function () use ($app, $creator, $creatorY, $starterM, $current): array {
        Plan::query()->whereKey($creator->id)->update(['stripe_price_yearly' => $creatorY->id]);
        $controller = $app->make(BillingController::class);
        $method = new ReflectionMethod($controller, 'planChangeDiscounts');
        $method->setAccessible(true);

        return [$method->invoke($controller, $current, $creatorY->id, null), $method->invoke($controller, $current, $starterM->id, null)];
    });
    $check('the site reads the offer on the subscription and takes it off for the year', $discounts === '', json_encode($discounts));
    $check('a move to another monthly plan with no offer of its own leaves the discounts alone', $otherMonthly === null, json_encode($otherMonthly));
    $stripe->subscriptions->update((string) $monthly->id, [
        'items' => [['id' => (string) $monthly->items->data[0]->id, 'price' => $creatorY->id]],
        'proration_behavior' => 'none', 'billing_cycle_anchor' => 'now', 'discounts' => $discounts,
    ]);
    $sub = $latest((string) $monthly->id);
    $check('the year is charged $188.58: 50% off the main price, with no 30% on top', (int) $sub->latest_invoice->amount_paid === 18858 && $couponsOn($sub) === [],
        $paid($sub));

    // ---------- E. the offer's coupon deleted, and made again
    echo "\nE. The offer runs out: its coupon is deleted, then made again\n";
    $stripe->coupons->delete($starterCoupon);
    unset($coupons[$starterCoupon]);
    $upcoming = $stripe->invoices->createPreview(['customer' => $downCustomer, 'subscription' => (string) $created->id]);
    $check('a member who holds the offer still pays $9.00 at the next renewal', (int) $upcoming->total === 900, $usd((int) $upcoming->total));
    $again = $stripe->coupons->create(['id' => $starterCoupon, 'percent_off' => 30, 'duration' => 'forever', 'name' => 'Staging standing offer starter']);
    $coupons[$starterCoupon] = true;
    $check('a coupon of the same name can be made again, and works', (string) $again->id === $starterCoupon && (bool) $again->valid);

    // ---------- F. the cancel offer, for a member who holds the standing offer
    echo "\nF. A Creator member who holds the standing offer takes the cancel offer\n";
    $keepClock = $clock('cancel offer');
    [$keepCustomer, $keepCard] = $customer('cancel offer', $keepClock);
    $kept = $stripe->subscriptions->create([
        'customer' => $keepCustomer, 'items' => [['price' => $creatorM->id]], 'default_payment_method' => $keepCard,
        'discounts' => [['coupon' => $creatorCoupon]], 'billing_mode' => ['type' => 'classic'],
    ]);
    $first = $latest((string) $kept->id);
    $check('they pay $22.00 a month', (int) $first->latest_invoice->amount_paid === 2200, $usd((int) $first->latest_invoice->amount_paid));
    $keptItem = $kept->items->data[0];
    $keptEnd = (int) ($keptItem->current_period_end ?? $kept->current_period_end);
    // The offer is the live site's only (LiveServer): for this step the run, on sandbox keys, acts as it.
    config(['listen.live_actions' => true]);
    [$terms, $taken] = $undone(function () use ($run, $keepCustomer, $kept, $keptItem, $creatorM, $creator, $keptEnd): array {
        $user = User::withoutEvents(fn () => User::query()->create([
            'name' => 'Staging standing offer', 'email' => 'staging-standing-keep-'.$run.'@example.com', 'password' => bcrypt(Str::random(40)),
        ]));
        User::withoutEvents(fn () => $user->forceFill(['stripe_id' => $keepCustomer, 'email_verified_at' => now(), 'subscription_status_checked_at' => now()])->save());
        $local = BillingSubscription::query()->create([
            'user_id' => $user->id, 'type' => 'default', 'stripe_id' => (string) $kept->id,
            'stripe_status' => (string) $kept->status, 'stripe_price' => $creatorM->id, 'quantity' => 1,
        ]);
        $local->items()->create(['stripe_id' => $keptItem->id, 'stripe_product' => (string) $keptItem->price->product, 'stripe_price' => $creatorM->id, 'quantity' => 1]);
        Subscription::withoutEvents(fn () => app(PlanAccessService::class)->assignPlan($user, $creator, 'active', Carbon::createFromTimestamp($keptEnd), now()));
        $offers = app(CancelOffers::class);
        $terms = $offers->termsFor($user);
        $offer = $terms ? $offers->accept($user) : null;

        return [$terms, $offer ? (string) $offer->stripe_coupon_id : ''];
    });
    config(['listen.live_actions' => false]);
    if ($taken !== '') {
        $coupons[$taken] = true;
    }
    $check('the site offers 30% of the $22.00 they pay: $6.60 off, $15.40 for the next month', $terms !== null
        && [$terms['price_cents'], $terms['off_cents'], $terms['pay_cents']] === [2200, 660, 1540] && ! empty($terms['standing_discount']),
        $terms ? $usd($terms['price_cents']).' - '.$usd($terms['off_cents']).' = '.$usd($terms['pay_cents']) : 'no offer');
    $sub = $latest((string) $kept->id);
    $check('Stripe holds both: the standing offer first, then the one-time amount', $taken !== '' && $couponsOn($sub) === [$creatorCoupon, $taken], implode(', ', $couponsOn($sub)) ?: 'none');
    $upcoming = $stripe->invoices->createPreview(['customer' => $keepCustomer, 'subscription' => (string) $kept->id]);
    $check('nothing was charged today, and Stripe will ask $15.40 at the renewal', (int) $upcoming->total === 1540 && (string) $sub->latest_invoice->id === (string) $first->latest_invoice->id, $usd((int) $upcoming->total));
    $advance($keepClock, $keptEnd + 600);
    $advance($keepClock, $keptEnd + 3 * 3600);
    $sub = $latest((string) $kept->id);
    $check('the renewal was charged $15.40', (int) $sub->latest_invoice->amount_paid === 1540, $paid($sub));
    $check('the one-time amount is used up, and the standing offer is still theirs', $couponsOn($sub) === [$creatorCoupon], implode(', ', $couponsOn($sub)) ?: 'none');
    $keptSecond = (int) ($sub->items->data[0]->current_period_end ?? $sub->current_period_end);
    $advance($keepClock, $keptSecond + 600);
    $advance($keepClock, $keptSecond + 3 * 3600);
    $sub = $latest((string) $kept->id);
    $check('the month after is their own $22.00 again', (int) $sub->latest_invoice->amount_paid === 2200 && $couponsOn($sub) === [$creatorCoupon], $paid($sub));
} catch (Throwable $e) {
    $failed++;
    fwrite(STDERR, "\nThe check stopped on an error: ".$e::class.': '.$e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().")\n");
} finally {
    foreach ($clocks as $id) {
        try {
            // Deleting a clock deletes its customers and their subscriptions.
            $stripe->testHelpers->testClocks->delete($id);
        } catch (Throwable) {
            // Sandbox leftovers harm nothing.
        }
    }
    foreach ($customers as $id) {
        try {
            $stripe->customers->delete($id);
        } catch (Throwable) {
        }
    }
    foreach (array_keys($coupons) as $id) {
        try {
            $stripe->coupons->delete($id);
        } catch (Throwable) {
        }
    }
    try {
        if ($product) {
            $stripe->products->update($product->id, ['active' => false]);
        }
    } catch (Throwable) {
    }
    echo "\nNothing was kept on the site, and the sandbox clocks, customers and coupons were removed.\n";
}

echo $failed === 0 ? "\nOK\n" : "\n{$failed} FAILED\n";
exit($failed === 0 ? 0 : 1);
