<?php

namespace App\Filament\Widgets;

use App\Support\VoiceRatingLabels;
use App\Support\VoiceRatingStats;
use Filament\Widgets\Widget;

/**
 * Content → Voice ratings, above the members: the last 30 days in numbers, and each dialect and
 * voice from the worst rated (rows with too few ratings to mean much are greyed and last). The
 * numbers are VoiceRatingStats's: members only, staff and test members left out.
 */
class VoiceRatingSummary extends Widget
{
    protected static bool $isDiscovered = false;

    /** Fewer ratings than this and a row says little: it is greyed and listed last. */
    public const ENOUGH = VoiceRatingStats::ENOUGH;

    protected string $view = 'filament.widgets.voice-rating-summary';

    protected int|string|array $columnSpan = 'full';

    protected function getViewData(): array
    {
        if (! VoiceRatingLabels::ready()) {
            return ['rows' => [], 'stats' => []];
        }
        $s = VoiceRatingStats::summary(30);

        return [
            'rows' => $s['rows'],
            'stats' => [
                'Ratings, last 30 days' => (string) $s['total'],
                'Sounds right' => $s['right_percent'] !== null ? $s['right_percent'].'%' : '—',
                'Members who rated' => (string) $s['members'],
                'Most reported problem' => $s['top_problem'] ?? '—',
            ],
        ];
    }
}
