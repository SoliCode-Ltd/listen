<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\PlanAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Google Ads counts a sign-up when its tag sees the address of the free demo page, "/ar/demo" or
 * "/en/demo" to the letter, and the campaigns bid on that count. The page is gone (December 2026):
 * the dashboard tells the ads tag of the same visit (App\Support\SeoHelper::freeArrivalForAds).
 */
class AdsSignUpCountTest extends TestCase
{
    use RefreshDatabase;

    private const APP = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/125.0 Mobile Safari/537.36 ListenApp/1.0 (Android)';

    private function tags(string $analytics = 'G-TEST1', string $ads = 'AW-123456'): void
    {
        SiteSetting::set('google_analytics_id', $analytics);
        SiteSetting::set('google_tag_id', $ads);
    }

    private function dashboard(User $member, string $locale = 'ar', string $browser = 'Mozilla/5.0 Chrome/131.0'): string
    {
        $this->actingAs($member);
        app()->setLocale($locale);

        return (string) $this->withHeader('User-Agent', $browser)->getLocalizedRoute('dashboard')->assertOk()->getContent();
    }

    /** What the page hands the ads tag: null when it hands it nothing. */
    private function told(string $page): ?array
    {
        if (preg_match("/gtag\('event', 'page_view', JSON\.parse\('(.*?)'\)\)/", $page, $found) !== 1) {
            return null;
        }

        return json_decode((string) json_decode('"'.$found[1].'"'), true);
    }

    public function test_a_free_members_arrival_is_counted_at_the_old_address_in_their_language(): void
    {
        $this->tags();
        $member = User::factory()->create();

        foreach (['ar', 'en'] as $locale) {
            $page = $this->dashboard($member, $locale);

            // No query and no "#": the account's rule asks for this address to the letter. Analytics is not told.
            $this->assertSame(['send_to' => ['AW-123456'], 'page_location' => 'http://localhost/'.$locale.'/demo'], $this->told($page));
            $this->assertLessThan(strpos($page, "gtag('event', 'page_view'"), strpos($page, "gtag('config', 'AW-123456')"), 'The tag is set up first.');
        }
    }

    public function test_the_tag_may_be_pasted_whole_instead(): void
    {
        SiteSetting::set('google_tag_head_code', "<script async src=\"https://www.googletagmanager.com/gtag/js?id=AW-777\"></script>\n<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag('js',new Date());gtag('config','AW-777');</script>");

        $this->assertSame(['AW-777'], $this->told($this->dashboard(User::factory()->create()))['send_to'] ?? null);
    }

    public function test_nobody_else_is_counted(): void
    {
        $this->tags();
        $paid = User::factory()->create();
        $plan = Plan::factory()->create(['slug' => 'pro', 'price_cents' => 2200, 'is_active' => true]);
        app(PlanAccessService::class)->assignPlan($paid, $plan);

        $this->assertNull($this->told($this->dashboard($paid)), 'A member with a plan never landed on the demo page.');
        $this->assertNull($this->told($this->dashboard(User::factory()->create(['is_admin' => true]))), 'Nor did an admin.');
        $this->assertNull($this->told($this->dashboard(User::factory()->create(), 'ar', self::APP)), 'The apps carry no ads tag.');
    }

    public function test_without_an_ads_tag_nothing_is_added(): void
    {
        $this->tags('G-TEST1', '');

        $page = $this->dashboard(User::factory()->create());
        $this->assertStringContainsString('G-TEST1', $page);
        $this->assertStringNotContainsString('listen_ads_arrival', $page);
    }
}
