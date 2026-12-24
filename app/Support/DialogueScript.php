<?php

namespace App\Support;

/**
 * Who says what in a dialogue's script: the one place that reads its "Name: line"
 * labels, for the studio's checks and for the voice.
 *
 * A label is found the way people really type it: with a space before the colon,
 * after a dash or bullet, in another letter case, with or without vowel marks and
 * hamzas («احمد :» for «أحمد»), with direction marks pasted from elsewhere. A line
 * without a label goes on with the speaker before it. canonical() writes each label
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
    ];

    /**
     * The speaker a line starts with, and what is left to say; null when the line
     * starts with none of $names.
     *
     * @param  list<string>  $names
     * @return array{name: string, spoken: string}|null
     */
    public static function label(string $line, array $names): ?array
    {
        // As written first, so two names that differ only in a hamza stay two people.
        foreach ([false, true] as $loosely) {
            foreach ($names as $name) {
                $pattern = '/^[\s\p{Cf}*_•\-–—]*'.self::pattern($name, $loosely).'[\s\p{Cf}*_]*['.self::COLONS.'][\s\p{Cf}*_]*/u'.($loosely ? 'i' : '');
                if ($name !== '' && preg_match($pattern, $line, $m) === 1) {
                    return ['name' => $name, 'spoken' => trim(substr($line, strlen($m[0])))];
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
     * The speakers who have words to say, in the order of $names.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function speaking(string $script, array $names): array
    {
        $said = [];
        foreach (self::turns($script, $names) as $turn) {
            if ($turn['named'] && GeminiVocalTags::hasWords($turn['text'])) {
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
        $bare = trim((string) preg_replace('/[\p{Mn}\p{Cf}\x{0640}]+/u', '', $name));
        if ($bare === '') {
            return preg_quote($name, '/');
        }

        return implode('', array_map(function (string $letter): string {
            if (trim($letter) === '') {
                return '[\s\p{Cf}]*';
            }

            return (isset(self::SAME_LETTERS[$letter]) ? '['.self::SAME_LETTERS[$letter].']' : preg_quote($letter, '/')).'[\p{Mn}\p{Cf}\x{0640}]*';
        }, mb_str_split($bare)));
    }
}
