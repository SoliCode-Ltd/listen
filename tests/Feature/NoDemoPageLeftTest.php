<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\User;
use App\Support\Agents\HouseAgent;
use App\Support\Agents\HouseGuide;
use App\Support\SeoDialectPages;
use App\Support\SeoEnglishPages;
use App\Support\SeoFeaturePages;
use App\Support\SeoGuides;
use App\Support\SeoHelper;
use Database\Seeders\PlanSeeder;
use Database\Seeders\VoiceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The demo was a page of its own until December 2026. A free member now uses their free characters in
 * the dashboard's studio, so nothing the site shows leads to the old address or speaks of "the demo":
 * the public pages, the language files, and what Raed and Sara tell visitors.
 * (The old address itself goes on working, for links already sent.)
 */
class NoDemoPageLeftTest extends TestCase
{
    use RefreshDatabase;

    /** What nobody may read any more. «تجربة مجانية» stays: it is a paid plan's free trial. */
    private const WORDS = '/\bdemos?\b|العرض التجريبي|عرضاً تجريبياً|الديمو|ديمو|صفحة التجربة|أحرف التجربة/iu';

    /** A link to the old page, in either language or none, with or without a question or a #part. */
    private const LINK = '~(?:^|["\'(>\s]|https?://[^/\s"\'<>()]+)(?:/(?:ar|en))?/demo(?=[?#"\'<>)\s]|$)~u';

    /** A customer's own product demo, made with Listen: another thing altogether, and it stays. */
    private const A_CUSTOMERS_OWN_DEMO = [
        'AI Voice Generator for Demos, Ads, Courses, and Product UX',
        'Product demos and launch videos',
        'Product demos and presentations',
    ];

    /**
     * Texts of the free studio itself, rewritten apart from this change.
     * TEMPORARY: take each one out as soon as its texts are done.
     */
    private const STILL_BEING_REWRITTEN = [
        'ui.demo.*', 'ui.demo_invite.*', 'ui.seo.demo_*', 'in_app.*', 'voice_design.*', 'agents.demo.*', 'transcribe.*',
    ];

    public function test_the_words_and_links_are_recognised(): void
    {
        foreach (['Try the demo', 'Demo', 'two demos', 'جرّب العرض التجريبي', 'بمسار الديمو', 'داخل صفحة التجربة'] as $text) {
            $this->assertMatchesRegularExpression(self::WORDS, $text);
        }
        foreach (['ابدأ تجربة مجانية لمدة 7 أيام', 'democracy', 'Start a free trial'] as $text) {
            $this->assertDoesNotMatchRegularExpression(self::WORDS, $text);
        }
        foreach (['href="/demo"', 'href="/ar/demo?try=1"', 'href="https://listenai.studio/en/demo#generateVoiceSection"', "href='http://localhost/demo'", '(https://listenai.studio/en/demo)'] as $link) {
            $this->assertMatchesRegularExpression(self::LINK, $link);
        }
        // The studio still sends a free voice to these, and they are nobody's link.
        foreach (['"http://localhost/demo/quota"', '/css/demo-agent.css', '/js/demo-device.js'] as $link) {
            $this->assertDoesNotMatchRegularExpression(self::LINK, $link);
        }
    }

    public function test_the_public_pages_neither_link_to_the_demo_nor_speak_of_it(): void
    {
        $this->openEverything();

        foreach (['en', 'ar'] as $locale) {
            foreach ($this->publicPages() as [$route, $parameters]) {
                app()->setLocale($locale);
                $this->assertNoDemo((string) $this->getLocalizedRoute($route, $parameters)->assertOk()->getContent(), $route.' '.json_encode($parameters).' '.$locale);
            }

            $this->assertNoDemo((string) $this->get('/'.$locale.'/no-such-page')->assertNotFound()->getContent(), '404 '.$locale);
        }
    }

    public function test_a_signed_in_free_members_menus_do_not_either(): void
    {
        $this->openEverything();
        $this->actingAs(User::factory()->create());

        foreach (['en', 'ar'] as $locale) {
            foreach (['home', 'pricing', 'samples'] as $route) {
                app()->setLocale($locale);
                $this->assertNoDemo((string) $this->getLocalizedRoute($route)->assertOk()->getContent(), 'member '.$route.' '.$locale);
            }
        }
    }

    public function test_every_search_page_is_free_of_it_and_so_are_llms_txt_and_the_sitemap(): void
    {
        $this->openEverything();

        // The words of every dialect, accent, feature and guide page, which are too many to open one by one.
        foreach (['en', 'ar'] as $locale) {
            $texts = ['dialects' => SeoDialectPages::hubContent($locale), 'accents' => SeoEnglishPages::hubContent($locale)];
            foreach (SeoDialectPages::slugs() as $slug) {
                $texts['dialect '.$slug] = SeoDialectPages::content($slug, $locale);
            }
            foreach (SeoDialectPages::regionSlugs() as $slug) {
                $texts['region '.$slug] = SeoDialectPages::regionContent($slug, $locale);
            }
            foreach (SeoEnglishPages::slugs() as $slug) {
                $texts['accent '.$slug] = SeoEnglishPages::content($slug, $locale);
            }
            foreach (SeoFeaturePages::slugs() as $slug) {
                $texts['feature '.$slug] = SeoFeaturePages::content($slug, $locale);
            }
            foreach (SeoGuides::slugs() as $slug) {
                $texts['guide '.$slug] = SeoGuides::content($slug, $locale);
            }
            foreach (SeoHelper::landingPageContentDefaults() as $key => $locales) {
                $texts['landing '.$key] = $locales[$locale] ?? [];
            }
            foreach (SeoHelper::pageDefinitions() as $page => $definition) {
                if ($definition['indexable'] ?? false) {
                    $texts['title and description '.$page] = [SeoHelper::title('', $page, $locale), SeoHelper::description($page, $locale)];
                }
            }
            foreach ($texts as $name => $text) {
                $this->assertNoDemoWords((string) json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $name.' '.$locale);
            }
        }

        $llms = (string) $this->get('/llms.txt')->assertOk()->getContent();
        $this->assertNoDemoWords($llms, 'llms.txt');
        $this->assertNoLink($llms, 'llms.txt');
        $this->assertNoLink((string) $this->get('/sitemap.xml')->assertOk()->getContent(), 'The sitemap');
    }

    public function test_the_language_files_do_not_speak_of_it(): void
    {
        $seen = 0;
        foreach (['en', 'ar'] as $locale) {
            foreach (glob(lang_path($locale.'/*.php')) ?: [] as $file) {
                $group = basename($file, '.php');
                foreach (Arr::dot((array) require $file) as $key => $text) {
                    $key = $group.'.'.$key;
                    // The admin's own words are the owner's, not the site's.
                    if (! is_string($text) || Str::is(['ui.admin.*', ...self::STILL_BEING_REWRITTEN], $key)) {
                        continue;
                    }
                    $seen++;
                    $this->assertNoDemoWords($text, $key.' '.$locale);
                }
            }
        }
        $this->assertGreaterThan(5000, $seen);
    }

    public function test_raed_and_sara_never_send_anyone_to_it(): void
    {
        $this->openEverything();

        foreach (['en', 'ar'] as $language) {
            $this->assertNoDemoWords(HouseGuide::for($language), 'guide '.$language);
            $this->assertNoDemoWords(HouseAgent::knowledge($language), 'facts '.$language);
            $this->assertNoLink(HouseAgent::knowledge($language), 'facts '.$language);
        }
    }

    /** @return list<array{0: string, 1: array<string, string>}> every kind of page a visitor can open */
    private function publicPages(): array
    {
        return [
            ['home', []], ['pricing', []], ['samples', []], ['contact', []], ['developers', []], ['agents-landing', []], ['browsers-extension.page', []],
            ['legal.privacy', []], ['legal.terms', []], ['legal.cookies', []],
            ['login', []], ['register', []], ['password.request', []],
            ['watch', ['video' => 'pronunciation']],
            ['seo.text-to-speech', []], ['seo.text-to-speech-arabic', []], ['seo.ai-text-to-speech', []], ['seo.ai-voice-generator', []],
            ['seo.arabic-dialects', []], ['seo.dialect', ['dialect' => 'egyptian']], ['seo.dialect-region', ['region' => 'gulf']],
            ['seo.english-accents', []], ['seo.accent', ['accent' => 'british']],
            ['seo.feature', ['feature' => SeoFeaturePages::slugs()[0]]],
            ['seo.guides', []], ['seo.guide', ['guide' => SeoGuides::slugs()[0]]],
        ];
    }

    private function openEverything(): void
    {
        $this->seed([PlanSeeder::class, VoiceSeeder::class]);
        foreach (['voice_cloning_audience', 'voice_design_audience', 'video_dubbing_audience', 'transcription_audience', 'agents_audience'] as $key) {
            SiteSetting::set($key, 'everyone');
        }
        Plan::query()->where('slug', 'creator')->update(['voice_cloning_enabled' => true, 'voice_design_enabled' => true]);
    }

    private function assertNoDemo(string $html, string $page): void
    {
        $this->assertNoLink($html, $page);

        // What search engines are told, then what a visitor reads, or hears from a screen reader.
        preg_match_all('~<script type="application/ld\+json">(.*?)</script>~s', $html, $data);
        $data = (string) json_encode(array_map(fn (string $json) => json_decode($json, true), $data[1]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertNoLink($data, "{$page} (structured data)");
        $this->assertNoDemoWords($data, "{$page} (structured data)");
        $body = (string) preg_replace('~<(script|style|svg|template)\b.*?</\1>|<!--.*?-->~su', ' ', $html);
        preg_match_all('~\s(?:alt|title|aria-label|placeholder|content)="([^"]*)"~u', $body, $said);
        $this->assertNoDemoWords(html_entity_decode(strip_tags($body).' '.implode(' ', $said[1]), ENT_QUOTES), $page);
    }

    private function assertNoLink(string $text, string $where): void
    {
        preg_match_all(self::LINK, $text, $found);
        $this->assertSame([], $found[0], "{$where} still links to the demo page.");
    }

    private function assertNoDemoWords(string $text, string $where): void
    {
        $text = str_replace(self::A_CUSTOMERS_OWN_DEMO, '', $text);
        preg_match_all('~.{0,60}(?:'.trim(self::WORDS, '/iu').').{0,60}~iu', $text, $found);
        $this->assertSame([], $found[0], "{$where} still speaks of the demo.");
    }
}
