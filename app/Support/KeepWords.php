<?php

namespace App\Support;

use App\Models\AudioGeneration;

/**
 * "Keep my words exactly": a switch in the studio, beside the dialect.
 *
 * A premium voice with a dialect (or, for a member's own or designed voice, an accent)
 * chosen is normally read from a script rewritten into that dialect first
 * (VoiceCloningService::speakableText), so a text in Fusha comes out in the dialect's own
 * words. With this switch on, the script is read as the member wrote it: the dialect still
 * directs the accent, and no word is changed.
 *
 * Off unless the member switches it on, and saved with the voice only when it is on
 * (settings_snapshot → keep_words), so a voice made without it is made, saved and cached
 * exactly as before.
 */
final class KeepWords
{
    public const KEY = 'keep_words';

    /** What a studio request asked for: only a premium voice has a dialect to rewrite into. */
    public static function asked(mixed $value, string $tier): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN) && VoiceTier::normalize($tier) === VoiceTier::HD;
    }

    /** Whether this voice was asked to be read as written. */
    public static function on(?AudioGeneration $generation): bool
    {
        return (($generation?->settings_snapshot ?? [])[self::KEY] ?? false) === true;
    }

    /** The dialect a script is rewritten into: none while the member's words are kept. */
    public static function rewriteDialect(bool $keepWords, ?string $dialect): ?string
    {
        return $keepWords ? null : $dialect;
    }

    /**
     * A line for the voice's direction while the member's words are kept: the directions for a
     * dialect speak of its character (and, for some, its wording), so the voice is told plainly
     * that the words stay. Empty when the switch is off, so those voices are directed as before.
     */
    public static function direction(bool $keepWords): string
    {
        return $keepWords
            ? 'Say every word of the transcript exactly as it is written: do not replace, add or leave out any word. The dialect changes the accent only.'
            : '';
    }
}
