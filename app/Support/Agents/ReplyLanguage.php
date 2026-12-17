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
        'voice', 'voices', 'pay', 'buy', 'subscribe', 'month', 'monthly', 'year', 'free', 'trial', 'today', "what's", "that's",
        "there's", "how's", "isn't", "aren't", "won't", "i've", "let's", 'than', 'between', 'difference'];

    /** Words of politeness alone ("ok thank you", "yes please") never tell the language. */
    private const COURTESY = ['ok', 'okay', 'k', 'thanks', 'thank', 'you', 'thx', 'ty', 'so', 'much', 'very', 'yes', 'yeah',
        'no', 'please', 'pls', 'plz', 'sure', 'great', 'good', 'nice', 'cool', 'perfect', 'alright', 'fine', 'hi', 'hello',
        'hey', 'bye', 'welcome', 'done', 'got', 'it', 'noted', 'right', 'awesome', 'amazing', 'excellent', 'super', 'tnx', 'thnx',
        'many', 'appreciate', 'appreciated', 'thankyou', 'thanx', 'wow', 'lol', 'haha', 'kk', 'ah', 'oh', 'cheers', 'and', 'a', 'lot', 'all', 'for', 'again'];

    /** The same in Arabic (as key() looks them up, loosely). */
    private const ARABIC_COURTESY = ['شكرا', 'شكر', 'مشكور', 'مشكوره', 'تسلم', 'تسلمي', 'تسلمين', 'تمام', 'ممتاز', 'حلو', 'جميل', 'رائع',
        'اوك', 'اوكي', 'اوكيه', 'ماشي', 'ميرسي', 'متشكر', 'متشكره', 'متشكرين', 'يعطيك', 'العافيه', 'الله', 'جزاك', 'خير', 'جزيلا',
        'كتير', 'كثير', 'حبيبي', 'يا', 'عسل', 'زين', 'الف', 'بارك', 'فيك', 'طيب', 'لك', 'ليك'];

    /**
     * Arabic written in Latin letters (Egyptian, Gulf, Levantine), the words no English shares. The
     * short ones English shorthand shares too (w/, ya, eh, salam) are WEAK: they count only beside
     * a strong one.
     */
    private const ARABIZI_WEAK = ['w', 'ya', 'eh', 'el', 'fi', 'fe', 'abi', 'bas', 'kam', 'ana', 'salam', 'shu', 'kol', 'fen'];

    private const ARABIZI = ['samaht', 'enta', 'enti', 'inta', 'inti', 'ente', 'enty', 'ehna', 'howa', 'heya', 'ezay', 'ezzay',
        'izzay', 'izay', 'ezayak', 'ezayek', 'keda', 'kda', 'kedda', 'tayeb', 'tayb', 'taib', 'tamam', 'tmam', 'mesh', 'msh',
        'mish', 'mush', 'yaani', 'yani', 'leh', 'leih', 'eih', 'ahlan', 'shukran', 'shokran', 'mashi', 'mashy',
        'yalla', 'yallah', 'wallah', 'wallahi', 'inshallah', 'habibi', 'habibti', 'aiz', 'ayez', 'ayza', 'awz', 'bta3', 'momken',
        'mumkin', 'mmkn', 'bkam', 'bekam', 'fih', 'feeh', 'aywa', 'aiwa', 'feen', 'fein',
        'wein', 'imta', 'emta', 'meen', 'kolo', 'haga', 'helw', 'gamed', 'mafi', 'mafish', 'mafeesh', 'shou',
        'eish', 'shlon', 'shlonak', 'abgha', 'ba3d', 'gowa', 'barra', 'delwa2ty', 'dlw2ty', 'delwaty', 'akhi', 'lw'];

    /** Small Arabic words: an Arabic sentence has them, a name in an English sentence does not. */
    private const ARABIC_SMALL = ['في', 'ثم', 'على', 'من', 'الى', 'عن', 'مع', 'هذا', 'هذه', 'ذلك', 'تلك', 'ده', 'دي', 'دا',
        'اللي', 'التي', 'الذي', 'الذين', 'ان', 'لو', 'اذا', 'لكن', 'بس', 'او', 'و', 'هل', 'ما', 'ماذا', 'كيف', 'ازاي', 'ايه',
        'يا', 'انا', 'انت', 'انتي', 'نحن', 'احنا', 'هو', 'هي', 'لك', 'لكم', 'عندنا', 'عندك', 'ممكن', 'لا', 'نعم', 'ايوه', 'كل',
        'كمان', 'عشان', 'علشان', 'لان', 'بعدين', 'بعد', 'قبل', 'حتى', 'لما', 'عند', 'فيه', 'فيها', 'منه', 'منها', 'به', 'بها',
        'له', 'لها', 'كده', 'كدا', 'كذلك', 'ايضا', 'جدا', 'هنا', 'هناك', 'الان', 'دلوقتي', 'تقدر', 'تحب', 'اضغط', 'افتح',
        'اترك', 'اختر', 'اكتب', 'الصق', 'سجل', 'علم', 'ادخل', 'شغل', 'انسخ', 'روح', 'دوس', 'اطلب', 'تاكد', 'عايز', 'عاوز', 'عايزه',
        'ابغى', 'ابغي', 'ابي', 'اريد', 'بدي', 'فين', 'وين', 'ليش', 'ايش', 'شو', 'وش', 'مش', 'مو', 'مب', 'مافي', 'ماكو', 'كم', 'بكام',
        'كام', 'بكم', 'محتاج', 'عندكم', 'ممكن', 'نبي', 'نبغى', 'نبغي'];

    /** Thanks and "ok" in Arabic written in Latin letters. */
    private const ARABIZI_THANKS = ['tamam', 'tmam', 'shukran', 'shokran', 'shokrn', 'habibi', 'habibti', 'yalla', 'yallah', 'inshallah',
        'wallah', 'wallahi', 'mashi', 'mashy', 'ahlan', 'salam', 'merci', 'mersi', 'tayeb', 'tayb', 'khalas', 'ya', 'akhi'];

    /** Only thanks or acknowledgement (onlyCourtesy()): never yes, no, please, done, a number. */
    private const THANKS = ['thanks', 'thank', 'you', 'thx', 'ty', 'tnx', 'thnx', 'thanx', 'thankyou', 'ok', 'okay', 'k', 'kk', 'great',
        'perfect', 'awesome', 'amazing', 'excellent', 'super', 'cool', 'nice', 'good', 'noted', 'got', 'it', 'so', 'much', 'very', 'a',
        'lot', 'appreciate', 'appreciated', 'cheers', 'wow', 'welcome', 'alright', 'fine', 'bye', 'many', 'again', 'and', 'for', 'all', 'u'];

    /**
     * What to do with a reply before it is sent: 'leave' it; 'swap' its names, and have the model
     * write it again if Arabic is still left; 'names': its names only, when that leaves no Arabic
     * (a chat whose language never showed, and a reply that is not an English sentence); or
     * 'model': have the model write it again with no swap first, when the customer lately asked
     * about Arabic itself (what a name is in Arabic, how a word is written), which only the model
     * can tell apart.
     *
     * @param  array<int, string>  $earlier  the customer's earlier messages in the conversation, oldest first
     */
    public static function decide(string $customerWords, array $earlier, string $reply): string
    {
        if (! self::hasArabic($reply)) {
            return 'leave';
        }
        $asks = false;
        foreach (array_merge(array_slice(array_values($earlier), -2), [$customerWords]) as $words) {
            $asks = $asks || self::asksForArabic((string) $words);
        }
        $tongue = self::tongue($customerWords, $earlier);
        if ($tongue === 'en') {
            return $asks ? 'model' : 'swap';
        }
        // Not plainly English: an English sentence gets Listen's names in English (and, when the
        // language never showed, written again if Arabic is still left).
        if (self::englishSentence($reply)) {
            return $tongue === 'ar' ? ($asks ? 'leave' : 'names') : ($asks ? 'model' : 'swap');
        }
        // A reply in Arabic (the connect steps with their English buttons among them, «باقة مُبدع
        // 👌») is left as written, unless the customer never wrote a word of Arabic: then its
        // names only.
        $wroteArabic = false;
        foreach (array_merge(array_values($earlier), [$customerWords]) as $words) {
            $wroteArabic = $wroteArabic || self::arabicWords(self::plain(self::customerOwn((string) $words))) !== [];
        }

        return $tongue === 'unclear' && ! $asks && ! $wroteArabic ? 'names' : 'leave';
    }

    /**
     * The language the customer writes in: their latest message that tells it, this one first.
     * 'ar' (Arabic letters), 'arabizi' (Arabic in Latin letters), 'en', or 'unclear'.
     *
     * @param  array<int, string>  $earlier  oldest first
     */
    public static function tongue(string $customerWords, array $earlier = []): string
    {
        // When unsure, 'unclear': then nothing in Arabic is changed and the agent is not told
        // which language to write. The latest message that plainly tells decides (an Arabic
        // sentence, Arabic in Latin letters, a plainly English message), unless the message being
        // answered is a short line leaning the other way ("send me the link" in an Arabic chat,
        // «طيب الخطوات؟» after an English one). Thanks, "ok", a name, a greeting, a time or a
        // number tell nothing. With no plain message, the short lines that lean are counted, the
        // message being answered twice.
        $answered = self::lean($customerWords);
        $short = 0;
        foreach (array_merge([$customerWords], array_reverse(array_values($earlier))) as $i => $words) {
            $words = (string) $words;
            $plain = self::plainTongue($words);
            if ($plain !== null) {
                return $i > 0 && $answered !== 0 && ($answered > 0) !== ($plain === 'en') ? 'unclear' : $plain;
            }
            $short += $i === 0 ? 2 * $answered : self::lean($words);
        }

        return $short > 0 ? 'en' : ($short < 0 ? 'ar' : 'unclear');
    }

    /** 'en' or 'ar' for a message that plainly tells its language, else null. */
    private static function plainTongue(string $customerWords): ?string
    {
        if (self::courtesyOnly($customerWords)) {
            return null;
        }
        $tongue = self::tongueOf($customerWords);

        return match (true) {
            $tongue === 'arabizi', $tongue === 'ar' && self::arabicSentence($customerWords) => 'ar',
            $tongue === 'en' && self::plainlyEnglish($customerWords) => 'en',
            default => null,
        };
    }

    /**
     * How a short line leans: toward English (1), Arabic (-1), or neither (0). A short Arabic
     * line leans only when it asks something or has a small word («الاسعار؟», «طيب الخطوات؟»): a
     * name («أحمد محمد», «حي النرجس») or a greeting («السلام عليكم») does not. A Latin line leans
     * with a word of English ("plans?"); Arabic names beside the Latin words it opens with do not.
     */
    private static function lean(string $customerWords): int
    {
        if (self::courtesyOnly($customerWords)) {
            return 0;
        }
        $own = self::plain(self::customerOwn($customerWords));
        $tongue = self::tongueOf($customerWords);
        $arabic = self::arabicWords($own);
        $asks = (bool) preg_match('/[?\x{061F}]/u', $own) || self::smallArabic($arabic) > 0;

        return match (true) {
            $tongue === 'arabizi' => -1,
            $tongue === 'en' => 1,
            $arabic !== [] => ! preg_match('/^[^\p{L}]*[A-Za-z]/u', $own) && $asks ? -1 : 0,
            default => array_diff(array_intersect(self::latinTokens($own), self::ENGLISH), self::COURTESY) !== [] ? 1 : 0,
        };
    }

    /** Only thanks, "ok" and the like, in English, Arabic or Arabic in Latin letters ("ok tamam", "shukran habibi"). */
    private static function courtesyOnly(string $customerWords): bool
    {
        if (self::onlyCourtesy($customerWords)) {
            return true;
        }
        $own = self::plain(self::customerOwn($customerWords));
        $latin = self::latinTokens($own);
        $arabic = array_map(fn (string $w): string => self::key($w, 'loose'), self::arabicWords($own));

        return ($latin !== [] || $arabic !== []) && array_diff($latin, array_merge(self::COURTESY, self::ARABIZI_THANKS)) === []
            && array_diff($arabic, self::ARABIC_COURTESY) === [];
    }

    /** Arabic as a sentence: three Arabic words or more, or one of its small words. */
    private static function arabicSentence(string $customerWords): bool
    {
        $own = self::plain(self::customerOwn($customerWords));
        $words = self::arabicWords($own);

        return self::smallArabic($words) > 0 || (count($words) >= 3 && ! self::fullName($own, $words));
    }

    /**
     * A full name as a customer gives it when asked («محمد عبدالله الشهري», «فهد بن ناصر الحربي»):
     * Arabic words only, asking nothing, a family name of ال…ي last and no other word with ال (a
     * sentence has them: «الاشتراك الشهري», «الصوت السعودي»), but for «عبد الله».
     *
     * @param  array<int, string>  $words
     */
    private static function fullName(string $own, array $words): bool
    {
        if (count($words) > 5 || self::latinTokens($own) !== [] || preg_match('/[?\x{061F}]/u', $own)) {
            return false;
        }
        $keys = array_map(fn (string $w): string => self::key($w, 'alef'), $words);
        foreach (array_slice($keys, 0, -1) as $i => $word) {
            if (str_starts_with($word, 'ال') && ($keys[$i - 1] ?? '') !== 'عبد') {
                return false;
            }
        }

        return (bool) preg_match('/^ال.{2,}ي$/u', (string) end($keys));
    }

    /**
     * How many of these Arabic words are small words, also with "and" or "so" before them («واضغط»).
     *
     * @param  array<int, string>  $words
     */
    private static function smallArabic(array $words): int
    {
        $small = 0;
        foreach ($words as $word) {
            $word = self::key($word, 'alef');
            $bare = mb_strlen($word) > 3 && preg_match('/^[وف]/u', $word) ? mb_substr($word, 1) : $word;
            $small += in_array($word, self::ARABIC_SMALL, true) || in_array($bare, self::ARABIC_SMALL, true) ? 1 : 0;
        }

        return $small;
    }

    /**
     * An English message no one could take for Arabic: four small English words or more, no
     * Arabic in Latin letters, and at most a name or two in Arabic ("What's the difference between
     * مبتدئ and مبدع?"), fewer than its English words and with no Arabic small word.
     */
    private static function plainlyEnglish(string $customerWords): bool
    {
        $own = self::plain(self::customerOwn($customerWords));
        $tokens = self::latinTokens($own);
        $english = count(array_intersect($tokens, self::ENGLISH));
        $arabic = self::arabicWords($own);

        // Arabic before the English is the customer's own («جربت وطلعلي There was an error…»), not a name.
        return ($arabic === [] || (self::smallArabic($arabic) === 0 && count($arabic) < $english && preg_match('/^[^\p{L}]*[A-Za-z]/u', $own))) && $english >= 4
            && array_intersect($tokens, array_merge(self::ARABIZI, self::ARABIZI_WEAK)) === []
            && array_filter($tokens, fn (string $t): bool => self::arabiziDigits($t)) === [];
    }

    /** The language of one message (tongue()): only when it says enough to tell. */
    public static function tongueOf(string $customerWords): string
    {
        $own = self::plain(self::customerOwn($customerWords));
        $tokens = self::latinTokens($own);
        $english = count(array_intersect($tokens, self::ENGLISH));
        // Words, not letters: an Arabic sentence naming an app or a product in Latin letters
        // («ازاي اربط Listen مع ChatGPT؟», «عندكم iPhone 15 Pro Max؟») is Arabic.
        $arabicWords = self::arabicWords($own);
        $arabic = count($arabicWords);
        if ($arabic > 0) {
            $small = self::smallArabic($arabicWords) > 0;
            // An English message quoting a little Arabic, or naming plans in it ("What's the
            // difference between مبتدئ and مُبدع?").
            // Arabic names quoted one at a time in a line that opens in English ("Does مبدع include
            // commercial rights?"), not Arabic words in a row ("Hi Listen team, محتاج تعليق صوتي").
            $names = (bool) preg_match('/^[^\p{L}]*[A-Za-z]/u', $own) && ! preg_match('/['.self::LETTERS.self::MARKS.']+\s+['.self::LETTERS.self::MARKS.']+/u', $own);
            $opensArabic = ! preg_match('/^[^\p{L}]*[A-Za-z]/u', $own);
            if (($english >= 2 && $english > $arabic && ! ($small && $opensArabic)) || (! $small && count($tokens) >= 3 && (($english >= 2 && $english >= $arabic) || ($names && $english >= 1)))) {
                return 'en';
            }
            // A word or two of Arabic beside Latin ones, with no Arabic small word («عندكم iPhone
            // 15 Pro Max؟», «اسمي Ahmed Hassan»): it tells nothing.
            if ($arabic < 3 && ! $small && $tokens !== []) {
                return 'unclear';
            }

            return 'ar';
        }
        if ($tokens === [] || array_diff($tokens, self::COURTESY) === []) {
            return 'unclear';
        }
        $strong = count(array_filter($tokens, fn (string $t): bool => in_array($t, self::ARABIZI, true) || self::arabiziDigits($t)));
        $weak = count(array_intersect($tokens, self::ARABIZI_WEAK));
        if ($english >= 2 && $english > 2 * $strong) {
            return 'en';
        }
        if ($strong >= 2 || ($strong >= 1 && ($strong + $weak >= 2 || ($english === 0 && count($tokens) >= 2)))) {
            return 'arabizi';
        }

        return 'unclear';
    }

    /**
     * The note on a customer's English message, for an agent whose facts are in Arabic: the whole
     * reply in English, with Listen's plans by their English names for Listen's own agents (on
     * trial the model made up its own: "Professional", "Beginner").
     */
    public static function englishNote(Agent $agent, string $customerWords = ''): string
    {
        $plans = [];
        $labels = [];
        if ($agent->setting('house')) {
            foreach (rescue(fn () => Plan::query()->where('is_active', true)->get(), collect(), false) as $plan) {
                $key = 'ui.pricing.plan_name_'.$plan->slug;
                if (trans($key, [], 'ar') !== $key && trans($key, [], 'en') !== $key) {
                    $plans[] = trans($key, [], 'ar').' = '.trans($key, [], 'en');
                }
            }
            // On trial the model wrote dialects its own way ("Saudi (Sharqawi)" for the site's
            // "Saudi (Eastern)"): when the customer asks about them, the site's names.
            $labels = self::dialectLabels(self::customerOwn($customerWords));
        }

        return '(Note, not the customer\'s words: the customer writes in English, so write your whole reply in English, with no Arabic letters: each name your facts give in Arabic in its English form. Write Arabic only where they ask to see something in Arabic.'
            .($plans !== [] ? ' Listen\'s plans in English: '.implode('; ', array_unique($plans)).'.' : '')
            .($labels !== [] ? ' Listen\'s dialects and accents in English, as the site writes them: '.implode('; ', array_unique($labels)).'.' : '').')';
    }

    /** Words that name a country or region (dialect code's country, or its region in ArabicDialects). */
    private const PLACES = [
        '/\b(?:saudi\w*|ksa)\b/i' => 'SA', '/\b(?:egypt\w*|masri)\b/i' => 'EG', '/\b(?:emirat\w*|uae|dubai|abu\s+dhabi)\b/i' => 'AE',
        '/\bkuwait\w*/i' => 'KW', '/\bqatar\w*/i' => 'QA', '/\bbahrain\w*/i' => 'BH', '/\boman\w*/i' => 'OM', '/\biraq\w*/i' => 'IQ',
        '/\bsyria\w*/i' => 'SY', '/\bleban\w*/i' => 'LB', '/\bjordan\w*/i' => 'JO', '/\bpalestin\w*/i' => 'PS', '/\bsudan\w*/i' => 'SD',
        '/\bliby\w*/i' => 'LY', '/\btunis\w*/i' => 'TN', '/\balger\w*/i' => 'DZ', '/\b(?:morocc\w*|darija)\b/i' => 'MA',
        '/\byemen\w*/i' => 'YE', '/\bmauritan\w*/i' => 'MR', '/\b(?:fusha|msa|classical|standard)\b/i' => 'XA',
        '/\b(?:gulf|khaleeji)\b/i' => 'gulf', '/\b(?:levant\w*|shami)\b/i' => 'levant', '/\b(?:maghreb\w*|north\s+africa\w*)\b/i' => 'maghreb',
    ];

    /**
     * The site's English names of Listen's dialects and accents, for a customer who asks about
     * them (on trial the model wrote "Saudi (Sharqawi)" for the site's "Saudi (Eastern)"): only
     * when they ask about dialects or accents, and only for the places they name.
     *
     * @return array<int, string>
     */
    private static function dialectLabels(string $asked): array
    {
        if (! preg_match('/\b(?:dialects?|accents?|lahjas?|lahjat)\b/i', $asked)) {
            return [];
        }
        $places = [];
        foreach (self::PLACES as $pattern => $place) {
            if (preg_match($pattern, $asked)) {
                $places[] = $place;
            }
        }
        $english = (bool) preg_match('/\b(?:english|british|american|australian|irish|scottish|indian|canadian)\b/i', $asked);
        $labels = [];
        if (! $english || $places !== []) {
            foreach (ArabicDialects::ALL as $code => $row) {
                $country = explode('-', (string) $code)[1] ?? '';
                if (isset($row['ar'], $row['en']) && ($places === [] || in_array($country, $places, true) || in_array($row['region'] ?? '', $places, true))) {
                    $labels[] = $row['ar'].' = '.$row['en'];
                }
            }
        }
        if ($english || ($places === [] && preg_match('/\baccents?\b/i', $asked))) {
            foreach (EnglishAccents::ALL as $row) {
                if (isset($row['ar'], $row['en'])) {
                    $labels[] = $row['ar'].' = '.$row['en'];
                }
            }
        }

        return $labels;
    }

    /** Whether the reply is an English sentence: English small words, and hardly any Arabic ones. */
    public static function englishSentence(string $reply): bool
    {
        $plain = self::plain($reply);
        // A button's name in brackets or words to type in quotes are English in any reply.
        $outside = (string) preg_replace('/\([^)]*\)|"[^"]*"|«[^»]*»|\x{201C}[^\x{201D}]*\x{201D}/u', ' ', $plain);
        $english = count(array_intersect(self::latinTokens($outside), self::ENGLISH));
        // «واضغط», «فاترك», «وبعدين» count as small words too.
        return $english >= 2 && self::smallArabic(self::arabicWords($plain)) <= 1;
    }

    /**
     * Whether the customer asks about Arabic itself: what something is called or how it is written
     * or said in Arabic, a translation, Arabic they quote, or something written in Arabic for
     * them. An Arabic voiceover, Arabic voices or a script read in Arabic are not: those are what
     * Listen makes, not Arabic to show.
     */
    public static function asksForArabic(string $customerWords): bool
    {
        $own = self::plain(self::customerOwn($customerWords));
        if (self::arabicWords($own) !== [] && self::tongueOf($customerWords) === 'en') {
            return true;
        }

        return (bool) preg_match('/\b(?:translate|translated|translation|transliterat\w*|spell|spelled|spelt|spelling|pronounce|pronounced|pronunciation)\b'
            .'|\bhow\s+(?:do|would|should|can|could|to)\s+(?:you\s+|i\s+|we\s+)?(?:write|say|spell|type)\b'
            .'|\bhow\s+(?:is|are)\s+.{1,40}?\s+(?:written|spelled|spelt|said|pronounced|called)\b|\bwhat\s+does\s+.{1,40}?\s+mean\b'
            .'|\bthe\s+arabic\s+(?:for|of|word|words|name|names|spelling|version|page|site|website|text)\b'
            .'|\barabic\s+(?:\w+\s+)?(?:letters?|spelling|words?|names?|translation|writing|version)\b'
            .'|\b(?:in|on)\s+the\s+arabic\s+(?:page|site|website|version|app)\b|\bshow\s+me\s+(?:the\s+|it\s+in\s+)?arabic\b'
            .'|\b(?:what(?:\'s|\s+is|\s+are)|write|show|say|give\s+me|send\s+me)\b[^.?!\n]{0,50}\bin\s+arabic\b/i', $own);
    }

    /** Whether the text has an Arabic letter. */
    public static function hasArabic(string $text): bool
    {
        return (bool) preg_match('/['.self::LETTERS.']/u', $text);
    }

    /**
     * The customer's own words: without the notes Listen adds to what they sent (a photo, a voice
     * message), and without what a photo shows, which Listen describes to the end of its line
     * (WhatsAppReplies::wordsOf); a message sent after the photo, on the next line, is theirs.
     */
    public static function customerOwn(string $words): string
    {
        $kept = [];
        foreach (preg_split('/\R/u', $words) ?: [] as $line) {
            $line = (string) preg_replace('/\(Note: what the photo shows:\).*$/u', '', $line);
            $kept[] = (string) preg_replace('/\(Note:[^)]*\)/u', '', $line);
        }

        return trim(implode("\n", $kept));
    }

    /**
     * The customer's lines in a record of earlier WhatsApp messages (AgentChats::record: one
     * «Customer: "…"» line each), oldest first.
     *
     * @return array<int, string>
     */
    public static function recordCustomers(string $record): array
    {
        preg_match_all('/^Customer: "(.*)"\s*$/mu', $record, $m);

        return array_values($m[1]);
    }

    /**
     * Whether a message is only politeness or an emoji ("thanks", "ok great, thank you!", 👍,
     * «شكرا»): nothing for the agent to answer an hour later (WhatsAppReplies::pickUp).
     */
    public static function onlyCourtesy(string $words): bool
    {
        $own = self::customerOwn($words);
        // A number, a question, a link or an email, or letters of another script: something to answer.
        if (preg_match('/[0-9\x{0660}-\x{0669}\x{06F0}-\x{06F9}?\x{061F}@]|https?:|www\./u', $own)
            || preg_match('/\p{L}/u', (string) preg_replace('/[A-Za-z\x{00C0}-\x{024F}'.self::LETTERS.self::MARKS.']/u', '', $own))) {
            return false;
        }
        $arabic = array_map(fn (string $w): string => self::key($w, 'loose'), self::arabicWords($own));
        $latin = preg_split("/[^a-z']+/", strtolower($own), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_diff($latin, self::THANKS) === [] && array_diff($arabic, self::ARABIC_COURTESY) === [];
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
            $following = substr($reply, $at + strlen($run));
            // A closing bracket belongs to the run only when the run opened it.
            $after = '';
            if (str_ends_with($run, ')') && substr_count($run, '(') < substr_count($run, ')')) {
                [$run, $after] = [substr($run, 0, -1), ')'];
            }
            $english = self::nameOf($run, ...$terms);
            if ($english === null) {
                return $run.$after;
            }
            // A sentence about the Arabic itself ("The Arabic for Starter is مبتدئ", "In Arabic the
            // plans are called …"): the Arabic is what it shows.
            $sentence = (string) preg_replace('/^.*[.!?\n]/su', '', substr($reply, 0, $at));
            if (preg_match('/\b(?:in\s+arabic|the\s+arabic|arabic\s+(?:name|names|word|words|spelling|letters)|called|named|written|spelled|spelt|says?|reads?|means?)\b/i', $sentence)) {
                return $run.$after;
            }
            foreach (preg_split('/,\s*/', $english) ?: [] as $one) {
                $core = trim((string) preg_replace('/^the\s+|\s+plan$|\s*\(.*\)$/i', '', $one));
                if (mb_strlen($core) >= 3 && preg_match('/\b'.preg_quote($core, '/').'\b/i', $sentence)) {
                    return $run.$after;
                }
            }
            // "the X plan" where the reply already says which ("This باقة مبدع", "the باقة مبتدئ
            // plan"): no word twice, here and nowhere else in the reply.
            if (str_starts_with($english, 'the ') && preg_match('/\b(?:the|a|an|this|these|those|your|our|my|each|every|its|their|his|any|no|which|what|whichever)\s+$/i', substr($reply, 0, $at))) {
                $english = substr($english, 4);
            }
            if (str_ends_with($english, ' plan') && $after === '' && preg_match('/^\s+plans?\b/i', $following)) {
                $english = substr($english, 0, -5);
            }
            // "the X plan" opens a sentence, or a line of a list, with a capital.
            if (str_starts_with($english, 'the ') && preg_match('/(?:^|[.!?\n])\s*(?:(?:[-\x{2022}*]|\d+[.)])\s*)?$/u', substr($reply, 0, $at))) {
                $english = 'The '.substr($english, 4);
            }
            $changed = true;

            return $english.$after;
        }, $reply, -1, $count, PREG_OFFSET_CAPTURE);

        return $changed ? $swapped : $reply;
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
        // A dialect or accent as the facts write it («سعودي (نجدي)»), and its two parts on their own
        // where each means one thing in every label («شرقاوي» is Sharqawi in one, Eastern in another:
        // left for the model).
        $parts = [];
        foreach ([ArabicDialects::ALL, EnglishAccents::ALL] as $rows) {
            foreach ($rows as $row) {
                if (! isset($row['ar'], $row['en'])) {
                    continue;
                }
                $add((string) $row['ar'], (string) $row['en']);
                if (preg_match('/^(.+?)\s*\((.+)\)$/u', (string) $row['ar'], $a) && preg_match('/^(.+?)\s*\((.+)\)$/u', (string) $row['en'], $e)) {
                    $parts[self::key($a[1], 'loose')][trim($a[1])][] = trim($e[1]);
                    $parts[self::key($a[2], 'loose')][trim($a[2])][] = trim($e[2]);
                }
            }
        }
        foreach ($parts as $forms) {
            $english = array_unique(array_merge(...array_values($forms)));
            if (count($english) === 1) {
                foreach (array_keys($forms) as $arabic) {
                    $add((string) $arabic, $english[0]);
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
        $text = ' '.self::key($reply, 'alef').' ';
        $found = [];
        foreach (self::terms($agent) as $arabic => $english) {
            $key = self::key($arabic, 'alef');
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
            'system' => 'You correct one reply that a business\'s assistant wrote in a chat. The customer writes in English, so the reply must be in English, but it has Arabic in it. Write the same reply again with every word in English: each name given in Arabic (a plan, a dialect, a voice, a page, a button, the business, a person) as the list of names gives it, or else in English letters as it is usually spelt in English; any other Arabic word or phrase translated. Keep everything else exactly: its meaning, facts, prices, numbers, links, emails, codes, line breaks and length. Add nothing, leave nothing out. Where Arabic in brackets only repeats the words before it, leave the brackets out. Keep Arabic only where the customer asked to see something in Arabic (a sample text, a translation, how something is written or said), and keep that Arabic exactly as it is. Write only the corrected reply, with nothing before or after it.',
            'user' => "The conversation so far (the latest last):\n".implode("\n", $lines)
                .($list !== [] ? "\n\nNames in the reply, as the business writes them in English:\n".implode("\n", $list) : '')
                ."\n\nThe reply to correct:\n".$reply,
        ];
    }

    /**
     * Whether a reply written again may take the place of the first: words, about as long, no more
     * Arabic, no words about the correction itself, and every link, email and number of the first
     * one kept. (Names are not checked: «احترافي» may be the Pro plan or "professional", and a
     * rewrite in English is better than a reply left in Arabic.)
     */
    public static function acceptable(string $before, string $after): bool
    {
        $after = trim($after);
        if ($after === '' || preg_match('/^(?:here(?:\'s|\s+is)\s+(?:the\s+|your\s+)?(?:corrected|rewritten|revised|english)|(?:the\s+)?corrected\s+(?:reply|version|text))\b/i', $after)) {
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
        // 2,500 and 2500 are one number.
        $digits = fn (string $text): string => (string) preg_replace('/(?<=\d)[,\x{066C}\x{2009}\x{202F} ](?=\d{3}(?!\d))/u', '', self::englishMarks($text));
        preg_match_all('/\d+/', $digits($before), $numbers);
        $kept = $digits($after);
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

    /**
     * The words of the text written in Latin letters, in lower case, each with a letter in it.
     *
     * @return array<int, string>
     */
    private static function latinTokens(string $text): array
    {
        $tokens = preg_split("/[^a-z0-9']+/", strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($tokens, fn (string $t): bool => (bool) preg_match('/[a-z]/', $t)));
    }

    /**
     * The words of the text written in Arabic letters.
     *
     * @return array<int, string>
     */
    private static function arabicWords(string $text): array
    {
        return array_values(array_filter(preg_split('/[^'.self::LETTERS.self::MARKS.']+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [], fn (string $w): bool => self::hasArabic($w)));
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
            && ! preg_match('/^(?:mp[34]|m4a|h26[45]|\d+(?:st|nd|rd|th|h|k|p|g|s|x|am|pm|min|mins|sec|gb|mb|kb|d|ish)|[a-z]\d)$/', $token)
            // A flat, a phone or a code ("3B", "S23", "SAVE25", "K7M2P", "Pixel7"): too few letters,
            // more than one digit, or a long word ending in its digit.
            && preg_match_all('/[a-z]/', $token) >= 3 && preg_match_all('/\d/', $token) === 1 && ! preg_match('/^.{4,}\d$/', $token);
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
