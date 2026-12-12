<?php

namespace Tests\Feature\WhatsApp;

use App\Console\Commands\AnnounceWhatsAppPagesCommand;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Support\Agents\AgentAccess;
use App\Support\PageCopies;
use App\Support\SeoGuides;
use App\Support\SeoHelper;
use App\Support\SeoWhatsAppPage;
use App\Support\StudioFacts;
use App\Support\WhatsApp\WhatsAppAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * WhatsApp on the public site (CLAUDE.md, eleventh exception, extended on 10 December 2026): a
 * page for people who look for an AI agent on WhatsApp, and a line on the home page, the voice
 * agents page, pricing, the footer and the search pages' related links, with the sitemap,
 * llms.txt, the structured data and IndexNow. All of it only while members can really connect a
 * number, gone again when they cannot, never inside the apps, by name only (no mark), and never
 * naming WhatsApp's maker.
 */
class SeoWhatsAppPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Plan::query()->update(['is_active' => false]);
        foreach ([['starter', 'Starter', 'المبتدئة', 1900, false], ['pro', 'Pro', 'الاحترافية', 4500, true], ['business', 'Business', 'الأعمال', 9900, true]] as [$slug, $en, $ar, $cents, $agents]) {
            $plan = Plan::query()->firstWhere('slug', $slug) ?? Plan::factory()->create(['slug' => $slug]);
            $plan->forceFill(['name_en' => $en, 'name_ar' => $ar, 'price_cents' => $cents, 'voice_tier' => 'hd', 'monthly_chars' => 500000,
                'is_active' => true, 'agents_enabled' => $agents, 'agent_concurrent_calls' => 5])->save();
        }
        SiteSetting::set('agents_chat_credits_per_reply', '70', 'agents');
        SiteSetting::flushGroupCache('agents');
    }

    /** What makes it open: the sign-up keys, and "Who can use it" set to all members. */
    private function open(): void
    {
        config([
            'services.whatsapp.app_secret' => 'test-app-secret',
            'services.whatsapp.app_id' => '1219472326999392',
            'services.whatsapp.signup_config_id' => '884412093551207',
        ]);
        SiteSetting::set('whatsapp_audience', WhatsAppAccess::MEMBERS, WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
    }

    private function close(): void
    {
        SiteSetting::set('whatsapp_audience', WhatsAppAccess::ADMINS, WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
    }

    private function page(string $locale = 'en'): TestResponse
    {
        app()->setLocale($locale);

        return $this->getLocalizedRoute('seo.whatsapp');
    }

    private function at(string $route, string $locale): string
    {
        app()->setLocale($locale);

        return (string) $this->getLocalizedRoute($route)->assertOk()->getContent();
    }

    /** A page's words as people read them, without scripts, styles or Listen's own contact button. */
    private function words(string $html, bool $mainOnly = false): string
    {
        $html = (string) preg_replace(['~<div id="whatsappWidget".*?</script>~s', '#<(script|style|template)\b.*?</\1>#si'], ' ', $html);
        if ($mainOnly && preg_match('#<main\b.*?</main>#s', $html, $main)) {
            $html = $main[0];
        }

        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)));
    }

    public function test_it_is_there_only_while_members_can_connect_a_number(): void
    {
        // As live is today: keys set, for admins only.
        $this->page()->assertNotFound();
        $this->open();
        $this->page()->assertOk();
        $this->page('ar')->assertOk();

        $this->close();
        $this->page()->assertNotFound();
        $this->open();

        config(['services.whatsapp.signup_config_id' => '']);
        $this->page()->assertNotFound();
        config(['services.whatsapp.signup_config_id' => '884412093551207', 'services.whatsapp.app_secret' => '']);
        $this->page()->assertNotFound();
        config(['services.whatsapp.app_secret' => 'test-app-secret']);

        SiteSetting::set('agents_audience', AgentAccess::AUDIENCE_PREVIEW, 'agents');
        SiteSetting::flushGroupCache('agents');
        $this->page()->assertNotFound();
        SiteSetting::set('agents_audience', AgentAccess::AUDIENCE_EVERYONE, 'agents');
        SiteSetting::flushGroupCache('agents');

        // No plan with agents on sale (the plans are read once a request: a new request here).
        Plan::query()->update(['agents_enabled' => false]);
        Once::flush();
        $this->page()->assertNotFound();
    }

    public function test_it_says_what_the_agent_does_and_costs_in_both_languages(): void
    {
        $this->open();
        SiteSetting::set('whatsapp_pause_hours', 3, WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);

        $en = (string) $this->page()->assertOk()->getContent();
        $this->assertStringContainsString('<title>WhatsApp AI Agent: Answers Your Customers in Arabic and English', $en);
        $this->assertMatchesRegularExpression('#<meta name="description" content="An AI agent that answers the messages customers send to your WhatsApp Business number#', $en);
        $this->assertStringContainsString('"@type":"FAQPage"', str_replace(' ', '', $en));
        $words = $this->words($en, true);
        $this->assertStringContainsString('An AI agent that answers your WhatsApp', $words);
        $this->assertStringContainsString('From 70 credits a reply', $words);
        $this->assertStringContainsString('for 3 hours', $words);
        $this->assertStringContainsString('every plan that has agents: the Pro and Business plans.', $words);
        $this->assertStringContainsString(StudioFacts::arabicDialects().' Arabic dialects', $words);
        $this->assertStringNotContainsString('Starter', $words);
        // Credits, never a price in money: the page is kept for every visitor, whatever their currency.
        $this->assertDoesNotMatchRegularExpression('/\$\s?\d|45\.00|99\.00/', $words);

        $ar = $this->words((string) $this->page('ar')->assertOk()->getContent(), true);
        $this->assertStringContainsString('وكيل ذكي يرد على واتساب نشاطك', $ar);
        $this->assertStringContainsString('من 70 رصيد للرد', $ar);
        $this->assertStringContainsString('الاحترافية', $ar);
    }

    public function test_it_names_whatsapp_in_words_only_and_never_its_maker(): void
    {
        $this->open();
        foreach (['en', 'ar'] as $locale) {
            $html = (string) $this->page($locale)->assertOk()->getContent();
            preg_match('#<main\b.*?</main>#s', $html, $main);
            $this->assertStringNotContainsString('<img', $main[0], $locale);
            // The mark is the studio's only (AgentWhatsApp::icon).
            $this->assertStringNotContainsString('M17.47 14.38', $main[0], $locale);
            $this->assertDoesNotMatchRegularExpression('#href="[^"]*(whatsapp\.com|wa\.me|facebook|meta\.com)#i', $main[0], $locale);
            $this->assertDoesNotMatchRegularExpression('/\bmeta\b|facebook|ميتا|فيسبوك/iu', $this->words($html), $locale);
        }
    }

    public function test_search_engines_and_ai_tools_find_it_only_while_it_is_open(): void
    {
        Cache::forget(SeoHelper::SITEMAP_CACHE);
        $this->assertStringNotContainsString(SeoWhatsAppPage::SLUG, (string) $this->get('/sitemap.xml')->getContent());
        $this->assertStringNotContainsString(SeoWhatsAppPage::SLUG, (string) $this->get('/llms.txt')->getContent());
        $this->assertStringNotContainsStringIgnoringCase('whatsapp', (string) $this->get('/llms.txt')->getContent());

        // Opening it drops the kept sitemap by itself.
        $this->get('/sitemap.xml');
        $this->open();
        $sitemap = (string) $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringContainsString('/en/'.SeoWhatsAppPage::SLUG.'</loc>', $sitemap);
        $this->assertStringContainsString('/ar/'.SeoWhatsAppPage::SLUG.'</loc>', $sitemap);

        $en = (string) $this->page()->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<link rel="canonical" href="[^"]*/en/'.SeoWhatsAppPage::SLUG.'"#', $en);
        $this->assertMatchesRegularExpression('#<meta name="robots" content="index,\s?follow#', $en);
        $this->assertMatchesRegularExpression('#hreflang="ar"[^>]*/ar/'.SeoWhatsAppPage::SLUG.'|/ar/'.SeoWhatsAppPage::SLUG.'"[^>]*hreflang="ar"#', $en);
        $this->assertStringContainsString('#whatsapp-agent', $en);

        $llms = (string) $this->get('/llms.txt')->assertOk()->getContent();
        $this->assertStringContainsString('- [AI agent for WhatsApp](', $llms);
        $this->assertStringContainsString('/ar/'.SeoWhatsAppPage::SLUG.')', $llms);
        $this->assertMatchesRegularExpression('/^- WhatsApp: .*70 credits/m', $llms);
        $this->assertDoesNotMatchRegularExpression('/\bmeta\b|facebook/i', $llms);

        // AI agents that ask for Markdown get the page's words.
        $markdown = $this->withHeader('Accept', 'text/markdown, text/html;q=0.5')->page();
        $markdown->assertOk();
        $this->assertStringStartsWith('text/markdown', (string) $markdown->headers->get('Content-Type'));
        $this->assertStringContainsString('An AI agent that answers your WhatsApp', (string) $markdown->getContent());
        $this->flushHeaders();

        // A copy of llms.txt saved in the admin while it was open loses these lines once it closes.
        SiteSetting::set('llms_txt', $llms, 'seo');
        $this->close();
        $this->assertStringNotContainsString(SeoWhatsAppPage::SLUG, (string) $this->get('/sitemap.xml')->getContent());
        $this->assertStringNotContainsStringIgnoringCase('whatsapp', (string) $this->get('/llms.txt')->getContent());
        SiteSetting::set('llms_txt', '', 'seo');
        $this->assertStringNotContainsStringIgnoringCase('whatsapp', (string) $this->get('/llms.txt')->getContent());
    }

    public function test_the_public_pages_mention_it_while_it_is_open_and_not_once_closed(): void
    {
        $routes = ['home', 'agents-landing', 'pricing', 'seo.arabic-dialects', 'seo.guides'];
        $guide = SeoGuides::slugs()[0];
        foreach (['en', 'ar'] as $locale) {
            foreach ($routes as $route) {
                $html = $this->at($route, $locale);
                $this->assertDoesNotMatchRegularExpression('/whatsapp|واتساب/iu', $this->words($html), "closed {$route} {$locale}");
                $this->assertStringNotContainsString(SeoWhatsAppPage::SLUG, $html, "closed {$route} {$locale}");
            }
        }
        // The drawing of the agent's channels: four rows, four lines.
        $this->assertSame(4, substr_count($this->at('agents-landing', 'en'), ' 160, 120 160" />'));

        $this->open();
        $home = $this->at('home', 'en');
        $link = '~href="[^"]*/'.SeoWhatsAppPage::SLUG.'"~';
        // In the footer (the home page's chips of features were taken off at the owner's request).
        $this->assertSame(1, preg_match_all($link, $home));
        $this->assertStringContainsString('Answers WhatsApp too', $this->words($home));
        $this->assertStringContainsString('Your WhatsApp messages', $this->words($home));
        $agentsHtml = $this->at('agents-landing', 'en');
        $agents = $this->words($agentsHtml);
        $this->assertStringContainsString('It answers your WhatsApp too', $agents);
        $this->assertStringContainsString('From 70 credits a reply', $agents);
        $this->assertStringContainsString('Can the agent answer WhatsApp?', $agents);
        $this->assertStringContainsString('Each reply uses from 70 credits.', $agents);
        // The question people read is the one the structured data carries.
        $this->assertStringContainsString('"name":"Can the agent answer WhatsApp?"', str_replace(['": "', '\\/'], ['":"', '/'], $agentsHtml));
        // Five rows now, five lines, the middle one straight across.
        $this->assertSame(5, substr_count($agentsHtml, ' 160, 120 160" />'));
        $this->assertStringContainsString('M0 160 C 62 160, 58 160, 120 160', $agentsHtml);
        $pricingHtml = $this->at('pricing', 'en');
        $pricing = $this->words($pricingHtml);
        $this->assertStringContainsString('WhatsApp replies', $pricing);
        $this->assertStringContainsString('From 70 credits a reply', $pricing);
        $this->assertStringContainsString('Can my agent answer WhatsApp?', $pricing);
        $this->assertMatchesRegularExpression($link, $pricingHtml);
        $this->assertStringContainsString('AI agent for WhatsApp', $this->words($this->at('seo.arabic-dialects', 'en')));
        app()->setLocale('en');
        $this->assertMatchesRegularExpression($link, (string) $this->getLocalizedRoute('seo.guide', ['guide' => $guide])->assertOk()->getContent());
        $this->assertStringContainsString('وكيل ذكي على واتساب', $this->words($this->at('home', 'ar')));
        $this->assertStringContainsString('يرد على واتساب أيضًا', $this->words($this->at('agents-landing', 'ar')));
        $this->assertStringContainsString('الرد على واتساب', $this->words($this->at('pricing', 'ar')));
        // Nowhere on these pages is its maker named, or its mark drawn (the studio's only).
        foreach (['home', 'agents-landing', 'pricing'] as $route) {
            foreach (['en', 'ar'] as $locale) {
                $html = (string) preg_replace('~<div id="whatsappWidget".*?</script>~s', ' ', $this->at($route, $locale));
                $this->assertStringNotContainsString('M17.47 14.38', $html, "{$route} {$locale}");
                $this->assertDoesNotMatchRegularExpression('/\bmeta\b|facebook|ميتا|فيسبوك/iu', $this->words($html), "{$route} {$locale}");
            }
        }

        $this->close();
        foreach (['en', 'ar'] as $locale) {
            foreach ($routes as $route) {
                $this->assertDoesNotMatchRegularExpression('/whatsapp|واتساب/iu', $this->words($this->at($route, $locale)), "closed again {$route} {$locale}");
            }
        }
        app()->setLocale('en');
        $this->assertStringNotContainsString(SeoWhatsAppPage::SLUG, (string) $this->getLocalizedRoute('seo.guide', ['guide' => $guide])->assertOk()->getContent());
    }

    public function test_the_structured_data_says_so_only_while_it_is_open(): void
    {
        $line = 'Answers the messages customers send to your WhatsApp Business number, day and night; you can step in any time';
        $this->assertNotContains($line, SeoHelper::voiceAgentFeatures('en'));
        $this->open();
        $this->assertContains($line, SeoHelper::voiceAgentFeatures('en'));
        $this->assertStringContainsString('WhatsApp', implode(' ', SeoHelper::featureList('en')));
    }

    public function test_it_never_shows_inside_the_apps(): void
    {
        $this->open();
        $this->withHeader('User-Agent', 'Mozilla/5.0 (Linux; Android 14) ListenApp/1.4 (Android)');
        app()->setLocale('en');
        // As the apps are today (no plans in them): no public page shows there at all.
        $this->getLocalizedRoute('seo.whatsapp')->assertRedirect();
        // And where the app shows the site's pages (plans "web"): still not this one.
        config(['services.android_app.plans' => 'web']);
        $this->getLocalizedRoute('seo.whatsapp')->assertRedirect();
        foreach (['home', 'agents-landing', 'seo.arabic-dialects'] as $route) {
            $html = (string) $this->getLocalizedRoute($route)->getContent();
            $this->assertDoesNotMatchRegularExpression('/whatsapp|واتساب/iu', $this->words($html), $route);
            $this->assertStringNotContainsString(SeoWhatsAppPage::SLUG, $html, $route);
            $this->assertStringNotContainsString('Can the agent answer WhatsApp?', $html, $route);
        }
        // Pricing shows in the app (plans "web"), with its footer: no row, no question, no link.
        $pricing = (string) $this->getLocalizedRoute('pricing')->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/whatsapp|واتساب/iu', $this->words($pricing));
        $this->assertStringNotContainsString(SeoWhatsAppPage::SLUG, $pricing);
    }

    public function test_each_change_refreshes_what_is_kept_and_tells_indexnow_once_from_the_live_site_only(): void
    {
        Http::fake(['api.indexnow.org/*' => Http::response('', 202)]);
        config(['listen.live_actions' => true]);
        // Never opened: nothing to do, and what is kept stays.
        Cache::put(SeoHelper::SITEMAP_CACHE, 'kept', 600);
        $this->artisan('seo:announce-whatsapp')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertSame('kept', Cache::get(SeoHelper::SITEMAP_CACHE));

        // Opened: the kept sitemap and page copies go, and the engines hear of the eight pages.
        $this->open();
        Cache::put(SeoHelper::SITEMAP_CACHE, 'kept', 600);
        Cache::store(PageCopies::STORE)->put('a-page', 'kept', 600);
        $this->artisan('seo:announce-whatsapp')->assertSuccessful();
        $this->assertNull(Cache::get(SeoHelper::SITEMAP_CACHE));
        $this->assertNull(Cache::store(PageCopies::STORE)->get('a-page'));
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $request): bool => in_array(SeoHelper::pageUrl(SeoWhatsAppPage::PAGE, 'ar'), $request['urlList'], true)
            && in_array(SeoHelper::pageUrl('home', 'en'), $request['urlList'], true)
            && in_array(SeoHelper::pageUrl('agents_landing', 'ar'), $request['urlList'], true)
            && in_array(SeoHelper::pageUrl('pricing', 'en'), $request['urlList'], true)
            && count($request['urlList']) === 8);
        $this->artisan('seo:announce-whatsapp')->assertSuccessful();
        Http::assertSentCount(1);

        // Closed by a key in the server's settings, which saves no setting: the same again, so
        // the engines see the page is gone.
        config(['services.whatsapp.signup_config_id' => '']);
        Cache::put(SeoHelper::SITEMAP_CACHE, 'kept', 600);
        $this->artisan('seo:announce-whatsapp')->assertSuccessful();
        $this->assertNull(Cache::get(SeoHelper::SITEMAP_CACHE));
        Http::assertSentCount(2);
        $this->artisan('seo:announce-whatsapp')->assertSuccessful();
        Http::assertSentCount(2);

        // Opened again: told again.
        config(['services.whatsapp.signup_config_id' => '884412093551207']);
        $this->artisan('seo:announce-whatsapp')->assertSuccessful();
        Http::assertSentCount(3);
    }

    public function test_staging_refreshes_what_is_kept_and_tells_no_one(): void
    {
        Http::fake(['api.indexnow.org/*' => Http::response('', 202)]);
        config(['listen.live_actions' => false]);
        $this->open();
        Cache::put(SeoHelper::SITEMAP_CACHE, 'kept', 600);
        $this->artisan('seo:announce-whatsapp')->assertSuccessful();
        $this->assertNull(Cache::get(SeoHelper::SITEMAP_CACHE));
        $this->assertSame(AnnounceWhatsAppPagesCommand::OPEN, Cache::get(AnnounceWhatsAppPagesCommand::STATE));
        Http::assertNothingSent();
    }

    public function test_indexnow_takes_a_list_of_this_sites_pages_only(): void
    {
        Http::fake(['api.indexnow.org/*' => Http::response('', 202)]);
        $this->artisan('seo:indexnow', ['--url' => ['https://elsewhere.example/page']])->assertFailed();
        Http::assertNothingSent();
        $this->artisan('seo:indexnow', ['--url' => [SeoHelper::pageUrl('pricing', 'en')]])->assertSuccessful();
        Http::assertSent(fn (HttpRequest $request): bool => $request['urlList'] === [SeoHelper::pageUrl('pricing', 'en')]);
    }
}
