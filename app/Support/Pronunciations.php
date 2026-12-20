<?php

namespace App\Support;

use App\Models\Pronunciation;
use App\Models\SiteSetting;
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
 *    hamza forms never equal each other; a saved token with a capital letter
 *    after its first character (US, iPhone) is matched with its case, any
 *    other token in any case.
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
 *    tanween there (or is added); a member's sukun or dagger alef on that
 *    letter is never replaced, and a shadda is kept.
 * 8. «محمداً» / «محمدًا»: an occurrence that ends in tanween fath + bare ا
 *    (either order) matches a saved word that does not end in ا ة ى ء; the
 *    member's last letter loses its short vowel or tanween, takes the text's
 *    tanween when it was on that letter, and the ا (with its marks) follows as
 *    written. Not when the member's last letter has a sukun or dagger alef or
 *    is not an Arabic letter, and never after ال or لل.
 * 9. Joined letters, only for entries saved with "with_prefixes" (prefixesAllowed):
 *    (و|ف)?(ب|ك|ل)? · (و|ف)?(ب|ك)?ال (with ا or ٱ) · (و|ف)?لل before the
 *    first token; for a saved word that starts with ال only (و|ف)?(ب|ك)? before
 *    it, or (و|ف)?ل before it without its alef («للعلم»). Never «اللهم» from
 *    «لهم». A match without joined letters is tried first. The prefix is kept
 *    as written; the member's spelling loses the marks on a leading plain alef
 *    (or the whole alef after ل), and the tanween of its first word after ال
 *    or لل.
 * 10. The full stop of a saved word is put back after the spelling when it ends
 *    the text or a line, or is followed by spaces and then a character that is
 *    not a letter or digit; otherwise it is dropped ("Dr. Lee" → "Doctor Lee").
 * 11. Growth cap: the member's words never make the text longer than
 *    max(1.5 × its length, its length + 200) characters (code points); from
 *    the first replacement (in text order) that would pass it, the rest are
 *    left as written.
 *
 * Switched on in Admin → TTS Settings ("Members' pronunciations"): off, for test
 * accounts only, or on for everyone. Off: no «النطق» button, no saving, and
 * voices are made from the text as written. Saved words are kept, and work
 * again when it is switched back on.
 */
final class Pronunciations
{
    public const SETTING = 'tts_pronunciations';

    public const MEMBERS_SETTING = 'tts_pronunciations_members';

    public const OFF = '0';

    public const TEST = 'test';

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

    private const SUKUN = "\u{0652}";

    private const DAGGER_ALEF = "\u{0670}";

    /** Short vowels and tanween: a case ending. */
    private const VOWELS = ["\u{064B}", "\u{064C}", "\u{064D}", "\u{064E}", "\u{064F}", "\u{0650}"];

    public static function mode(): string
    {
        $mode = (string) SiteSetting::get(self::SETTING, self::OFF);

        return in_array($mode, [self::TEST, self::ON], true) ? $mode : self::OFF;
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

    /** Whether this member has the panel and their words are used: everyone when on, the listed accounts when testing. */
    public static function allowsMember(?int $userId): bool
    {
        return match (self::mode()) {
            self::ON => true,
            self::TEST => $userId !== null && in_array($userId, self::testMembers(), true),
            default => false,
        };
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
     * @return array{text: string, spoken: list<string>} spoken: what was put in the text, for the voice's direction and the dialect rewrite's lock
     */
    public static function apply(string $text, ?int $userId, array $labels = [], ?callable $keepsDot = null): array
    {
        $entries = self::allowsMember($userId) ? self::forUser($userId) : collect();

        return $entries->isEmpty() ? ['text' => $text, 'spoken' => []] : self::applyEntries($text, $entries, $labels, $keepsDot);
    }

    /**
     * A line for the voice's direction, when the text it reads has any of the member's
     * words: they are written the way they are said, and read evenly like the rest
     * (the same wording as the automatic readings, Tashkeel\WordReadings::direction).
     *
     * @param  list<string>  $spoken
     */
    public static function direction(string $text, array $spoken): string
    {
        $here = array_values(array_unique(array_filter($spoken, fn ($s): bool => is_string($s) && $s !== '' && mb_strpos($text, $s) !== false)));
        if ($here === []) {
            return '';
        }
        $one = count($here) === 1;

        return 'In this text '.($one ? 'the word «' : 'the words «').implode('», «', array_slice($here, 0, 20)).'» '
            .($one ? 'is written the way it is said' : 'are written the way they are said')
            .'. Read the whole text as you would without this note: the same pace, pitch and loudness on every word, '
            .'with no stress, pause or slowing on '.($one ? 'that word' : 'those words').'.';
    }

    /**
     * @param  iterable<Pronunciation|array{word:string, spoken:string, with_prefixes?:bool}>  $entries
     * @param  list<string>  $labels
     * @param  (callable(string, string): bool)|null  $keepsDot  for the voice only (SpeechText::forVoice): given a
     *                                                           replaced word as written and the text after it, whether a full stop right after it stays
     *                                                           (smoothing reads "Dr. Lee" as "Dr Lee": a saved "Dr" must not leave "Doctor. Lee")
     * @return array{text: string, spoken: list<string>}
     */
    public static function applyEntries(string $text, iterable $entries, array $labels = [], ?callable $keepsDot = null): array
    {
        $found = self::run($text, $entries, $labels);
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
    private static function run(string $text, iterable $entries, array $labels): array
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

        // The growth cap (rule 11).
        $length = mb_strlen($text);
        $cap = max(1.5 * $length, $length + 200);
        $kept = [];
        foreach ($found as $m) {
            $grow = mb_strlen($m['replace']) - mb_strlen(substr($text, $m['s'], $m['e'] - $m['s']));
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
            'al' => count($first) > 2 && in_array($first[0]['b'], self::BARE_ALEFS, true) && $first[1]['b'] === 'ل',
            'tail' => ! in_array($last[count($last) - 1]['b'], ['ا', 'ة', 'ى', 'ء'], true),
        ];
    }

    /** Two letters are the same letter (rule 4). */
    private static function same(string $text, string $saved, bool $cased): bool
    {
        if ($text === $saved) {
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
        $kinds = ['none'];
        if ($k === 0 && $entry['prefixes']) {
            $kinds[] = 'joined';
            if ($entry['al']) {
                $kinds[] = 'drop';
            }
        }
        $tails = $k === count($entry['tokens']) - 1 && $entry['tail'] ? [0, 1] : [0];
        foreach ($kinds as $kind) {
            foreach ($tails as $t) {
                $avail = count($units) - $t;
                $drop = $kind === 'drop';
                $p = match ($kind) {
                    'none' => 0,
                    'joined' => $avail - $len,
                    default => $avail - $len + 1,
                };
                if ($kind !== 'none' && $p < 1) {
                    continue;
                }
                $core = array_slice($units, $p, $avail - $p);
                $want = $drop ? array_slice($saved['units'], 1) : $saved['units'];
                if (count($core) !== count($want) || $core === []) {
                    continue;
                }
                $prefix = implode('', array_column(array_slice($units, 0, $p), 'b'));
                if ($kind !== 'none' && ! self::prefixFits($prefix, $entry['al'], $drop, implode('', array_column($core, 'b')))) {
                    continue;
                }
                // «اً» is an indefinite ending: never after ال or لل.
                if ($t === 1 && (! self::tailFits($units) || $drop || preg_match('/(?:[اٱ]ل|لل)$/u', $prefix))) {
                    continue;
                }
                $exact = true;
                foreach ($core as $u => $unit) {
                    if (! self::same($unit['b'], $want[$u]['b'], $saved['cased'])) {
                        continue 2;
                    }
                    $exact = $exact && $unit['b'] === $want[$u]['b'];
                }

                return ['units' => $units, 'p' => $p, 'drop' => $drop, 't' => $t, 'core' => $core, 'exact' => $exact, 'prefix' => $prefix];
            }
        }

        return null;
    }

    /** Rule 9: the joined letters before the word. */
    private static function prefixFits(string $prefix, bool $al, bool $drop, string $rest): bool
    {
        if ($drop) {
            return preg_match('/^[وف]?ل$/u', $prefix) === 1;
        }
        if ($al) {
            return preg_match('/^(?:[وف]?[بك]|[وف])$/u', $prefix) === 1;
        }
        if (preg_match('/^(?:[وف]?[بكل]|[وف]|[وف]?[بك]?[اٱ]ل|[وف]?لل)$/u', $prefix) !== 1) {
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
            $shift = $part['drop'] ? 1 : 0;
            $core = $part['core'];
            $last = count($core) - 1;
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
            if ($k === $n - 1 && $part['t'] === 1) {
                // Rule 8: «محمداً».
                if (! self::isArabicLetter($said[$ks]['units'][$lastSaid]['b']) || self::fixedEnd($pieces[$x])) {
                    return null;
                }
                $pieces[$x] = self::withoutVowels($pieces[$x]).(in_array(self::FATHATAN, $core[$last]['m'], true) ? self::FATHATAN : '');
            } elseif ($entry['marking']) {
                // Rule 7: the text's own case ending.
                $ending = self::vowel($core[$last]['m']);
                if ($ending !== null && ! self::fixedEnd($pieces[$x])) {
                    $pieces[$x] = self::withoutVowels($pieces[$x]).$ending;
                }
            }
        }

        // Rule 9: joined letters.
        $first = $c['parts'][0];
        $prefix = '';
        if ($first['p'] > 0) {
            $prefix = substr($text, $first['units'][0]['s'], $first['units'][$first['p']]['s'] - $first['units'][0]['s']);
            $x = $index[0][0];
            if ($first['drop']) {
                $pieces[$x] = '';
            } elseif (in_array($said[0]['units'][0]['b'], self::BARE_ALEFS, true)) {
                $pieces[$x] = (string) preg_replace('/[\x{064B}-\x{0652}]/u', '', $pieces[$x]);
            }
            if ($first['drop'] || preg_match('/(?:[اٱ]ل|لل)$/u', $first['prefix'])) {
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
