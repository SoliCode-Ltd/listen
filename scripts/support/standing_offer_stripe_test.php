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
 *
 * It pays only with test keys (sk_test_ / pk_test_): the keys in use when they are test keys, or
 * else sandbox keys kept beside them in .env, used for this run only. With no test keys it does
 * nothing. It never prints a secret key. Refuses to run on the live site.
 *
 * Staging keeps no trace: what it writes on the site (two test members, and the Starter and
 * Creator plans given sandbox prices for the run) is inside one database transaction that is
 * rolled back, and the sandbox clocks, customers, coupons and product are removed.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/support/standing_offer_stripe_test.php
 */

use App\Http\Controllers\BillingController;
use App\Models\BillingSubscription;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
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
DB::beginTransaction();

try {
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
        $stripe->coupons->create(['id' => $id, 'percent_off' => 30, 'duration' => 'forever', 'name' => "Staging standing offer {$slug}"]);
        $coupons[$id] = true;

        return $id;
    };
    $starterCoupon = $coupon('starter');
    $creatorCoupon = $coupon('creator');

    // The two plans as they would be on live, for this run only (rolled back at the end).
    foreach ([[$starter, 1286, $starterM->id, null, $starterCoupon], [$creator, 3143, $creatorM->id, $creatorY->id, $creatorCoupon]] as [$plan, $main, $monthly, $yearly, $couponId]) {
        $plan->forceFill([
            'price_cents' => $main, 'discount_percentage' => 30, 'discount_duration' => Plan::DISCOUNT_FOREVER,
            'discount_duration_months' => null, 'discount_ends_at' => now()->addDays(5),
            'stripe_price_monthly' => $monthly, 'stripe_price_yearly' => $yearly ?? $plan->stripe_price_yearly, 'stripe_coupon_id' => $couponId,
        ])->saveQuietly();
    }
    $starter = $starter->fresh();
    $creator = $creator->fresh();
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
    $latest = fn (string $sub) => $stripe->subscriptions->retrieve($sub, ['expand' => ['latest_invoice', 'discounts']]);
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
        (string) $sub->status.', '.$usd((int) $sub->latest_invoice->amount_paid));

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
    $user = User::withoutEvents(fn () => User::query()->create([
        'name' => 'Staging standing offer', 'email' => 'staging-standing-'.$run.'@example.com', 'password' => bcrypt(Str::random(40)),
    ]));
    User::withoutEvents(fn () => $user->forceFill(['stripe_id' => $downCustomer, 'email_verified_at' => now(), 'subscription_status_checked_at' => now()])->save());
    $local = BillingSubscription::query()->create([
        'user_id' => $user->id, 'type' => 'default', 'stripe_id' => (string) $created->id,
        'stripe_status' => (string) $created->status, 'stripe_price' => $creatorM->id, 'quantity' => 1,
    ]);
    $item = $created->items->data[0];
    $local->items()->create(['stripe_id' => $item->id, 'stripe_product' => (string) $item->price->product, 'stripe_price' => $creatorM->id, 'quantity' => 1]);
    $periodEnd = (int) ($item->current_period_end ?? $created->current_period_end);
    Subscription::withoutEvents(fn () => app(PlanAccessService::class)->assignPlan($user, $creator, 'active', Carbon::createFromTimestamp($periodEnd), now()));

    $change = app(PlanChanges::class)->scheduleOnSubscription($user, $local, $creator, $starter, 'monthly', $starterM->id);
    $check('the site books Starter at $9.00 a month', (int) $change->amount_cents === 900, $usd((int) $change->amount_cents));
    $schedule = $stripe->subscriptionSchedules->retrieve((string) $change->stripe_schedule_id, []);
    $next = $schedule->phases[1] ?? null;
    $check('Stripe took the Starter phase with its standing coupon', $next !== null && (string) ($next->items[0]->price ?? '') === $starterM->id
        && (string) ($next->discounts[0]->coupon ?? '') === $starterCoupon, (string) ($next->discounts[0]->coupon ?? 'no coupon'));
    $advance($downClock, $periodEnd + 600);
    $advance($downClock, $periodEnd + 3 * 3600);
    $sub = $latest((string) $created->id);
    $check('at the renewal the plan is Starter, and the card was charged $9.00', (string) $sub->items->data[0]->price->id === $starterM->id && (int) $sub->latest_invoice->amount_paid === 900,
        $usd((int) $sub->latest_invoice->amount_paid));
    $check('the subscription holds Starter\'s coupon only', $couponsOn($sub) === [$starterCoupon], implode(', ', $couponsOn($sub)) ?: 'none');
    $secondEnd = (int) ($sub->items->data[0]->current_period_end ?? $sub->current_period_end);
    $advance($downClock, $secondEnd + 600);
    $advance($downClock, $secondEnd + 3 * 3600);
    $sub = $latest((string) $created->id);
    $check('the month after, with the schedule over, it is $9.00 again', (int) $sub->latest_invoice->amount_paid === 900 && $couponsOn($sub) === [$starterCoupon],
        $usd((int) $sub->latest_invoice->amount_paid).', schedule '.((string) ($sub->schedule ?? '') ?: 'none'));

    // ---------- D. monthly to yearly
    echo "\nD. A Creator member who holds the standing offer moves to yearly billing\n";
    [$yearCustomer, $yearCard] = $customer('yearly');
    $monthly = $stripe->subscriptions->create([
        'customer' => $yearCustomer, 'items' => [['price' => $creatorM->id]], 'default_payment_method' => $yearCard,
        'discounts' => [['coupon' => $creatorCoupon]], 'billing_mode' => ['type' => 'classic'],
    ]);
    $controller = $app->make(BillingController::class);
    $method = new ReflectionMethod($controller, 'planChangeDiscounts');
    $method->setAccessible(true);
    $current = $stripe->subscriptions->retrieve((string) $monthly->id, []);
    $discounts = $method->invoke($controller, $current, $creatorY->id, null);
    $check('the site reads the offer on the subscription and takes it off for the year', $discounts === '', json_encode($discounts));
    $check('a move to another monthly plan with no offer of its own leaves the discounts alone', $method->invoke($controller, $current, $starterM->id, null) === null);
    $stripe->subscriptions->update((string) $monthly->id, [
        'items' => [['id' => (string) $monthly->items->data[0]->id, 'price' => $creatorY->id]],
        'proration_behavior' => 'none', 'billing_cycle_anchor' => 'now', 'discounts' => $discounts,
    ]);
    $sub = $latest((string) $monthly->id);
    $check('the year is charged $188.58: 50% off the main price, with no 30% on top', (int) $sub->latest_invoice->amount_paid === 18858 && $couponsOn($sub) === [],
        $usd((int) $sub->latest_invoice->amount_paid));

    // ---------- E. the offer's coupon deleted, and made again
    echo "\nE. The offer runs out: its coupon is deleted, then made again\n";
    $stripe->coupons->delete($starterCoupon);
    unset($coupons[$starterCoupon]);
    $upcoming = $stripe->invoices->createPreview(['customer' => $downCustomer, 'subscription' => (string) $created->id]);
    $check('a member who holds the offer still pays $9.00 at the next renewal', (int) $upcoming->total === 900, $usd((int) $upcoming->total));
    $again = $stripe->coupons->create(['id' => $starterCoupon, 'percent_off' => 30, 'duration' => 'forever', 'name' => 'Staging standing offer starter']);
    $coupons[$starterCoupon] = true;
    $check('a coupon of the same name can be made again, and works', (string) $again->id === $starterCoupon && (bool) $again->valid);
} catch (Throwable $e) {
    $failed++;
    fwrite(STDERR, "\nThe check stopped on an error: ".$e::class.': '.$e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().")\n");
} finally {
    // Staging keeps nothing: the plans and the test member are as they were.
    DB::rollBack();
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
    echo "\nThe plans and the test member were put back on the site, and the sandbox clocks, customers and coupons removed.\n";
}

echo $failed === 0 ? "\nOK\n" : "\n{$failed} FAILED\n";
exit($failed === 0 ? 0 : 1);
