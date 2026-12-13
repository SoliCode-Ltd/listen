<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\SiteSetting;
use App\Support\Agents\AgentAccess;
use App\Support\InApp\InApp;
use App\Support\PageDefinitionsMemo;
use App\Support\SeoHelper;
use App\Support\SeoSettingDefaults;
use App\Support\SeoWhatsAppPage;
use App\Support\WhatsApp\WhatsAppAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Once;
use Tests\TestCase;

/**
 * The site's page list (SeoHelper::pageDefinitions) is built once per web request and kept only
 * for that request: every change shows on the next request, and a change made inside a request
 * shows on the next read in it. WhatsApp's mentions come and go exactly as before.
 */
class PageDefinitionsMemoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Plan::query()->update(['is_active' => false]);
        foreach ([['starter', 1900, false], ['pro', 4500, true], ['business', 9900, true]] as [$slug, $cents, $agents]) {
            $plan = Plan::query()->firstWhere('slug', $slug) ?? Plan::factory()->create(['slug' => $slug]);
            $plan->forceFill(['name_en' => ucfirst($slug), 'price_cents' => $cents, 'voice_tier' => 'hd', 'monthly_chars' => 500000,
                'is_active' => true, 'agents_enabled' => $agents, 'agent_concurrent_calls' => 5])->save();
        }
    }

    private function openWhatsApp(): void
    {
        config([
            'services.whatsapp.app_secret' => 'test-app-secret',
            'services.whatsapp.app_id' => '1219472326999392',
            'services.whatsapp.signup_config_id' => '884412093551207',
        ]);
        SiteSetting::set('whatsapp_audience', WhatsAppAccess::MEMBERS, WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
    }

    private function whatsAppIndexable(): bool
    {
        return (bool) (SeoHelper::pageDefinitions()[SeoWhatsAppPage::PAGE]['indexable'] ?? false);
    }

    private function home(): string
    {
        app()->setLocale('en');

        return (string) $this->getLocalizedRoute('home')->assertOk()->getContent();
    }

    private function homeLinksWhatsApp(string $html): bool
    {
        return str_contains($html, '/'.SeoWhatsAppPage::SLUG.'"');
    }

    /** Queries on the plans table while $read runs. */
    private function planQueries(callable $read): int
    {
        $count = 0;
        DB::listen(function ($query) use (&$count): void {
            if (str_contains($query->sql, '"plans"') || str_contains($query->sql, '`plans`')) {
                $count++;
            }
        });
        $read();
        DB::flushQueryLog();

        return $count;
    }

    public function test_one_request_builds_the_list_once(): void
    {
        $counts = [];
        Route::get('/__page-list-test', function () use (&$counts) {
            foreach (range(1, 3) as $i) {
                $counts[] = $this->planQueries(fn () => SeoHelper::pageDefinitions());
            }

            return 'ok';
        });
        $this->get('/__page-list-test')->assertOk();

        $this->assertGreaterThan(0, $counts[0]);
        $this->assertSame([0, 0], [$counts[1], $counts[2]]);
    }

    public function test_outside_a_request_the_list_is_built_every_time(): void
    {
        // As a command, a scheduled task or a queue job reads it: no route, nothing kept.
        $this->assertGreaterThan(0, $this->planQueries(fn () => SeoHelper::pageDefinitions()));
        $this->assertGreaterThan(0, $this->planQueries(fn () => SeoHelper::pageDefinitions()));

        $this->openWhatsApp();
        $this->assertTrue($this->whatsAppIndexable());
        Plan::query()->update(['agents_enabled' => false]);
        Once::flush();
        $this->assertFalse($this->whatsAppIndexable());
    }

    public function test_whatsapp_comes_and_goes_between_requests_in_one_test(): void
    {
        $this->assertFalse($this->homeLinksWhatsApp($this->home()));

        $this->openWhatsApp();
        $this->assertTrue($this->homeLinksWhatsApp($this->home()));
        $this->assertTrue($this->whatsAppIndexable());

        // Closed by "Who can use it".
        SiteSetting::set('whatsapp_audience', WhatsAppAccess::ADMINS, WhatsAppAccess::GROUP);
        $this->assertFalse($this->homeLinksWhatsApp($this->home()));
        $this->assertStringNotContainsStringIgnoringCase('whatsapp', (string) $this->get('/llms.txt')->getContent());
        $this->assertFalse($this->whatsAppIndexable());

        // Open again, then closed by a missing sign-up key in the server settings.
        $this->openWhatsApp();
        $this->assertTrue($this->homeLinksWhatsApp($this->home()));
        config(['services.whatsapp.signup_config_id' => '']);
        $this->assertFalse($this->homeLinksWhatsApp($this->home()));
        // Read straight after a request, as the sitemap and llms.txt checks do.
        $this->assertFalse($this->whatsAppIndexable());
        config(['services.whatsapp.signup_config_id' => '884412093551207']);
        $this->assertTrue($this->whatsAppIndexable());
        $this->assertTrue($this->homeLinksWhatsApp($this->home()));

        // Inside the app it is never mentioned (the sign-in page's footer); the next browser request mentions it again.
        app()->setLocale('en');
        $inApp = (string) $this->withUnencryptedCookie(InApp::COOKIE, InApp::COOKIE_ANDROID)->getLocalizedRoute('login')->assertOk()->getContent();
        $this->assertStringNotContainsString('/'.SeoWhatsAppPage::SLUG.'"', $inApp);
        $this->unencryptedCookies = [];
        $browser = (string) $this->getLocalizedRoute('login')->assertOk()->getContent();
        $this->assertStringContainsString('/'.SeoWhatsAppPage::SLUG.'"', $browser);
    }

    public function test_a_plan_taken_off_sale_between_requests_shows_on_the_next_one(): void
    {
        $this->openWhatsApp();
        $this->assertTrue($this->homeLinksWhatsApp($this->home()));

        foreach (['pro', 'business'] as $slug) {
            Plan::query()->firstWhere('slug', $slug)->forceFill(['is_active' => false])->save();
        }
        Once::flush();
        $this->assertFalse($this->homeLinksWhatsApp($this->home()));
        $this->getLocalizedRoute('seo.whatsapp')->assertNotFound();

        Plan::query()->firstWhere('slug', 'business')->forceFill(['is_active' => true])->save();
        Once::flush();
        $this->assertTrue($this->homeLinksWhatsApp($this->home()));

        // A change with no model events (a mass update) shows on the next request too.
        Plan::query()->update(['agents_enabled' => false]);
        Once::flush();
        $this->assertFalse($this->homeLinksWhatsApp($this->home()));
    }

    public function test_a_read_straight_after_a_request_builds_the_list_again(): void
    {
        // The list kept for a request goes once the request has been answered (RequestHandled).
        // The changes below fire no events and leave the key as it was, so only that throws
        // the list away before the next read.
        $this->openWhatsApp();
        $this->assertTrue($this->homeLinksWhatsApp($this->home()));
        $this->assertTrue((bool) SeoHelper::pageDefinitions()['agents_landing']['indexable']);
        $this->assertTrue($this->whatsAppIndexable());

        // No plan with agents left, by a mass update (no model events).
        $this->home();
        Plan::query()->update(['agents_enabled' => false]);
        Once::flush();
        $this->assertFalse($this->whatsAppIndexable());

        // A setting changed in the database and the cache directly (no model events, nothing forgotten).
        $this->home();
        DB::table('site_settings')->updateOrInsert(['key' => 'agents_audience'],
            ['value' => AgentAccess::AUDIENCE_PREVIEW, 'group' => 'agents']);
        Cache::put('site_setting.agents_audience', AgentAccess::AUDIENCE_PREVIEW, 60);
        $this->assertFalse((bool) SeoHelper::pageDefinitions()['agents_landing']['indexable']);
    }

    public function test_a_change_inside_a_request_shows_on_the_next_read_in_it(): void
    {
        $seen = [];
        Route::get('/__page-list-change', function () use (&$seen) {
            $indexable = fn (): bool => (bool) SeoHelper::pageDefinitions()['agents_landing']['indexable'];
            $seen[] = $indexable();
            // A setting saved, as the admin's settings pages do.
            SiteSetting::set('agents_audience', AgentAccess::AUDIENCE_PREVIEW, 'agents');
            $seen[] = $indexable();
            // A setting deleted without a model (SeoSettingDefaults::forget).
            SeoSettingDefaults::forget('agents_audience');
            $seen[] = $indexable();
            // The server settings changed inside the request.
            $seen[] = $this->whatsAppIndexable();
            $this->openWhatsApp();
            $seen[] = $this->whatsAppIndexable();
            config(['services.whatsapp.app_secret' => '']);
            $seen[] = $this->whatsAppIndexable();
            config(['services.whatsapp.app_secret' => 'test-app-secret']);
            $seen[] = $this->whatsAppIndexable();
            // A plan saved: no plan with agents left.
            foreach (['pro', 'business'] as $slug) {
                Plan::query()->firstWhere('slug', $slug)->forceFill(['agents_enabled' => false])->save();
            }
            Once::flush();
            $seen[] = $this->whatsAppIndexable();
            Plan::query()->firstWhere('slug', 'business')->forceFill(['agents_enabled' => true])->save();
            Once::flush();
            $seen[] = $this->whatsAppIndexable();

            return 'ok';
        });
        $this->get('/__page-list-change')->assertOk();

        $this->assertSame([true, false, true, false, true, false, true, false, true], $seen);
    }

    public function test_a_queue_job_starts_without_the_list(): void
    {
        Route::get('/__page-list-job', function () {
            SeoHelper::pageDefinitions();
            $this->assertTrue(app()->resolved(PageDefinitionsMemo::class));
            // What the queue worker does between jobs.
            app()->forgetScopedInstances();

            return (string) $this->planQueries(fn () => SeoHelper::pageDefinitions());
        });
        $this->assertGreaterThan(0, (int) $this->get('/__page-list-job')->assertOk()->getContent());
    }
}
