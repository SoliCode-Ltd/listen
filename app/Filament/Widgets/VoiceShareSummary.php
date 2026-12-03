<?php

namespace App\Filament\Widgets;

use App\Support\VoiceShareStats;
use Filament\Widgets\Widget;

/**
 * Content → Shared voices, above the links: every member's link added up (staff and test
 * members' own links left out), from the first share to now.
 */
class VoiceShareSummary extends Widget
{
    protected static bool $isDiscovered = false;

    protected string $view = 'filament.widgets.voice-share-summary';

    protected int|string|array $columnSpan = 'full';

    protected function getViewData(): array
    {
        $t = VoiceShareStats::totals();

        return [
            'stats' => [
                'Voices shared' => $t['links'].' by '.$t['members'].' '.($t['members'] === 1 ? 'member' : 'members'),
                'Links live now' => (string) $t['live'],
                'Sent' => 'Copied '.$t['sent']['copy'].' · Sheet '.$t['sent']['sheet'].' · File '.$t['sent']['file'],
                'Pages opened' => (string) $t['opens'],
                'Plays' => (string) $t['plays'],
                'People who played (about)' => (string) $t['listeners'],
                'Accounts made' => (string) $t['signups'],
                'Paid' => $t['paying'].' '.($t['paying'] === 1 ? 'account' : 'accounts').' · '.$t['money'],
            ],
        ];
    }
}
