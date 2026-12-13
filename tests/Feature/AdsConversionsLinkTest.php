<?php

namespace Tests\Feature;

use App\Filament\Resources\ExpenseResource\Pages\ListExpenses;
use App\Models\AdsPurchase;
use App\Models\BillingTrial;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\Billing\PurchaseAdsConversionExport;
use App\Services\Billing\TrialAdsConversionExport;
use App\Support\Billing\AdsConversionsLink;
use App\Support\Billing\AdSpendFeed;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The Google Ads account fetches the paid sales that came from an ad click by
 * itself, every day, from two secret addresses (App\Support\Billing\AdsConversionsLink,
 * GET /api/ads-conversions/{secret}/purchases.csv and /trials.csv): the same two
 * files the admin's "Export … for Google Ads" buttons download.
 */
class AdsConversionsLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 12:00:00');
        config(['app.url' => 'https://example.test']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A card sale, a payment by hand, a paid trial, and the same from a member where the consent rules for ads apply. */
    private function sales(): void
    {
        $plan = Plan::factory()->create();
        $member = User::factory()->create(['country_code' => 'EG']);
        $european = User::factory()->create(['country_code' => 'DE']);

        AdsPurchase::query()->create(['user_id' => $member->id, 'source' => AdsPurchase::SOURCE_CARD, 'reference' => 'invoice:in_1', 'gclid' => 'Cj0-card',
            'value_minor' => 2200, 'currency' => 'USD', 'purchased_at' => Carbon::parse('2026-11-28 09:30:00', 'UTC')]);
        AdsPurchase::query()->create(['user_id' => $member->id, 'source' => AdsPurchase::SOURCE_MANUAL, 'reference' => 'manual:1', 'gclid' => 'Cj0-manual',
            'value_minor' => 99500, 'currency' => 'EGP', 'purchased_at' => Carbon::parse('2026-11-29 10:00:00', 'UTC')]);
        AdsPurchase::query()->create(['user_id' => $european->id, 'source' => AdsPurchase::SOURCE_CARD, 'reference' => 'invoice:in_de', 'gclid' => 'Cj0-card-europe',
            'value_minor' => 2200, 'currency' => 'USD', 'purchased_at' => Carbon::parse('2026-11-30 10:00:00', 'UTC')]);
        // Older than the 90 days the file holds.
        AdsPurchase::query()->create(['user_id' => $member->id, 'source' => AdsPurchase::SOURCE_CARD, 'reference' => 'invoice:in_old', 'gclid' => 'Cj0-card-old',
            'value_minor' => 900, 'currency' => 'USD', 'purchased_at' => now()->subDays(95)]);

        foreach ([[$member, 'Cj0-trial'], [$european, 'Cj0-trial-europe']] as [$user, $gclid]) {
            BillingTrial::query()->create(['user_id' => $user->id, 'plan_id' => $plan->id, 'status' => BillingTrial::STATUS_PAID, 'gclid' => $gclid,
                'amount_cents' => 2200, 'amount_paid_cents' => 2200, 'paid_at' => Carbon::parse('2026-12-01 08:00:00', 'UTC')]);
        }
    }

    private function path(string $token, string $file): string
    {
        return '/api/ads-conversions/'.$token.'/'.$file.'.csv';
    }

    public function test_the_right_address_gives_the_same_purchases_file_as_the_admins_button(): void
    {
        $this->sales();
        $csv = app(PurchaseAdsConversionExport::class)->csv();
        $this->assertSame(
            "\"Google Click ID\",\"Conversion Name\",\"Conversion Time\",\"Conversion Value\",\"Conversion Currency\"\n"
            ."Cj0-card,\"Card purchase (server)\",\"2026-11-28 09:30:00+00:00\",22.00,USD\n"
            ."Cj0-manual,\"Manual purchase\",\"2026-11-29 10:00:00+00:00\",995.00,EGP\n",
            $csv,
        );

        $response = $this->get($this->path(AdsConversionsLink::token(), 'purchases'))->assertOk();
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));

        $this->assertSame($csv, $response->getContent());
        $this->assertStringNotContainsString('europe', $response->getContent());
        $this->assertStringNotContainsString('Cj0-card-old', $response->getContent());
        $this->assertStringNotContainsString('Cj0-trial', $response->getContent());
        $this->assertFetchedAsAFileNobodyKeeps($response);
    }

    public function test_the_right_address_gives_the_same_paid_trials_file_as_the_admins_button(): void
    {
        $this->sales();
        $csv = app(TrialAdsConversionExport::class)->csv();
        $this->assertSame(
            "\"Google Click ID\",\"Conversion Name\",\"Conversion Time\",\"Conversion Value\",\"Conversion Currency\"\n"
            ."Cj0-trial,\"Trial converted\",\"2026-12-01 08:00:00+00:00\",22.00,USD\n",
            $csv,
        );

        $response = $this->get($this->path(AdsConversionsLink::token(), 'trials'))->assertOk();

        $this->assertSame($csv, $response->getContent());
        $this->assertStringNotContainsString('europe', $response->getContent());
        $this->assertFetchedAsAFileNobodyKeeps($response);
    }

    public function test_the_file_follows_the_conversion_names_in_the_settings(): void
    {
        $this->sales();
        SiteSetting::set('google_ads_manual_purchase_conversion_name', 'InstaPay sale', 'seo');
        SiteSetting::set('google_ads_trial_paid_conversion_name', 'Trial paid', 'seo');
        $token = AdsConversionsLink::token();

        $this->assertStringContainsString('Cj0-manual,"InstaPay sale",', $this->get($this->path($token, 'purchases'))->assertOk()->getContent());
        $this->assertStringContainsString('Cj0-trial,"Trial paid",', $this->get($this->path($token, 'trials'))->assertOk()->getContent());
    }

    public function test_a_wrong_address_is_not_found_and_says_nothing(): void
    {
        $this->sales();
        $token = AdsConversionsLink::token();

        $wrong = [
            $this->path('wrong', 'purchases'),
            $this->path('wrong', 'trials'),
            $this->path(substr($token, 0, 47), 'purchases'),
            $this->path($token.'x', 'trials'),
            // The secret of the advertising cost is another one.
            $this->path(AdSpendFeed::token(), 'purchases'),
        ];
        foreach ($wrong as $path) {
            $response = $this->get($path)->assertNotFound();
            $this->assertSame('', $response->getContent(), $path);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->assertSame([], $response->headers->getCookies());
        }

        // No secret in the address, another file, or another way of asking.
        $this->get('/api/ads-conversions/purchases.csv')->assertNotFound();
        $this->get('/api/ads-conversions//purchases.csv')->assertNotFound();
        $this->get('/api/ads-conversions/'.$token.'/members.csv')->assertNotFound();
        $this->get('/api/ads-conversions/'.$token)->assertNotFound();
        $this->post($this->path($token, 'purchases'))->assertStatus(405);
        $this->get('/api/ads-conversions/purchases.csv?token='.$token)->assertNotFound();
    }

    public function test_nothing_answers_until_an_admin_has_asked_for_the_links(): void
    {
        $this->sales();

        $this->get($this->path('anything', 'purchases'))->assertNotFound();
        $this->get($this->path('anything', 'trials'))->assertNotFound();
        $this->get($this->path(' ', 'purchases'))->assertNotFound();
        $this->get('/api/ads-conversions/%20/trials.csv')->assertNotFound();

        // Asking did not make a secret.
        $this->assertNull(SiteSetting::query()->where('key', AdsConversionsLink::TOKEN_SETTING)->value('value'));
        $this->assertFalse(AdsConversionsLink::accepts(''));
        $this->assertFalse(AdsConversionsLink::accepts(null));
    }

    public function test_the_secret_is_its_own_stays_the_same_and_a_new_one_ends_the_old_links(): void
    {
        $this->sales();
        $token = AdsConversionsLink::token();
        $this->assertSame(48, strlen($token));
        $this->assertSame($token, AdsConversionsLink::token(), 'the same secret each time it is asked for');
        $this->assertNotSame(AdSpendFeed::token(), $token);
        $this->assertSame('https://example.test/api/ads-conversions/'.$token.'/purchases.csv', AdsConversionsLink::url(AdsConversionsLink::PURCHASES));
        $this->assertSame('https://example.test/api/ads-conversions/'.$token.'/trials.csv', AdsConversionsLink::url(AdsConversionsLink::TRIALS));
        $this->get($this->path($token, 'purchases'))->assertOk();
        $this->get($this->path($token, 'trials'))->assertOk();

        $new = AdsConversionsLink::renewToken();

        $this->assertNotSame($token, $new);
        $this->get($this->path($token, 'purchases'))->assertNotFound();
        $this->get($this->path($token, 'trials'))->assertNotFound();
        $this->assertSame(app(PurchaseAdsConversionExport::class)->csv(), $this->get($this->path($new, 'purchases'))->assertOk()->getContent());
        $this->assertSame(app(TrialAdsConversionExport::class)->csv(), $this->get($this->path($new, 'trials'))->assertOk()->getContent());
        // The advertising cost's own secret was not touched.
        $this->assertTrue(AdSpendFeed::accepts(AdSpendFeed::token()));
    }

    public function test_the_addresses_are_asked_for_without_a_session_and_not_too_often(): void
    {
        foreach (['api.ads-conversions.purchases', 'api.ads-conversions.trials'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertSame(['GET', 'HEAD'], $route->methods());
            $middleware = $route->gatherMiddleware();
            $this->assertContains('api', $middleware);
            // Counted by itself: the other addresses asked from the same place do not use it up.
            $this->assertContains('throttle:30,1,ads-conversions', $middleware);
            $this->assertNotContains('web', $middleware);
        }

        // A member's browser is given nothing more than anyone else.
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->get($this->path('wrong', 'purchases'))->assertNotFound();

        // The thirty-first wrong guess of a minute is turned away before it is looked at.
        $this->app['auth']->forgetGuards();
        $token = AdsConversionsLink::token();
        for ($i = 0; $i < 30; $i++) {
            $this->get($this->path('guess'.$i, 'trials'))->assertNotFound();
        }
        $this->get($this->path($token, 'trials'))->assertStatus(429);
        $this->get($this->path($token, 'purchases'))->assertStatus(429);
        // Neither does it use up the advertising cost's turn.
        $this->postJson('/api/ad-spend', [], ['X-Ad-Spend-Token' => 'wrong'])->assertStatus(403);
    }

    public function test_each_fetch_is_noted_so_the_admin_sees_the_schedule_running(): void
    {
        $this->assertSame([], AdsConversionsLink::lastFetched());
        $token = AdsConversionsLink::token();

        $this->get($this->path('wrong', 'purchases'))->assertNotFound();
        $this->assertSame([], AdsConversionsLink::lastFetched());

        $this->get($this->path($token, 'purchases'))->assertOk();
        Carbon::setTestNow('2026-12-11 03:00:00');
        $this->get($this->path($token, 'trials'))->assertOk();

        $this->assertEqualsCanonicalizing(
            ['purchases' => '2026-12-10T12:00:00+00:00', 'trials' => '2026-12-11T03:00:00+00:00'],
            AdsConversionsLink::lastFetched(),
        );
    }

    public function test_the_admin_shows_the_two_links_how_to_use_them_and_makes_new_ones(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $page = Livewire::test(ListExpenses::class)->assertActionVisible('adsConversionsLinks');
        // Looking at the page makes no secret: opening the links does.
        $this->assertNull(SiteSetting::query()->where('key', AdsConversionsLink::TOKEN_SETTING)->value('value'));

        $page->mountAction('adsConversionsLinks');
        $token = (string) SiteSetting::query()->where('key', AdsConversionsLink::TOKEN_SETTING)->value('value');
        $this->assertSame(48, strlen($token));
        $page->assertSchemaStateSet([
            'purchases' => 'https://example.test/api/ads-conversions/'.$token.'/purchases.csv',
            'trials' => 'https://example.test/api/ads-conversions/'.$token.'/trials.csv',
        ])
            ->assertMountedActionModalSee('Open Goals, Conversions, Uploads, then Schedules.')
            ->assertMountedActionModalSee('choose HTTPS as the source')
            ->assertMountedActionModalSee('Set it to run every day')
            ->assertMountedActionModalSee('No names or emails: only the click id, the conversion name, the time, the amount and the currency')
            ->assertMountedActionModalSee('Google skips a row it already has')
            ->assertMountedActionModalSee('Not fetched yet.');

        $this->get($this->path($token, 'purchases'))->assertOk();
        Livewire::test(ListExpenses::class)->mountAction('adsConversionsLinks')
            ->assertMountedActionModalSee('Last fetched')
            ->assertMountedActionModalSee('10 December 2026, 12:00 UTC');

        Livewire::test(ListExpenses::class)
            ->callAction([TestAction::make('adsConversionsLinks'), TestAction::make('renewAdsConversionsLinks')])
            ->assertNotified('New links were made. Open this again and put the new addresses in the Google Ads schedules.');
        $new = (string) SiteSetting::query()->where('key', AdsConversionsLink::TOKEN_SETTING)->value('value');
        $this->assertNotSame($token, $new);
        $this->get($this->path($token, 'purchases'))->assertNotFound();
        $this->get($this->path($new, 'purchases'))->assertOk();
    }

    public function test_the_links_are_shown_to_an_admin_alone(): void
    {
        $token = AdsConversionsLink::token();

        $this->get('/admin/spending')->assertRedirect();
        $this->actingAs(User::factory()->create());
        $this->get('/admin/spending')->assertForbidden()->assertDontSee($token)->assertDontSee('ads-conversions');

        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->get('/admin/spending')->assertOk()->assertSee('Google Ads sales links')->assertDontSee($token);
    }

    private function assertFetchedAsAFileNobodyKeeps($response): void
    {
        $response->assertHeader('Content-Type', 'text/csv; charset=utf-8');
        $response->assertHeader('X-Robots-Tag', 'noindex');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('public', (string) $response->headers->get('Cache-Control'));
        $response->assertHeaderMissing('Set-Cookie');
        $this->assertSame([], $response->headers->getCookies());
    }
}
