<?php

namespace Tests\Feature;

use App\Support\Pronunciations;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The server (App\Support\Pronunciations) and the panel's underline
 * (public/js/voice-studio.js, pronMatch) must find the member's words in exactly
 * the same places, or the panel would promise one thing and the voice say
 * another. Both run every case of tests/Fixtures/pronunciations/cases.json:
 * - text: the text the voice reads (PHP only: the panel never changes the text);
 * - expect_spans: [start, end) of each word changed, in UTF-16 code units of the
 *   text as written (what the browser counts), in text order;
 * - expect_joined: the spans found with joined letters (و ف ب ل ك ال), drawn in
 *   their own subtle style; none when missing.
 * "marked" shows the same spans inline for people: ⟦…⟧, and ⟪…⟫ when joined.
 */
class PronunciationMatcherTest extends TestCase
{
    public const CASES = 'tests/Fixtures/pronunciations/cases.json';

    /** @return list<array<string, mixed>> */
    public static function cases(): array
    {
        $cases = json_decode((string) file_get_contents(base_path(self::CASES)), true, 512, JSON_THROW_ON_ERROR);

        return is_array($cases) ? $cases : [];
    }

    public function test_the_fixture_covers_every_rule_with_enough_cases(): void
    {
        $cases = self::cases();
        $this->assertGreaterThanOrEqual(80, count($cases));
        $names = array_column($cases, 'name');
        $this->assertSame(count($names), count(array_unique($names)), 'each case has its own name');
        foreach (['A2', 'B1', 'B2', 'B3', 'B4', 'B5', 'B6', 'B7', 'B8', 'B9'] as $rule) {
            $this->assertContains($rule, array_column($cases, 'rule'), "no case for {$rule}");
        }
        foreach ($cases as $case) {
            // The inline marks say the same as the spans.
            $marked = str_replace(['⟦', '⟧', '⟪', '⟫'], '', (string) $case['marked']);
            $this->assertSame($case['text'], $marked, $case['name']);
        }
    }

    public function test_the_server_changes_the_text_as_every_case_expects(): void
    {
        foreach (self::cases() as $case) {
            $said = Pronunciations::applyEntries((string) $case['text'], $case['entries'], $case['labels'] ?? []);
            $this->assertSame($case['expect_text'], $said['text'], "{$case['name']} ({$case['rule']}): {$case['marked']}");
        }
    }

    public function test_the_server_finds_the_spans_the_panel_underlines(): void
    {
        foreach (self::cases() as $case) {
            $found = Pronunciations::matches((string) $case['text'], $case['entries'], $case['labels'] ?? []);
            $this->assertSame(
                $case['expect_spans'],
                array_map(fn (array $m): array => [$m['start'], $m['end']], $found),
                "{$case['name']} ({$case['rule']}): {$case['marked']}",
            );
            $this->assertSame(
                $case['expect_joined'] ?? [],
                array_values(array_map(fn (array $m): array => [$m['start'], $m['end']], array_filter($found, fn (array $m): bool => $m['joined']))),
                "{$case['name']} joined: {$case['marked']}",
            );
        }
    }

    public function test_the_spoken_list_holds_what_was_put_in_the_text(): void
    {
        // The dialect rewrite locks these strings and the direction names them: they must be in the text as they are.
        foreach (self::cases() as $case) {
            $said = Pronunciations::applyEntries((string) $case['text'], $case['entries'], $case['labels'] ?? []);
            foreach ($said['spoken'] as $spoken) {
                $this->assertStringContainsString($spoken, $said['text'], $case['name']);
            }
            $this->assertSame($said['spoken'] === [], $case['expect_spans'] === [], $case['name']);
        }
    }

    /**
     * The panel's own matcher (window.ListenPron at the top of public/js/voice-studio.js,
     * free of the page) runs every case in Node: the same text, the same spans, the same
     * joined spans and the same spoken list as the server. Its word helpers (the key that
     * finds a saved word from a selection, clean, the word checks and whether joined letters
     * are offered) give what the server gives too.
     */
    /**
     * Older iPhone web views cannot read a lookbehind; one anywhere in the studio's script would
     * stop all of it (Node reads them, so the test below would not notice).
     */
    public function test_the_studio_script_has_no_lookbehind(): void
    {
        $this->assertDoesNotMatchRegularExpression('/\(\?<[=!]/', (string) file_get_contents(public_path('js/voice-studio.js')));
    }

    public function test_the_panel_matcher_agrees_with_the_server_in_node(): void
    {
        $node = (new ExecutableFinder)->find('node');
        if ($node === null) {
            $this->markTestSkipped('Node is not installed.');
        }

        $cases = [];
        foreach (self::cases() as $case) {
            $said = Pronunciations::applyEntries((string) $case['text'], $case['entries'], $case['labels'] ?? []);
            $cases[] = $case + ['expect_spoken' => $said['spoken']];
        }
        $words = [];
        foreach ($this->words() as [$word, $spoken]) {
            $words[] = [
                'word' => $word,
                'spoken' => $spoken,
                'key' => Pronunciations::key($word),
                'clean' => Pronunciations::clean($word),
                'is_word' => Pronunciations::isWord($word),
                'tokens' => Pronunciations::tokenCount($word),
                'prefixes' => Pronunciations::prefixesAllowed($word, $spoken),
            ];
        }

        $input = tempnam(sys_get_temp_dir(), 'pron');
        file_put_contents($input, json_encode([
            'script' => public_path('js/voice-studio.js'),
            'cases' => $cases,
            'words' => $words,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $harness = <<<'JS'
            const fs = require('fs');
            const vm = require('vm');
            const input = JSON.parse(fs.readFileSync(process.argv[1], 'utf8'));
            vm.runInThisContext(fs.readFileSync(input.script, 'utf8'));
            const pron = globalThis.ListenPron;
            const span = (m) => [m.start, m.end];
            const cases = input.cases.map((c) => {
              const found = pron.matches(c.text, c.entries, c.labels || []);
              const said = pron.apply(c.text, c.entries, c.labels || []);
              return { name: c.name, text: said.text, spoken: said.spoken, spans: found.map(span), joined: found.filter((m) => m.joined).map(span) };
            });
            const words = input.words.map((w) => ({
              word: w.word, key: pron.key(w.word), clean: pron.clean(w.word), is_word: pron.isWord(w.word),
              tokens: pron.tokenCount(w.word), prefixes: pron.prefixesAllowed(w.word, w.spoken),
            }));
            process.stdout.write(JSON.stringify({ cases, words }));
            JS;
        $process = new Process([$node, '-e', $harness, $input]);
        $process->setTimeout(60);
        $process->run();
        @unlink($input);
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $out = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertCount(count($cases), $out['cases']);
        foreach ($cases as $i => $case) {
            $got = $out['cases'][$i];
            $label = "{$case['name']} ({$case['rule']}): {$case['marked']}";
            $this->assertSame($case['expect_text'], $got['text'], $label);
            $this->assertSame($case['expect_spans'], $got['spans'], $label);
            $this->assertSame($case['expect_joined'] ?? [], $got['joined'], "{$label} joined");
            $this->assertSame($case['expect_spoken'], $got['spoken'], "{$label} spoken");
        }
        foreach ($words as $i => $word) {
            $got = $out['words'][$i];
            foreach (['key', 'clean', 'is_word', 'tokens', 'prefixes'] as $field) {
                $this->assertSame($word[$field], $got[$field], "{$field} of «{$word['word']}»");
            }
        }
    }

    /**
     * The panel's list shows «في نصّك أيضاً» for the joined forms each word would take once its
     * joined letters are ticked. It works them out in one pass (ListenPron.scan, with each word's
     * twin), which must give what one run per word with only that word ticked gives: on every
     * fixture case, with each case's words switched off in turn.
     */
    public function test_the_panels_one_pass_list_agrees_with_one_run_per_word(): void
    {
        $node = (new ExecutableFinder)->find('node');
        if ($node === null) {
            $this->markTestSkipped('Node is not installed.');
        }
        $input = tempnam(sys_get_temp_dir(), 'pron');
        file_put_contents($input, json_encode(['script' => public_path('js/voice-studio.js'), 'cases' => self::cases()], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $harness = <<<'JS'
            const fs = require('fs');
            const vm = require('vm');
            const input = JSON.parse(fs.readFileSync(process.argv[1], 'utf8'));
            vm.runInThisContext(fs.readFileSync(input.script, 'utf8'));
            const P = globalThis.ListenPron;
            const out = { checked: 0, forms: 0, differ: [] };
            for (const c of input.cases) {
              // As saved, and with every word's joined letters off.
              for (const off of [false, true]) {
                const items = c.entries.map((e, i) => ({ ...e, with_prefixes: off ? false : e.with_prefixes, id: i + 1 }));
                const one = {};
                items.forEach((e, i) => {
                  if (e.with_prefixes || !P.prefixesAllowed(e.word, e.spoken)) return;
                  const trial = items.map((x, j) => (j === i ? { ...x, with_prefixes: true } : x));
                  const forms = [];
                  P.matches(c.text, trial, c.labels || []).forEach((m) => {
                    const form = c.text.slice(m.start, m.end);
                    if (m.joined && m.word === P.clean(e.word) && !forms.includes(form)) forms.push(form);
                  });
                  if (forms.length) one[e.id] = forms;
                });
                const scan = P.scan(c.text, P.prepare(items, true), c.labels || []);
                out.checked++;
                out.forms += Object.keys(one).length;
                if (JSON.stringify(one) !== JSON.stringify(scan.also)
                  || JSON.stringify(scan.matches) !== JSON.stringify(P.matches(c.text, items, c.labels || []))) {
                  out.differ.push(c.name + (off ? ' (all off)' : ''));
                }
              }
            }
            process.stdout.write(JSON.stringify(out));
            JS;
        $process = new Process([$node, '-e', $harness, $input]);
        $process->setTimeout(60);
        $process->run();
        @unlink($input);
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $out = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame([], $out['differ']);
        $this->assertGreaterThan(20, $out['forms'], 'enough cases offer joined forms to prove it');
    }

    /**
     * Words for the helpers: every saved word of the fixture, and the forms a selection or a
     * paste brings (marks, invisible characters, case, alef forms, a full stop, symbols).
     *
     * @return list<array{0: string, 1: string}>
     */
    private function words(): array
    {
        $words = [];
        foreach (self::cases() as $case) {
            foreach ($case['entries'] as $entry) {
                $words[] = [(string) $entry['word'], (string) $entry['spoken']];
            }
        }
        foreach ([
            ['عِلْم', 'عِلْم'], ['ٱلعلم', 'العِلْم'], ['أحمد', 'أَحْمَد'], ['احمد', 'أحمد'], ['على', 'عَلَى'], ['علي', 'عَلِي'],
            ["مح\u{200C}مد", 'مُحَمَّد'], ['محـــمد', 'مُحَمَّد'], ["  Listen\u{00A0}\u{00A0}AI ", 'Lissen AI'], ['iPhone', 'آيفون'],
            ['US', 'يو إس'], ['us', 'أس'], ['O’Brien', "O'Brien"], ['Dr.', 'Doctor'], ['C++', 'C plus plus'], ['Wi-Fi', 'واي فاي'],
            ['هذه جملة طويلة جداً', 'x'], ['ري', 'رِي'], ['AI', 'إيه آي'], ['٢٠٢٤م', 'ألفين وأربعة وعشرين ميلادي'], ['', ''],
            ['<علم>', 'عِلْم'], ['GIF', 'jif'], ['İstanbul', 'Istanbul'], ['ﻻ', 'لا'], ["\u{FEFF}عمر", 'عُمَر'],
        ] as $pair) {
            $words[] = $pair;
        }

        return $words;
    }

    /**
     * Step 1 of the panel shows the member's text with every word a button. Those words are the
     * matcher's own (ListenPron.words): never a tag or a speaker's label, and every span the
     * matcher changes begins at one of them, so a word that can be tapped is a word the voice reads.
     */
    public function test_the_panels_word_buttons_are_the_matchers_own_words(): void
    {
        $node = (new ExecutableFinder)->find('node');
        if ($node === null) {
            $this->markTestSkipped('Node is not installed.');
        }

        $input = tempnam(sys_get_temp_dir(), 'pron');
        file_put_contents($input, json_encode([
            'script' => public_path('js/voice-studio.js'),
            'cases' => self::cases(),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $harness = <<<'JS'
            const fs = require('fs');
            const vm = require('vm');
            const input = JSON.parse(fs.readFileSync(process.argv[1], 'utf8'));
            vm.runInThisContext(fs.readFileSync(input.script, 'utf8'));
            const P = globalThis.ListenPron;
            const cut = (text, labels) => P.words(text, labels).map((w) => text.slice(w.start, w.end));
            const out = {
              // A sound, a delivery tag and a speaker's label are never words to pick.
              tags: cut('Sara: مرحبا [calm] يا <laugh> محمد.\nAli : it\'s fine', ['Sara', 'Ali']),
              plain: cut('Sara: مرحبا', []),
              empty: cut('', []),
              outside: [],
              checked: 0,
            };
            // Every span the matcher changes begins at one of these words and ends inside or at one.
            for (const c of input.cases) {
              const words = P.words(c.text, c.labels || []);
              for (const m of P.matches(c.text, c.entries, c.labels || [])) {
                out.checked++;
                if (!words.some((w) => w.start === m.start) || !words.some((w) => w.start < m.end && w.end >= m.end - 1)) out.outside.push(c.name);
              }
            }
            process.stdout.write(JSON.stringify(out));
            JS;
        $process = new Process([$node, '-e', $harness, $input]);
        $process->setTimeout(60);
        $process->run();
        @unlink($input);
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $out = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(['مرحبا', 'يا', 'محمد', "it's", 'fine'], $out['tags']);
        $this->assertSame(['Sara', 'مرحبا'], $out['plain']);
        $this->assertSame([], $out['empty']);
        $this->assertSame([], $out['outside']);
        $this->assertGreaterThan(100, $out['checked']);
    }
}
