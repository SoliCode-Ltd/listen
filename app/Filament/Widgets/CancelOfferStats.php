<?php

namespace App\Filament\Widgets;

use App\Models\CancelOffer;
use App\Services\Billing\CancelOffers;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Billing → Cancel offers: over the last 90 days, how many members saw the offer to stay,
 * how many took it and how many cancelled anyway; and of those who took it 60 days ago or
 * more, how many still subscribe.
 */
class CancelOfferStats extends BaseWidget
{
    protected static bool $isDiscovered = false;

    /** How long after taking the offer a member counts as kept. */
    public const KEPT_AFTER_DAYS = 60;

    protected function getStats(): array
    {
        $recent = CancelOffer::query()->where('shown_at', '>=', now()->subDays(90));
        $seen = (clone $recent)->count();
        $took = (clone $recent)->whereNotNull('accepted_at')->count();
        $left = (clone $recent)->whereNull('accepted_at')->whereNotNull('declined_at')->count();
        $share = fn (int $n): string => $seen > 0 ? round($n * 100 / $seen).'% of those who saw it' : '';

        // Long enough ago to tell whether the offer kept them.
        $settled = CancelOffer::query()->whereNotNull('accepted_at')
            ->where('accepted_at', '<=', now()->subDays(self::KEPT_AFTER_DAYS))->get();
        $kept = $settled->filter(fn (CancelOffer $offer): bool => $offer->stillSubscribed())->count();

        return [
            Stat::make('Saw the offer, last 90 days', (string) $seen)
                ->description('Pressed "Cancel subscription" and were offered '.CancelOffers::PERCENT.'% off'),
            Stat::make('Took the offer', (string) $took)->description($share($took)),
            Stat::make('Cancelled anyway', (string) $left)->description($share($left)),
            Stat::make('Closed the dialog', (string) max(0, $seen - $took - $left))->description('Neither took it nor cancelled'),
            Stat::make('Still subscribed '.self::KEPT_AFTER_DAYS.' days later', $settled->isEmpty() ? '—' : $kept.' of '.$settled->count())
                ->description($settled->isEmpty()
                    ? 'Nobody took the offer '.self::KEPT_AFTER_DAYS.' days ago or more yet'
                    : round($kept * 100 / $settled->count()).'% of those who took it'),
        ];
    }
}
