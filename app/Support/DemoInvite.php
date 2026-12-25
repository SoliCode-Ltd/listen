<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * The free characters, for a member on the free plan with next to no credits: the
 * studio makes their voices with these, on the website and in the apps. (Until
 * December 2026 they were used on a page of their own, /demo.)
 *
 * The studio sends the text to HomeController::preview with the device it is sent from
 * (public/js/demo-device.js), so one person's accounts share one allowance. The device
 * is known once the page has sent it, so the studio asks for the true number as soon as
 * it opens.
 */
final class DemoInvite
{
    /** Down to the last character: while any are left the studio offers them. */
    public const LEAST_CHARS = 1;

    /**
     * @param  array<string, mixed>  $voices  the studio's premium voices by language, for the faces on the card
     * @param  bool  $hasVoices  whether they have made a voice in the studio before
     * @param  bool  $asked  the free characters are asked for although credits are left (StudioHandOver)
     * @return array{left: int, limit: int, percent: int, longest: int, bonus: int, started: bool, avatars: list<string>}|null null: nothing to offer
     */
    public static function for(?User $user, ?Request $request = null, array $voices = [], bool $hasVoices = false, bool $asked = false): ?array
    {
        if (! ($asked ? FreeMember::is($user) : FreeMember::withoutCredits($user))) {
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
            // One free text is never longer than the allowance itself, invitation characters or not.
            'longest' => min($quota['total_remaining_chars'], $quota['limit_chars']),
            // Of these, the ones earned by inviting friends.
            'bonus' => $quota['reward_chars_remaining'],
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
