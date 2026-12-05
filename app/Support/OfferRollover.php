<?php

namespace App\Support;

use App\Models\Plan;
use App\Models\SiteSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Keeps the offers running until the owner ends them: when the plans' standing offer ("30% off
 * every month", scripts/support/price_offer.php) reaches its last day, that day moves on by five
 * days (10 December becomes 15 December, then 20 December), and the yearly offer bar's last day
 * by ten. The owner's choice (5 December 2026), switched off in Admin → Billing settings.
 *
 * Run by plans:expire-discounts, every five minutes, before it ends anything: an offer is moved
 * on in the last quarter of an hour of its last day, so no buyer ever meets the plan without it.
 * Only standing offers: an offer for a first month or first months ends on its date as before.
 * Nothing changes at Stripe, where the offer's coupon has no last day.
 */
final class OfferRollover
{
    public const ENABLED = 'offer_auto_extend';

    public const MONTHLY_DAYS = 'offer_auto_extend_days';

    public const YEARLY_DAYS = 'offer_auto_extend_yearly_days';

    public const GROUP = 'billing';

    public const DEFAULT_MONTHLY_DAYS = 5;

    public const DEFAULT_YEARLY_DAYS = 10;

    /** How long before its end an offer is moved on: three runs of the command, should one be missed. */
    public const MINUTES_BEFORE = 15;

    /** On unless the owner switched it off. */
    public static function enabled(): bool
    {
        return (string) SiteSetting::get(self::ENABLED, '1') !== '0';
    }

    public static function monthlyDays(): int
    {
        return self::days(self::MONTHLY_DAYS, self::DEFAULT_MONTHLY_DAYS);
    }

    public static function yearlyDays(): int
    {
        return self::days(self::YEARLY_DAYS, self::DEFAULT_YEARLY_DAYS);
    }

    /**
     * Moves on what is due. Returns what moved: each plan's new last moment, and the yearly
     * bar's new last day.
     *
     * @return array{plans: array<string, string>, yearly: ?string}
     */
    public static function roll(?CarbonImmutable $now = null): array
    {
        $moved = ['plans' => [], 'yearly' => null];
        if (! self::enabled()) {
            return $moved;
        }
        $due = ($now ?? CarbonImmutable::now())->addMinutes(self::MINUTES_BEFORE);

        $plans = Plan::query()
            ->where('discount_percentage', '>', 0)
            ->where('discount_duration', Plan::DISCOUNT_FOREVER)
            ->whereNotNull('discount_ends_at')
            ->where('discount_ends_at', '<=', $due)
            ->get();
        foreach ($plans as $plan) {
            $end = self::after(CarbonImmutable::instance($plan->discount_ends_at), $due, self::monthlyDays());
            $plan->forceFill(['discount_ends_at' => $end])->save();
            $moved['plans'][(string) $plan->slug] = $end->toDateTimeString();
        }

        $bar = YearlyOfferBanner::enabled() ? YearlyOfferBanner::endsOn() : null;
        if ($bar !== null && $bar->endOfDay()->lessThanOrEqualTo($due)) {
            $end = self::after($bar->endOfDay(), $due, self::yearlyDays())->toDateString();
            SiteSetting::set(YearlyOfferBanner::ENDS_ON, $end, YearlyOfferBanner::GROUP);
            $moved['yearly'] = $end;
        }

        if ($moved['plans'] !== [] || $moved['yearly'] !== null) {
            Log::info('Offers moved on by themselves.', $moved);
        }

        return $moved;
    }

    /** The end moved on by whole steps of $days until it is past what is due. */
    private static function after(CarbonImmutable $end, CarbonImmutable $due, int $days): CarbonImmutable
    {
        do {
            $end = $end->addDays($days);
        } while ($end->lessThanOrEqualTo($due));

        return $end;
    }

    private static function days(string $key, int $default): int
    {
        $value = (int) SiteSetting::get($key, $default);

        return $value >= 1 && $value <= 365 ? $value : $default;
    }
}
