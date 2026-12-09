<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\SiteSetting;
use App\Services\Api\ApiSpeechService;
use App\Support\AiAppPlans;
use App\Support\Api\ApiDocs;
use App\Support\Api\ApiFeatureGate;
use App\Support\ArabicDialects;
use App\Support\AudioEffects;
use App\Support\Credits;
use App\Support\PlanUsageGuard;
use App\Support\SeoClaudePage;
use App\Support\SeoHelper;
use App\Support\StudioFacts;
use App\Support\Transcription\TranscriptionAccess;
use App\Support\Transcription\TranscriptionSettings;
use App\Support\TtsStudioConfig;
use App\Support\VideoDubbing;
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

    public function test_what_each_plan_gives_is_read_from_the_plans_and_from_the_code_that_applies_it(): void
    {
        $creator = $this->plan('creator', ['monthly_chars' => 300 * Credits::PER_MINUTE, 'max_chars_per_request' => 3000,
            'monthly_requests' => 500, 'daily_requests' => 0, 'dialogue_enabled' => false, 'download_formats' => ['mp3'], 'recent_voices_days' => 7]);
        // More text than one request may carry in the background: the page says the limit the tools apply.
        $max = $this->plan('studio_max', ['monthly_chars' => 1500 * Credits::PER_MINUTE, 'max_chars_per_request' => 50000,
            'monthly_requests' => 2000, 'daily_requests' => 0, 'dialogue_enabled' => true, 'download_formats' => ['mp3', 'wav'], 'recent_voices_days' => 30]);

        $table = AiAppPlans::table('en');
        // The plan with the standard voices cannot connect: it has no column.
        $this->assertSame(['Creator', 'Studio Max'], $table['plans']);
        $rows = array_column($table['rows'], 'values', 'key');
        $this->assertSame(['300 min', '1,500 min'], $rows[AiAppPlans::MINUTES]);
        $this->assertSame(['3,000 characters', number_format(ApiSpeechService::ASYNC_MAX_TEXT).' characters'], $rows[AiAppPlans::MAX_TEXT]);
        $this->assertSame(['500', '2,000'], $rows[AiAppPlans::MONTHLY]);
        $this->assertSame(['7 days', '30 days'], $rows[AiAppPlans::HISTORY]);
        $this->assertArrayNotHasKey(AiAppPlans::DAILY, $rows, 'A row no plan has is left out.');
        // Every value is the enforcing code's own answer for that plan.
        foreach ([$creator, $max] as $i => $plan) {
            $this->assertSame(number_format(ApiSpeechService::maxCharsFor($plan, true)).' characters', $rows[AiAppPlans::MAX_TEXT][$i]);
            $this->assertSame(implode(', ', array_map('strtoupper', ApiSpeechService::formatsFor($plan))), $rows[AiAppPlans::FORMATS][$i]);
            $this->assertSame(ApiFeatureGate::planOffers($plan, ApiFeatureGate::DIALOGUE) ? '✓' : null, $rows[AiAppPlans::DIALOGUE][$i] ?? null);
            $this->assertSame(VideoDubbing::keepDays($plan), (int) $rows[AiAppPlans::HISTORY][$i]);
            $this->assertSame(Credits::minutesFor(PlanUsageGuard::planChars($plan)), (int) str_replace(',', '', $rows[AiAppPlans::MINUTES][$i]));
        }
        $this->assertSame([null, '✓'], $rows[AiAppPlans::DIALOGUE]);

        $html = (string) $this->page('en')->assertOk()->getContent();
        $main = $this->words($html);
        $this->assertStringContainsString('What each Listen plan gives you in Claude', $main);
        $this->assertStringContainsString('What you get Creator Studio Max Voice usage minutes 300 min 1,500 min Credits a month '.number_format(300 * Credits::PER_MINUTE).' '.number_format(1500 * Credits::PER_MINUTE).' Max text per generation 3,000 characters 10,000 characters', $main);
        $this->assertStringContainsString('Multi-speaker dialogue — Not included ✓', $main);
        // A dialogue's own limit, as the tools apply it: shorter than one voice's longest text.
        $this->assertStringContainsString('A dialogue between voices takes up to '.number_format(ApiSpeechService::maxCharsFor($max, true, true)).' characters in one request.', $main);
        // The page says what a higher plan adds, of the rows on which no dearer plan gives less.
        $this->assertStringContainsString('Every plan that connects uses the same voices, dialects and emotions. A higher plan adds: more minutes of audio a month, longer texts in one request', $main);
        $this->assertStringContainsString('a longer audio history', $main);
        $this->assertStringContainsString('dialogue between voices', $main);
        $this->assertStringContainsString('Does a higher Listen plan give more in Claude? Yes. Every plan that connects', $main);
        // The request only one plan answers says which, under it.
        $this->assertStringContainsString('Each speaker gets a voice of their own, in one recording. On the Studio Max plan', $main);
        $this->assertStringContainsString('Some requests need a plan that includes them, as the next table shows.', $main);
        // No prices here: they follow the visitor's country, and this page is kept for every visitor.
        $this->assertDoesNotMatchRegularExpression('/[$€£]|\b(USD|EGP|SAR|AED)\b|\/month|a month for/u', $main);
        $this->assertMatchesRegularExpression('#Prices and credit packs are on <a href="[^"]*/pricing">the pricing page</a>#', $html);

        $ar = $this->words((string) $this->page('ar')->assertOk()->getContent());
        $this->assertStringContainsString('ماذا تعطيك كل باقة من إسمع في Claude', $ar);
        $this->assertStringContainsString('ما تحصل عليه مُبدع ستوديو ماكس دقائق الصوت 300 دقيقة 1,500 دقيقة', $ar);
        $this->assertStringContainsString('والباقة الأعلى تضيف: دقائق صوت أكثر في الشهر، ونصوصاً أطول في الطلب الواحد', $ar);
        $this->assertStringContainsString('في باقة ستوديو ماكس', $ar);

        // A plan edited in the admin changes the page by itself.
        $creator->forceFill(['monthly_chars' => 450 * Credits::PER_MINUTE, 'dialogue_enabled' => true])->save();
        $main = $this->words((string) $this->page('en')->getContent());
        $this->assertStringContainsString('Voice usage minutes 450 min 1,500 min', $main);
        $this->assertStringContainsString('Multi-speaker dialogue ✓ ✓', $main);
        $this->assertStringNotContainsString('in one recording. On the', $main, 'Every plan answers it now: nothing to say beside it.');
        $this->assertDoesNotMatchRegularExpression('/A higher plan adds:[^.]*dialogue between voices/', $main);

        // A row on which the dearer plan gives less is not among what a higher plan adds.
        $creator->forceFill(['max_chars_per_request' => 9000])->save();
        $max->forceFill(['max_chars_per_request' => 4000])->save();
        $main = $this->words((string) $this->page('en')->getContent());
        $this->assertStringContainsString('Max text per generation 9,000 characters 4,000 characters', $main);
        $this->assertStringContainsString('A higher plan adds: more minutes of audio a month', $main);
        $this->assertStringNotContainsString('longer texts in one request', $main);

        // A plan taken off sale loses its column; with one plan left there is nothing to compare.
        $max->forceFill(['is_active' => false])->save();
        $main = $this->words((string) $this->page('en')->getContent());
        $this->assertStringContainsString('What you get Creator Voice usage minutes 450 min Credits a month', $main);
        $this->assertStringNotContainsString('Studio Max', $main);
        $this->assertStringNotContainsString('Does a higher Listen plan give more', $main);
    }

    public function test_it_says_a_higher_plan_adds_more_only_while_the_plans_say_so(): void
    {
        $same = ['monthly_chars' => 300 * Credits::PER_MINUTE, 'max_chars_per_request' => 3000, 'monthly_requests' => 500, 'daily_requests' => 0,
            'dialogue_enabled' => false, 'download_formats' => ['mp3'], 'recent_voices_days' => 7, 'sound_effects_enabled' => false,
            'custom_prompt_enabled' => false, 'voice_cloning_enabled' => false];
        $creator = $this->plan('creator', $same);
        $max = $this->plan('studio_max', $same);
        // Plans that give the same: nothing is promised of the dearer one.
        $this->assertSame([], AiAppPlans::growing());
        $main = $this->words((string) $this->page('en')->getContent());
        $this->assertStringContainsString('Today they all give the same in Claude.', $main);
        $this->assertStringContainsString('Does a higher Listen plan give more in Claude? No. Every plan that connects', $main);
        $this->assertStringNotContainsString('A higher plan adds', $main);
        $this->assertStringContainsString('واليوم تعطي كلها الشيء نفسه في Claude.', $this->words((string) $this->page('ar')->getContent()));

        // The dearer plan gives less and nothing more: the plans differ, and that is all the page says.
        $creator->forceFill(['monthly_chars' => 400 * Credits::PER_MINUTE])->save();
        $this->assertSame([], AiAppPlans::growing());
        $main = $this->words((string) $this->page('en')->getContent());
        $this->assertStringContainsString('The plans differ in what this table lists.', $main);
        $this->assertStringNotContainsString('A higher plan adds', $main);
        $this->assertStringNotContainsString('Does a higher Listen plan give more in Claude? Yes.', $main);
        $creator->forceFill(['monthly_chars' => 300 * Credits::PER_MINUTE])->save();

        // An option every plan has from one up says where it starts; one plan alone is named.
        $pro = Plan::factory()->create(['slug' => 'pro']);
        $pro->forceFill(['name_en' => 'Pro', 'name_ar' => 'احترافي', 'price_cents' => 7000, 'voice_tier' => 'hd', 'api_access_enabled' => false, 'is_active' => true] + $same)->save();
        $pro->forceFill(['dialogue_enabled' => true])->save();
        $max->forceFill(['dialogue_enabled' => true])->save();
        $this->assertSame('Pro', AiAppPlans::from(AiAppPlans::DIALOGUE, 'en'));
        $main = $this->words((string) $this->page('en')->getContent());
        $this->assertStringContainsString('in one recording. From the Pro plan up', $main);
        $this->assertStringContainsString('A higher plan adds: dialogue between voices.', $main);
        $this->assertStringContainsString('من باقة احترافي فما فوق', $this->words((string) $this->page('ar')->getContent()));
        // Not the dearest plans in a row: they are named instead.
        $pro->forceFill(['dialogue_enabled' => false])->save();
        $creator->forceFill(['dialogue_enabled' => true])->save();
        $this->assertNull(AiAppPlans::from(AiAppPlans::DIALOGUE, 'en'));
        $main = $this->words((string) $this->page('en')->getContent());
        $this->assertStringContainsString('in one recording. On the Creator and Studio Max plans', $main);
        $this->assertStringNotContainsString('A higher plan adds', $main);
    }

    public function test_nothing_the_page_names_is_a_written_figure(): void
    {
        // The meta description counts the developers page's own steps.
        $steps = count((array) __('developers.docs.mcp.claude.steps', [], 'en'));
        $en = (string) $this->page('en')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<meta name="description" content="[^"]* '.$steps.' steps to connect, no code\."#', $en);

        // What the examples ask for by name is in the studio's own lists.
        foreach (['ar-EG', 'ar-SA', 'ar-KW', 'ar-MA'] as $code) {
            $this->assertNotEmpty(array_filter(array_keys(ArabicDialects::ALL), fn (string $key): bool => str_starts_with($key, $code)), $code);
        }
        $this->assertContains('warm', array_column(TtsStudioConfig::emotionCatalog(), 'value'));
        $this->assertArrayHasKey('radio', AudioEffects::ALL);

        // A file type besides MP3 is asked for only while a plan that connects gives one, and by its name.
        $this->plan('creator', ['download_formats' => ['mp3'], 'dialogue_enabled' => false]);
        $this->plan('studio_max', ['download_formats' => ['mp3'], 'dialogue_enabled' => false]);
        $main = $this->words((string) $this->page('en')->getContent());
        $this->assertStringContainsString('Read it again a little slower. Claude changes the speed and gives you a new link.', $main);
        $this->assertStringNotContainsString('give it to me as', $main);
        // No plan that connects has dialogue: the page asks for none, in its opening, its requests and its description.
        $this->assertStringNotContainsString('dialogue', strtolower($main));
        $this->assertStringContainsString('ask in plain words for an Egyptian ad or a Saudi narration, and it gives you a link', $main);
        $this->assertStringContainsString('emotions and styles. '.$steps.' steps to connect', SeoClaudePage::description('en'));

        $format = AiAppPlans::otherFormat();
        $this->assertNull($format);
        if (in_array('wav', ApiSpeechService::formatsFor($this->plan('studio_max', ['download_formats' => ['mp3', 'wav']])), true)) {
            $main = $this->words((string) $this->page('en')->getContent());
            $this->assertStringContainsString('Read it again a little slower, and give it to me as WAV. Claude changes the speed and the file type and gives you a new link. On the Studio Max plan', $main);
        }

        // Arabic nouns take the form their number asks for.
        $ar = $this->words((string) $this->page('ar')->getContent());
        $this->assertStringContainsString(StudioFacts::arabicCount(StudioFacts::emotions(), 'شعور', 'مشاعر', 'شعوراً'), $ar);
    }

    public function test_speech_to_text_is_spoken_of_only_while_it_is_public(): void
    {
        $main = $this->words((string) $this->page('en')->assertOk()->getContent());
        $this->assertSame(StudioFacts::speechToText(), str_contains($main, 'speech to text minutes'));
        $this->assertSame(StudioFacts::speechToText(), str_contains($main, 'give me an SRT file'));
        $this->assertArrayNotHasKey(AiAppPlans::SPEECH_TO_TEXT, array_column(AiAppPlans::table('en')['rows'], 'values', 'key'));

        // Open to everyone and on a plan: the page asks for it, says what it costs and lists its minutes by plan.
        if (! TranscriptionAccess::planColumns()) {
            return;
        }
        SiteSetting::set('transcription_audience', TranscriptionSettings::AUDIENCE_EVERYONE, 'transcription');
        $this->plan('creator', ['transcription_enabled' => true, 'transcription_minutes_month' => 250]);
        $this->plan('studio_max', ['transcription_enabled' => true, 'transcription_minutes_month' => 1000]);
        $this->assertTrue(StudioFacts::speechToText());
        $main = $this->words((string) $this->page('en')->getContent());
        $this->assertStringContainsString('give me an SRT file', $main);
        $this->assertStringContainsString('Turning a recording into text uses your plan\'s speech to text minutes, not your credits.', $main);
        $this->assertStringContainsString('Speech to text 250 minutes 1,000 minutes', $main);
        $this->assertStringContainsString('more speech to text minutes', $main);
        // A plan without it: the request says which plans take it.
        $this->assertStringNotContainsString('if you ask for them. On the', $main);
        $this->plan('creator', ['transcription_enabled' => false, 'transcription_minutes_month' => 0]);
        $this->assertStringContainsString('if you ask for them. On the Studio Max plan', $this->words((string) $this->page('en')->getContent()));
        $ar = $this->words((string) $this->page('ar')->getContent());
        $this->assertStringContainsString('تحويل الصوت إلى نص', $ar);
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

    /**
     * A plan on sale, set as the test needs it.
     *
     * @param  array<string, mixed>  $set
     */
    private function plan(string $slug, array $set): Plan
    {
        $plan = Plan::query()->where('slug', $slug)->firstOrFail();
        $plan->forceFill($set)->save();

        return $plan;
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
