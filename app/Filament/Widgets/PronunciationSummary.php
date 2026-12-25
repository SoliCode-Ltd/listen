<?php

namespace App\Filament\Widgets;

use App\Support\PronunciationStats;
use Filament\Widgets\Widget;

/**
 * Content → Pronunciations, above the words: how much members use the «النُطق» button
 * (App\Support\PronunciationStats). Staff and test members are left out and counted apart.
 */
class PronunciationSummary extends Widget
{
    protected static bool $isDiscovered = false;

    protected string $view = 'filament.widgets.pronunciation-summary';

    protected int|string|array $columnSpan = 'full';

    protected function getViewData(): array
    {
        $t = PronunciationStats::totals();
        $many = fn (int $n, string $one, string $more): string => $n.' '.($n === 1 ? $one : $more);

        return [
            // Each card: its large figure, then an optional smaller line under it.
            'stats' => [
                'Members who saved a word' => [(string) $t['members'], null],
                'Words saved now' => [(string) $t['words'], $t['words_week'].' saved in the last 7 days'],
                'Voices that used a saved word (30 days)' => [(string) $t['voices']['month'], 'Today '.$t['voices']['today'].' · last 7 days '.$t['voices']['week']],
                'Members whose voices used one (30 days)' => [(string) $t['voice_members'], null],
            ],
            'note' => 'The button is on for: '.PronunciationStats::reach().'. Staff and test accounts are left out of these figures: they have '
                .$many($t['staff']['words'], 'saved word', 'saved words').' and made '.$many($t['staff']['voices'], 'voice', 'voices').' with one in the last 30 days.',
        ];
    }
}
