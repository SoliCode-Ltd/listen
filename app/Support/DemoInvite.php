<?php

namespace App\Support;

use App\Models\User;
use App\Support\InApp\InApp;
use Illuminate\Http\Request;

/**
 * The studio's invitation to the free demo, for a member who has no credits to
 * spend in the studio but still has free characters in the demo. Until 24
 * December 2026 the website's studio asked them to choose a plan and never
 * said that their free voice was one page away (the apps already did).
 *
 * The free characters stay on the demo page, and are not given again here:
 * that page is where one person's allowance is counted across their accounts.
 * The demo also knows the device once it has been opened there, so for a second
 * account that has not opened it yet the card can show more than the demo then gives.
 */
final class DemoInvite
{
    /** With fewer characters left than this there is no sentence to make: the plans are shown alone. */
    public const LEAST_CHARS = 20;

    /**
     * @param  array<string, mixed>  $voices  the studio's premium voices by language, for the faces on the card
     * @param  bool  $hasVoices  whether they have made a voice in the studio before
     * @return array{left: int, limit: int, percent: int, longest: int, started: bool, avatars: list<string>}|null null: nothing to offer
     */
    public static function for(?User $user, ?Request $request = null, array $voices = [], bool $hasVoices = false): ?array
    {
        // Inside the apps the studio has its own line and button (InApp::noCreditsLine).
        if (! $user || InApp::active($request) || ! InApp::studioIsDemo($user)) {
            return null;
        }

        $quota = DemoAllowance::quota($user, $request);
        if ($quota['total_remaining_chars'] < self::LEAST_CHARS) {
            return null;
        }

        $limit = max($quota['limit_chars'], $quota['total_remaining_chars']);

        return [
            'left' => $quota['total_remaining_chars'],
            'limit' => $limit,
            'percent' => (int) round(100 * $quota['total_remaining_chars'] / $limit),
            // One demo text is never longer than the allowance itself, invitation characters or not.
            'longest' => min($quota['total_remaining_chars'], $quota['limit_chars']),
            'started' => $hasVoices || $quota['used_chars'] > 0,
            'avatars' => self::avatars((array) ($voices[app()->getLocale() === 'ar' ? 'ar' : 'en'] ?? [])),
        ];
    }

    /**
     * @param  array<int|string, mixed>  $voices
     * @return list<string> a few of the speakers, a man and a woman in turn
     */
    private static function avatars(array $voices): array
    {
        $voices = collect($voices)
            ->filter(fn ($voice): bool => is_array($voice) && filled($voice['avatar'] ?? null))
            ->groupBy(fn (array $voice): string => (string) ($voice['gender'] ?? ''))
            ->map(fn ($group) => $group->pluck('avatar')->unique()->values());

        return collect(range(0, 1))->flatMap(fn (int $i) => $voices->map(fn ($group) => $group->get($i))->values())->filter()->take(4)->values()->all();
    }
}
