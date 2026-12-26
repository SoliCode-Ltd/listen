<?php

namespace App\Models;

use App\Services\Analytics\BusinessStatsService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Something the business spent (Billing → Spending): advertising, a subscription,
 * a store account, servers, or what an AI provider's own bill says a month cost.
 * Amounts are kept in the currency paid, in its smallest unit. One that repeats
 * is paid again on the same day of each month after, until it ends.
 */
class Expense extends Model
{
    public const AI_PROVIDER = 'ai_provider';

    public const ADS = 'ads';

    public const SOFTWARE = 'software';

    public const STORES = 'stores';

    public const HOSTING = 'hosting';

    public const OTHER = 'other';

    public const CATEGORIES = [
        self::AI_PROVIDER => 'AI provider\'s own bill',
        self::ADS => 'Advertising',
        self::SOFTWARE => 'Subscriptions and tools',
        self::STORES => 'App store accounts',
        self::HOSTING => 'Servers and domains',
        self::OTHER => 'Other',
    ];

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_GOOGLE_ADS = 'google_ads';

    public const SOURCE_META_ADS = 'meta_ads';

    protected $fillable = [
        'category', 'label', 'amount_minor', 'currency', 'spent_on', 'repeats_monthly', 'ends_on',
        'source', 'reference', 'meta', 'note',
    ];

    // Kept by hand unless its sender says otherwise.
    protected $attributes = [
        'source' => self::SOURCE_MANUAL,
        'repeats_monthly' => false,
    ];

    protected $casts = [
        'amount_minor' => 'integer',
        'spent_on' => 'date',
        'ends_on' => 'date',
        'repeats_monthly' => 'boolean',
        'meta' => 'array',
    ];

    // Added, changed or removed, by hand or by itself: the dashboard's kept figures are thrown away.
    protected static function booted(): void
    {
        $forget = fn () => rescue(fn () => BusinessStatsService::forgetSnapshots(), null, false);
        static::saved($forget);
        static::deleted($forget);
    }

    public static function categoryLabel(string $category): string
    {
        return self::CATEGORIES[$category] ?? ucfirst(str_replace('_', ' ', $category));
    }

    public function isAutomatic(): bool
    {
        return ($this->source ?? self::SOURCE_MANUAL) !== self::SOURCE_MANUAL;
    }

    /**
     * The days it was paid, up to $until: its own day, and for one that repeats,
     * the same day of each month after (the month's last day when the month is
     * shorter), until it ends.
     *
     * @return list<string> Y-m-d
     */
    public function paidOn(Carbon $until): array
    {
        $first = $this->spent_on?->copy()->startOfDay();
        if ($first === null) {
            return [];
        }
        $until = $until->copy()->endOfDay();
        $last = $this->ends_on !== null && $this->ends_on->copy()->endOfDay()->lessThan($until) ? $this->ends_on->copy()->endOfDay() : $until;
        if (! $this->repeats_monthly) {
            return $first->lessThanOrEqualTo($until) ? [$first->format('Y-m-d')] : [];
        }

        $days = [];
        for ($i = 0; $i < 600; $i++) {
            $day = $first->copy()->addMonthsNoOverflow($i);
            if ($day->greaterThan($last)) {
                break;
            }
            $days[] = $day->format('Y-m-d');
        }

        return $days;
    }
}
