<?php

namespace App\Support\Agents;

use App\Models\Agent;
use App\Models\Plan;
use App\Support\ArabicDialects;
use App\Support\EnglishAccents;
use App\Support\VoiceCatalog;

/**
 * An English reply carries no Arabic. An agent whose facts are in Arabic, answering a customer
 * who writes in English, now and then wrote a name as its facts have it ("Which plan would you
 * like: الأساسية, مبتدئ…", on live on 17 Dec 2026). AgentChats::reply() looks at every written
 * reply before it is kept and sent:
 *
 * - needed(): only a reply that is mostly English, with Arabic letters in it, to a customer whose
 *   own words have none. A reply in Arabic (the agent chose to answer in Arabic) and a customer
 *   who wrote some Arabic themselves (a phrase to read, a name) are left as they are;
 * - swapNames(): the names Listen knows in both languages, each standing on its own in the reply,
 *   take their English form: Listen's plans, its dialects and accents, its speakers' names, its
 *   own name and the agent's; Arabic commas, question marks and digits become English ones;
 * - what is still Arabic after that is written again by the model, once (prompt()), keeping
 *   Arabic only where the customer asked to see Arabic.
 */
final class ReplyLanguage
{
    private const ARABIC = '/\p{Arabic}/u';

    /** Whether a reply to these words must be English only, and is not yet. */
    public static function needed(string $customerWords, string $reply): bool
    {
        $words = self::customerOwn($customerWords);
        if (self::count('/[A-Za-z]/', $words) < 2 || preg_match(self::ARABIC, $words)) {
            return false;
        }
        $arabic = self::count('/\p{Arabic}/u', $reply);

        return $arabic > 0 && self::count('/[A-Za-z]/', $reply) > $arabic;
    }

    /** Whether the text has any Arabic letter or sign. */
    public static function hasArabic(string $text): bool
    {
        return (bool) preg_match(self::ARABIC, $text);
    }

    /**
     * The customer's own words: without the notes Listen adds to what they sent (a photo, a voice
     * message), and without what a photo shows, which Listen describes in English.
     */
    public static function customerOwn(string $words): string
    {
        $lines = preg_split('/\R/u', $words) ?: [];
        $kept = [];
        foreach ($lines as $line) {
            if (str_starts_with(ltrim($line), '(Note: what the photo shows:)')) {
                continue;
            }
            $kept[] = (string) preg_replace('/\(Note:[^)]*\)/u', '', $line);
        }

        return trim(implode("\n", $kept));
    }

    /**
     * The reply with every Arabic name Listen knows in English, where the name stands on its own
     * (a run of Arabic letters that is exactly that name), and Arabic punctuation and digits in
     * English. A longer run of Arabic (a sentence) is left for the model.
     */
    public static function swapNames(Agent $agent, string $reply): string
    {
        $reply = strtr($reply, ['،' => ',', '؛' => ';', '؟' => '?', '٪' => '%',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        $terms = self::terms($agent);
        if ($terms === []) {
            return $reply;
        }

        // A run: Arabic letters and signs, with spaces between them (a word in brackets too, as
        // «سعودي (نجدي)»), as one piece of the reply. A run that is not a name as a whole has its
        // words in brackets and outside them looked up on their own.
        return (string) preg_replace_callback('/[\p{Arabic}\x{200C}\x{200D}]+(?:[ \x{00A0}]+\(?[\p{Arabic}\x{200C}\x{200D}]+\)?)*/u', function (array $m) use ($terms): string {
            if (isset($terms[self::key($m[0])])) {
                return $terms[self::key($m[0])];
            }
            if (! str_contains($m[0], '(')) {
                return $m[0];
            }

            return (string) preg_replace_callback('/[\p{Arabic}\x{200C}\x{200D}]+(?:[ \x{00A0}]+[\p{Arabic}\x{200C}\x{200D}]+)*/u', fn (array $part): string => $terms[self::key($part[0])] ?? $part[0], $m[0]);
        }, $reply);
    }

    /**
     * Arabic name (as key()) => English name: the agent's own, and for Listen's own agents also
     * Listen's name, its plans, dialects, accents and speakers.
     *
     * @return array<string, string>
     */
    public static function terms(Agent $agent): array
    {
        $terms = [];
        $add = function (string $arabic, string $english) use (&$terms): void {
            $arabic = trim($arabic);
            $english = trim($english);
            if ($arabic !== '' && $english !== '' && preg_match(self::ARABIC, $arabic) && ! preg_match(self::ARABIC, $english)) {
                $terms[self::key($arabic)] ??= $english;
            }
        };
        $name = trim((string) $agent->name);
        if ($name !== '' && ($latin = VoiceCatalog::latinName($name)) !== null) {
            $add($name, $latin);
        }
        if (! $agent->setting('house')) {
            return $terms;
        }
        foreach (['إسمع', 'اسمع', 'منصة إسمع', 'منصة اسمع'] as $listen) {
            $add($listen, 'Listen');
        }
        foreach (rescue(fn () => Plan::query()->get(), collect(), false) as $plan) {
            $key = 'ui.pricing.plan_name_'.$plan->slug;
            $english = trans($key, [], 'en') !== $key ? (string) trans($key, [], 'en') : (string) $plan->name;
            $arabic = array_filter([trans($key, [], 'ar') !== $key ? (string) trans($key, [], 'ar') : '', (string) $plan->getLocalizedName('ar'), HouseAgent::arabicPlan($plan)]);
            foreach ($arabic as $one) {
                $add($one, $english);
                // "الأساسية" also as "باقة الأساسية" / "الباقة الأساسية", as the facts write it.
                foreach (['باقة ', 'الباقة '] as $prefix) {
                    $add($prefix.preg_replace('/^(?:ال)?باقة\s+/u', '', $one), $english.' plan');
                }
            }
        }
        // A dialect or accent as the facts write it («سعودي (نجدي)»), and its two parts on their own.
        $label = function (string $arabic, string $english) use ($add): void {
            $add($arabic, $english);
            if (preg_match('/^(.+?)\s*\((.+)\)$/u', $arabic, $a) && preg_match('/^(.+?)\s*\((.+)\)$/u', $english, $e)) {
                $add($a[1], $e[1]);
                $add($a[2], $e[2]);
            }
        };
        foreach ([ArabicDialects::ALL, EnglishAccents::ALL] as $rows) {
            foreach ($rows as $row) {
                if (isset($row['ar'], $row['en'])) {
                    $label((string) $row['ar'], (string) $row['en']);
                }
            }
        }
        foreach (VoiceCatalog::latinNames() as $arabic => $english) {
            $add($arabic, $english);
        }

        return $terms;
    }

    /** The instructions for writing a reply again in English only, and what to write it from. */
    public static function prompt(string $customerWords, string $reply): array
    {
        return [
            'system' => 'You correct one reply that a business\'s assistant wrote to a customer who writes in English. The reply has Arabic words in it. Write the same reply again with every word in English: an Arabic name in its English form, or in English letters as it is usually spelt in English; any other Arabic word or phrase translated. Keep everything else exactly: its meaning, facts, prices, numbers, links, line breaks and length. Add nothing, leave nothing out. Keep Arabic only where the customer asked to see something in Arabic (an example sentence, a translation, words to read). Write only the corrected reply, with nothing before or after it.',
            'user' => "The customer wrote:\n".self::customerOwn($customerWords)."\n\nThe reply to correct:\n".$reply,
        ];
    }

    /** Whether a reply written again may take the place of the first: words, about as long, and less Arabic. */
    public static function acceptable(string $before, string $after): bool
    {
        $after = trim($after);
        if ($after === '') {
            return false;
        }
        $length = mb_strlen($before);

        return mb_strlen($after) >= 0.5 * $length && mb_strlen($after) <= 1.8 * $length + 40
            && self::count('/\p{Arabic}/u', $after) < self::count('/\p{Arabic}/u', $before);
    }

    /** A name as it is looked up: no diacritics or tatweel, one form of alef, single spaces. */
    private static function key(string $text): string
    {
        $text = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}\x{200C}\x{200D}]/u', '', $text);
        $text = strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا']);

        return trim((string) preg_replace('/[ \x{00A0}]+/u', ' ', $text));
    }

    private static function count(string $pattern, string $text): int
    {
        return (int) preg_match_all($pattern, $text);
    }
}
