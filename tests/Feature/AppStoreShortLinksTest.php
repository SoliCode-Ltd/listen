<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** /ios, /iphone and /android send a visitor to the app's page on its store. */
class AppStoreShortLinksTest extends TestCase
{
    use RefreshDatabase;

    public function test_ios_and_iphone_lead_to_the_app_store(): void
    {
        foreach (['/ios', '/iphone'] as $path) {
            $this->get($path)
                ->assertStatus(302)
                ->assertRedirect('https://apps.apple.com/app/id6840875093')
                ->assertHeader('Cache-Control', 'no-store, private');
        }
    }

    public function test_android_leads_to_google_play(): void
    {
        $this->get('/android')
            ->assertStatus(302)
            ->assertRedirect('https://play.google.com/store/apps/details?id=studio.listenai.app');
    }

    public function test_the_links_follow_the_configured_store_addresses(): void
    {
        config(['services.ios_app.store_url' => 'https://apps.apple.com/app/id1', 'services.android_app.store_url' => 'https://play.google.com/store/apps/details?id=x']);

        $this->get('/ios')->assertRedirect('https://apps.apple.com/app/id1');
        $this->get('/android')->assertRedirect('https://play.google.com/store/apps/details?id=x');
    }

    public function test_the_links_start_no_session_and_set_no_cookie(): void
    {
        $response = $this->get('/ios?utm_source=instagram');

        $response->assertRedirect('https://apps.apple.com/app/id6840875093');
        $this->assertSame([], $response->headers->getCookies());
    }
}
