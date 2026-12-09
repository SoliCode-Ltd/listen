<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\SiteSetting;
use App\Support\Api\ApiDocs;
use App\Support\Credits;
use App\Support\SeoClaudePage;
use App\Support\SeoHelper;
use App\Support\StudioFacts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The page for people who look for text to speech in Claude (App\Support\SeoClaudePage): what
 * to ask for, the developers page's own steps to connect, what it costs and who can connect.
 * Claude is named there in plain text, and in none of the other pages' words.
 */
class SeoClaudePageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Only these three are on sale; the cheapest has the standard voices only.
        Plan::query()->update(['is_active' => false]);
        foreach ([
            ['basic', 'Basic', 'الأساسية', 714, 'standard'],
            ['creator', 'Creator', 'مُبدع', 3143, 'hd'],
            ['studio_max', 'Studio Max', 'ستوديو ماكس', 14143, 'hd'],
        ] as [$slug, $en, $ar, $cents, $tier]) {
            $plan = Plan::query()->firstWhere('slug', $slug) ?? Plan::factory()->create(['slug' => $slug]);
            $plan->forceFill(['name_en' => $en, 'name_ar' => $ar, 'price_cents' => $cents, 'voice_tier' => $tier,
                'api_access_enabled' => false, 'monthly_chars' => 100 * Credits::PER_MINUTE, 'is_active' => true])->save();
        }
    }

    public function test_it_says_what_to_ask_for_and_how_to_connect_in_both_languages(): void
    {
        $address = url('/mcp');
        $en = (string) $this->page('en')->assertOk()->getContent();
        $this->assertStringContainsString('<title>Claude Text to Speech: Arabic Dialects and English Voices', $en);
        $this->assertMatchesRegularExpression('#<meta name="description" content="Connect Listen to Claude and ask for a voice-over in plain words#', $en);
        $this->assertStringContainsString('"@type":"FAQPage"', str_replace(' ', '', $en));
        $main = $this->words($en);
        $this->assertStringContainsString('Text to speech in Claude, with Listen\'s voices', $main);
        $this->assertStringContainsString('Read this ad in Egyptian Arabic, in a warm voice.', $main);
        $this->assertStringContainsString(StudioFacts::arabicDialects().' Arabic dialects', $main);
        // The address to paste, and the command for Claude Code.
        $this->assertStringContainsString('<code dir="ltr" id="clAddress">'.$address.'</code>', $en);
        $this->assertStringContainsString('claude mcp add --transport http listen', $main);
        $this->assertStringContainsString(Credits::PER_SECOND.' credits for each second of audio', $main);
        $this->assertStringContainsString('Claude is another company\'s product. Listen is independent and is not affiliated with it.', $main);
        // Trouble and API keys are the developers page's part.
        $this->assertMatchesRegularExpression('#<a href="[^"]*/developers\#mcp-claude-help">the developers page</a>#', $en);

        $ar = (string) $this->page('ar')->assertOk()->getContent();
        $this->assertStringContainsString('<title>تحويل النص إلى كلام في Claude (كلود) باللهجات العربية', $ar);
        $main = $this->words($ar);
        $this->assertStringContainsString('تحويل النص إلى كلام في Claude بأصوات إسمع', $main);
        $this->assertStringContainsString('اقرأ هذا الإعلان باللهجة المصرية وبصوت دافئ.', $main);
        $this->assertStringContainsString('claude mcp add --transport http listen', $main);
        // Arabic first, then the button's name as Claude's screen shows it.
        $this->assertStringContainsString('<strong class="docs-ui" dir="auto">إضافة موصّل مخصص</strong> <span class="docs-ui-as" dir="ltr">(Add custom connector)</span>', $ar);
    }

    public function test_the_steps_are_the_developers_pages_own(): void
    {
        foreach (['en', 'ar'] as $locale) {
            $page = (string) $this->page($locale)->assertOk()->getContent();
            app()->setLocale($locale);
            $docs = (string) $this->getLocalizedRoute('developers')->assertOk()->getContent();
            $steps = (array) __('developers.docs.mcp.claude.steps', [], $locale);
            $this->assertCount(5, $steps);
            foreach ($steps as $step) {
                $html = ApiDocs::screenText($step);
                $this->assertStringContainsString($html, $page, $locale);
                $this->assertStringContainsString($html, $docs, $locale);
            }
            // And the developers page leads to it.
            $this->assertMatchesRegularExpression('#<a href="[^"]*/'.SeoClaudePage::SLUG.'">#', $docs, $locale);
        }
    }

    public function test_it_says_beside_the_button_who_can_connect_from_the_plans_on_sale(): void
    {
        $main = $this->words((string) $this->page('en')->assertOk()->getContent());
        $who = 'Connecting needs a paid Listen plan or credit pack with the premium voices, after its first payment. Today that is the Creator and Studio Max plans.';
        // Under the buttons, and again as an answer.
        $this->assertSame(2, substr_count($main, $who));
        $this->assertStringContainsString($who.' It does not open during a free trial.', $main);
        // Listen has no free plan, so the words "free plan" are on the page nowhere; whose
        // subscription is meant is always said.
        $this->assertStringContainsString('Do I need a paid Claude subscription?', $main);
        $this->assertStringContainsString('What you need is a paid Listen plan.', $main);
        $this->assertStringNotContainsString('free plan', strtolower($main));
        $this->assertStringNotContainsString('free Claude', $main);
        $this->assertStringNotContainsString('the Basic', $main);

        $ar = $this->words((string) $this->page('ar')->assertOk()->getContent());
        $this->assertStringContainsString('بعد إتمام أول دفعة. واليوم يشمل ذلك باقتي مُبدع وستوديو ماكس.', $ar);
        $this->assertStringContainsString('هل أحتاج إلى اشتراك مدفوع في Claude؟', $ar);
        $this->assertStringNotContainsString('الباقة المجانية', $ar);
        $this->assertStringNotContainsString('باقة مجانية', $ar);

        // A trial is spoken of only while one is on offer.
        SiteSetting::set('billing_trial_enabled', '0', 'billing');
        $this->assertStringNotContainsString('free trial', $this->words((string) $this->page('en')->getContent()));
        $this->assertStringNotContainsString('التجريبية', $this->words((string) $this->page('ar')->getContent()));
        SiteSetting::set('billing_trial_enabled', '1', 'billing');

        // Once every monthly plan has the premium voices, none is named; a credit pack never is.
        Plan::query()->where('slug', 'basic')->update(['voice_tier' => 'hd']);
        $pack = Plan::factory()->create(['slug' => 'premium_pack', 'name_en' => 'Premium Pack', 'price_cents' => 1000, 'voice_tier' => 'hd', 'is_active' => true]);
        $pack->forceFill(['kind' => 'pack'])->save();
        $main = $this->words((string) $this->page('en')->getContent());
        $this->assertStringContainsString('after its first payment. Today, every plan on sale includes them.', $main);
        $this->assertStringNotContainsString('Premium Pack', $main);
        $this->assertStringContainsString('واليوم كل الباقات المعروضة تشملها.', $this->words((string) $this->page('ar')->getContent()));
    }

    public function test_speech_to_text_is_spoken_of_only_while_it_is_public(): void
    {
        $main = $this->words((string) $this->page('en')->assertOk()->getContent());
        $this->assertSame(StudioFacts::speechToText(), str_contains($main, 'speech to text minutes'));
        $this->assertSame(StudioFacts::speechToText(), str_contains($main, 'give me an SRT file'));
    }

    public function test_it_is_words_only_with_no_mark_no_picture_and_no_link_to_the_other_company(): void
    {
        foreach (['en', 'ar'] as $locale) {
            $html = (string) $this->page($locale)->assertOk()->getContent();
            preg_match('#<main\b.*?</main>#s', $html, $main);
            $this->assertStringNotContainsString('<img', $main[0], $locale);
            $this->assertStringNotContainsString('claude-mark', $html, $locale);
            $this->assertDoesNotMatchRegularExpression('#href="[^"]*(claude\.ai|claude\.com|anthropic)#i', $html, $locale);
            // No further company is named: not its maker, and no other AI app.
            $this->assertDoesNotMatchRegularExpression('/anthropic|chatgpt|openai|gemini|google/i', $this->words($html), $locale);
        }
    }

    public function test_the_name_is_in_no_other_pages_words(): void
    {
        foreach (['en', 'ar'] as $locale) {
            foreach (['home', 'pricing', 'seo.arabic-dialects', 'seo.english-accents', 'seo.guides', 'seo.compare'] as $route) {
                app()->setLocale($locale);
                $html = (string) $this->getLocalizedRoute($route)->assertOk()->getContent();
                $words = strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#s', '', $html));
                $this->assertDoesNotMatchRegularExpression('/claude|'.SeoClaudePage::NAME_AR.'/iu', $words, "{$route} {$locale}");
                $this->assertStringNotContainsString(SeoClaudePage::SLUG, $html, "{$route} {$locale}");
            }
        }
        // Its label for the admin and the breadcrumb names no one.
        $this->assertStringNotContainsStringIgnoringCase('claude', (string) SeoHelper::pageDefinitions()[SeoClaudePage::PAGE]['label']);
    }

    public function test_search_engines_and_ai_tools_find_it(): void
    {
        Cache::forget(SeoHelper::SITEMAP_CACHE);
        $sitemap = (string) $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringContainsString('/en/'.SeoClaudePage::SLUG.'</loc>', $sitemap);
        $this->assertStringContainsString('/ar/'.SeoClaudePage::SLUG.'</loc>', $sitemap);

        $en = (string) $this->page('en')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<link rel="canonical" href="[^"]*/en/'.SeoClaudePage::SLUG.'"#', $en);
        $this->assertMatchesRegularExpression('#<meta name="robots" content="index,\s?follow#', $en);
        $this->assertMatchesRegularExpression('#hreflang="ar"[^>]*/ar/'.SeoClaudePage::SLUG.'|/ar/'.SeoClaudePage::SLUG.'"[^>]*hreflang="ar"#', $en);

        // One line in the AI index, and the name in no other line of it.
        $llms = (string) $this->get('/llms.txt')->assertOk()->getContent();
        $named = array_values(array_filter(explode("\n", $llms), fn (string $line): bool => stripos($line, 'claude') !== false));
        $this->assertCount(1, $named);
        $this->assertStringStartsWith('- [Text to speech in Claude](', $named[0]);
        $this->assertStringContainsString('/ar/'.SeoClaudePage::SLUG, $named[0]);
    }

    private function page(string $locale): TestResponse
    {
        app()->setLocale($locale);

        return $this->getLocalizedRoute('seo.claude');
    }

    /** The page's own words, without tags, scripts or styles. */
    private function words(string $html): string
    {
        preg_match('#<main\b.*?</main>#s', $html, $main);
        $text = strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#s', '', $main[0] ?? ''));

        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5)));
    }
}
