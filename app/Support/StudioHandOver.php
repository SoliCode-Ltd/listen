<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * A member on the free plan makes voices with their free characters or with gift credits, and the
 * studio opens for one of the two. When the one in use is not enough and the other is, the studio
 * opens again for the other with everything as they left it: the text, the voice and every choice.
 *
 * What was in the form waits in the session for that one opening (DashboardController::handOver
 * keeps it, index takes it). Nothing is made by itself after it: the member presses the button.
 */
final class StudioHandOver
{
    public const FREE = 'free';

    public const CREDITS = 'credits';

    private const KEY = 'studio_hand_over';

    /** The page opens right after it is kept; anything older belongs to a page that never came. */
    private const SECONDS = 120;

    /** @param  array<string, mixed>  $choices  the studio's form, as it was sent */
    public static function keep(Request $request, string $to, array $choices): void
    {
        $language = (string) ($choices['target_language'] ?? '');
        // A switch that is off was not chosen (the form sends "0").
        foreach (['translate', 'is_dialogue', KeepWords::KEY] as $switch) {
            $choices[$switch] = filter_var($choices[$switch] ?? null, FILTER_VALIDATE_BOOLEAN) ?: null;
        }
        $request->session()->put(self::KEY, [
            'to' => $to,
            'at' => now()->getTimestamp(),
            'preset' => array_filter([
                // The dialect left on "Auto" comes back as "Auto", not as the default dialect.
                'dialect_auto' => array_key_exists('dialect', $choices) && blank($choices['dialect']) && in_array($language, ['ar', 'en'], true),
            ] + $choices, static fn (mixed $value): bool => ! in_array($value, [null, '', []], true)),
        ]);
    }

    /** @return array{to: string, preset: array<string, mixed>}|null what was kept, once */
    public static function take(Request $request): ?array
    {
        $kept = $request->session()->pull(self::KEY);

        return is_array($kept) && now()->getTimestamp() - (int) ($kept['at'] ?? 0) <= self::SECONDS ? $kept : null;
    }

    /**
     * The credits are not enough for this text: whether the free characters are the way to make it.
     * They are when it fits in them, and whenever next to no credits are left, as the studio works
     * with the free characters from then on.
     */
    public static function freeCanMake(?User $user, Request $request, string $text): bool
    {
        $free = DemoInvite::for($user, $request, asked: true);

        return $free !== null && (mb_strlen($text) <= $free['longest'] || FreeMember::withoutCredits($user));
    }
}
