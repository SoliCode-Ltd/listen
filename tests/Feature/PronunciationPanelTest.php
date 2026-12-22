<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\Pronunciation;
use App\Models\SiteSetting;
use App\Models\User;
use App\Support\Pronunciations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Tests\TestCase;

/**
 * The «النطق» panel as the studio and the demo hand it to the browser
 * (components/voice-studio/panel.blade.php, public/js/voice-studio.js: buildPron):
 * two steps (which word, how it is said) and the member's words in a second tab.
 * The panel is drawn by the script, so these tests hold what the server gives it
 * and what the script must keep: the three ways in only while the panel is on,
 * every label in both languages and none left over, the examples to listen to,
 * and the note that a saved word is said that way in every new voice.
 */
class PronunciationPanelTest extends TestCase
{
    use RefreshDatabase;

    private const PAGES = ['dashboard', 'demo.page'];

    protected function setUp(): void
    {
        parent::setUp();
        Plan::factory()->free()->create(['slug' => 'free']);
        // Off until switched on in the admin.
        SiteSetting::set(Pronunciations::SETTING, Pronunciations::ON);
    }

    /** @return array<string, mixed> the studio's data on the page, as the script reads it */
    private function meta(string $html): array
    {
        $this->assertSame(1, preg_match('/<script type="application\/json" data-vs-meta>(.*?)<\/script>/s', $html, $m));

        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }

    private static function script(): string
    {
        $script = (string) file_get_contents(public_path('js/voice-studio.js'));
        $from = strpos($script, "// ---------- How words are said: the member's own pronunciations ----------");
        $to = strpos($script, 'function lockToolbar(');

        return substr($script, (int) $from, (int) $to - (int) $from);
    }

    // ──────────────────────────────────────────────────────────────────
    //  Three ways in, and none while the panel is off
    // ──────────────────────────────────────────────────────────────────

    public function test_the_line_under_a_finished_voice_is_on_the_page_only_while_the_panel_is_on(): void
    {
        $this->actingAs(User::factory()->create());

        foreach (['en', 'ar'] as $language) {
            app()->setLocale($language);
            foreach (self::PAGES as $page) {
                $html = $this->getLocalizedRoute($page)->assertOk()->getContent();
                // Hidden as the page draws it: the studio's script shows it once the panel is ready.
                $this->assertStringContainsString(
                    '<button type="button" class="vs-pron-fix" data-vs-pron-fix hidden>'.e(__('ui.dashboard.pron.fix')).'</button>',
                    $html,
                    "{$page} ({$language})",
                );
                $this->assertSame(1, substr_count($html, 'data-vs-pron-fix'), "{$page} ({$language})");
                $this->assertIsArray($this->meta($html)['pron']);
            }
        }
        $this->assertSame('A word said wrong?', __('ui.dashboard.pron.fix', [], 'en'));
        $this->assertSame('كلمة لم تُنطق صح؟', __('ui.dashboard.pron.fix', [], 'ar'));
    }

    public function test_switched_off_the_pages_carry_no_way_into_the_panel(): void
    {
        $member = User::factory()->create();
        Pronunciation::query()->create(['user_id' => $member->id, 'word' => 'Nguyen', 'word_key' => 'nguyen', 'spoken' => 'Win']);
        $this->actingAs($member);

        // Off for everyone, and on live's own setting: admin accounts only, so every ordinary member.
        foreach ([Pronunciations::OFF, Pronunciations::ADMINS] as $mode) {
            SiteSetting::set(Pronunciations::SETTING, $mode);
            foreach (['en', 'ar'] as $language) {
                app()->setLocale($language);
                foreach (self::PAGES as $page) {
                    $html = $this->getLocalizedRoute($page)->assertOk()->getContent();
                    $label = "{$page} ({$language}, {$mode})";
                    $this->assertStringContainsString('"pron":null', $html, $label);
                    $this->assertNull($this->meta($html)['pron'], $label);
                    $this->assertStringNotContainsString('data-vs-pron-fix', $html, $label);
                    $this->assertStringNotContainsString('vs-pron-fix', $html, $label);
                    $this->assertStringNotContainsString(__('ui.dashboard.pron.fix'), $html, $label);
                    $this->assertStringNotContainsString('"spoken":"Win"', $html, $label);
                }
            }
        }
    }

    public function test_the_script_does_nothing_about_pronunciations_without_the_servers_words(): void
    {
        $script = self::script();

        // The first thing the panel's code does: no words from the server, no button, no dialog,
        // no button on a selected word and no line under a voice. Everything it adds comes after.
        $this->assertSame(1, preg_match('/function buildPron\(form, meta, toolbar, textarea\) \{\s+var cfg = meta\.pron;.{0,200}?if \(!cfg \|\| !editor \|\| !textarea \|\| !P\) return null;/s', $script));
        $guard = strpos($script, 'if (!cfg || !editor || !textarea || !P) return null;');
        foreach (['document.createElement(', 'appendChild(', 'insertBefore(', 'addEventListener(', "querySelectorAll('[data-vs-pron-fix]')", '.hidden = false', 'innerHTML'] as $changesThePage) {
            $first = strpos($script, $changesThePage);
            $this->assertNotFalse($first, $changesThePage);
            $this->assertGreaterThan($guard, $first, $changesThePage);
        }
        // Nothing about the panel outside that function, but the matcher (which touches no page) and the call itself.
        $whole = (string) file_get_contents(public_path('js/voice-studio.js'));
        $outside = str_replace($script, '', $whole);
        $this->assertStringNotContainsString('vs-pron', $outside);
        $this->assertStringNotContainsString('data-vs-pron-fix', $outside);
        $this->assertStringContainsString('var pron = buildPron(form, meta, toolbar, textarea);', $outside);
        $this->assertStringContainsString('backdrop.innerHTML = (pron ? pron.paint(text, tagHtml) : tagHtml(text))', $outside);
    }

    public function test_the_script_keeps_the_three_ways_in(): void
    {
        $script = self::script();

        // The toolbar's button, with one label whatever is selected.
        $this->assertStringContainsString("escAttr(tr('button'))", $script);
        $this->assertStringNotContainsString('button_word', $script);
        // On the word: a selection, or the cursor resting in a saved word; typing hides it.
        $this->assertStringContainsString("label: known ? 'chip_edit' : 'chip_set'", $script);
        $this->assertStringContainsString("textarea.addEventListener('input', typed);", $script);
        // A phone's own Copy and Paste bar sits above the word.
        $this->assertStringContainsString('var below = coarse();', $script);
        // Under a finished voice: shown by the script, and it opens on step 1.
        $this->assertStringContainsString("line.addEventListener('click', function () { open(null, line); });", $script);
    }

    // ──────────────────────────────────────────────────────────────────
    //  Words
    // ──────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $labels
     * @return list<string>
     */
    private static function keys(array $labels, string $prefix = ''): array
    {
        $keys = [];
        foreach ($labels as $key => $value) {
            $keys = array_merge($keys, is_array($value) ? self::keys($value, $prefix.$key.'.') : [$prefix.$key]);
        }

        return $keys;
    }

    public function test_arabic_and_english_have_the_same_labels_and_none_is_empty(): void
    {
        $ar = (require lang_path('ar/ui.php'))['dashboard']['pron'];
        $en = (require lang_path('en/ui.php'))['dashboard']['pron'];

        $this->assertSame(self::keys($en), self::keys($ar));
        foreach (['ar' => $ar, 'en' => $en] as $language => $labels) {
            array_walk_recursive($labels, function ($value, $key) use ($language): void {
                $this->assertIsString($value, "{$language}: {$key}");
                $this->assertNotSame('', trim($value), "{$language}: {$key}");
            });
        }
        // The same placeholders on both sides (:word, :spoken, :forms, :count, :letter, :dialect).
        foreach (self::keys($en) as $key) {
            preg_match_all('/:[a-z]+/', (string) data_get($en, $key), $inEnglish);
            preg_match_all('/:[a-z]+/', (string) data_get($ar, $key), $inArabic);
            sort($inEnglish[0]);
            sort($inArabic[0]);
            $this->assertSame($inEnglish[0], $inArabic[0], $key);
        }
    }

    public function test_every_label_is_used_and_every_label_the_script_asks_for_exists(): void
    {
        $labels = (require lang_path('en/ui.php'))['dashboard']['pron'];
        $script = self::script();
        $server = file_get_contents(app_path('Http/Controllers/PronunciationController.php'))
            .file_get_contents(app_path('Support/PronunciationList.php'))
            .file_get_contents(app_path('Support/Agents/HouseGuide.php'))
            .file_get_contents(resource_path('views/components/voice-studio/panel.blade.php'))
            .file_get_contents(resource_path('views/dashboard.blade.php'))
            .file_get_contents(resource_path('views/demo.blade.php'));

        foreach (array_keys($labels) as $key) {
            $used = str_contains($script, "'{$key}'")
                || str_contains($server, "pron.{$key}")
                // Built from a part: 'mark_' + its name, 'spoken_placeholder_' + the voice's language.
                || (str_starts_with($key, 'mark_') && str_contains($script, "'".substr($key, 5)."'") && str_contains($script, "tr('mark_' + m[1])"))
                || (str_starts_with($key, 'spoken_placeholder_') && str_contains($script, "tr('spoken_placeholder_' + voiceLang())"));
            $this->assertTrue($used, "dashboard.pron.{$key} is no longer used: remove it from both languages");
        }

        preg_match_all("/\\b(?:tr|wordsHtml|wordsHtmlText|formsHtml)\\('([a-z_]+)'/", $script, $asked);
        preg_match_all("/'(error_[a-z_]+|chip_[a-z]+|by_[a-z]+|other_[a-z]+|last_only[a-z_]*)'/", $script, $named);
        foreach (array_unique(array_merge($asked[1], $named[1])) as $key) {
            if (str_ends_with($key, '_')) {
                continue;
            }
            $this->assertArrayHasKey($key, $labels, "the panel asks for dashboard.pron.{$key}");
        }
        $this->assertGreaterThan(40, count(array_unique($asked[1])));
    }

    public function test_the_member_is_told_a_saved_word_is_said_that_way_in_every_new_voice(): void
    {
        // One line right above «احفظ», read at the moment of saving.
        $this->assertSame('Saved to your words and said this way in every new voice.', __('ui.dashboard.pron.save_note', [], 'en'));
        $this->assertSame('تُحفظ في كلماتك وتُقال هكذا في كل صوت جديد.', __('ui.dashboard.pron.save_note', [], 'ar'));
        // The fuller note: where it applies, that it is free, and that voices already made stay.
        $en = __('ui.dashboard.pron.foot', [], 'en');
        $ar = __('ui.dashboard.pron.foot', [], 'ar');
        foreach (['every new voice', 'the studio', 'the browser extension', 'the developer API', 'free', 'already made'] as $part) {
            $this->assertStringContainsString($part, $en);
        }
        foreach (['كل صوت جديد', 'الاستوديو', 'إضافة المتصفح', 'واجهة المطورين', 'مجاني', 'أصواتك السابقة'] as $part) {
            $this->assertStringContainsString($part, $ar);
        }

        // Both reach the page in its language, on the studio and the demo.
        $this->actingAs(User::factory()->create());
        foreach (['en', 'ar'] as $language) {
            app()->setLocale($language);
            foreach (self::PAGES as $page) {
                $i18n = $this->meta($this->getLocalizedRoute($page)->assertOk()->getContent())['pron']['i18n'];
                $this->assertSame(__('ui.dashboard.pron.save_note', [], $language), $i18n['save_note'], "{$page} ({$language})");
                $this->assertSame(__('ui.dashboard.pron.foot', [], $language), $i18n['foot'], "{$page} ({$language})");
            }
        }

        // Where the script puts them: the short line in the footer of step 2, always there (so
        // nothing moves the save button), the fuller one behind «؟» and at the foot of «كلماتي».
        $script = self::script();
        $this->assertStringContainsString("'<footer class=\"vs-pron-foot\" hidden><p class=\"vs-pron-save-note\" id=\"vsPronSaveNote\">' + escAttr(tr('save_note')) + '</p>'", $script);
        $this->assertStringContainsString("'<p class=\"vs-pron-help-foot\">' + escAttr(tr('foot')) + '</p>", $script);
        $this->assertStringContainsString("'<p class=\"vs-pron-list-foot\">' + escAttr(tr('foot')) + '</p>'", $script);
        // Said once: under the list only while the card behind «؟» is not open above it.
        $this->assertStringContainsString('.vs-pron-help:not(.is-folded) ~ .vs-pron-view .vs-pron-list-foot { display: none; }', (string) file_get_contents(public_path('css/voice-studio.css')));
        // After saving the member lands on «كلماتي» with the new row marked: the row is the confirmation.
        $this->assertStringContainsString('toList(saved ? saved.id : null);', $script);
    }

    public function test_the_agents_guide_describes_the_panel_with_its_own_labels(): void
    {
        $guide = (string) file_get_contents(app_path('Support/Agents/HouseGuide.php'));
        preg_match_all('/\[\[ui\.dashboard\.pron\.([a-z_]+)\]\]/', $guide, $found);

        $this->assertNotEmpty($found[1]);
        foreach (array_unique($found[1]) as $key) {
            foreach (['en', 'ar'] as $language) {
                $this->assertNotSame("ui.dashboard.pron.{$key}", __("ui.dashboard.pron.{$key}", [], $language), "{$key} ({$language})");
            }
        }
    }

    // ──────────────────────────────────────────────────────────────────
    //  The examples to listen to, in Arabic and in English
    // ──────────────────────────────────────────────────────────────────

    public function test_the_examples_for_an_arabic_and_an_english_voice_come_with_their_recordings(): void
    {
        $this->actingAs(User::factory()->create());

        foreach (['en', 'ar'] as $language) {
            app()->setLocale($language);
            foreach (self::PAGES as $page) {
                $examples = $this->meta($this->getLocalizedRoute($page)->assertOk()->getContent())['pron']['examples'];
                $label = "{$page} ({$language})";

                // By the voice's language, in either language of the page.
                $this->assertSame(['عِلْم', 'عَلَم', 'عَلِمَ'], array_column($examples['ar']['items'], 'spoken'), $label);
                $this->assertSame(['reed', 'red'], array_column($examples['en']['items'], 'spoken'), $label);
                foreach (['ar', 'en'] as $voice) {
                    // One short line.
                    $this->assertSame(__("ui.dashboard.pron.example_{$voice}_text", [], $language), $examples[$voice]['text'], $label);
                    $this->assertLessThanOrEqual(60, mb_strlen($examples[$voice]['text']), $label);
                    $this->assertSame(['text', 'items'], array_keys($examples[$voice]), $label);
                    foreach ($examples[$voice]['items'] as $item) {
                        $this->assertNotSame('', trim((string) $item['gloss']), $label);
                        // A recording made once and kept with the site: playing it makes no voice.
                        $path = (string) parse_url((string) $item['audio'], PHP_URL_PATH);
                        $this->assertMatchesRegularExpression('#^/audio/pronunciation/(ar|en)-[a-z]+\.mp3$#', $path, $label);
                        $this->assertFileExists(public_path(ltrim($path, '/')), $label);
                        $this->assertGreaterThan(1000, filesize(public_path(ltrim($path, '/'))), $label);
                    }
                }
            }
        }

        // The script plays those files and nothing else, behind «؟» and open on a first visit.
        $script = self::script();
        $this->assertStringContainsString('exAudio.src = it.audio;', $script);
        $this->assertStringContainsString("var EX_KEY = 'listen:pron-example';", $script);
        $this->assertStringContainsString("helpOpen = !(choice === 'closed' || (choice !== 'open' && items.length > 0));", $script);
        // Step 2 keeps the example behind «؟» without remembering it as closed.
        $this->assertStringContainsString("if (changed) foldHelp(!helpOpen || next === 'word');", $script);
        $this->assertStringNotContainsString('fetch(', str_replace('panelFetch(', '', $script));
    }

    public function test_where_the_text_box_is_kept_out_of_visit_recordings_so_is_the_panel(): void
    {
        // The demo's text box is masked in visit recordings; the panel shows that same text.
        $this->assertStringContainsString('<textarea id="text" name="text" data-clarity-mask="True"', (string) file_get_contents(resource_path('views/demo.blade.php')));
        $this->assertStringContainsString(
            "if (textarea.hasAttribute('data-clarity-mask')) modal.setAttribute('data-clarity-mask', textarea.getAttribute('data-clarity-mask'));",
            self::script(),
        );
    }

    // ──────────────────────────────────────────────────────────────────
    //  What the script must never do
    // ──────────────────────────────────────────────────────────────────

    public function test_a_tap_on_a_letter_or_a_mark_rebuilds_nothing(): void
    {
        $script = self::script();
        $this->assertSame(1, preg_match('/function setMark\(mark, b\) \{(.*?)\n    \}\n/s', $script, $setMark));
        $this->assertSame(1, preg_match('/function selectLetter\(i, focus\) \{(.*?)\n    \}\n/s', $script, $selectLetter));

        // Only that letter, the marks row and the large word: never the tiles, the step or the panel.
        foreach ([$setMark[1], $selectLetter[1]] as $body) {
            foreach (['innerHTML', 'buildLetters', 'drawWord', 'drawMode', 'show(', 'classList.add'] as $rebuilds) {
                $this->assertStringNotContainsString($rebuilds, $body);
            }
        }
        $this->assertStringContainsString('drawLetter(cur.at);', $setMark[1]);
        $this->assertStringContainsString('drawMarks();', $setMark[1]);
        $this->assertStringContainsString('drawSaid();', $setMark[1]);

        // And nothing a mark can show or hide is animated: the stylesheet's animations are the
        // sheet's own (in once, out once), a step's crossfade, a new row and the button on a word.
        $css = (string) file_get_contents(public_path('css/voice-studio.css'));
        $panel = substr($css, (int) strpos($css, '/* ---------- «النطق»'), (int) strpos($css, "/*\n * The library's tabs") - (int) strpos($css, '/* ---------- «النطق»'));
        preg_match_all('/([^{}]+)\{[^{}]*\banimation:\s*(?!none)[^;]+;[^{}]*\}/', $panel, $animated);
        $selectors = implode(' ', $animated[1]);
        foreach (['.vs-pron-mark', '.vs-pron-letter', '.vs-pron-to', '.vs-pron-lastnote', '.vs-pron-field-error', '.vs-pron-foot', '.vs-pron-save'] as $never) {
            $this->assertStringNotContainsString($never, $selectors);
        }
        // Reduced motion switches all of it off.
        $this->assertSame(1, preg_match('/@media \(prefers-reduced-motion: reduce\) \{\s*\.vs-pron \.vs-modal-dialog, \.vs-pron \.vs-modal-backdrop, \.vs-pron-view\.is-swap, \.vs-pron-row\.is-new, \.vs-pron-chip\.is-in,\s*\.vs-pron\.is-closing \.vs-modal-dialog, \.vs-pron\.is-closing \.vs-modal-backdrop \{ animation: none; \}/', $panel));
    }

    public function test_a_letters_marks_stay_inside_its_tile_and_the_mark_buttons(): void
    {
        $script = self::script();
        $body = function (string $function) use ($script): string {
            $this->assertSame(1, preg_match('/function '.$function.'\([^)]*\) \{(.*?)\n    \}\n/s', $script, $found), $function);

            return $found[1];
        };

        // Madda, the dagger alef and the two hamzas are alternatives: a new one takes the other's
        // place, so no letter is left carrying a stack that is not Arabic.
        $this->assertStringContainsString("without(function (m) { return pronKind(m) === 'other'; });", $body('setMark'));

        // Whatever draws a letter, the marks row or the large word also fits it to its box.
        foreach (['drawLetter' => 'fitTile(b);', 'drawMarks' => 'fitMarkGlyphs();', 'drawSaid' => 'fitSaid();', 'fitLetters' => 'fitGlyphs();'] as $function => $fits) {
            $this->assertStringContainsString($fits, $body($function), $function);
        }

        // A fit moves nothing around it: the tile keeps its size, the marks and the word are drawn
        // with a transform.
        foreach (['fitMarkGlyphs', 'fitSaid'] as $function) {
            foreach (['fontSize', 'padding', 'height', 'margin'] as $resizes) {
                $this->assertStringNotContainsString('style.'.$resizes, $body($function), $function);
            }
        }
        $this->assertStringContainsString("toEl.style.transform = 'translateY('", $body('fitSaid'));

        // Opening the other marks lands on the letters' row, so the word over it is not left cut
        // in half under the tabs; the room that scroll needs goes when the marks are folded again.
        $this->assertStringContainsString('body.scrollTo({ top: first, behavior: how });', $body('seeMore'));
        $this->assertStringContainsString("if (folded && box === moreBox) wordForm.style.paddingBottom = '';", $body('setFold'));

        $css = (string) file_get_contents(public_path('css/voice-studio.css'));
        $this->assertSame(1, preg_match('/\n\.vs-pron-letter \{(.*?)\n\}/s', $css, $tile));
        foreach (['flex: none;', 'width: 52px;', 'height: 62px;'] as $fixed) {
            $this->assertStringContainsString($fixed, $tile[1]);
        }
        $this->assertStringContainsString('transform: translateY(var(--pron-glyph-shift, 0px)) scale(var(--pron-glyph-scale, 1));', $css);
    }

    public function test_the_arabic_name_is_written_with_its_damma_in_the_studio(): void
    {
        // «النُطق», so it is read "nutq": the owner's spelling, on the button, in the panel's title
        // and wherever else the studio and the demo write the word.
        $this->assertSame('النُطق', __('ui.dashboard.pron.button', [], 'ar'));
        $this->assertSame('نُطق الكلمات', __('ui.dashboard.pron.title', [], 'ar'));

        $bare = [];
        foreach (['dashboard', 'demo'] as $section) {
            foreach (Arr::dot((array) __('ui.'.$section, [], 'ar')) as $key => $line) {
                // The noun without its damma; «منطقة» and the verbs («تُنطق», «ينطق») are other words.
                if (is_string($line) && preg_match('/(?<![\x{064F}ميت])نطق/u', $line) === 1) {
                    $bare[] = $section.'.'.$key;
                }
            }
        }
        $this->assertSame([], $bare);
    }

    public function test_the_texts_words_are_listed_the_way_the_text_reads(): void
    {
        // An English text in the Arabic studio: its words left to right, as it is read. The list
        // takes its direction from the text's first letter, not from the text box.
        $this->assertSame(1, preg_match('/function drawPick\(\) \{(.*?)\n    \}\n/s', self::script(), $drawPick));
        $this->assertStringContainsString('.exec(text);', $drawPick[1]);
        $this->assertStringContainsString("pickBox.setAttribute('dir', rtl ? 'rtl' : 'ltr');", $drawPick[1]);
        $this->assertStringNotContainsString("pickBox.setAttribute('dir', window.getComputedStyle(textarea).direction", $drawPick[1]);
    }
}
