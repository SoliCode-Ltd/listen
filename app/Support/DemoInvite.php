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
 */
final class DemoInvite
{
    /** With fewer characters left than this there is no sentence to make: the plans are shown alone. */
    public const LEAST_CHARS = 20;

    /**
     * @return array{left: int, limit: int, percent: int, started: bool, avatars: list<string>}|null null: nothing to offer
     */
    public static function for(?User $user, ?Request $request = null): ?array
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
            'started' => $quota['used_chars'] > 0,
            'avatars' => self::avatars(),
        ];
    }

    /** @return list<string> a few of the speakers the demo offers in the page's language, a man and a woman in turn */
    private static function avatars(): array
    {
        $voices = collect(VoiceCatalog::publicCatalog(VoiceTier::HD)[app()->getLocale() === 'ar' ? 'ar' : 'en'] ?? [])
            ->filter(fn ($voice): bool => is_array($voice) && filled($voice['avatar'] ?? null))
            ->groupBy(fn (array $voice): string => (string) ($voice['gender'] ?? ''))
            ->map(fn ($group) => $group->pluck('avatar')->unique()->values());

        return collect(range(0, 1))->flatMap(fn (int $i) => $voices->map(fn ($group) => $group->get($i))->values())->filter()->take(4)->values()->all();
    }
}
