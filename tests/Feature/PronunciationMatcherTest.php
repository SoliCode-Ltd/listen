<?php

namespace Tests\Feature;

use App\Support\Pronunciations;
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
     * The panel's underline runs the same cases in Node. Completed with the panel
     * (public/js/voice-studio.js): until pronMatch is there, this is skipped.
     */
    public function test_the_panel_underline_agrees_with_the_server_in_node(): void
    {
        $this->markTestSkipped('Until the panel\'s pronMatch (public/js/voice-studio.js) is built: run every case of '.self::CASES.' through it in Node and compare expect_spans and expect_joined.');
    }
}
