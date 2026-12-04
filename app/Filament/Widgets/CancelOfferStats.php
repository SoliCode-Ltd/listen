<?php

namespace App\Filament\Widgets;

use App\Models\CancelOffer;
use App\Services\Billing\CancelOffers;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Billing → Cancel offers: over the last 90 days, how many members saw the offer to stay,
 * how many took it and how many cancelled anyway; and of those who took it 60 days ago or
 * more, how many still subscribe. The offer before a renewal first; the one made while a
 * renewal is unpaid (taken = paid) counted apart, once its table columns are there.
 */
class CancelOfferStats extends BaseWidget
{
    protected static bool $isDiscovered = false;

    /** How long after taking the offer a member counts as kept. */
    public const KEPT_AFTER_DAYS = 60;

    protected function getStats(): array
    {
        $recent = CancelOffer::query()->renewalOffers()->where('shown_at', '>=', now()->subDays(90));
        $seen = (clone $recent)->count();
        $took = (clone $recent)->whereNotNull('accepted_at')->count();
        $left = (clone $recent)->whereNull('accepted_at')->whereNotNull('declined_at')->count();
        $share = fn (int $n): string => $seen > 0 ? round($n * 100 / $seen).'% of those who saw it' : '';

        // Long enough ago to tell whether the offer kept them.
        $settled = CancelOffer::query()->renewalOffers()->whereNotNull('accepted_at')
            ->where('accepted_at', '<=', now()->subDays(self::KEPT_AFTER_DAYS))->get();
        $kept = $settled->filter(fn (CancelOffer $offer): bool => $offer->stillSubscribed())->count();

        return array_merge([
            Stat::make('Saw the offer, last 90 days', (string) $seen)
                ->description('Pressed "Cancel subscription" and were offered '.CancelOffers::PERCENT.'% off'),
            Stat::make('Took the offer', (string) $took)->description($share($took)),
            Stat::make('Cancelled anyway', (string) $left)->description($share($left)),
            Stat::make('Closed the dialog', (string) max(0, $seen - $took - $left))->description('Neither took it nor cancelled'),
            Stat::make('Still subscribed '.self::KEPT_AFTER_DAYS.' days later', $settled->isEmpty() ? '—' : $kept.' of '.$settled->count())
                ->description($settled->isEmpty()
                    ? 'Nobody took the offer '.self::KEPT_AFTER_DAYS.' days ago or more yet'
                    : round($kept * 100 / $settled->count()).'% of those who took it'),
        ], $this->unpaidStats());
    }

    /** @return list<Stat> */
    private function unpaidStats(): array
    {
        if (! CancelOffer::kindsReady()) {
            return [];
        }
        $recent = CancelOffer::query()->unpaidOffers()->where('shown_at', '>=', now()->subDays(90));
        $seen = (clone $recent)->count();
        $paid = (clone $recent)->whereNotNull('paid_at')->count();
        $left = (clone $recent)->whereNull('paid_at')->whereNotNull('declined_at')->count();
        $share = fn (int $n): string => $seen > 0 ? round($n * 100 / $seen).'% of those who saw it' : '';

        return [
            Stat::make('Renewal unpaid: saw the offer, last 90 days', (string) $seen)
                ->description('In the grace days, offered to pay '.CancelOffers::PERCENT.'% less now'),
            Stat::make('Renewal unpaid: paid and kept the plan', (string) $paid)->description($share($paid)),
            Stat::make('Renewal unpaid: cancelled anyway', (string) $left)->description($share($left)),
        ];
    }
}
