<?php

namespace App\Support;

/**
 * Who says what in a dialogue's script: the one place that reads its "Name: line"
 * labels, for the studio's checks and for the voice.
 *
 * A label is found the way people really type it: with a space before the colon,
 * after a dash, bullet or number, after a sound or a mood («<ضحكة> أحمد:»), in another
 * letter case, with or without vowel marks, hamzas and inner spaces («احمد :» for «أحمد»),
 * with direction marks pasted from elsewhere. A line without a label goes on with the speaker before it. canonical() writes each label
 * as "Name: ", so every later step finds the same speaker for the same line.
 * public/js/dialogue-mode.js reads labels by the same rules on the page.
 */
final class DialogueScript
{
    /** Marks a colon may be typed as. */
    private const COLONS = ':：﹕';

    /** Letters people write for one another, by the letter in the name. */
    private const SAME_LETTERS = [
        'ا' => 'اأإآٱ', 'أ' => 'اأإآٱ', 'إ' => 'اأإآٱ', 'آ' => 'اأإآٱ', 'ٱ' => 'اأإآٱ',
        'ى' => 'ىي', 'ي' => 'ىي', 'ة' => 'ةه', 'ه' => 'ةه',
        '0' => '0٠۰', '1' => '1١۱', '2' => '2٢۲', '3' => '3٣۳', '4' => '4٤۴', '5' => '5٥۵', '6' => '6٦۶', '7' => '7٧۷', '8' => '8٨۸', '9' => '9٩۹',
        '٠' => '0٠۰', '١' => '1١۱', '٢' => '2٢۲', '٣' => '3٣۳', '٤' => '4٤۴', '٥' => '5٥۵', '٦' => '6٦۶', '٧' => '7٧۷', '٨' => '8٨۸', '٩' => '9٩۹',
    ];

    /** A sound, a mood or an aside: <laugh>, [happily], (بصوت منخفض). */
    private const TAG = '(?:<[^<>]{1,40}>|\[[^\[\]]{1,40}\]|\((?=[^()]*\p{L})[^()]{1,40}\))';

    /** Spaces, invisible marks and the stars of bold text. */
    private const LOOSE = '\s\p{Cf}*_';

    /**
     * The speaker a line starts with, and what is left to say; null when the line
     * starts with none of $names. A sound or mood written before the name, or between
     * it and the colon, belongs to what that speaker says.
     *
     * @param  list<string>  $names
     * @return array{name: string, spoken: string}|null
     */
    public static function label(string $line, array $names): ?array
    {
        // The longer name first, so «علي (الأب)» is not taken for «علي».
        usort($names, fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        // As written first, so two names that differ only in a hamza stay two people.
        foreach ([false, true] as $loosely) {
            foreach ($names as $name) {
                if ($name === '') {
                    continue;
                }
                // A name typed with its colon («سارة:») is the name.
                $bare = (string) preg_replace('/[\s'.self::COLONS.']+$/u', '', $name);
                $bare = $bare === '' ? $name : $bare;
                $pattern = '/^[\s\p{Cf}*_•\-–—]*?(?:(?<lead>\*\*|__)?\p{Nd}{1,3}[.)\-]['.self::LOOSE.']*?)?(?<before>(?:'.self::TAG.'['.self::LOOSE.']*?)*)(?<open>[*_]*)'
                    .self::pattern($bare, $loosely)
                    .'(?<after>(?:['.self::LOOSE.']|'.self::TAG.')*)['.self::COLONS.']'.($bare !== $name ? '+' : '').'(?:\k<lead>)?(?:\k<open>)?[\s\p{Cf}]*/u'.($loosely ? 'i' : '');
                if (preg_match($pattern, $line, $m) === 1) {
                    preg_match_all('/'.self::TAG.'/u', $m['before'].$m['after'], $tags);

                    return ['name' => $name, 'spoken' => trim(self::directions($tags[0]).' '.substr($line, strlen($m[0])))];
                }
            }
        }

        return null;
    }

    /**
     * The script with every speaker's label written as "Name: ", the rest untouched.
     *
     * @param  list<string>  $names
     */
    public static function canonical(string $script, array $names): string
    {
        $names = self::names($names);

        return implode("\n", array_map(function (string $line) use ($names): string {
            $label = self::label($line, $names);

            return $label === null ? $line : rtrim($label['name'].': '.$label['spoken']);
        }, self::lines($script)));
    }

    /**
     * The turns in order: a label starts one, and lines without one go on with it.
     * Lines before the first label are the first speaker's.
     *
     * @param  list<string>  $names
     * @return list<array{speaker: string, named: bool, text: string}>
     */
    public static function turns(string $script, array $names): array
    {
        $names = self::names($names);
        $turns = [];
        foreach (self::lines($script) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $label = self::label($line, $names);
            if ($label !== null || $turns === []) {
                $turns[] = ['speaker' => $label['name'] ?? ($names[0] ?? 'Speaker'), 'named' => $label !== null, 'text' => ''];
            }
            $spoken = $label['spoken'] ?? trim($line);
            $last = array_key_last($turns);
            $turns[$last]['text'] = trim($turns[$last]['text']."\n".$spoken);
        }

        return $turns;
    }

    /**
     * What is said, without the names: they tell nothing of the language it is said in
     * (an English dialogue whose speaker has an Arabic name).
     *
     * @param  list<string>  $names
     */
    public static function words(string $script, array $names): string
    {
        $said = trim(implode("\n", array_column(self::turns($script, $names), 'text')));

        return $said !== '' ? $said : $script;
    }

    /**
     * The speakers who have something to say (words, or a sound such as a laugh), in the order of $names.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function speaking(string $script, array $names): array
    {
        $said = [];
        foreach (self::turns($script, $names) as $turn) {
            if ($turn['named'] && (GeminiVocalTags::hasWords($turn['text']) || self::hasSound($turn['text']))) {
                $said[$turn['speaker']] = true;
            }
        }

        return array_values(array_filter(self::names($names), fn (string $name): bool => isset($said[$name])));
    }

    /**
     * The script with each turn's words changed by $change (a translation), the
     * labels kept as they are.
     *
     * @param  list<string>  $names
     * @param  callable(string): string  $change
     */
    public static function mapWords(string $script, array $names, callable $change): string
    {
        return implode("\n", array_map(function (array $turn) use ($change): string {
            $words = GeminiVocalTags::hasWords($turn['text']) ? $change($turn['text']) : $turn['text'];

            return ($turn['named'] ? $turn['speaker'].': ' : '').$words;
        }, self::turns($script, $names)));
    }

    /**
     * The tags beside a name as the voice takes them: an aside in round brackets is a sound or a
     * mood («(ضحك)»), or it only tells the reader who speaks («(المذيعة)») and is not said.
     *
     * @param  list<string>  $tags
     */
    private static function directions(array $tags): string
    {
        $kept = [];
        foreach ($tags as $tag) {
            $aside = $tag[0] === '(';
            $tag = $aside ? '['.trim(substr($tag, 1, -1)).']' : $tag;
            if (! $aside || ! GeminiVocalTags::hasWords($tag)) {
                $kept[] = $tag;
            }
        }

        return implode(' ', $kept);
    }

    private static function hasSound(string $text): bool
    {
        // Read part by part: "[laugh]" becomes a sound only there, "[calm]" a mood.
        foreach (GeminiVocalTags::parts($text, true) as $part) {
            if (preg_match('/<[^<>]+>/u', $part['text']) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, mixed>  $names
     * @return list<string>
     */
    private static function names(array $names): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($name): string => trim((string) $name), $names), fn (string $name): bool => $name !== '')));
    }

    /** @return list<string> */
    private static function lines(string $script): array
    {
        return preg_split("/\r\n|\n|\r/", $script) ?: [];
    }

    private static function pattern(string $name, bool $loosely): string
    {
        if (! $loosely) {
            return preg_quote($name, '/');
        }
        $bare = (string) preg_replace('/[\s\p{Mn}\p{Cf}\x{0640}]+/u', '', $name);
        if ($bare === '') {
            return preg_quote($name, '/');
        }

        return implode('', array_map(function (string $letter): string {
            return (isset(self::SAME_LETTERS[$letter]) ? '['.self::SAME_LETTERS[$letter].']' : preg_quote($letter, '/')).'[\s\p{Mn}\p{Cf}\x{0640}]*';
        }, mb_str_split($bare)));
    }
}
