<?php

namespace App\Support;

use App\Models\SiteSetting;

/**
 * The text as the voice should read it: abbreviations whose dot would read as
 * the end of a sentence (a long pause in the middle of a line) are written out,
 * and doubled punctuation is made single. Only abbreviations that mean one
 * thing where they stand are changed; anything unsure is left as written.
 * Sound and delivery tags (<laugh>, [calm]) are never touched.
 *
 * Switched off in Admin → TTS Settings ("Smooth abbreviations and punctuation").
 */
final class SpeechText
{
    public const SETTING = 'tts_smooth_text';

    private const TAG = '/(<[^<>\n]{1,40}>|\[[^\[\]\n]{1,40}\])/u';

    /**
     * What a voice reads for a member: the member's own pronunciations
     * (App\Support\Pronunciations) on the text as they wrote it, as the panel underlines
     * them (so a saved «Dr.» or «٢٠٢٤م» is found before smoothing changes it), then
     * abbreviations written out.
     *
     * @param  list<string>  $speakers  a dialogue's speaker names, kept as written
     * @return array{text: string, keep: list<string>} keep: the member's spellings in the text, to be read exactly
     */
    public static function forVoice(string $text, ?string $language, ?int $userId, array $speakers = []): array
    {
        // A full stop after a replaced word stays only where smoothing would keep it after the word as written.
        $keepsDot = fn (string $word, string $after): bool => str_starts_with(self::smooth($word.'.'.$after, $language), $word.'.');
        $pronounced = Pronunciations::apply($text, $userId, $speakers, $keepsDot);

        return ['text' => self::smooth($pronounced['text'], $language), 'keep' => $pronounced['spoken']];
    }

    public static function enabled(): bool
    {
        return (string) SiteSetting::get(self::SETTING, '1') !== '0';
    }

    public static function smooth(string $text, ?string $language = null): string
    {
        if (trim($text) === '' || ! self::enabled()) {
            return $text;
        }
        $parts = preg_split(self::TAG, $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0 && $part !== '') {
                $parts[$i] = self::english(self::arabic(self::punctuation($part)));
            }
        }

        return implode('', $parts);
    }

    /** Doubled marks to one; four dots or more to an ellipsis (an ellipsis is a pause the writer chose). */
    private static function punctuation(string $text): string
    {
        return (string) preg_replace(
            ['/!{2,}/u', '/\?{2,}/u', '/؟{2,}/u', '/،{2,}/u', '/,{2,}/u', '/\.{4,}/u', '/(?<=\S)[ \t]{2,}(?=\S)/u'],
            ['!', '?', '؟', '،', ',', '…', ' '],
            $text,
        );
    }

    private static function arabic(string $text): string
    {
        $d = '[0-9٠-٩]';
        // A word's own characters: letters, and the vowel marks and joiners inside it. «مُحَمَّد. أحمد»
        // ends in a shadda and a vowel, not in «د», and «صَباحاً» goes on after its «ص».
        $w = '\p{L}\p{M}\x{200C}\x{200D}';
        $replace = [
            // «د. أحمد»: a doctor before a name (never after a number: «٥ د.» is minutes).
            '/(?<![\p{N}'.$w.'])(?<!'.$d.' )([وف]?)د\.\s*(?=\p{Arabic})/u' => '$1دكتور ',
            // The rest are said in full; a full stop after them stays, as it may end the sentence.
            // Times: «الساعة ٩ م» or «٩:٣٠ م» is the evening, «ص» the morning.
            '/((?:الساعة|الساعه)\s*'.$d.'{1,2}(?:[:٫.]'.$d.'{2})?|'.$d.'{1,2}[:]'.$d.'{2})\s*م(?!['.$w.'])/u' => '$1 مساءً',
            '/((?:الساعة|الساعه)\s*'.$d.'{1,2}(?:[:٫.]'.$d.'{2})?|'.$d.'{1,2}[:]'.$d.'{2})\s*ص(?!['.$w.'])/u' => '$1 صباحاً',
            // Years: «٢٠٢٤م» or «١٤٤٦ هـ».
            '/(?<!'.$d.')('.$d.'{4})\s*م(?!['.$w.'])/u' => '$1 ميلادي',
            '/(?<!'.$d.')('.$d.'{3,4})\s*هـ(?!['.$w.'])/u' => '$1 هجري',
            // «و» or «ف» may be joined to the front: «وص.ب».
            '/(?<!['.$w.'])([وف]?)ق\.\s?م(?!['.$w.'])/u' => '$1قبل الميلاد',
            '/(?<!['.$w.'])([وف]?)ص\.\s?ب(?!['.$w.'])/u' => '$1صندوق بريد',
            '/(?<!['.$w.'])(?:إلخ|الخ)(?=\.)/u' => 'إلى آخره',
        ];

        return (string) preg_replace(array_keys($replace), array_values($replace), $text);
    }

    private static function english(string $text): string
    {
        $replace = [
            // A title before a name keeps its word and loses the dot: "Dr. Lee" is read "Doctor Lee".
            // (Not Jr. or Sr.: they come after a name, where the dot may end the sentence.)
            '/\b(Dr|Mr|Mrs|Ms|Prof)\.(?=\s+\p{Lu})/u' => '$1',
            '/\be\.g\.(?=\s|,)/iu' => 'for example',
            '/\bi\.e\.(?=\s|,)/iu' => 'that is',
            '/\bvs\.(?=\s)/iu' => 'versus',
            // "etc." in the middle of a sentence; at its end the full stop stays.
            '/\betc\.(?=\s+\p{Ll}|\s*,)/u' => 'et cetera',
            // Times: "9 a.m. today" → "9 AM today"; at the end of a sentence the full stop stays.
            // (Case is spelled out, not /i: with /i newer PCRE matches \p{Ll} to capitals too,
            // and "9 a.m. Then" lost its full stop.)
            '/(\d)\s*[aA]\.[mM]\.(?=\s+\p{Ll}|\s*,)/u' => '$1 AM',
            '/(\d)\s*[pP]\.[mM]\.(?=\s+\p{Ll}|\s*,)/u' => '$1 PM',
            '/(\d)\s*[aA]\.[mM]\.(?=\s*(?:$|\s\p{Lu}))/u' => '$1 AM.',
            '/(\d)\s*[pP]\.[mM]\.(?=\s*(?:$|\s\p{Lu}))/u' => '$1 PM.',
        ];

        return (string) preg_replace(array_keys($replace), array_values($replace), $text);
    }
}
