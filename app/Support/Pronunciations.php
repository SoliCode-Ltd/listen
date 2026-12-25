<?php

namespace App\Support;

use App\Models\Pronunciation;
use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Support\Collection;
use Normalizer;

/**
 * A member's pronunciations: words they write one way and want said another
 * (with Arabic vowel marks, or spelled the way it sounds). Saved in the
 * studio's (or the demo's) pronunciation panel, applied to the text of every new
 * voice just before it is read: the studio, the demo, the browser extension and
 * the developer API (App\Support\SpeechText::forVoice).
 *
 * Guiding rule: when unsure, the word is read exactly as the member wrote it.
 * A missed match leaves the text as written; a wrong match makes the voice say
 * another word.
 *
 * THE MATCHER. The panel's underline (public/js/voice-studio.js, pronMatch) runs
 * the same steps, and tests/Fixtures/pronunciations/cases.json proves the two
 * agree (tests/Feature/PronunciationMatcherTest.php).
 *
 * 1. Protected spans are never changed: sound and delivery tags `<...>` and
 *    `[...]` (1–40 characters, no line break), and a dialogue's speaker labels
 *    at the start of a line ("Sara:"). The text between them is matched piece
 *    by piece; a match never runs across a protected span.
 * 2. Tokens: a run that starts with a letter, mark or digit (\p{L}\p{M}\p{N})
 *    and goes on with letters, marks and digits; invisible characters
 *    (U+200C–U+200F, U+061C, U+FEFF) only between two of those; an apostrophe
 *    (' or ’) only between two letters. The tatweel ـ is a letter of the token.
 *    For comparing, a token is a list of letters: each base character with
 *    the marks after it (composed by NFC letter by letter, so ا + U+0654 is أ),
 *    with the tatweel and the invisible characters left out and ’ read as '.
 * 3. A saved word is 1–3 tokens. Between its tokens the text must have the
 *    same characters as the saved word, any run of spaces standing for any run
 *    of spaces ("Listen AI", "Wi-Fi"). It may end in one full stop ("Dr."),
 *    which must follow its last token directly and must not be followed by a
 *    letter, mark or digit. Nothing else may come before or after its tokens.
 * 4. Letters are equal when their bases are equal: ى/ي and ة/ه are different
 *    letters; a bare ا or ٱ on either side equals any alef (ا أ إ آ ٱ) but two
 *    hamza forms never equal each other; ٠–٩ and 0–9 are the same digits; a
 *    saved token with a capital letter after its first character (US, iPhone)
 *    is matched with its case, any other token in any case, except that a
 *    token with no capital at all (us, it) never takes an occurrence of 2–4
 *    letters all in capitals (US, IT: an abbreviation). The writer's hamza
 *    stays: an occurrence with أ إ آ is used only when the member's spelling
 *    (for a respelling, the saved word) has that same alef there; a bare ا in
 *    the text may take the member's hamza.
 * 5. Longer entries first: more tokens, then more letters, then the one with
 *    the full stop; within that, text order. A span matched once is never
 *    matched again. Two entries of the same length on the same span: the one
 *    whose letters are exactly the text's (no alef rule, same case) wins;
 *    otherwise the span is read as written.
 * 6. The writer's own marks win (harakat U+064B–U+0652 on a letter that is not
 *    the token's last; joined letters and the «اً» ending not counted): a
 *    respelling leaves such an occurrence as written; an entry that only adds
 *    marks to the same letters (a "marking" entry) is used only when every one
 *    of those marks is on the same letter of the member's spelling.
 * 7. The text's case ending stays (marking entries): a short vowel or tanween
 *    on the occurrence's last letter replaces the member's short vowel or
 *    tanween there (or is added), and so does a sukun where the member's letter
 *    has no shadda; the text's shadda there is added when the member's letter
 *    has none («عليٌّ»); a member's sukun or dagger alef on that letter is
 *    never replaced, and a shadda is kept. A respelling whose occurrence has a
 *    shadda on its last letter the spelling lacks is read as written.
 * 8. «محمداً» / «محمدًا»: an occurrence that ends in tanween fath + bare ا
 *    (either order) matches a saved word of three letters or more (not «جداً»
 *    from «جد») that can take the ending: not after ا ة ى أ إ آ, and after ء
 *    only when the letter before it does not join forward (د ذ ر ز و: «جزءاً»,
 *    not «شيء»). The member's last letter loses its short vowel or tanween,
 *    takes the text's tanween (and shadda) when they were on that letter, and
 *    the ا (with its marks) follows as written. Not when the member's spelling
 *    cannot take the ending either («هُدى»), its last letter has a sukun or
 *    dagger alef or is not an Arabic letter, and never after ال or لل.
 * 9. Joined letters, only for entries saved with "with_prefixes" (prefixesAllowed):
 *    (و|ف)?(ب|ك|ل)? · (و|ف)?(ب|ك)?ال (with ا or ٱ) · (و|ف)?لل before the
 *    first token. A saved word has the article only when it and the member's
 *    spelling both start with a plain ا (or ٱ) and ل, the spelling's alef with
 *    no vowel («العِلْم», not «إِلٰه» or «اِلْتِزَام»): then only (و|ف)?(ب|ك)?
 *    before it, or (و|ف)?ل before it without its alef («للعلم»), and when its
 *    third letter is ل too, without its alef and first lam («لله» from «الله»).
 *    Never «اللهم» from «لهم», and never (و|ف)?لل? before a word that starts with
 *    ل («وللغة» is almost always the article: read as written). A joined form
 *    that, without some of its joined letters, is another of the member's
 *    one-word entries (whatever that entry's option) is that word's, and is
 *    read as written («وكريم» with «كريم» saved, «ولبنان» with «لبنان»). A match
 *    without joined letters is tried first. The prefix is kept as written; the
 *    member's spelling loses the marks on a leading plain alef (or the letters
 *    left out after ل), and the tanween of its first word after ال or لل.
 * 10. The full stop of a saved word is put back after the spelling when it ends
 *    the text or a line, or is followed by spaces and then a character that is
 *    not a letter or digit; otherwise it is dropped ("Dr. Lee" → "Doctor Lee").
 * 11. Growth cap: the member's words never make the text longer than
 *    max(1.5 × its length, its length + 200) characters (code points); from
 *    the first replacement (in text order) that would pass it, the rest are
 *    left as written.
 *
 * Switched on in Admin → TTS Settings ("Members' pronunciations"): off, for admin
 * accounts only, for test accounts only, or on for everyone. Off: no «النطق» button, no saving, and
 * voices are made from the text as written. Saved words are kept, and work
 * again when it is switched back on.
 */
final class Pronunciations
{
    public const SETTING = 'tts_pronunciations';

    public const MEMBERS_SETTING = 'tts_pronunciations_members';

    public const OFF = '0';

    public const TEST = 'test';

    /** Admin accounts only: the owner tries it on their own voices before members see it. */
    public const ADMINS = 'admins';

    public const ON = '1';

    public const LIMIT = 200;

    public const WORD_MAX = 60;

    public const SPOKEN_MAX = 80;

    /** Most tokens in a saved word, and in how it is said (an abbreviation may expand: «AI» → «إيه آي»). */
    public const WORD_TOKENS = 3;

    public const SPOKEN_TOKENS = 5;

    /** Every run of joined letters rule 9 allows before a word, for the save's word-list check. */
    public const JOINED_FRONTS = [
        'و', 'ف', 'ب', 'ك', 'ل', 'وب', 'وك', 'ول', 'فب', 'فك', 'فل',
        'ال', 'وال', 'فال', 'بال', 'كال', 'وبال', 'وكال', 'فبال', 'فكال', 'لل', 'ولل', 'فلل',
    ];

    /** Invisible characters a pasted word may carry; the tatweel is left out of a saved word too. */
    private const INVISIBLE = '\x{200C}\x{200D}\x{200E}\x{200F}\x{061C}\x{FEFF}';

    private const TOKEN = '/[\p{L}\p{M}\p{N}](?:[\p{L}\p{M}\p{N}]|['.self::INVISIBLE.']+(?=[\p{L}\p{M}\p{N}])|(?<=\p{L})[\x{0027}\x{2019}](?=\p{L}))*/u';

    /** Spaces, written out so PHP and the browser agree. */
    private const SPACE = ' \t\n\r\f\x{000B}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}';

    /** The same without the line ends. */
    private const LINE_SPACE = ' \t\f\x{000B}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}';

    private const TAG = '<[^<>\n]{1,40}>|\[[^\[\]\n]{1,40}\]';

    private const ALEFS = ['ا', 'أ', 'إ', 'آ', 'ٱ'];

    private const BARE_ALEFS = ['ا', 'ٱ'];

    private const FATHATAN = "\u{064B}";

    private const SHADDA = "\u{0651}";

    /** Alef with a hamza: the writer's own, never changed into another alef (rule 4). */
    private const HAMZA_ALEFS = ['أ', 'إ', 'آ'];

    /** Before a final ء, the letters that do not join forward: «جزءاً», «ضوءاً» take the «اً» ending, «شيء» and «سماء» do not. */
    private const BEFORE_HAMZA_ENDING = ['د', 'ذ', 'ر', 'ز', 'و'];

    private const SUKUN = "\u{0652}";

    private const DAGGER_ALEF = "\u{0670}";

    /**
     * How each mark is told to the voice (soundsNote), a letter's vowel before its shadda. Only the
     * five marks heard in the listening tests: a word's other marks are still in its spelling.
     */
    private const SOUNDS = [
        "\u{064E}" => 'said with a short "a" (fatha)',
        "\u{064F}" => 'said with a short "u" (damma)',
        "\u{0650}" => 'said with a short "i" (kasra)',
        self::SUKUN => 'said with no vowel (sukun)',
        self::SHADDA => 'doubled (shadda)',
    ];

    /**
     * Most characters of that note: the longest one heard (four words with every letter marked). A longer direction can pull the rest of the voice off its tone, so a word that does not
     * fit is named with its marks only.
     */
    private const SOUNDS_MAX = 420;

    /** Short vowels and tanween: a case ending. */
    private const VOWELS = ["\u{064B}", "\u{064C}", "\u{064D}", "\u{064E}", "\u{064F}", "\u{0650}"];

    public static function mode(): string
    {
        $mode = (string) SiteSetting::get(self::SETTING, self::OFF);

        return in_array($mode, [self::ADMINS, self::TEST, self::ON], true) ? $mode : self::OFF;
    }

    /** On for everyone. Off until switched on, so the feature reaches no one by a deploy alone. */
    public static function enabled(): bool
    {
        return self::mode() === self::ON;
    }

    /**
     * The test accounts, as member ids.
     *
     * @return list<int>
     */
    public static function testMembers(): array
    {
        preg_match_all('/\d+/', (string) SiteSetting::get(self::MEMBERS_SETTING, ''), $found);

        return array_values(array_unique(array_map('intval', $found[0])));
    }

    /** Whether this member has the panel and their words are used: everyone when on, admin accounts or the listed accounts when testing. */
    public static function allowsMember(?int $userId): bool
    {
        return match (self::mode()) {
            self::ON => true,
            self::ADMINS => $userId !== null && self::isAdmin($userId),
            self::TEST => $userId !== null && in_array($userId, self::testMembers(), true),
            default => false,
        };
    }

    /** An admin account that is not blocked, read fresh each time so a queued voice follows a change at once. */
    private static function isAdmin(int $userId): bool
    {
        $user = User::query()->find($userId);

        return $user !== null && $user->is_admin === true && ! $user->isBlocked();
    }

    /**
     * The «النطق» panel for the studio and the demo, or null (no button) while it is off for this member.
     *
     * @return array{items: list<array<string, mixed>>, url: string, limit: int}|null
     */
    public static function panel(?int $userId): ?array
    {
        return self::allowsMember($userId)
            ? ['items' => self::panelItems($userId), 'url' => route('dashboard.pronunciations.save'), 'limit' => self::LIMIT]
            : null;
    }

    /** The word without invisible characters and tatweel (pasted from a document), with single spaces. */
    public static function clean(string $word): string
    {
        if (! mb_check_encoding($word, 'UTF-8')) {
            return '';
        }
        $word = (string) preg_replace('/['.self::INVISIBLE.'\x{0640}]/u', '', $word);

        return trim((string) preg_replace('/['.self::SPACE.']+/u', ' ', $word));
    }

    /**
     * The word as a key, for one row per word: vowel marks and invisible characters
     * left out, ٱ as ا, ’ as ', lower case for a token matched in any case, single
     * spaces. ى/ي, ة/ه and the hamza forms stay apart.
     */
    public static function key(string $word): string
    {
        $word = self::clean($word);
        $parsed = self::parseWord($word);
        if ($parsed === null) {
            return mb_substr(mb_strtolower($word), 0, self::WORD_MAX);
        }
        $key = '';
        foreach ($parsed['tokens'] as $i => $token) {
            if ($i > 0) {
                $key .= $parsed['gaps'][$i - 1];
            }
            foreach ($token['units'] as $unit) {
                $base = $unit['b'] === 'ٱ' ? 'ا' : $unit['b'];
                $key .= $token['cased'] ? $base : mb_strtolower($base);
            }
        }

        return mb_substr($key.($parsed['dot'] ? '.' : ''), 0, self::WORD_MAX);
    }

    /** How many tokens a text has (rule 2). */
    public static function tokenCount(string $text): int
    {
        return count(self::tokens(self::clean($text)));
    }

    /** Whether the panel's word can be matched: 1–3 tokens, nothing around them but a final full stop (rule 3). */
    public static function isWord(string $word): bool
    {
        return self::parseWord(self::clean($word)) !== null;
    }

    /**
     * Joined letters (rule 9) are offered only for an Arabic word of three letters or
     * more whose spelling also starts with an Arabic letter.
     */
    public static function prefixesAllowed(string $word, string $spoken): bool
    {
        $parsed = self::parseWord(self::clean($word));
        $said = self::tokens(self::clean($spoken));
        if ($parsed === null || $said === []) {
            return false;
        }
        $letters = array_sum(array_map(fn (array $t): int => count($t['units']), $parsed['tokens']));

        return $letters >= 3
            && self::isArabicLetter($parsed['tokens'][0]['units'][0]['b'])
            && self::isArabicLetter($said[0]['units'][0]['b']);
    }

    /**
     * Read fresh each time: the queue worker that makes the voice runs for days, and must
     * see a word the member changed a moment ago.
     *
     * @return Collection<int, Pronunciation> newest first
     */
    public static function forUser(?int $userId): Collection
    {
        if (! $userId) {
            return collect();
        }

        return Pronunciation::query()->where('user_id', $userId)->latest('id')->get();
    }

    /** @return list<array{id:int, word:string, spoken:string, with_prefixes:bool}> for the studio's panel */
    public static function panelItems(?int $userId): array
    {
        return self::forUser($userId)
            ->map(fn (Pronunciation $p): array => [
                'id' => (int) $p->id,
                'word' => (string) $p->word,
                'spoken' => (string) $p->spoken,
                'with_prefixes' => (bool) $p->with_prefixes,
            ])
            ->values()
            ->all();
    }

    /**
     * The text with the member's words said their way. A dialogue's speaker labels
     * ("Sara:" at the start of a line) stay as written, so its turns are still found.
     *
     * @param  list<string>  $labels  the dialogue's speaker names
     * @param  (callable(string, string): bool)|null  $keepsDot  see applyEntries
     * @param  bool  $countedAsTyped  see applyEntries
     * @return array{text: string, spoken: list<string>} spoken: what was put in the text, for the voice's direction and the dialect rewrite's lock
     */
    public static function apply(string $text, ?int $userId, array $labels = [], ?callable $keepsDot = null, bool $countedAsTyped = false): array
    {
        $entries = self::allowsMember($userId) ? self::forUser($userId) : collect();

        return $entries->isEmpty() ? ['text' => $text, 'spoken' => []] : self::applyEntries($text, $entries, $labels, $keepsDot, $countedAsTyped);
    }

    /**
     * A line for the voice's direction, when the text it reads has any of the member's
     * words: pronounced exactly as written, every vowel mark followed, and read evenly like the rest
     * (the same wording as the automatic readings, Tashkeel\WordReadings::direction).
     *
     * @param  list<string>  $spoken
     * @param  list<string>  $sounds  the member's own words among them, whose marks are also told letter by letter (soundsNote)
     */
    public static function direction(string $text, array $spoken, array $sounds = []): string
    {
        $here = array_values(array_unique(array_filter($spoken, fn ($s): bool => is_string($s) && $s !== '' && mb_strpos($text, $s) !== false)));
        if ($here === []) {
            return '';
        }
        $one = count($here) === 1;

        // Exactly as written, every vowel mark followed (the member chose them); and read evenly,
        // so the word is not stressed or slowed.
        return 'Pronounce '.($one ? 'this word' : 'these words').' exactly as '.($one ? 'it is' : 'they are')
            .' written, following every vowel mark and letter: «'.implode('», «', array_slice($here, 0, 20)).'», '
            .self::soundsNote(array_values(array_intersect($here, $sounds)))
            .'even where the dialect or accent asked for would say '.($one ? 'it' : 'them').' another way. '
            .'Say '.($one ? 'it' : 'them').' at the same pace, pitch and loudness as the rest of the text, '
            .'with no stress, pause or slowing.';
    }

    /**
     * The sound of each marked letter, in words: «سُمْك» is told that its س has a short "u" and its م no
     * vowel. A mark alone is sometimes passed over for how the dialect would say the word. Told this way
     * too (listening tests, 22 December 2026, one or two takes each), nothing was said worse, Egyptian
     * was put right, and Saudi only when every letter was marked («هَتْحُلَّك», not «هتحُلك»); Qatari still
     * said that word its own way. Heard in a single voice only: cloned and designed voices and
     * dialogues are told as before.
     *
     * @param  list<string>  $words
     */
    private static function soundsNote(array $words): string
    {
        $told = [];
        $length = 0;
        foreach ($words as $word) {
            preg_match_all('/(\p{L})(\p{Mn}+)/u', $word, $letters, PREG_SET_ORDER);
            $of = [];
            foreach ($letters as [, $letter, $marks]) {
                $said = array_intersect_key(self::SOUNDS, array_flip(mb_str_split($marks)));
                if ($said !== []) {
                    $of[] = "its {$letter} is ".implode(' and ', $said);
                }
            }
            $line = "in «{$word}» ".implode(', ', $of).'; ';
            if ($of !== [] && $length + mb_strlen($line) <= self::SOUNDS_MAX) {
                $told[] = $line;
                $length += mb_strlen($line);
            }
        }

        return $told === [] ? '' : 'that is, '.implode('', $told);
    }

    /**
     * @param  iterable<Pronunciation|array{word:string, spoken:string, with_prefixes?:bool}>  $entries
     * @param  list<string>  $labels
     * @param  (callable(string, string): bool)|null  $keepsDot  for the voice only (SpeechText::forVoice): given a
     *                                                           replaced word as written and the text after it, whether a full stop right after it stays
     *                                                           (smoothing reads "Dr. Lee" as "Dr Lee": a saved "Dr" must not leave "Doctor. Lee")
     * @param  bool  $countedAsTyped  the free characters: only the typed letters are counted, so the words may
     *                                make the voice read only a little more than those (run, the growth cap)
     * @return array{text: string, spoken: list<string>}
     */
    public static function applyEntries(string $text, iterable $entries, array $labels = [], ?callable $keepsDot = null, bool $countedAsTyped = false): array
    {
        $found = self::run($text, $entries, $labels, $countedAsTyped);
        if ($found === []) {
            return ['text' => $text, 'spoken' => []];
        }
        $out = '';
        $at = 0;
        $spoken = [];
        foreach ($found as $m) {
            $out .= substr($text, $at, max(0, $m['s'] - $at)).$m['replace'];
            $at = $m['e'];
            if ($keepsDot !== null && ($text[$at] ?? '') === '.' && ! $keepsDot(substr($text, $m['s'], $m['e'] - $m['s']), mb_strcut($text, $at + 1, 160))) {
                $at++;
            }
            $spoken[$m['output']] = true;
        }

        return ['text' => $out.substr($text, $at), 'spoken' => array_map('strval', array_keys($spoken))];
    }

    /**
     * What the member's words change in the text, as the panel underlines it: each
     * span in UTF-16 code units of the text (as the browser counts), whether it was
     * found with joined letters, and what is put there.
     *
     * @param  iterable<Pronunciation|array{word:string, spoken:string, with_prefixes?:bool}>  $entries
     * @param  list<string>  $labels
     * @return list<array{start: int, end: int, joined: bool, word: string, replace: string}>
     */
    public static function matches(string $text, iterable $entries, array $labels = []): array
    {
        $out = [];
        foreach (self::run($text, $entries, $labels) as $m) {
            $out[] = [
                'start' => self::utf16(substr($text, 0, $m['s'])),
                'end' => self::utf16(substr($text, 0, $m['e'])),
                'joined' => $m['joined'],
                'word' => $m['word'],
                'replace' => $m['replace'],
            ];
        }

        return $out;
    }

    // ──────────────────────────────────────────────────────────────────
    //  The matcher
    // ──────────────────────────────────────────────────────────────────

    /**
     * @param  iterable<mixed>  $entries
     * @param  list<string>  $labels
     * @return list<array{s: int, e: int, replace: string, output: string, joined: bool, word: string}> in text order, byte offsets
     */
    private static function run(string $text, iterable $entries, array $labels, bool $countedAsTyped = false): array
    {
        if (trim($text) === '' || ! mb_check_encoding($text, 'UTF-8')) {
            return [];
        }
        $list = [];
        foreach ($entries as $e) {
            $entry = self::compile((string) data_get($e, 'word'), (string) data_get($e, 'spoken'), (bool) data_get($e, 'with_prefixes', false));
            if ($entry !== null) {
                $list[] = $entry;
            }
        }
        $segments = $list === [] ? null : self::segments($text, $labels);
        if ($segments === null) {
            return [];
        }
        // The member's one-word entries, for rule 9: a joined form that is another saved word is not this one.
        $whole = [];
        foreach ($list as $entry) {
            if (count($entry['tokens']) === 1) {
                $whole[self::fold($entry['tokens'][0]['units'])] = true;
            }
        }
        foreach (array_keys($list) as $i) {
            $list[$i]['whole'] = $whole;
        }
        // Longer first: more tokens, then more letters, then the one with the full stop.
        usort($list, fn (array $a, array $b): int => [count($b['tokens']), $b['letters'], (int) $b['dot']] <=> [count($a['tokens']), $a['letters'], (int) $a['dot']]);
        $groups = [];
        foreach ($list as $entry) {
            $groups[count($entry['tokens']).':'.$entry['letters'].':'.(int) $entry['dot']][] = $entry;
        }

        $claimed = [];
        $found = [];
        foreach ($groups as $group) {
            foreach ($segments as $si => $tokens) {
                foreach (array_keys($tokens) as $i) {
                    if (isset($claimed[$si][$i])) {
                        continue;
                    }
                    $candidates = [];
                    foreach ($group as $entry) {
                        $c = self::matchAt($text, $tokens, $i, $entry, $claimed[$si] ?? []);
                        if ($c !== null) {
                            $candidates[] = $c;
                        }
                    }
                    if ($candidates === []) {
                        continue;
                    }
                    $winner = $candidates[0];
                    if (count($candidates) > 1) {
                        $exact = array_values(array_filter($candidates, fn (array $c): bool => $c['exact']));
                        $winner = count($exact) === 1 ? $exact[0] : null;
                    }
                    // A span found is the member's, used or read as written: never matched again.
                    for ($k = 0; $k < count($candidates[0]['entry']['tokens']); $k++) {
                        $claimed[$si][$i + $k] = true;
                    }
                    $built = $winner !== null ? self::build($text, $winner) : null;
                    if ($built !== null) {
                        $found[] = $built;
                    }
                }
            }
        }
        usort($found, fn (array $a, array $b): int => $a['s'] <=> $b['s']);

        // The growth cap (rule 11). On the free characters it is half as much again, or up to six letters in a short
        // text but never more than the text has itself; vowel marks add nothing to it.
        $size = fn (string $s): int => mb_strlen($countedAsTyped ? (string) preg_replace('/\p{Mn}+/u', '', $s) : $s);
        $length = $size($text);
        $cap = $countedAsTyped ? $length + max(min(6, $length), $length / 2) : max(1.5 * $length, $length + 200);
        $kept = [];
        foreach ($found as $m) {
            $grow = $size($m['replace']) - $size(substr($text, $m['s'], $m['e'] - $m['s']));
            if ($length + $grow > $cap) {
                break;
            }
            $length += $grow;
            $kept[] = $m;
        }

        return $kept;
    }

    /**
     * The tokens of each piece of the text between protected spans (rule 1).
     *
     * @param  list<string>  $labels
     * @return list<list<array<string, mixed>>>|null
     */
    private static function segments(string $text, array $labels): ?array
    {
        $keep = self::TAG;
        $labels = array_values(array_filter(array_map('trim', $labels), fn (string $l): bool => $l !== ''));
        if ($labels !== []) {
            $keep .= '|(?m:^[ \t]*(?:'.implode('|', array_map(fn (string $l): string => preg_quote($l, '/'), $labels)).')[ \t]*:)';
        }
        $parts = preg_split('/('.$keep.')/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_OFFSET_CAPTURE);
        if ($parts === false) {
            return null;
        }
        $segments = [];
        foreach ($parts as $i => [$part, $offset]) {
            if ($i % 2 === 1 || $part === '') {
                continue;
            }
            $segments[] = self::tokens($part, (int) $offset);
        }

        return $segments;
    }

    /**
     * The tokens of a text (rule 2), with byte offsets and their letters.
     *
     * @return list<array{s: int, e: int, units: list<array{b: string, m: list<string>, s: int, e: int}>}>
     */
    private static function tokens(string $text, int $offset = 0): array
    {
        if ($text === '' || ! preg_match_all(self::TOKEN, $text, $found, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $tokens = [];
        foreach ($found[0] as [$raw, $at]) {
            $units = self::units($raw, $offset + (int) $at);
            if ($units !== []) {
                $tokens[] = ['s' => $offset + (int) $at, 'e' => $offset + (int) $at + strlen($raw), 'units' => $units];
            }
        }

        return $tokens;
    }

    /**
     * A token's letters: each base character with the marks after it, composed (NFC),
     * the tatweel and invisible characters left out. A mark before any letter is left out.
     *
     * @return list<array{b: string, m: list<string>, s: int, e: int}>
     */
    private static function units(string $raw, int $offset): array
    {
        preg_match_all('/./su', $raw, $chars, PREG_OFFSET_CAPTURE);
        $units = [];
        foreach ($chars[0] as [$ch, $at]) {
            $at = $offset + (int) $at;
            if (preg_match('/^['.self::INVISIBLE.'\x{0640}]$/u', $ch)) {
                continue;
            }
            if (preg_match('/^\p{M}$/u', $ch)) {
                if ($units !== []) {
                    $units[count($units) - 1]['raw'] .= $ch;
                    $units[count($units) - 1]['e'] = $at + strlen($ch);
                }

                continue;
            }
            $units[] = ['raw' => $ch, 's' => $at, 'e' => $at + strlen($ch)];
        }

        return array_map(function (array $u): array {
            $composed = Normalizer::normalize($u['raw'], Normalizer::FORM_C);
            $chars = mb_str_split(is_string($composed) && $composed !== '' ? $composed : $u['raw']);
            $base = (string) array_shift($chars);

            return ['b' => $base === '’' ? "'" : $base, 'm' => $chars, 's' => $u['s'], 'e' => $u['e']];
        }, $units);
    }

    /** A gap between two tokens, with any run of spaces as one space. */
    private static function gap(string $gap): string
    {
        return (string) preg_replace('/['.self::SPACE.']+/u', ' ', $gap);
    }

    /**
     * The saved word in tokens (rule 3), or null when it is not one.
     *
     * @return array{tokens: list<array<string, mixed>>, gaps: list<string>, dot: bool}|null
     */
    private static function parseWord(string $word): ?array
    {
        $tokens = self::tokens($word);
        if ($tokens === [] || count($tokens) > self::WORD_TOKENS || $tokens[0]['s'] !== 0) {
            return null;
        }
        $rest = substr($word, $tokens[count($tokens) - 1]['e']);
        if ($rest !== '' && $rest !== '.') {
            return null;
        }
        $gaps = [];
        for ($i = 1; $i < count($tokens); $i++) {
            $gaps[] = self::gap(substr($word, $tokens[$i - 1]['e'], $tokens[$i]['s'] - $tokens[$i - 1]['e']));
        }
        foreach ($tokens as $i => $token) {
            $bases = array_column($token['units'], 'b');
            $tokens[$i]['cased'] = preg_match('/\p{Lu}/u', implode('', array_slice($bases, 1))) === 1;
        }

        return ['tokens' => $tokens, 'gaps' => $gaps, 'dot' => $rest === '.'];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function compile(string $word, string $spoken, bool $withPrefixes): ?array
    {
        $word = self::clean($word);
        $spoken = self::clean($spoken);
        $parsed = self::parseWord($word);
        $said = self::tokens($spoken);
        if ($parsed === null || $said === [] || preg_match('/[<>\[\]]/u', $spoken)) {
            return null;
        }
        $tokens = $parsed['tokens'];
        // A marking entry: the same letters, only marks added.
        $marking = count($said) === count($tokens);
        foreach ($tokens as $k => $token) {
            if (! $marking || count($token['units']) !== count($said[$k]['units'])) {
                $marking = false;
                break;
            }
            foreach ($token['units'] as $u => $unit) {
                if (! self::same($said[$k]['units'][$u]['b'], $unit['b'], false)) {
                    $marking = false;
                    break 2;
                }
            }
        }
        $first = $tokens[0]['units'];
        $last = $tokens[count($tokens) - 1]['units'];
        $saidFirst = $said[0]['units'];
        // The article: the saved word and the spelling both start with a plain ا (or ٱ) and ل, and
        // the spelling's alef carries no vowel («العِلْم», «اللّٰه»). «إِلٰه», «أَلْف», «اِلْتِزَام» are
        // words of their own, found with the ordinary joined letters.
        $al = count($first) > 2 && in_array($first[0]['b'], self::BARE_ALEFS, true) && $first[1]['b'] === 'ل'
            && count($saidFirst) > 2 && in_array($saidFirst[0]['b'], self::BARE_ALEFS, true) && $saidFirst[1]['b'] === 'ل'
            && self::harakat($saidFirst[0]['m']) === [];
        foreach ($tokens as $k => $token) {
            // A token with no capital at all (us, it): never an abbreviation written in capitals (US, IT).
            $tokens[$k]['lower'] = preg_match('/\p{Lu}/u', implode('', array_column($token['units'], 'b'))) !== 1;
        }

        return [
            'word' => $word,
            'spoken' => $spoken,
            'tokens' => $tokens,
            'gaps' => $parsed['gaps'],
            'dot' => $parsed['dot'],
            'said' => $said,
            'marking' => $marking,
            'letters' => array_sum(array_map(fn (array $t): int => count($t['units']), $tokens)),
            'prefixes' => $withPrefixes && self::prefixesAllowed($word, $spoken),
            'al' => $al,
            // «الله» → «لله»: the article's alef and lam both go after ل.
            'al3' => $al && count($first) > 3 && $first[2]['b'] === 'ل' && count($saidFirst) > 3 && $saidFirst[2]['b'] === 'ل',
            // The «اً» ending: a word of three letters or more (not «جداً» from «جد») that can take it.
            'tail' => count($last) >= 3 && self::takesAlefEnding(array_column($last, 'b')),
        ];
    }

    /** Two letters are the same letter (rule 4). */
    private static function same(string $text, string $saved, bool $cased): bool
    {
        if ($text === $saved) {
            return true;
        }
        if (self::digit($text) !== null && self::digit($text) === self::digit($saved)) {
            return true;
        }
        if (in_array($text, self::BARE_ALEFS, true) && in_array($saved, self::ALEFS, true)) {
            return true;
        }
        if (in_array($saved, self::BARE_ALEFS, true) && in_array($text, self::ALEFS, true)) {
            return true;
        }

        return ! $cased && mb_strtolower($text) === mb_strtolower($saved);
    }

    /** A digit's value, whether written ٠–٩, ۰–۹ or 0–9; null for anything else. */
    private static function digit(string $char): ?int
    {
        if (preg_match('/^[0-9]$/', $char) === 1) {
            return (int) $char;
        }
        $code = mb_ord($char);
        if ($code >= 0x0660 && $code <= 0x0669) {
            return $code - 0x0660;
        }

        return $code >= 0x06F0 && $code <= 0x06F9 ? $code - 0x06F0 : null;
    }

    /**
     * Whether a word ending in these letters takes the «اً» ending (rule 8): not after ا ة ى or a
     * hamza on an alef, and after ء only when the letter before it does not join forward («جزءاً»).
     *
     * @param  list<string>  $bases
     */
    private static function takesAlefEnding(array $bases): bool
    {
        $n = count($bases);
        if ($n === 0 || in_array($bases[$n - 1], ['ا', 'ة', 'ى', 'أ', 'إ', 'آ'], true)) {
            return false;
        }

        return $bases[$n - 1] !== 'ء' || ($n >= 2 && in_array($bases[$n - 2], self::BEFORE_HAMZA_ENDING, true));
    }

    /**
     * A token's letters as one string, every alef as ا, any case and any digits as one: for
     * comparing a token with the member's other saved words (a wider net than same()).
     *
     * @param  list<array<string, mixed>>  $units
     */
    private static function fold(array $units): string
    {
        $out = '';
        foreach ($units as $unit) {
            $out .= self::letterKey($unit['b']);
        }

        return $out;
    }

    private static function letterKey(string $char): string
    {
        if (in_array($char, self::ALEFS, true)) {
            return 'ا';
        }
        $digit = self::digit($char);

        return $digit !== null ? (string) $digit : mb_strtolower($char);
    }

    private static function isArabicLetter(string $char): bool
    {
        return $char !== 'ـ' && preg_match('/^(?=\p{Arabic})\p{L}$/u', $char) === 1;
    }

    /**
     * The entry at the text's i-th token, or null.
     *
     * @param  list<array<string, mixed>>  $tokens
     * @param  array<int, bool>  $claimed
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>|null
     */
    private static function matchAt(string $text, array $tokens, int $i, array $entry, array $claimed): ?array
    {
        $n = count($entry['tokens']);
        if ($i + $n > count($tokens)) {
            return null;
        }
        for ($k = 0; $k < $n; $k++) {
            if (isset($claimed[$i + $k])) {
                return null;
            }
            if ($k > 0 && self::gap(substr($text, $tokens[$i + $k - 1]['e'], $tokens[$i + $k]['s'] - $tokens[$i + $k - 1]['e'])) !== $entry['gaps'][$k - 1]) {
                return null;
            }
        }
        $end = $tokens[$i + $n - 1]['e'];
        if ($entry['dot']) {
            if (($text[$end] ?? '') !== '.' || preg_match('/\G[\p{L}\p{M}\p{N}]/u', $text, $m, 0, $end + 1) === 1) {
                return null;
            }
            $end++;
        }

        $parts = [];
        $exact = true;
        for ($k = 0; $k < $n; $k++) {
            $part = self::matchToken($tokens[$i + $k]['units'], $entry, $k);
            if ($part === null) {
                return null;
            }
            $exact = $exact && $part['exact'];
            $parts[] = $part;
        }

        return ['entry' => $entry, 'parts' => $parts, 'exact' => $exact, 's' => $tokens[$i]['s'], 'e' => $end];
    }

    /**
     * One token of the text against the entry's k-th token: how many letters are a
     * joined prefix (p), whether the saved word's alef is left out after ل (drop),
     * and whether an ا after tanween fath ends it (t).
     *
     * @param  list<array<string, mixed>>  $units
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>|null
     */
    private static function matchToken(array $units, array $entry, int $k): ?array
    {
        $saved = $entry['tokens'][$k];
        $len = count($saved['units']);
        // How many of the saved word's first letters the text leaves out after its joined letters.
        $kinds = ['none' => 0];
        if ($k === 0 && $entry['prefixes']) {
            $kinds['joined'] = 0;
            if ($entry['al']) {
                $kinds['drop'] = 1;
            }
            if ($entry['al3']) {
                $kinds['drop2'] = 2;
            }
        }
        $tails = $k === count($entry['tokens']) - 1 && $entry['tail'] ? [0, 1] : [0];
        foreach ($kinds as $kind => $shift) {
            foreach ($tails as $t) {
                $avail = count($units) - $t;
                $p = $kind === 'none' ? 0 : $avail - $len + $shift;
                if ($kind !== 'none' && $p < 1) {
                    continue;
                }
                $core = array_slice($units, $p, $avail - $p);
                $want = array_slice($saved['units'], $shift);
                if (count($core) !== count($want) || $core === []) {
                    continue;
                }
                $prefix = implode('', array_column(array_slice($units, 0, $p), 'b'));
                if ($kind !== 'none' && ! self::prefixFits($prefix, $entry['al'], $shift, implode('', array_column($core, 'b')))) {
                    continue;
                }
                // «اً» is an indefinite ending: never after ال or لل.
                if ($t === 1 && (! self::tailFits($units) || $shift > 0 || preg_match('/(?:[اٱ]ل|لل)$/u', $prefix))) {
                    continue;
                }
                $exact = true;
                foreach ($core as $u => $unit) {
                    if (! self::same($unit['b'], $want[$u]['b'], $saved['cased'])) {
                        continue 2;
                    }
                    $exact = $exact && $unit['b'] === $want[$u]['b'];
                }
                // A word saved with no capital is not an abbreviation written in capitals («us» is not «US»).
                if ($saved['lower'] && self::isCapitals($core)) {
                    continue;
                }
                $part = ['units' => $units, 'p' => $p, 'shift' => $shift, 't' => $t, 'core' => $core, 'exact' => $exact, 'prefix' => $prefix, 'blocked' => false];
                // Joined letters never take a form that is another of the member's saved words: «وكريم»
                // with «كريم» saved is not و + ك + «ريم», even while «كريم» has no joined letters.
                if ($p > 0) {
                    $own = self::fold($saved['units']);
                    for ($q = 0; $q < $p && ! $part['blocked']; $q++) {
                        $before = implode('', array_column(array_slice($units, 0, $q), 'b'));
                        if ($q > 0 && preg_match('/^(?:[وف]?[بكل]|[وف]|[وف]?[بك]?[اٱ]ل|[وف]?لل)$/u', $before) !== 1) {
                            continue;
                        }
                        $rest = self::fold(array_slice($units, $q, $avail - $q));
                        $part['blocked'] = $rest !== $own && isset($entry['whole'][$rest]);
                    }
                }

                return $part;
            }
        }

        return null;
    }

    /**
     * Rule 4: two letters or more, all capitals, four at most: an abbreviation («US», «IT»).
     *
     * @param  list<array<string, mixed>>  $units
     */
    private static function isCapitals(array $units): bool
    {
        $n = count($units);
        if ($n < 2 || $n > 4) {
            return false;
        }
        foreach ($units as $unit) {
            if (preg_match('/^\p{Lu}$/u', $unit['b']) !== 1) {
                return false;
            }
        }

        return true;
    }

    /** Rule 9: the joined letters before the word. */
    private static function prefixFits(string $prefix, bool $al, int $shift, string $rest): bool
    {
        if ($shift > 0) {
            return preg_match('/^[وف]?ل$/u', $prefix) === 1;
        }
        if ($al) {
            return preg_match('/^(?:[وف]?[بك]|[وف])$/u', $prefix) === 1;
        }
        if (preg_match('/^(?:[وف]?[بكل]|[وف]|[وف]?[بك]?[اٱ]ل|[وف]?لل)$/u', $prefix) !== 1) {
            return false;
        }
        // «للغة» before a word that starts with ل is almost always «لِلُّغَة» (the article), not ل + «لغة».
        if (preg_match('/^[وف]?لل?$/u', $prefix) === 1 && str_starts_with($rest, 'ل')) {
            return false;
        }

        // «اللهم» is not ال + «لهم».
        return ! (preg_match('/[اٱ]ل$/u', $prefix) && $rest === 'لهم');
    }

    /**
     * Rule 8: the token ends in a bare ا with tanween fath on it or on the letter before.
     *
     * @param  list<array<string, mixed>>  $units
     */
    private static function tailFits(array $units): bool
    {
        $n = count($units);

        return $n >= 2
            && $units[$n - 1]['b'] === 'ا'
            && (in_array(self::FATHATAN, $units[$n - 1]['m'], true) || in_array(self::FATHATAN, $units[$n - 2]['m'], true));
    }

    /**
     * The replacement for a match, or null to read it as written (rules 6–10).
     *
     * @param  array<string, mixed>  $c
     * @return array{s: int, e: int, replace: string, output: string, joined: bool, word: string}|null
     */
    private static function build(string $text, array $c): ?array
    {
        $entry = $c['entry'];
        $said = $entry['said'];
        $spoken = $entry['spoken'];
        // Rule 9: a joined form that is another of the member's words, read as written.
        if ($c['parts'][0]['blocked']) {
            return null;
        }
        // The spelling letter by letter, as written, so marks can be changed on one letter.
        $pieces = [];
        $index = [];
        $at = 0;
        foreach ($said as $k => $token) {
            foreach ($token['units'] as $u => $unit) {
                if ($at < $unit['s']) {
                    $pieces[] = substr($spoken, $at, $unit['s'] - $at);
                }
                $index[$k][$u] = count($pieces);
                $pieces[] = substr($spoken, $unit['s'], $unit['e'] - $unit['s']);
                $at = $unit['e'];
            }
        }
        $pieces[] = substr($spoken, $at);

        $n = count($entry['tokens']);
        foreach ($c['parts'] as $k => $part) {
            $shift = $part['shift'];
            $core = $part['core'];
            $last = count($core) - 1;
            // Rule 4: the writer's hamza stays: an alef with a hamza in the text takes only a spelling
            // with that same alef there («أمام» is not «إِمَام», «أحمد» never loses its hamza).
            foreach ($core as $u => $unit) {
                if (! in_array($unit['b'], self::HAMZA_ALEFS, true)) {
                    continue;
                }
                $theirs = $entry['marking'] ? $said[$k]['units'][$u + $shift]['b'] : $entry['tokens'][$k]['units'][$u + $shift]['b'];
                if ($theirs !== $unit['b']) {
                    return null;
                }
            }
            // Rule 6: the writer's own marks before the last letter.
            for ($u = 0; $u < $last; $u++) {
                $own = self::harakat($core[$u]['m']);
                if ($own === []) {
                    continue;
                }
                if (! $entry['marking'] || array_diff($own, $said[$k]['units'][$u + $shift]['m']) !== []) {
                    return null;
                }
            }
            // The spelling's word for this one: the same word for a marking entry, its last word for the «اً» ending.
            $ks = $k === $n - 1 ? count($said) - 1 : min($k, count($said) - 1);
            $lastSaid = count($said[$ks]['units']) - 1;
            $x = $index[$ks][$lastSaid];
            // The writer's shadda on the last letter («عليٌّ») is kept: doubling is the word's, not the member's.
            $textShadda = in_array(self::SHADDA, $core[$last]['m'], true);
            $addShadda = $textShadda && ! str_contains($pieces[$x], self::SHADDA);
            if ($addShadda && (! $entry['marking'] || ! self::isArabicLetter($said[$ks]['units'][$lastSaid]['b']))) {
                // A respelling has another last letter: whether it doubles is unknown.
                return null;
            }
            if ($k === $n - 1 && $part['t'] === 1) {
                // Rule 8: «محمداً», only where the spelling can take the ending too (not «هُدىاً»).
                if (! self::isArabicLetter($said[$ks]['units'][$lastSaid]['b']) || self::fixedEnd($pieces[$x])
                    || ! self::takesAlefEnding(array_column($said[$ks]['units'], 'b'))) {
                    return null;
                }
                $pieces[$x] = self::withoutVowels($pieces[$x]).($addShadda ? self::SHADDA : '')
                    .(in_array(self::FATHATAN, $core[$last]['m'], true) ? self::FATHATAN : '');
            } elseif ($entry['marking'] && ! self::fixedEnd($pieces[$x])) {
                // Rule 7: the text's own case ending, its shadda, or its sukun («محمدْ»).
                $ending = self::vowel($core[$last]['m']);
                $hasShadda = $addShadda || str_contains($pieces[$x], self::SHADDA);
                if ($ending === null && in_array(self::SUKUN, $core[$last]['m'], true) && ! $hasShadda) {
                    $ending = self::SUKUN;
                }
                if ($ending !== null || $addShadda) {
                    $kept = $ending === null ? self::vowel(mb_str_split($pieces[$x])) : null;
                    $pieces[$x] = self::withoutVowels($pieces[$x]).($addShadda ? self::SHADDA : '').($ending ?? $kept ?? '');
                }
            }
        }

        // Rule 9: joined letters.
        $first = $c['parts'][0];
        $prefix = '';
        if ($first['p'] > 0) {
            $prefix = substr($text, $first['units'][0]['s'], $first['units'][$first['p']]['s'] - $first['units'][0]['s']);
            $x = $index[0][0];
            if ($first['shift'] > 0) {
                // «للعلم», «لله»: the article's alef (and with «الله» its first lam) left out after ل.
                for ($u = 0; $u < $first['shift']; $u++) {
                    $pieces[$index[0][$u]] = '';
                }
            } elseif (in_array($said[0]['units'][0]['b'], self::BARE_ALEFS, true)) {
                $pieces[$x] = (string) preg_replace('/[\x{064B}-\x{0652}]/u', '', $pieces[$x]);
            }
            if ($first['shift'] > 0 || preg_match('/(?:[اٱ]ل|لل)$/u', $first['prefix'])) {
                $y = $index[0][count($said[0]['units']) - 1];
                $pieces[$y] = (string) preg_replace('/[\x{064B}-\x{064D}]/u', '', $pieces[$y]);
            }
        }

        $output = $prefix.implode('', $pieces);
        $lastPart = $c['parts'][$n - 1];
        if ($lastPart['t'] === 1) {
            $tail = $lastPart['units'][count($lastPart['units']) - 1];
            $output .= substr($text, $tail['s'], $tail['e'] - $tail['s']);
        }
        $replace = $output.($entry['dot'] && self::dotStays($text, $c['e']) ? '.' : '');

        return ['s' => $c['s'], 'e' => $c['e'], 'replace' => $replace, 'output' => $output, 'joined' => $first['p'] > 0, 'word' => $entry['word']];
    }

    /**
     * @param  list<string>  $marks
     * @return list<string> the harakat among them
     */
    private static function harakat(array $marks): array
    {
        return array_values(array_filter($marks, fn (string $m): bool => preg_match('/^[\x{064B}-\x{0652}]$/u', $m) === 1));
    }

    /** @param  list<string>  $marks */
    private static function vowel(array $marks): ?string
    {
        foreach ($marks as $m) {
            if (in_array($m, self::VOWELS, true)) {
                return $m;
            }
        }

        return null;
    }

    /** A member's sukun or dagger alef on the last letter is never replaced. */
    private static function fixedEnd(string $raw): bool
    {
        return str_contains($raw, self::SUKUN) || str_contains($raw, self::DAGGER_ALEF);
    }

    private static function withoutVowels(string $raw): string
    {
        return (string) preg_replace('/[\x{064B}-\x{0650}]/u', '', $raw);
    }

    /** Rule 10: whether the saved word's full stop stays, from what follows it in the text. */
    private static function dotStays(string $text, int $after): bool
    {
        if (preg_match('/\G(['.self::LINE_SPACE.']*)(.?)/su', $text, $m, 0, $after) !== 1) {
            return false;
        }
        if ($m[2] === '' || preg_match('/^[\n\r\x{2028}\x{2029}]$/u', $m[2]) === 1) {
            return true;
        }

        return $m[1] !== '' && preg_match('/^[\p{L}\p{N}]$/u', $m[2]) !== 1;
    }

    /** The length of a text in UTF-16 code units, as a browser counts it. */
    private static function utf16(string $text): int
    {
        return intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }
}
