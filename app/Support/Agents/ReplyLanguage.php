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
 * reply before it is kept and sent (decide()):
 *
 * - the customer's language comes from their own words in the conversation (tongue()): the
 *   message they just sent, or, when it is too short to tell ("ok", "ChatGPT", a link), the latest
 *   one that told. An Arabic chat, or Arabic written in Latin letters, is left as it is: an Arabic
 *   reply with English button names and a link (the connect steps for Claude or ChatGPT) is the
 *   one mix the owner wants kept. A chat whose language never showed is judged by the reply
 *   itself: an English sentence (englishSentence());
 * - in an English chat, the names Listen knows in both languages take their English form when
 *   they stand alone in the reply (swapNames()), and if no Arabic is left, that is all;
 * - otherwise the model writes the reply again once (prompt()), seeing the conversation, and
 *   keeps Arabic only where the customer asked to see Arabic (asksForArabic()).
 */
final class ReplyLanguage
{
    /** Arabic letters (not the Arabic comma or question mark, not digits, not diacritics). */
    private const LETTERS = '\x{0621}-\x{063A}\x{0641}-\x{064A}\x{066E}-\x{066F}\x{0671}-\x{06D3}\x{06FA}-\x{06FF}';

    /** Diacritics, tatweel and the joiners, which go with the letters of a word. */
    private const MARKS = '\x{064B}-\x{065F}\x{0670}\x{0640}\x{200C}\x{200D}';

    /** Small English words: two of them make English of Latin letters. */
    public const ENGLISH = ['i', "i'm", 'im', "i'd", "i'll", 'me', 'my', 'you', 'your', "you're", 'we', 'our', 'us', 'they',
        'it', "it's", 'is', 'are', 'am', 'was', 'were', 'be', 'been', 'do', 'does', 'did', "don't", "doesn't", 'can', "can't",
        'could', 'would', 'will', 'should', 'have', 'has', 'had', 'want', 'need', 'like', 'know', 'get', 'make', 'use', 'try',
        'see', 'tell', 'give', 'send', 'show', 'help', 'how', 'what', 'which', 'where', 'when', 'why', 'who', 'the', 'a', 'an',
        'to', 'for', 'of', 'in', 'on', 'with', 'from', 'about', 'and', 'or', 'but', 'not', 'no', 'yes', 'this', 'that',
        'these', 'those', 'there', 'here', 'please', 'thanks', 'thank', 'hello', 'hi', 'hey', 'much', 'many', 'more', 'some',
        'any', 'all', 'just', 'also', 'only', 'very', 'so', 'if', 'then', 'than', 'plan', 'plans', 'price', 'prices', 'cost',
        'voice', 'voices', 'pay', 'buy', 'subscribe', 'month', 'monthly', 'year', 'free', 'trial', 'today'];

    /** Words of politeness alone ("ok thank you", "yes please") never tell the language. */
    private const COURTESY = ['ok', 'okay', 'k', 'thanks', 'thank', 'you', 'thx', 'ty', 'so', 'much', 'very', 'yes', 'yeah',
        'no', 'please', 'pls', 'plz', 'sure', 'great', 'good', 'nice', 'cool', 'perfect', 'alright', 'fine', 'hi', 'hello',
        'hey', 'bye', 'welcome', 'done', 'got', 'it', 'noted', 'right'];

    /** Arabic written in Latin letters (Egyptian, Gulf, Levantine), the words no English shares. */
    private const ARABIZI = ['ana', 'enta', 'enti', 'inta', 'inti', 'ente', 'enty', 'ehna', 'howa', 'heya', 'ezay', 'ezzay',
        'izzay', 'izay', 'ezayak', 'ezayek', 'keda', 'kda', 'kedda', 'tayeb', 'tayb', 'taib', 'tamam', 'tmam', 'mesh', 'msh',
        'mish', 'mush', 'yaani', 'yani', 'leh', 'leih', 'eh', 'eih', 'ahlan', 'salam', 'shukran', 'shokran', 'mashi', 'mashy',
        'yalla', 'yallah', 'wallah', 'wallahi', 'inshallah', 'habibi', 'habibti', 'aiz', 'ayez', 'ayza', 'awz', 'bta3', 'momken',
        'mumkin', 'mmkn', 'kam', 'bkam', 'bekam', 'el', 'fi', 'fe', 'fih', 'feeh', 'aywa', 'aiwa', 'bas', 'fen', 'feen', 'fein',
        'wein', 'imta', 'emta', 'meen', 'kol', 'kolo', 'haga', 'helw', 'gamed', 'mafi', 'mafish', 'mafeesh', 'shu', 'shou',
        'eish', 'shlon', 'shlonak', 'abi', 'abgha', 'ba3d', 'gowa', 'barra', 'delwa2ty', 'dlw2ty', 'delwaty', 'w', 'ya', 'akhi'];

    /** Small Arabic words: an Arabic sentence has them, a name in an English sentence does not. */
    private const ARABIC_SMALL = ['في', 'ثم', 'على', 'من', 'الى', 'عن', 'مع', 'هذا', 'هذه', 'ذلك', 'تلك', 'ده', 'دي', 'دا',
        'اللي', 'التي', 'الذي', 'الذين', 'ان', 'لو', 'اذا', 'لكن', 'بس', 'او', 'و', 'هل', 'ما', 'ماذا', 'كيف', 'ازاي', 'ايه',
        'يا', 'انا', 'انت', 'انتي', 'نحن', 'احنا', 'هو', 'هي', 'لك', 'لكم', 'عندنا', 'عندك', 'ممكن', 'لا', 'نعم', 'ايوه', 'كل',
        'كمان', 'عشان', 'علشان', 'لان', 'بعدين', 'بعد', 'قبل', 'حتى', 'لما', 'عند', 'فيه', 'فيها', 'منه', 'منها', 'به', 'بها',
        'له', 'لها', 'كده', 'كدا', 'كذلك', 'ايضا', 'جدا', 'هنا', 'هناك', 'الان', 'دلوقتي', 'تقدر', 'تحب', 'اضغط', 'افتح'];

    /**
     * What to do with a reply before it is sent: 'leave' it, 'swap' its names (and write it again
     * if Arabic is still left), or have the model write it again ('model': the customer asked to
     * see something in Arabic, lately, so only the model can tell what to keep).
     *
     * @param  array<int, string>  $earlier  the customer's earlier messages in the conversation, oldest first
     */
    public static function decide(string $customerWords, array $earlier, string $reply): string
    {
        if (! self::hasArabic($reply)) {
            return 'leave';
        }
        $tongue = self::tongue($customerWords, $earlier);
        if ($tongue === 'ar' || $tongue === 'arabizi' || ($tongue === 'unclear' && ! self::englishSentence($reply))) {
            return 'leave';
        }
        $recent = array_merge(array_slice(array_values($earlier), -2), [$customerWords]);
        foreach ($recent as $words) {
            if (self::asksForArabic((string) $words)) {
                return 'model';
            }
        }

        return 'swap';
    }

    /**
     * The language the customer writes in: their latest message that tells it, this one first.
     * 'ar' (Arabic letters), 'arabizi' (Arabic in Latin letters), 'en', or 'unclear'.
     *
     * @param  array<int, string>  $earlier  oldest first
     */
    public static function tongue(string $customerWords, array $earlier = []): string
    {
        foreach (array_merge([$customerWords], array_reverse(array_values($earlier))) as $words) {
            $tongue = self::tongueOf((string) $words);
            if ($tongue !== 'unclear') {
                return $tongue;
            }
        }

        return 'unclear';
    }

    /** The language of one message (tongue()): only when it says enough to tell. */
    public static function tongueOf(string $customerWords): string
    {
        $own = self::plain(self::customerOwn($customerWords));
        $arabic = self::count('/['.self::LETTERS.']/u', $own);
        $latin = self::count('/[A-Za-z]/', $own);
        if ($arabic > 0) {
            // Arabic, or an English message quoting a little of it (asksForArabic()).
            return $arabic >= $latin ? 'ar' : 'en';
        }
        $tokens = preg_split("/[^a-z0-9']+/", strtolower($own), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $tokens = array_values(array_filter($tokens, fn (string $t): bool => (bool) preg_match('/[a-z]/', $t)));
        if ($tokens === [] || array_diff($tokens, self::COURTESY) === []) {
            return 'unclear';
        }
        $english = count(array_intersect($tokens, self::ENGLISH));
        $arabizi = count(array_filter($tokens, fn (string $t): bool => in_array($t, self::ARABIZI, true) || self::arabiziDigits($t)));
        if ($english >= 2 && $english > 2 * $arabizi) {
            return 'en';
        }
        if ($arabizi >= 2 || ($arabizi >= 1 && $english === 0 && count($tokens) >= 2)) {
            return 'arabizi';
        }

        return 'unclear';
    }

    /**
     * The note on a customer's English message, for an agent whose facts are in Arabic: the whole
     * reply in English, with Listen's plans by their English names for Listen's own agents (on
     * trial the model made up its own: "Professional", "Beginner").
     */
    public static function englishNote(Agent $agent): string
    {
        $plans = [];
        if ($agent->setting('house')) {
            foreach (rescue(fn () => Plan::query()->get(), collect(), false) as $plan) {
                $key = 'ui.pricing.plan_name_'.$plan->slug;
                if (trans($key, [], 'ar') !== $key && trans($key, [], 'en') !== $key) {
                    $plans[] = trans($key, [], 'ar').' = '.trans($key, [], 'en');
                }
            }
        }

        return '(Note, not the customer\'s words: the customer writes in English, so write your whole reply in English, with no Arabic letters: each name your facts give in Arabic in its English form. Write Arabic only where they ask to see something in Arabic.'
            .($plans !== [] ? ' Listen\'s plans in English: '.implode('; ', array_unique($plans)).'.' : '').')';
    }

    /** Whether the reply is an English sentence: English small words, and hardly any Arabic ones. */
    public static function englishSentence(string $reply): bool
    {
        $plain = self::plain($reply);
        $tokens = preg_split("/[^a-z']+/", strtolower($plain), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $english = count(array_intersect($tokens, self::ENGLISH));
        $arabicWords = preg_split('/[^'.self::LETTERS.self::MARKS.']+/u', $plain, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $small = count(array_intersect(array_map(fn (string $w): string => self::key($w, 'alef'), $arabicWords), self::ARABIC_SMALL));

        return $english >= 2 && $small <= 1;
    }

    /**
     * Whether the customer asks to see something in Arabic: a translation, how a word is written or
     * said, a sample in Arabic, or Arabic they quote themselves.
     */
    public static function asksForArabic(string $customerWords): bool
    {
        $own = self::plain(self::customerOwn($customerWords));
        $arabic = self::count('/['.self::LETTERS.']/u', $own);
        if ($arabic > 0 && $arabic < self::count('/[A-Za-z]/', $own)) {
            return true;
        }

        return (bool) preg_match('/\b(?:in|into|to)\s+arabic\b|\barabic\s+(?:letters?|script|text|writing|spelling|words?|names?|version|translation|samples?|examples?|please|pls|plz)\b'
            .'|\b(?:translate|translated|translation|transliterat\w*|spell|spelled|spelt|spelling|pronounce|pronounced|pronunciation)\b'
            .'|\bhow\s+(?:do|would|should|can|could|to)\s+(?:you\s+|i\s+|we\s+)?(?:write|say|spell|type|read)\b'
            .'|\bhow\s+(?:is|are)\s+.{1,40}?\s+(?:written|spelled|spelt|said|pronounced)\b|\bwhat\s+does\s+.{1,40}?\s+mean\b'
            .'|\b(?:sample|example)\s+(?:text|script|lines?|sentences?|greeting|ad|message)s?\b/i', $own);
    }

    /** Whether the text has an Arabic letter. */
    public static function hasArabic(string $text): bool
    {
        return (bool) preg_match('/['.self::LETTERS.']/u', $text);
    }

    /**
     * The customer's own words: without the notes Listen adds to what they sent (a photo, a voice
     * message), and without what a photo shows (all of its lines), which Listen describes.
     */
    public static function customerOwn(string $words): string
    {
        $kept = [];
        $photo = false;
        foreach (preg_split('/\R/u', $words) ?: [] as $line) {
            if (str_starts_with(ltrim($line), '(Note:')) {
                $photo = str_starts_with(ltrim($line), '(Note: what the photo shows:)');
            }
            if (! $photo) {
                $kept[] = (string) preg_replace('/\(Note:[^)]*\)/u', '', $line);
            }
        }

        return trim(implode("\n", $kept));
    }

    /**
     * The reply with every Arabic name Listen knows in English, where the names stand alone: a run
     * of Arabic (words with spaces, commas, colons, dots or digits between them) changes only when
     * it is a name, or a list of names, as a whole. A sentence, or a name inside one («سارة: أهلًا
     * بيك»), is left whole, for the model.
     */
    public static function swapNames(Agent $agent, string $reply): string
    {
        $terms = self::swapTerms($agent);
        if ($terms === [[], [], []]) {
            return $reply;
        }
        $word = '['.self::LETTERS.self::MARKS.']+';
        $between = '[\s\x{00A0}،,؛;:.\-\x{2013}\x{2014}()\/0-9\x{0660}-\x{0669}%\x{066A}"«»\x{2019}\']+';
        $changed = false;
        $swapped = (string) preg_replace_callback('/'.$word.'(?:'.$between.$word.')*\)?/u', function (array $m) use ($reply, $terms, &$changed): string {
            [$run, $at] = $m[0];
            // A closing bracket belongs to the run only when the run opened it.
            $after = '';
            if (str_ends_with($run, ')') && substr_count($run, '(') < substr_count($run, ')')) {
                [$run, $after] = [substr($run, 0, -1), ')'];
            }
            $english = self::nameOf($run, ...$terms);
            if ($english === null) {
                return $run.$after;
            }
            // "the X plan" opens a sentence with a capital.
            if (str_starts_with($english, 'the ') && preg_match('/(?:^|[.!?\n])\s*$/u', substr($reply, 0, $at))) {
                $english = 'The '.substr($english, 4);
            }
            $changed = true;

            return $english.$after;
        }, $reply, -1, $count, PREG_OFFSET_CAPTURE);

        return $changed ? self::tidyArticles($swapped) : $reply;
    }

    /** Arabic commas, question marks, percent signs and digits as English ones (a reply with no Arabic left). */
    public static function englishMarks(string $text): string
    {
        return strtr($text, ['،' => ',', '؛' => ';', '؟' => '?', '٪' => '%',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']);
    }

    /**
     * Arabic name => English, for the model's list of names (glossary()) and for swapNames(): the
     * agent's own name; for Listen's own agents also Listen's name, its plans, dialects, accents
     * and (for the model's list only) its speakers' names.
     *
     * @return array<string, string>
     */
    public static function terms(Agent $agent, bool $voices = true): array
    {
        $terms = [];
        $add = function (string $arabic, string $english) use (&$terms): void {
            $arabic = trim((string) preg_replace('/['.self::MARKS.']/u', '', $arabic));
            $english = trim($english);
            if ($arabic !== '' && $english !== '' && self::hasArabic($arabic) && ! self::hasArabic($english)) {
                $terms[$arabic] ??= $english;
            }
        };
        $name = trim((string) $agent->name);
        if ($name !== '' && ($latin = VoiceCatalog::latinName($name)) !== null) {
            $add($name, $latin);
        }
        if (! $agent->setting('house')) {
            return $terms;
        }
        foreach (['إسمع', 'منصة إسمع', 'منصة اسمع'] as $listen) {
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
                    $add($prefix.preg_replace('/^(?:ال)?باقة\s+/u', '', $one), 'the '.$english.' plan');
                }
            }
        }
        // A dialect or accent as the facts write it («سعودي (نجدي)»), and its two parts on their own.
        foreach ([ArabicDialects::ALL, EnglishAccents::ALL] as $rows) {
            foreach ($rows as $row) {
                if (! isset($row['ar'], $row['en'])) {
                    continue;
                }
                $add((string) $row['ar'], (string) $row['en']);
                if (preg_match('/^(.+?)\s*\((.+)\)$/u', (string) $row['ar'], $a) && preg_match('/^(.+?)\s*\((.+)\)$/u', (string) $row['en'], $e)) {
                    $add($a[1], $e[1]);
                    $add($a[2], $e[2]);
                }
            }
        }
        if ($voices) {
            // Speakers' names are also everyday words (نور, أمل, كامل): for the model's list only.
            foreach (VoiceCatalog::latinNames() as $arabic => $english) {
                $add($arabic, $english);
            }
        }

        return $terms;
    }

    /**
     * The names of terms() that are in this reply, for the model to write as Listen writes them.
     *
     * @return array<string, string>
     */
    public static function glossary(Agent $agent, string $reply): array
    {
        $text = ' '.self::key($reply, 'loose').' ';
        $found = [];
        foreach (self::terms($agent) as $arabic => $english) {
            $key = self::key($arabic, 'loose');
            if (preg_match('/(?<!['.self::LETTERS.'])'.preg_quote($key, '/').'(?!['.self::LETTERS.'])/u', $text)) {
                $found[$arabic] = $english;
            }
        }

        return array_slice($found, 0, 40, true);
    }

    /**
     * The instructions for writing a reply again in English only, and what to write it from: the
     * conversation's latest turns (["Customer" or "Assistant", words], oldest first, this message
     * last) and the names in the reply as Listen writes them in English.
     *
     * @param  array<int, array{0: string, 1: string}>  $conversation
     * @param  array<string, string>  $names
     * @return array{system: string, user: string}
     */
    public static function prompt(array $conversation, string $reply, array $names = []): array
    {
        $lines = [];
        foreach (array_slice($conversation, -7) as [$who, $words]) {
            $words = $who === 'Customer' ? self::customerOwn($words) : $words;
            if (trim($words) !== '') {
                $lines[] = $who.': '.mb_strimwidth(trim($words), 0, 600, '…');
            }
        }
        $list = array_map(fn (string $ar, string $en): string => '- '.$ar.': '.$en, array_keys($names), array_values($names));

        return [
            'system' => 'You correct one reply that a business\'s assistant wrote in a chat. The customer writes in English, so the reply must be in English, but it has Arabic in it. Write the same reply again with every word in English: each name given in Arabic (a plan, a dialect, a voice, a page, a button, the business, a person) as the list of names gives it, or else in English letters as it is usually spelt in English; any other Arabic word or phrase translated. Keep everything else exactly: its meaning, facts, prices, numbers, links, emails, codes, line breaks and length. Add nothing, leave nothing out. Keep Arabic only where the customer asked to see something in Arabic (a sample text, a translation, how something is written or said), and keep that Arabic exactly as it is. Write only the corrected reply, with nothing before or after it.',
            'user' => "The conversation so far (the latest last):\n".implode("\n", $lines)
                .($list !== [] ? "\n\nNames in the reply, as the business writes them in English:\n".implode("\n", $list) : '')
                ."\n\nThe reply to correct:\n".$reply,
        ];
    }

    /**
     * Whether a reply written again may take the place of the first: words, about as long, no more
     * Arabic, and every link, email and number of the first one kept.
     */
    public static function acceptable(string $before, string $after): bool
    {
        $after = trim($after);
        if ($after === '') {
            return false;
        }
        $length = mb_strlen($before);
        if (mb_strlen($after) < 0.5 * $length || mb_strlen($after) > 1.8 * $length + 40) {
            return false;
        }
        if (self::count('/['.self::LETTERS.']/u', $after) > self::count('/['.self::LETTERS.']/u', $before)) {
            return false;
        }
        preg_match_all('/https?:\/\/\S+?(?=[)\],.!?؟،]*(?:\s|$))|[\w.+-]+@[\w-]+\.[\w.-]+/u', $before, $links);
        foreach ($links[0] as $link) {
            if (! str_contains($after, $link)) {
                return false;
            }
        }
        preg_match_all('/\d+/', self::englishMarks($before), $numbers);
        $kept = self::englishMarks($after);
        foreach (array_unique($numbers[0]) as $number) {
            if (! preg_match('/(?<!\d)'.$number.'(?!\d)/', $kept)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The names swapNames() may put in English with no model, as three lookups: Listen's name only
     * exactly as «إسمع» (with its hamza: «اسمع» is also "listen!"); the agent's own name, in any
     * form of alef; plans, dialects and accents loosely (ى as ي, ة as ه). No speakers' names.
     *
     * @return array{0: array<string, string>, 1: array<string, string>, 2: array<string, string>}
     */
    private static function swapTerms(Agent $agent): array
    {
        $exact = [];
        $own = [];
        $loose = [];
        $name = trim((string) $agent->name);
        $latin = $name !== '' ? VoiceCatalog::latinName($name) : null;
        if ($latin !== null) {
            $own[self::key($name, 'alef')] = $latin;
        }
        foreach (self::terms($agent, false) as $arabic => $english) {
            if ($arabic === 'إسمع') {
                $exact[self::key($arabic, 'exact')] = $english;
            } elseif ($latin === null || self::key($arabic, 'alef') !== self::key($name, 'alef')) {
                $loose[self::key($arabic, 'loose')] ??= $english;
            }
        }

        return [$exact, $own, $loose];
    }

    /**
     * The English for a run of Arabic that is a name, or a list of names (split at commas outside
     * brackets), as a whole; null when any part of it is not.
     *
     * @param  array<string, string>  $exact
     * @param  array<string, string>  $own
     * @param  array<string, string>  $loose
     */
    private static function nameOf(string $run, array $exact, array $own, array $loose): ?string
    {
        $lookup = function (string $item) use ($exact, $own, $loose): ?string {
            $item = trim($item, " \t\n\r\x{00A0}\"'«»\x{2019}");
            if ($item === '' || preg_match('/[:.\d\x{0660}-\x{0669}%\x{066A}\/\-\x{2013}\x{2014}]/u', $item)) {
                return null;
            }

            return $exact[self::key($item, 'exact')] ?? $own[self::key($item, 'alef')] ?? $loose[self::key($item, 'loose')] ?? null;
        };
        if (($whole = $lookup($run)) !== null) {
            return $whole;
        }
        // A list: the commas outside brackets.
        $items = [];
        $depth = 0;
        $start = 0;
        $chars = mb_str_split($run);
        foreach ($chars as $i => $c) {
            $depth += $c === '(' ? 1 : ($c === ')' ? -1 : 0);
            if ($depth === 0 && in_array($c, ['،', ',', '؛', ';'], true)) {
                $items[] = [implode('', array_slice($chars, $start, $i - $start)), $c];
                $start = $i + 1;
            }
        }
        $items[] = [implode('', array_slice($chars, $start)), ''];
        $out = '';
        foreach ($items as [$item, $comma]) {
            $english = $lookup($item);
            // A label not found as a whole, as «سعودي (نجدي)» written another way: its two parts.
            if ($english === null && preg_match('/^\s*([^()]+?)\s*\(([^()]+)\)\s*$/u', $item, $p)
                && ($outer = $lookup($p[1])) !== null && ($inner = $lookup($p[2])) !== null) {
                $english = $outer.' ('.$inner.')';
            }
            if ($english === null) {
                return null;
            }
            preg_match('/^\s*/u', $item, $lead);
            preg_match('/\s*$/u', $item, $trail);
            $out .= $lead[0].$english.$trail[0].($comma === '' ? '' : ($comma === '؛' ? ';' : ($comma === '،' ? ',' : $comma)));
        }

        return $out;
    }

    /** "the the Starter plan plan", as a prefixed plan name can leave it, as "the Starter plan". */
    private static function tidyArticles(string $text): string
    {
        $text = (string) preg_replace('/\b(the|The|a|A) (?:the|The) /', '$1 ', $text);
        $text = (string) preg_replace('/\b(?:a|A) (the) /', '$1 ', $text);

        return (string) preg_replace('/\bplan plan\b/', 'plan', $text);
    }

    /** Text without its links and emails, which are written in Latin letters whatever the language. */
    private static function plain(string $text): string
    {
        return (string) preg_replace('/https?:\/\/\S+|www\.\S+|[\w.+-]+@[\w-]+\.[\w.-]+|`[^`]*`/u', ' ', $text);
    }

    /** A word of Arabic in Latin letters with a digit for a letter (a3mel, 3ayez, 7aga), not mp3 or 2nd. */
    private static function arabiziDigits(string $token): bool
    {
        return (bool) preg_match('/[a-z][235679]|[235679][a-z]/', $token)
            && ! preg_match('/^(?:mp[34]|m4a|h26[45]|\d+(?:st|nd|rd|th|h|k|p|g|s|x|am|pm|min|mins|sec|gb|mb|kb|d)|[a-z]\d)$/', $token);
    }

    /**
     * A name as it is looked up: no diacritics or tatweel, single spaces, the Arabic comma as a
     * comma ('exact'); also one form of alef ('alef'); also ى as ي and ة as ه, as names are often
     * typed ('loose').
     */
    private static function key(string $text, string $how): string
    {
        $text = (string) preg_replace('/['.self::MARKS.']/u', '', $text);
        $text = strtr($text, ['،' => ',', '؛' => ';']);
        if ($how !== 'exact') {
            $text = self::foldAlef($text);
        }
        if ($how === 'loose') {
            $text = strtr($text, ['ى' => 'ي', 'ة' => 'ه']);
        }
        $text = (string) preg_replace('/\s*([,;])\s*/u', '$1 ', $text);

        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text));
    }

    private static function foldAlef(string $text): string
    {
        return strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا']);
    }

    private static function count(string $pattern, string $text): int
    {
        return (int) preg_match_all($pattern, $text);
    }
}
