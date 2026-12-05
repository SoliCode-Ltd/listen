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
 * REHEARSE=1 (price-offer-rehearse, on staging only) runs the whole apply against the Stripe
 * SANDBOX, with sandbox keys kept in .env and used for this run only: the offer set, its last
 * day moved on, the offer run out and on again, and everything put back, each step read back
 * from Stripe. The site's own writes are inside one database transaction that is rolled back.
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
use Illuminate\Support\Facades\Artisan;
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
$rehearse = getenv('REHEARSE') === '1';
$apply = getenv('APPLY') === '1' || $rehearse;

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
$rememberedNow = function (): array {
    $kept = json_decode((string) SiteSetting::query()->where('key', REMEMBERED)->value('value'), true);

    return is_array($kept) ? $kept : [];
};
$plansOnSale = fn () => Plan::query()->subscriptionPlans()->where('is_active', true)->where('price_cents', '>', 0)->orderBy('price_cents')->get();

// A plan as it is, and as the offer would have it: what is done to it, what a buyer pays, its main price.
$rowFor = function (Plan $plan) use ($off, $site, $mainFor, $rememberedNow, $fail, $usd): array {
    $main = (int) $plan->price_cents;
    $percent = (int) $plan->discount_percentage;
    if ($percent <= 0 && (int) ($rememberedNow()[$plan->slug] ?? 0) === $main) {
        // Raised by an earlier run, and its offer ran out since: the offer comes back on it.
        return ['plan' => $plan, 'today' => $site($main), 'main' => $main, 'what' => 'offer back on (already raised)'];
    }
    if ($percent <= 0) {
        $newMain = $mainFor($main);
        if ($newMain === null) {
            $fail("{$plan->slug}: no main price gives exactly {$usd($main)} after {$off}% off. Nothing was changed.");
        }

        return ['plan' => $plan, 'today' => $main, 'main' => $newMain, 'what' => 'raised'];
    }
    if ($percent === $off && $plan->discountDuration() === Plan::DISCOUNT_FOREVER) {
        // Already under this offer (running or ended): the main price stays, only the date moves.
        return ['plan' => $plan, 'today' => $site($main), 'main' => $main, 'what' => 'date only'];
    }
    $fail("{$plan->slug} has another offer ({$percent}%, ".$plan->discountDuration().'). Take it off in Admin -> Plans first. Nothing was changed.');
};

// Everything as it is now, to put back if it ever comes to that.
$columns = ['price_cents', 'discount_percentage', 'discount_duration', 'discount_duration_months', 'discount_ends_at'];
$stripeIds = ['stripe_price_monthly', 'stripe_price_yearly', 'stripe_coupon_id'];
$settings = ['billing_yearly_discount_percentage', YearlyOfferBanner::ENABLED, YearlyOfferBanner::ENDS_ON, REMEMBERED];
$backupOf = function (array $rows) use ($columns, $stripeIds, $settings): array {
    $backup = ['plans' => [], 'settings' => []];
    foreach ($rows as $row) {
        $backup['plans'][$row['plan']->slug] = array_intersect_key($row['plan']->getRawOriginal(), array_flip([...$columns, ...$stripeIds]));
    }
    foreach ($settings as $key) {
        $backup['settings'][$key] = SiteSetting::query()->where('key', $key)->value('value');
    }

    return $backup;
};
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

/*
 * Sets the offer on these plans and reads everything back from Stripe. Null when every plan is
 * exactly as meant; else what is not (the caller then puts everything back).
 */
$setOffer = function (array $rows, Carbon $until, object $sync, StripeClient $stripe) use ($off, $yearly, $yearlyUntil, $yearlyOf, $usd, $write, $rememberedNow): ?string {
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
        REMEMBERED => json_encode(array_map(fn (array $values): int => (int) $values['price_cents'], $plansTo) + $rememberedNow()),
    ]);

    echo "\n== Stripe ==\n";
    foreach ($rows as $row) {
        $slug = (string) $row['plan']->slug;
        try {
            $result = $sync->syncPlan(Plan::query()->where('slug', $slug)->firstOrFail());
            if (empty($result['success'])) {
                return "{$slug}: ".(string) ($result['message'] ?? 'Stripe gave no reason');
            }
            $plan = Plan::query()->where('slug', $slug)->firstOrFail();
            $monthly = $stripe->prices->retrieve((string) $plan->stripe_price_monthly);
            $year = $stripe->prices->retrieve((string) $plan->stripe_price_yearly);
            $coupon = $stripe->coupons->retrieve((string) $plan->stripe_coupon_id);
        } catch (Throwable $exception) {
            return "{$slug}: ".$exception->getMessage();
        }
        $problems = array_keys(array_filter([
            'the monthly price' => (int) $monthly->unit_amount !== $row['main'] || ! $monthly->active || (string) $monthly->recurring->interval !== 'month',
            'the yearly price' => (int) $year->unit_amount !== $yearlyOf($row['main'], $yearly) || ! $year->active || (string) $year->recurring->interval !== 'year',
            'the coupon' => (float) $coupon->percent_off !== (float) $off || (string) $coupon->duration !== 'forever' || ! $coupon->valid || ! empty($coupon->redeem_by),
            'what a new buyer pays' => (int) $plan->getEffectivePriceCents() !== $row['today'] || ! $plan->hasStandingOffer(),
        ]));
        if ($problems !== []) {
            return "{$slug}: wrong at Stripe: ".implode(', ', $problems);
        }
        printf("  %s: monthly %s (%s) | yearly %s (%s) | coupon %s, %d%% for good | a new buyer pays %s a month\n", $slug,
            $usd((int) $monthly->unit_amount), $monthly->id, $usd((int) $year->unit_amount), $year->id, $coupon->id, (int) $coupon->percent_off, $usd((int) $plan->getEffectivePriceCents()));
    }

    return null;
};

/*
 * Everything as the backup has it: the plans with the Stripe prices they had (made active
 * again, the ones this run made archived) and the settings, then Stripe synced to that.
 */
$putBack = function (array $backup, string $why, object $sync, StripeClient $stripe) use ($write): void {
    echo "\nNOT AS MEANT: {$why}\nPutting everything back as it was.\n";
    $made = Plan::query()->whereIn('slug', array_keys($backup['plans']))->get()->keyBy('slug');
    $write($backup['plans'], $backup['settings']);
    foreach ($backup['plans'] as $slug => $values) {
        foreach (['stripe_price_monthly', 'stripe_price_yearly'] as $column) {
            $before = trim((string) ($values[$column] ?? ''));
            $now = trim((string) ($made[$slug]->{$column} ?? ''));
            if ($before === '' || $before === $now) {
                continue;
            }
            try {
                $stripe->prices->update($before, ['active' => true]);
                if ($now !== '') {
                    $stripe->prices->update($now, ['active' => false]);
                }
            } catch (Throwable $exception) {
                echo "  {$slug}: {$column} {$before} could not be made active again (".$exception->getMessage()."); the sync below makes a price of the same amount\n";
            }
        }
        $again = $sync->syncPlan(Plan::query()->where('slug', $slug)->firstOrFail());
        echo "  {$slug}: put back; Stripe synced to it again: ", ! empty($again['success']) ? 'yes' : 'NO ('.($again['message'] ?? '').')', "\n";
    }
};

$yearlyNow = SiteSetting::yearlyDiscountPercent();
$plans = $plansOnSale();
if ($plans->isEmpty()) {
    $fail('No paid plan is on sale on this site.');
}

echo "== The offer ==\n";
printf("  %d%% off every plan, kept for as long as the buyer stays subscribed, until %s UTC\n", $off, $until->format('j F Y H:i'));
printf("  yearly discount: %d%% now, %d%% after | yearly offer bar: on, last day %s\n", $yearlyNow, $yearly, Carbon::parse($yearlyUntil)->format('j F Y'));

// The last days as they stand, and whether they move on by themselves (App\Support\OfferRollover).
echo "\n== Offer dates now ==\n";
if (class_exists(\App\Support\OfferRollover::class)) {
    $on = \App\Support\OfferRollover::enabled();
    printf("  moving on by itself: %s | plans' offer by %d days, yearly offer bar by %d days\n", $on ? 'on' : 'off',
        \App\Support\OfferRollover::monthlyDays(), \App\Support\OfferRollover::yearlyDays());
    foreach ($plans as $plan) {
        $end = $plan->discount_ends_at;
        $standing = (int) $plan->discount_percentage > 0 && $plan->discountDuration() === Plan::DISCOUNT_FOREVER;
        printf("  %s: %s\n", $plan->slug, ! $standing ? 'no standing offer on it now' : ($end === null ? 'no last day' : sprintf('last day %s UTC%s',
            $end->format('j F Y H:i'), $on ? ', then '.$end->copy()->addDays(\App\Support\OfferRollover::monthlyDays())->format('j F Y').' (moved in its last '.\App\Support\OfferRollover::MINUTES_BEFORE.' minutes)' : ', and it ends then')));
    }
    $bar = YearlyOfferBanner::endsOn();
    printf("  yearly offer bar: %s, %s\n", YearlyOfferBanner::enabled() ? 'on' : 'off', $bar === null ? 'no last day'
        : 'last day '.$bar->format('j F Y').($on && YearlyOfferBanner::enabled() ? ', then '.$bar->addDays(\App\Support\OfferRollover::yearlyDays())->format('j F Y') : ''));
} else {
    echo "  this site's code does not move them on by itself\n";
}

echo "\n== Plans on sale ==\n";
$rows = [];
foreach ($plans as $plan) {
    $row = $rowFor($plan);
    $main = (int) $plan->price_cents;
    $subs = Schema::hasTable('subscriptions')
        ? DB::table('subscriptions')->where('plan_id', $plan->id)->where('status', 'active')->count()
        : 0;
    $rows[] = $row;
    printf("%s (#%d) %s | subscriptions active %d\n", $plan->slug, $plan->id, $row['what'], $subs);
    printf("  monthly: main price %s -> %s | a new buyer pays %s -> %s\n", $usd($main), $usd($row['main']), $usd((int) $plan->getEffectivePriceCents()), $usd($site($row['main'])));
    printf("  yearly:  %s -> %s (%s a month)\n", $usd($yearlyOf($main, $yearlyNow)), $usd($yearlyOf($row['main'], $yearly)), $usd((int) round($yearlyOf($row['main'], $yearly) / 12)));
    printf("  Stripe now: monthly price %s | yearly price %s | coupon %s\n", $plan->stripe_price_monthly ?: '-', $plan->stripe_price_yearly ?: '-', $plan->stripe_coupon_id ?: '-');
}

$waiting = Schema::hasTable('plan_changes') ? PlanChange::query()->scheduled()->count() : 0;
echo "\nMoves to a lower plan waiting for a renewal: {$waiting} (each keeps the price it was booked at)\n";

if (! $apply) {
    echo "\nNothing was changed (run price-offer-apply on live to change it).\n";
    exit(0);
}

if ($rehearse) {
    // ---------- The whole apply in the Stripe sandbox, on staging: nothing is kept.
    if (str_contains(strtolower((string) config('app.url')), 'listenai.studio')) {
        $fail('This is the live site: the rehearsal runs on staging only. Nothing was changed.');
    }
    $env = (string) @file_get_contents(getcwd().'/.env');
    $sandboxKey = preg_match('/^[ \t]*(?:#[ \t]*)?[A-Za-z0-9_]+[ \t]*=[ \t]*["\']?(sk_test_[A-Za-z0-9]{16,})/m', $env, $m) === 1 ? $m[1] : trim((string) config('services.stripe.secret'));
    if (! str_starts_with($sandboxKey, 'sk_test_')) {
        $fail('This server holds no Stripe sandbox key: nothing is rehearsed. Nothing was changed.');
    }
    // For this run only: the sandbox key, and the sync allowed (it is the sandbox it changes).
    config(['services.stripe.secret' => $sandboxKey, 'cashier.secret' => $sandboxKey, 'listen.live_actions' => true]);
    $sync = app(StripeProductSyncService::class);
    $stripe = new StripeClient($sandboxKey);
    $failed = 0;
    $check = function (string $what, bool $ok, string $detail = '') use (&$failed): void {
        echo '  '.($ok ? 'passed' : 'FAILED').'  '.$what.($detail !== '' ? '  ['.$detail.']' : '')."\n";
        $failed += $ok ? 0 : 1;
    };
    $idsOf = fn (): array => $plansOnSale()->mapWithKeys(fn (Plan $plan): array => [$plan->slug => [$plan->stripe_price_monthly, $plan->stripe_price_yearly, $plan->stripe_coupon_id]])->all();
    $rowsNow = fn (): array => $plansOnSale()->map(fn (Plan $plan): array => $rowFor($plan))->all();
    $whats = fn (array $rows): array => array_values(array_unique(array_column($rows, 'what')));

    DB::beginTransaction();
    try {
        echo "\n== Rehearsal in the Stripe sandbox ==\n0. Today's plans, made in the sandbox (the stand-in for live)\n";
        foreach ($plansOnSale() as $plan) {
            // Live's own ids mean nothing in the sandbox: the sync makes the plan there as it is today.
            $plan->forceFill(['stripe_product_id' => null, 'stripe_price_monthly' => null, 'stripe_price_yearly' => null, 'stripe_coupon_id' => null])->saveQuietly();
            $made = $sync->syncPlan($plan->fresh());
            $check("{$plan->slug} as it is today", ! empty($made['success']), (string) ($made['message'] ?? ''));
        }
        $rows = $rowsNow();
        $backup = $backupOf($rows);
        $today = $idsOf();

        echo "\n1. The offer is set\n";
        $why = $setOffer($rows, $until, $sync, $stripe);
        $check('every plan raised, with its prices and coupon as meant at Stripe', $why === null, (string) $why);
        $first = $idsOf();

        echo "\n2. The last day is moved on a week\n";
        $rows = $rowsNow();
        $check('every plan is "date only": no price is raised twice', $whats($rows) === ['date only'], implode(', ', $whats($rows)));
        $why = $setOffer($rows, $until->copy()->addWeek(), $sync, $stripe);
        $check('set again, with the same prices and the same coupons', $why === null && $idsOf() === $first, (string) $why);

        echo "\n3. The offer runs out, then is on again\n";
        Plan::query()->whereIn('slug', array_keys($first))->update(['discount_ends_at' => now()->subMinute()]);
        Artisan::call('plans:expire-discounts');
        $ended = $plansOnSale();
        $check('no plan gives the offer any more', $ended->every(fn (Plan $plan): bool => ! $plan->hasActiveDiscount() && $plan->stripe_coupon_id === null));
        $kept = collect($first)->every(fn (array $ids): bool => (bool) rescue(fn () => $stripe->coupons->retrieve((string) $ids[2])->valid, false, false));
        $check('its coupons are still in Stripe, for the moves booked with them', $kept);
        $rows = $rowsNow();
        $check('every plan is "offer back on": the main prices are remembered', $whats($rows) === ['offer back on (already raised)'], implode(', ', $whats($rows)));
        $why = $setOffer($rows, $until, $sync, $stripe);
        $check('on again, with the same prices and the same coupons', $why === null && $idsOf() === $first, (string) $why);

        echo "\n4. Everything is put back\n";
        $putBack($backup, 'the rehearsal of putting back', $sync, $stripe);
        $back = $plansOnSale();
        $asBefore = $back->every(fn (Plan $plan): bool => array_intersect_key($plan->getRawOriginal(), $backup['plans'][$plan->slug]) == $backup['plans'][$plan->slug]);
        $check('every plan has its price, no offer and the Stripe prices it had', $asBefore && $idsOf() === $today);
        $settingsBack = collect($backup['settings'])->every(fn ($value, string $key): bool => SiteSetting::query()->where('key', $key)->value('value') === $value);
        $check('the yearly discount, the bar and the remembered prices are as before', $settingsBack);
        $live = collect($today)->every(fn (array $ids): bool => $stripe->prices->retrieve((string) $ids[0])->active && $stripe->prices->retrieve((string) $ids[1])->active);
        $archived = collect($first)->every(fn (array $ids): bool => ! $stripe->prices->retrieve((string) $ids[0])->active && ! $stripe->prices->retrieve((string) $ids[1])->active);
        $check('at Stripe the prices of before are active, and the raised ones archived', $live && $archived);
    } finally {
        // Staging keeps nothing: the plans and settings are as they were.
        try {
            DB::rollBack();
        } catch (Throwable) {
            // A lost connection has already undone it.
        }
        foreach ($settings as $key) {
            Cache::forget("site_setting.{$key}");
        }
        echo "\nNothing was kept on the site. The sandbox keeps the test products, prices and coupons it was given.\n";
    }
    echo $failed === 0 ? "\nREHEARSAL OK\n" : "\n{$failed} FAILED\n";
    exit($failed === 0 ? 0 : 1);
}

if (! LiveServer::allowsCustomerActions()) {
    $fail('Only the live site makes Stripe prices (this site has LISTEN_LIVE_ACTIONS off). Nothing was changed.');
}
$sync = app(StripeProductSyncService::class);
if (! $sync->isConfigured()) {
    $fail('Stripe is not set up on this site. Nothing was changed.');
}

$backup = $backupOf($rows);
echo "\n== Before (backup) ==\n".json_encode($backup, JSON_UNESCAPED_SLASHES)."\n";

$stripe = new StripeClient((string) config('services.stripe.secret'));
$why = $setOffer($rows, $until, $sync, $stripe);
if ($why !== null) {
    $putBack($backup, $why, $sync, $stripe);
    $fail('Put back as it was. Look at the lines above before trying again.');
}

echo "\nDONE: every plan on sale has its new main price and the {$off}% standing offer; yearly discount {$yearly}%; the yearly offer bar is on until ".Carbon::parse($yearlyUntil)->format('j F Y').".\n";
