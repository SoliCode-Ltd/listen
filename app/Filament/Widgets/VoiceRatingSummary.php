<?php

namespace App\Filament\Widgets;

use App\Models\VoiceRating;
use App\Support\VoiceRatingLabels;
use Filament\Widgets\Widget;

/**
 * Content → Voice ratings, above the members: the last 30 days in numbers, and each dialect and
 * voice from the worst rated (rows with too few ratings to mean much are greyed and last).
 */
class VoiceRatingSummary extends Widget
{
    protected static bool $isDiscovered = false;

    /** Fewer ratings than this and a row says little: it is greyed and listed last. */
    public const ENOUGH = 10;

    protected string $view = 'filament.widgets.voice-rating-summary';

    protected int|string|array $columnSpan = 'full';

    protected function getViewData(): array
    {
        if (! VoiceRatingLabels::ready()) {
            return ['total' => 0, 'rows' => [], 'stats' => []];
        }
        $recent = VoiceRating::query()->whereNotNull('rating')->where('rated_at', '>=', now()->subDays(30))->get();
        $total = $recent->count();
        $up = $recent->where('rating', VoiceRating::UP)->count();
        $topReason = $recent->where('rating', VoiceRating::DOWN)->whereNotNull('reason')->countBy('reason')->sortDesc();
        $topGroup = $recent->where('rating', VoiceRating::DOWN)->countBy(fn (VoiceRating $r): string => $r->group())->sortDesc();

        $rows = $recent->groupBy(fn (VoiceRating $r): string => $r->group().'|'.VoiceRatingLabels::voice($r))
            ->map(function ($set, string $key): array {
                [$group, $voice] = explode('|', $key, 2);
                $n = $set->count();
                $reasons = $set->where('rating', VoiceRating::DOWN)->countBy('reason');

                return [
                    'dialect' => VoiceRatingLabels::groupLabel($group),
                    'voice' => $voice,
                    'rated' => $n,
                    'right' => (int) round($set->where('rating', VoiceRating::UP)->count() * 100 / max(1, $n)),
                    'wrong_dialect' => (int) ($reasons['wrong_dialect'] ?? 0),
                    'mispronounced' => (int) ($reasons['mispronounced'] ?? 0),
                    'robotic' => (int) ($reasons['robotic'] ?? 0),
                    'other' => (int) (($reasons['other'] ?? 0) + ($reasons[''] ?? 0)),
                    'few' => $n < self::ENOUGH,
                ];
            })
            ->sortBy(fn (array $row): array => [$row['few'] ? 1 : 0, $row['right'], -$row['rated']])
            ->values()->all();

        return [
            'total' => $total,
            'rows' => $rows,
            'stats' => [
                'Ratings, last 30 days' => (string) $total,
                'Sounds right' => $total > 0 ? round($up * 100 / $total).'%' : '—',
                'Members who rated' => (string) $recent->pluck('user_id')->unique()->count(),
                'Most reported problem' => $topReason->isNotEmpty()
                    ? VoiceRating::reasonLabel((string) $topReason->keys()->first()).($topGroup->isNotEmpty() ? ' · '.VoiceRatingLabels::groupLabel((string) $topGroup->keys()->first()) : '')
                    : '—',
            ],
        ];
    }
}
