<?php

/*
 * For the "Server deploy" workflow's price-offer modes: every plan on sale gets a higher main
 * price and a standing offer (kept for as long as the buyer stays subscribed) that brings a
 * month back to exactly what it costs today, with the yearly discount and the yearly offer bar
 * set in the same step. New buyers pay today's monthly price; the main price is what the cards
 * cross out.
 *
 * PRICE_OFFER is "off=30,until=2026-12-10,yearly=50,yearly_until=2026-12-15":
 *   off           the standing offer, in percent, on every plan
 *   until         the offer's last day (the site's own clock, UTC)
 *   yearly        the yearly discount, in percent (Admin -> Billing settings)
 *   yearly_until  the last day the yearly offer bar shows; the bar is switched on
 *
 * A plan with no offer is raised: its main price becomes the one whose offer price is today's
 * price to the cent, as the site rounds it and as Stripe's coupon rounds it. A plan that already
 * has this standing offer keeps its main price, so running it again only moves the dates (that
 * is how the offer is extended) and never raises a price twice: the main prices it set are
 * remembered (the setting "price_offer_main_prices"), so a plan whose offer ran out, and so
 * shows none, gets its offer back on the same main price. A plan with any other offer stops
 * the run: nothing is guessed.
 *
 * APPLY=0 shows every plan as it is and as it would be, and changes nothing. APPLY=1 changes it,
 * on the live site only (the one site that makes Stripe prices): the plans, the yearly discount
 * and the bar in one database transaction, then each plan's Stripe prices and coupon, each read
 * back from Stripe. If anything is not exactly as meant, everything is put back as it was and
 * Stripe is synced to that again. Members who bought at an old price keep paying it.
 * Prints no member data: subscriptions as counts.
 *
 *   ssh user@host 'cd ~/public_html && PRICE_OFFER=off=30,until=2026-12-10,yearly=50,yearly_until=2026-12-15 APPLY=0 php' < scripts/support/price_offer.php
 */

use App\Models\Plan;
use App\Models\PlanChange;
use App\Models\SiteSetting;
use App\Services\StripeProductSyncService;
use App\Support\LiveServer;
use App\Support\YearlyOfferBanner;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Stripe\StripeClient;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// An error nothing caught ends the run as failed, never as done.
set_exception_handler(function (Throwable $e): never {
    fwrite(STDERR, "\nSTOPPED on an error: ".$e::class.': '.$e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().")\n");
    exit(1);
});

$fail = function (string $why): never {
    echo "STOPPED: {$why}\n";
    exit(1);
};
$usd = fn (int $cents): string => '$'.number_format($cents / 100, 2);

$input = [];
foreach (explode(',', (string) getenv('PRICE_OFFER')) as $pair) {
    [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
    $input[trim($key)] = trim($value);
}
$off = (int) ($input['off'] ?? 0);
$yearly = (int) ($input['yearly'] ?? -1);
$day = '/^20\d\d-\d\d-\d\d$/';
if ($off < 1 || $off > 90 || $yearly < 0 || $yearly > 90
    || preg_match($day, (string) ($input['until'] ?? '')) !== 1 || preg_match($day, (string) ($input['yearly_until'] ?? '')) !== 1) {
    $fail('price: off=30,until=2026-12-10,yearly=50,yearly_until=2026-12-15 (percents and last days)');
}
$until = Carbon::parse($input['until'], 'UTC')->endOfDay()->startOfSecond();
$yearlyUntil = Carbon::parse($input['yearly_until'], 'UTC')->toDateString();
if ($until->isPast() || Carbon::parse($yearlyUntil, 'UTC')->endOfDay()->isPast()) {
    $fail('The last days must not be in the past.');
}
$apply = getenv('APPLY') === '1';

// What a month costs after the offer: as the site rounds it, and as Stripe's coupon rounds it.
$site = fn (int $main): int => (int) round($main * (1 - $off / 100));
$stripeRounds = fn (int $main): int => $main - (int) round($main * $off / 100);
// The main price whose offer price is exactly $today, or null when no price does it.
$mainFor = function (int $today) use ($off, $site, $stripeRounds): ?int {
    $near = (int) round($today / (1 - $off / 100));
    foreach ([0, 1, -1, 2, -2] as $step) {
        if ($site($near + $step) === $today && $stripeRounds($near + $step) === $today) {
            return $near + $step;
        }
    }

    return null;
};
$yearlyOf = fn (int $main, int $percent): int => (int) round($main * 12 * (1 - $percent / 100));

// The main prices an earlier run set (slug => cents): such a plan is never raised again.
const REMEMBERED = Plan::PRICE_OFFER_MAIN_PRICES;
$remembered = json_decode((string) SiteSetting::query()->where('key', REMEMBERED)->value('value'), true);
$remembered = is_array($remembered) ? $remembered : [];

$yearlyNow = SiteSetting::yearlyDiscountPercent();
$plans = Plan::query()->subscriptionPlans()->where('is_active', true)->where('price_cents', '>', 0)->orderBy('price_cents')->get();
if ($plans->isEmpty()) {
    $fail('No paid plan is on sale on this site.');
}

echo "== The offer ==\n";
printf("  %d%% off every plan, kept for as long as the buyer stays subscribed, until %s UTC\n", $off, $until->format('j F Y H:i'));
printf("  yearly discount: %d%% now, %d%% after | yearly offer bar: on, last day %s\n", $yearlyNow, $yearly, Carbon::parse($yearlyUntil)->format('j F Y'));

echo "\n== Plans on sale ==\n";
$rows = [];
foreach ($plans as $plan) {
    $main = (int) $plan->price_cents;
    $percent = (int) $plan->discount_percentage;
    if ($percent <= 0 && (int) ($remembered[$plan->slug] ?? 0) === $main) {
        // Raised by an earlier run, and its offer ran out since: the offer comes back on it.
        $today = $site($main);
        $newMain = $main;
        $what = 'offer back on (already raised)';
    } elseif ($percent <= 0) {
        $today = $main;
        $newMain = $mainFor($today);
        if ($newMain === null) {
            $fail("{$plan->slug}: no main price gives exactly {$usd($today)} after {$off}% off. Nothing was changed.");
        }
        $what = 'raised';
    } elseif ($percent === $off && $plan->discountDuration() === Plan::DISCOUNT_FOREVER) {
        // Already under this offer (running or ended): the main price stays, only the date moves.
        $today = $site($main);
        $newMain = $main;
        $what = 'date only';
    } else {
        $fail("{$plan->slug} has another offer ({$percent}%, ".$plan->discountDuration().'). Take it off in Admin -> Plans first. Nothing was changed.');
    }
    $subs = Schema::hasTable('subscriptions')
        ? DB::table('subscriptions')->where('plan_id', $plan->id)->where('status', 'active')->count()
        : 0;
    $rows[] = ['plan' => $plan, 'today' => $today, 'main' => $newMain, 'what' => $what];
    printf("%s (#%d) %s | subscriptions active %d\n", $plan->slug, $plan->id, $what, $subs);
    printf("  monthly: main price %s -> %s | a new buyer pays %s -> %s\n", $usd($main), $usd($newMain), $usd((int) $plan->getEffectivePriceCents()), $usd($site($newMain)));
    printf("  yearly:  %s -> %s (%s a month)\n", $usd($yearlyOf($main, $yearlyNow)), $usd($yearlyOf($newMain, $yearly)), $usd((int) round($yearlyOf($newMain, $yearly) / 12)));
    printf("  Stripe now: monthly price %s | yearly price %s | coupon %s\n", $plan->stripe_price_monthly ?: '-', $plan->stripe_price_yearly ?: '-', $plan->stripe_coupon_id ?: '-');
}

$waiting = Schema::hasTable('plan_changes') ? PlanChange::query()->scheduled()->count() : 0;
echo "\nMoves to a lower plan waiting for a renewal: {$waiting} (each keeps the price it was booked at)\n";

if (! $apply) {
    echo "\nNothing was changed (run price-offer-apply on live to change it).\n";
    exit(0);
}
if (! LiveServer::allowsCustomerActions()) {
    $fail('Only the live site makes Stripe prices (this site has LISTEN_LIVE_ACTIONS off). Nothing was changed.');
}
$sync = app(StripeProductSyncService::class);
if (! $sync->isConfigured()) {
    $fail('Stripe is not set up on this site. Nothing was changed.');
}

// Everything as it is now, to put back by hand if it ever comes to that.
$columns = ['price_cents', 'discount_percentage', 'discount_duration', 'discount_duration_months', 'discount_ends_at'];
$settings = ['billing_yearly_discount_percentage', YearlyOfferBanner::ENABLED, YearlyOfferBanner::ENDS_ON, REMEMBERED];
$backup = ['plans' => [], 'settings' => []];
foreach ($rows as $row) {
    $backup['plans'][$row['plan']->slug] = array_intersect_key($row['plan']->getRawOriginal(), array_flip($columns))
        + ['stripe_price_monthly' => $row['plan']->stripe_price_monthly, 'stripe_price_yearly' => $row['plan']->stripe_price_yearly, 'stripe_coupon_id' => $row['plan']->stripe_coupon_id];
}
foreach ($settings as $key) {
    $backup['settings'][$key] = SiteSetting::query()->where('key', $key)->value('value');
}
echo "\n== Before (backup) ==\n".json_encode($backup, JSON_UNESCAPED_SLASHES)."\n";

$write = function (array $plansTo, array $settingsTo): void {
    DB::transaction(function () use ($plansTo, $settingsTo): void {
        foreach ($plansTo as $slug => $values) {
            Plan::query()->where('slug', $slug)->firstOrFail()->forceFill($values)->save();
        }
        foreach ($settingsTo as $key => $value) {
            if ($value === null) {
                // It was never saved: back to that.
                SiteSetting::query()->where('key', $key)->delete();
                Cache::forget("site_setting.{$key}");

                continue;
            }
            SiteSetting::set($key, (string) $value, 'billing');
        }
    });
};
$putBack = function (string $why) use ($backup, $write, $sync, $columns, $fail): never {
    echo "\nNOT AS MEANT: {$why}\nPutting everything back as it was.\n";
    $write(
        array_map(fn (array $values): array => array_intersect_key($values, array_flip($columns)), $backup['plans']),
        $backup['settings'],
    );
    foreach (array_keys($backup['plans']) as $slug) {
        $again = $sync->syncPlan(Plan::query()->where('slug', $slug)->firstOrFail());
        echo "  {$slug}: put back; Stripe synced to it again: ", ! empty($again['success']) ? 'yes' : 'NO ('.($again['message'] ?? '').')', "\n";
    }
    $fail('Put back as it was. Look at the lines above before trying again.');
};

$plansTo = [];
foreach ($rows as $row) {
    $plansTo[$row['plan']->slug] = [
        'price_cents' => $row['main'],
        'discount_percentage' => $off,
        'discount_duration' => Plan::DISCOUNT_FOREVER,
        'discount_duration_months' => null,
        'discount_ends_at' => $until,
    ];
}
$write($plansTo, [
    'billing_yearly_discount_percentage' => $yearly,
    YearlyOfferBanner::ENABLED => '1',
    YearlyOfferBanner::ENDS_ON => $yearlyUntil,
    REMEMBERED => json_encode(array_map(fn (array $values): int => (int) $values['price_cents'], $plansTo) + $remembered),
]);

echo "\n== Stripe ==\n";
$stripe = new StripeClient((string) config('services.stripe.secret'));
foreach ($rows as $row) {
    $slug = (string) $row['plan']->slug;
    try {
        $result = $sync->syncPlan(Plan::query()->where('slug', $slug)->firstOrFail());
        if (empty($result['success'])) {
            $putBack("{$slug}: ".(string) ($result['message'] ?? 'Stripe gave no reason'));
        }
        $plan = Plan::query()->where('slug', $slug)->firstOrFail();
        $monthly = $stripe->prices->retrieve((string) $plan->stripe_price_monthly);
        $year = $stripe->prices->retrieve((string) $plan->stripe_price_yearly);
        $coupon = $stripe->coupons->retrieve((string) $plan->stripe_coupon_id);
    } catch (Throwable $exception) {
        $putBack("{$slug}: ".$exception->getMessage());
    }
    $problems = array_keys(array_filter([
        'the monthly price' => (int) $monthly->unit_amount !== $row['main'] || ! $monthly->active || (string) $monthly->recurring->interval !== 'month',
        'the yearly price' => (int) $year->unit_amount !== $yearlyOf($row['main'], $yearly) || ! $year->active || (string) $year->recurring->interval !== 'year',
        'the coupon' => (float) $coupon->percent_off !== (float) $off || (string) $coupon->duration !== 'forever' || ! $coupon->valid || ! empty($coupon->redeem_by),
        'what a new buyer pays' => (int) $plan->getEffectivePriceCents() !== $row['today'] || ! $plan->hasStandingOffer(),
    ]));
    if ($problems !== []) {
        $putBack("{$slug}: wrong at Stripe: ".implode(', ', $problems));
    }
    printf("  %s: monthly %s (%s) | yearly %s (%s) | coupon %s, %d%% for good | a new buyer pays %s a month\n", $slug,
        $usd((int) $monthly->unit_amount), $monthly->id, $usd((int) $year->unit_amount), $year->id, $coupon->id, (int) $coupon->percent_off, $usd((int) $plan->getEffectivePriceCents()));
}

echo "\nDONE: every plan on sale has its new main price and the {$off}% standing offer; yearly discount {$yearly}%; the yearly offer bar is on until ".Carbon::parse($yearlyUntil)->format('j F Y').".\n";
