<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\User;
use App\Support\DemoOffer;
use App\Support\FreeAllowance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A free member's studio shows the Starter plan's offer under a free voice just made, by itself:
 * there while Starter has an offer running, gone when it ends. Its words are that offer and
 * its last day, and its button opens the checkout for Starter. Never inside the apps.
 */
class DemoOfferTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        Plan::query()->update(['is_active' => false]);
        Plan::factory()->free()->create(['monthly_chars' => 10000, 'voice_tier' => 'standard']);
        foreach (['basic' => 400, 'starter' => 900, 'creator' => 2200] as $slug => $cents) {
            $plan = Plan::query()->firstOrNew(['slug' => $slug]);
            $plan->forceFill(array_merge(Plan::factory()->raw(), [
                'slug' => $slug, 'name' => ucfirst($slug), 'kind' => Plan::KIND_SUBSCRIPTION, 'is_active' => true,
                'price_cents' => $cents, 'monthly_chars' => $cents * 100, 'discount_percentage' => null, 'discount_ends_at' => null,
            ]))->save();
        }
        // The studio of a member on the free characters.
        SiteSetting::set(FreeAllowance::NEW_MEMBERS_KEY, '0');
        $this->member = User::factory()->create(['email_verified_at' => now(), 'ai_consent_at' => now()]);
    }

    protected function tearDown(): void
    {
        app()->setLocale('en');

        parent::tearDown();
    }

    public function test_no_offer_running_shows_nothing(): void
    {
        $this->assertNull(DemoOffer::current());
        $this->studio('en')->assertDontSee('id="freeOffer"', false)->assertDontSee('Like the voice?');
    }

    public function test_starters_offer_shows_under_the_result_with_its_last_day_and_a_button_to_its_checkout(): void
    {
        $this->travelTo('2026-11-12 10:00:00');
        $this->offer(['basic'], 25, '2026-11-16 00:00:00');
        $this->offer(['starter', 'creator'], 50, '2026-11-16 00:00:00');

        $checkout = route('billing.page', ['plan' => 'starter', 'billing_cycle' => 'monthly']);
        $this->assertStringEndsWith('/billing?plan=starter&billing_cycle=monthly', $checkout);
        $html = (string) $this->studio('en')
            ->assertSee('Like the voice?')
            ->assertSee('Subscribe now and get <b>50% off your first month</b>. The offer ends 15 November.', false)
            ->assertSee('<a class="free-note-go is-main" href="'.e($checkout).'">Get the offer</a>', false)
            ->getContent();
        // Hidden as the page opens: the script shows it under a voice just made.
        $this->assertMatchesRegularExpression('/id="freeOffer"[^>]*\shidden/', $html);
        $this->assertStringContainsString('freeOffer.hidden = !job?.just_made;', $html);

        $this->studio('ar')
            ->assertSee('أعجبك الصوت؟')
            ->assertSee('اشترك الآن واحصل على <b>خصم 50% على أول شهر</b>. ينتهي العرض 15 نوفمبر.', false)
            ->assertSee('احصل على الخصم');
    }

    public function test_an_offer_with_no_end_date_says_no_last_day(): void
    {
        $this->offer(['starter'], 30);

        $this->studio('en')->assertSee('Subscribe now and get <b>30% off your first month</b>.', false)->assertDontSee('The offer ends');
    }

    public function test_an_offer_on_other_plans_only_shows_nothing_as_the_button_opens_starter(): void
    {
        $this->offer(['basic', 'creator'], 50);

        $this->assertNull(DemoOffer::current());
        $this->studio('en')->assertDontSee('Like the voice?');
    }

    public function test_pressing_download_shows_why_a_plan_is_needed_with_the_offer_and_a_button_to_starters_checkout(): void
    {
        $this->offer(['starter'], 50);
        $checkout = e(route('billing.page', ['plan' => 'starter', 'billing_cycle' => 'monthly']));

        // The player hands "download" to the note on the page; the note waits hidden, in the offer's place.
        $this->studio('en')
            ->assertSee("dataset.downloadNotice = 'freeDownload'", false)
            ->assertSee('id="freeDownload"', false)
            ->assertSee('data-replaces="freeOffer"', false)
            ->assertSee('Downloading is part of every plan')
            ->assertSee('Subscribe with <b>50% off your first month</b> and download your voice right away.', false)
            ->assertSee('<a class="free-note-go is-main" href="'.$checkout.'">Subscribe and download</a>', false);

        $this->studio('ar')
            ->assertSee('التحميل متاح مع أي باقة')
            ->assertSee('اشترك الآن مع <b>خصم 50% على أول شهر</b>.', false)
            ->assertSee('اشترك وحمّل');
    }

    public function test_with_no_offer_running_the_download_note_names_no_discount(): void
    {
        $this->studio('en')
            ->assertSee('id="freeDownload"', false)
            ->assertSee('Subscribe and download your voice right away.')
            ->assertDontSee('% off');

        // Starter not on sale: the button opens the cheapest plan's checkout instead.
        Plan::query()->where('slug', 'starter')->update(['is_active' => false]);
        $this->studio('en')->assertSee('href="'.e(route('billing.page', ['plan' => 'basic', 'billing_cycle' => 'monthly'])).'">Subscribe and download</a>', false);
    }

    public function test_it_goes_by_itself_when_the_offer_ends(): void
    {
        $this->travelTo('2026-11-12 10:00:00');
        $this->offer(['starter'], 50, '2026-11-13 00:00:00');
        $this->studio('en')->assertSee('Like the voice?');

        $this->travelTo('2026-11-13 00:00:01');
        $this->studio('en')->assertDontSee('Like the voice?');
    }

    public function test_the_apps_never_show_it(): void
    {
        $this->offer(['starter'], 50);

        foreach (['Mozilla/5.0 (Linux; Android 14) ListenApp/1.4.0 (Android)', 'Mozilla/5.0 (iPhone) ListenApp/1.2.0 (iOS)'] as $app) {
            $this->withHeader('User-Agent', $app)->studio('en')
                ->assertDontSee('id="freeOffer"', false)->assertDontSee('id="freeDownload"', false)
                ->assertDontSee('% off')->assertDontSee('/billing?plan=', false);
        }
    }

    private function studio(string $locale): \Illuminate\Testing\TestResponse
    {
        app()->setLocale($locale);

        return $this->actingAs($this->member)->getLocalizedRoute('dashboard')->assertOk();
    }

    /**
     * @param  array<int, string>  $slugs
     */
    private function offer(array $slugs, int $percent, ?string $until = null): void
    {
        Plan::query()->whereIn('slug', $slugs)->update(['discount_percentage' => $percent, 'discount_ends_at' => $until, 'discount_duration' => Plan::DISCOUNT_FIRST_PAYMENT]);
    }
}
