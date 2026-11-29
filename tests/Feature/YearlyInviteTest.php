<?php

namespace Tests\Feature;

use App\Models\BillingSubscription;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PlanChange;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\PlanAccessService;
use App\Support\YearlyInvite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The studio's invitation to pay yearly: only for members who pay monthly by card and have
 * paid at least twice, never on a trial, a plan set to end, an unpaid renewal, a waiting plan
 * change, or once closed. Paying by hand monthly, the billing page offers yearly in one click.
 */
class YearlyInviteTest extends TestCase
{
    use RefreshDatabase;

    private Plan $starter;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-29 10:00:00', 'UTC'));
        SiteSetting::set('billing_yearly_discount_percentage', '50', 'billing');
        Plan::create(['slug' => 'free', 'name' => 'Free', 'price_cents' => 0, 'monthly_chars' => 5000, 'is_active' => true]);
        $this->starter = Plan::create([
            'slug' => 'starter', 'name' => 'Starter', 'price_cents' => 900, 'monthly_chars' => 90000, 'is_active' => true,
            'stripe_price_monthly' => 'price_starter_m', 'stripe_price_yearly' => 'price_starter_y',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function member(string $price = 'price_starter_m', string $status = 'active', int $payments = 2, array $subscription = []): User
    {
        $user = User::factory()->create();
        $user->forceFill(['stripe_id' => 'cus_'.$user->id])->save();
        app(PlanAccessService::class)->assignPlan($user, $this->starter, 'active', now()->addDays(20), now()->subDays(10));
        $row = BillingSubscription::query()->create($subscription + [
            'user_id' => $user->id, 'type' => 'default', 'stripe_id' => 'sub_'.$user->id, 'stripe_status' => $status,
            'stripe_price' => $price, 'quantity' => 1,
        ]);
        $row->items()->create(['stripe_id' => 'si_'.$user->id, 'stripe_product' => 'prod_x', 'stripe_price' => $price, 'quantity' => 1]);
        for ($i = 0; $i < $payments; $i++) {
            Payment::query()->create([
                'user_id' => $user->id, 'reference' => 'charge:ch_'.$user->id.'_'.$i, 'method' => Payment::METHOD_CARD,
                'amount_minor' => 900, 'currency' => 'USD', 'paid_at' => now()->subMonths($i),
            ]);
        }

        return $user->fresh();
    }

    public function test_a_monthly_card_member_who_paid_twice_is_invited_to_their_own_plan_yearly(): void
    {
        $offer = YearlyInvite::offer($this->member());

        $this->assertNotNull($offer);
        $this->assertSame('starter', $offer['plan']->slug);
        $this->assertSame(50, $offer['percent']);
        $this->assertSame(6, $offer['months']);
        $this->assertStringContainsString('plan=starter', $offer['url']);
        $this->assertStringContainsString('billing_cycle=yearly', $offer['url']);
    }

    public function test_nobody_else_is_invited(): void
    {
        $this->assertNull(YearlyInvite::offer($this->member(payments: 1)), 'Paid once only.');
        $this->assertNull(YearlyInvite::offer($this->member(price: 'price_starter_y')), 'Already yearly.');
        $this->assertNull(YearlyInvite::offer($this->member(status: 'trialing', subscription: ['trial_ends_at' => now()->addDays(3)])), 'On a trial.');
        $this->assertNull(YearlyInvite::offer($this->member(status: 'past_due')), 'Renewal unpaid.');
        $this->assertNull(YearlyInvite::offer($this->member(subscription: ['ends_at' => now()->addDays(20)])), 'Set to end.');

        $refunded = $this->member();
        Payment::query()->where('user_id', $refunded->id)->limit(1)->update(['refunded_minor' => 900]);
        $this->assertNull(YearlyInvite::offer($refunded), 'One of the two payments was refunded.');

        $changing = $this->member();
        PlanChange::query()->create([
            'user_id' => $changing->id, 'from_plan_id' => $this->starter->id, 'to_plan_id' => $this->starter->id,
            'billing_cycle' => 'monthly', 'source' => PlanChange::SOURCE_CARD, 'status' => PlanChange::STATUS_SCHEDULED,
            'starts_at' => now()->addDays(20),
        ]);
        $this->assertNull(YearlyInvite::offer($changing), 'A plan change waits.');

        SiteSetting::set('billing_yearly_discount_percentage', '0', 'billing');
        $this->assertNull(YearlyInvite::offer($this->member()), 'No yearly saving to offer.');
    }

    public function test_the_studio_shows_it_and_no_thanks_closes_it_for_good(): void
    {
        $user = $this->member();
        $this->actingAs($user);

        $html = view('components.yearly-invite')->render();
        $this->assertStringContainsString('Save 6 months by paying yearly', $html);
        $this->assertStringContainsString('You pay for Starter every month.', $html);
        $this->assertStringContainsString('billing_cycle=yearly', $html);

        $this->withoutMiddleware(\App\Http\Middleware\SyncSubscriptionStatus::class)
            ->postJson(route('dashboard.yearly-invite.dismiss'))->assertOk();
        $this->assertNotNull($user->fresh()->yearly_invite_dismissed_at);
        $this->actingAs($user->fresh());
        $this->assertStringNotContainsString('yearlyInvite', view('components.yearly-invite')->render());
    }

    public function test_it_reads_in_arabic(): void
    {
        $this->actingAs($this->member());
        app()->setLocale('ar');

        $html = view('components.yearly-invite')->render();
        $this->assertStringContainsString('وفّر 6 أشهر مع الدفع السنوي', $html);
        $this->assertStringContainsString('التحويل إلى سنوي', $html);
        $this->assertStringContainsString('لا، شكراً', $html);
    }

    public function test_paying_by_hand_monthly_the_billing_page_offers_yearly_in_one_click(): void
    {
        $this->manualMethodsOn();
        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            $this->actingAs(User::factory()->create(['subscription_status_checked_at' => now()]))
                ->withHeaders(['CF-IPCountry' => 'EG'])
                ->getLocalizedRoute('billing.page')->assertOk()
                ->assertSee('id="manualYearlyNudge" hidden', false)
                ->assertSee(__('ui.billing.manual_yearly_nudge_button', [], $locale))
                ->assertSee('"manual_yearly_nudge":'.json_encode(__('ui.billing.manual_yearly_nudge', [], $locale), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT), false)
                ->assertSee("cycleSelect.value = 'yearly';", false);
        }
    }

    public function test_the_pay_by_hand_page_names_the_real_yearly_saving(): void
    {
        $this->manualMethodsOn();
        foreach (['en' => 'Yearly (save 50%)', 'ar' => 'سنوي (توفير 50%)'] as $locale => $label) {
            app()->setLocale($locale);
            $this->withoutMiddleware([
                \Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect::class,
                \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter::class,
                \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath::class,
            ])->actingAs(User::factory()->create(['subscription_status_checked_at' => now()]))->withHeaders(['CF-IPCountry' => 'EG'])
                ->get($this->localizedRoute('billing.manual.instructions').'?plan=starter&billing_cycle=yearly&payment_method=instapay')
                ->assertOk()->assertSee($label)->assertDontSee('save 20%')->assertDontSee('توفير 20%');
        }
    }

    private function manualMethodsOn(): void
    {
        SiteSetting::set('manual_instapay_enabled', '1', 'billing');
        SiteSetting::set('manual_instapay_number', '0123456789', 'billing');
        SiteSetting::set('manual_vodafone_cash_enabled', '1', 'billing');
        SiteSetting::set('manual_vodafone_cash_number', '01098765432', 'billing');
        SiteSetting::set('pricing_exchange_rate_EGP', '52.35', 'billing');
        config(['services.stripe.key' => 'pk_test_fake', 'services.stripe.secret' => 'sk_test_fake']);
    }

    public function test_the_email_goes_to_the_same_members_and_names_their_own_plan(): void
    {
        $invited = $this->member();
        $paidOnce = $this->member(payments: 1);
        $email = app(\App\Services\Newsletter\YearlyInviteEmail::class);

        $recipients = $email->recipients();
        $this->assertSame([$invited->id], $recipients->pluck('id')->all());
        $this->assertNotContains($paidOnce->id, $recipients->pluck('id')->all());

        $content = $email->content($recipients, 'https://listenai.studio');
        $this->assertSame(\App\Models\Newsletter::AUDIENCE_CUSTOM, $content['audience']);
        $this->assertSame(strtolower($invited->email), $content['custom_emails']);
        $this->assertSame('https://listenai.studio/ar/billing?billing_cycle=yearly', $content['cta_url_ar']);

        $newsletter = new \App\Models\Newsletter($content);
        $renderer = app(\App\Services\Newsletter\NewsletterRenderer::class);
        $recipient = ['email' => $invited->email, 'name' => 'Sara Ali', 'user_id' => $invited->id];
        // The subject is sent as it is (never filled in per member): no placeholder in it.
        $this->assertSame('Pay yearly and save 6 months', $renderer->subject($newsletter, 'en'));
        $this->assertSame('ادفع سنوياً ووفّر 6 أشهر', $renderer->subject($newsletter, 'ar'));
        $this->assertStringNotContainsString('{', $content['preheader_en'].$content['preheader_ar']);
        $text = $renderer->text($newsletter, 'en', $recipient);
        $this->assertStringContainsString('Save 6 months on Starter', $text);
        $this->assertStringContainsString('a full year for the price of 6 months', $text);
        $this->assertStringNotContainsString('{plan}', $text);
        $this->assertStringContainsString('وفّر 6 أشهر على باقة', $renderer->text($newsletter, 'ar', $recipient));
    }

    public function test_a_yearly_link_with_no_plan_opens_the_members_own_plan_yearly(): void
    {
        config(['services.stripe.key' => 'pk_test_fake', 'services.stripe.secret' => 'sk_test_fake']);
        Plan::create([
            'slug' => 'creator', 'name' => 'Creator', 'price_cents' => 2200, 'monthly_chars' => 180000, 'is_active' => true,
            'stripe_price_monthly' => 'price_creator_m', 'stripe_price_yearly' => 'price_creator_y',
        ]);
        $user = $this->member();
        $user->forceFill(['subscription_status_checked_at' => now()])->save();

        $this->actingAs($user)->withoutMiddleware([
            \Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect::class,
            \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter::class,
            \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath::class,
        ])->get($this->localizedRoute('billing.page').'?billing_cycle=yearly')->assertOk()
            ->assertSee('<option value="starter" selected>', false)
            ->assertSee('<option value="yearly" selected>', false);
    }

    public function test_closing_it_needs_a_signed_in_member(): void
    {
        $this->post(route('dashboard.yearly-invite.dismiss'))->assertRedirect();
    }
}
