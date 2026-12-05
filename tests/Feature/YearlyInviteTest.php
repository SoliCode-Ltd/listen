<?php

namespace Tests\Feature;

use App\Models\BillingSubscription;
use App\Models\ManualPaymentRequest;
use App\Models\Newsletter;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\StripePricePlans;
use App\Services\Newsletter\NewsletterAudience;
use App\Services\Newsletter\NewsletterRenderer;
use App\Services\Newsletter\YearlyInviteEmail;
use App\Services\PlanAccessService;
use App\Support\YearlyInvite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\TestCase;

/**
 * The email inviting members to pay yearly goes only to members with a card subscription in
 * Stripe on a monthly price: never a plan paid by manual payment or assigned by the team, a
 * yearly plan, a free trial, a pack or an unpaid card renewal. Its button opens their own plan,
 * yearly. Paying by manual payment monthly, the billing page offers yearly in one click.
 * Nothing is shown in the studio.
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

    public function test_the_studio_shows_nothing(): void
    {
        $this->assertFileDoesNotExist(resource_path('views/components/yearly-invite.blade.php'));
        $this->assertStringNotContainsString('yearly-invite', file_get_contents(resource_path('views/dashboard.blade.php')));
    }

    /** A member who pays by manual payment: Starter, approved for this billing cycle. */
    private function manualMember(string $cycle = 'monthly', string $method = 'instapay', bool $paid = true): User
    {
        $user = User::factory()->create(['subscription_status_checked_at' => now()]);
        $row = app(PlanAccessService::class)->assignPlan($user, $this->starter, 'active', now()->addDays(20), now()->subDays(10));
        $row->forceFill(['billing_payment_state' => 'manual_override'])->save();
        if ($paid) {
            ManualPaymentRequest::query()->create([
                'user_id' => $user->id, 'plan_id' => $this->starter->id, 'billing_cycle' => $cycle,
                'payment_method' => $method, 'expected_amount_minor' => 45000, 'currency' => 'EGP',
                'country_code' => 'EG', 'status' => ManualPaymentRequest::STATUS_APPROVED,
                'approved_subscription_id' => $row->id, 'submitted_at' => now()->subDays(10), 'reviewed_at' => now()->subDays(10),
            ]);
        }

        return $user->fresh();
    }

    public function test_every_member_paying_monthly_by_card_is_invited_to_their_own_plan_yearly(): void
    {
        $once = YearlyInvite::offer($this->member(payments: 1));
        $this->assertNotNull($once, 'One payment is enough: everyone on a monthly plan.');
        $this->assertSame('starter', $once['plan']->slug);
        $this->assertSame(YearlyInvite::WAY_CARD, $once['way']);
        $this->assertSame(50, $once['percent']);
        $this->assertStringContainsString('billing_cycle=yearly', $once['url']);

        $this->assertNotNull(YearlyInvite::offer($this->member(subscription: ['ends_at' => now()->addDays(20)])), 'Asked to cancel: still on the plan.');
    }

    // ── Plans sold with a standing offer ("$12.86 less 30% every month") ────────

    public function test_under_a_standing_offer_the_email_names_what_a_year_really_saves(): void
    {
        // $12.86 less 30% for as long as they stay subscribed: members pay $9.00 a month. A year
        // at 50% off $12.86 is $77.16, which is 28% less than twelve times $9.00, not 50%.
        $this->standingOffer();
        $this->assertSame(900, $this->starter->fresh()->getSoldPriceCents());
        $this->assertSame(28, Plan::yearlySavingPercent());

        $member = $this->member();
        $offer = YearlyInvite::offer($member);
        $this->assertNotNull($offer, 'A member who holds the standing offer is invited.');
        $this->assertSame(28, $offer['percent']);

        $newsletter = Newsletter::create(app(YearlyInviteEmail::class)->content('https://listenai.studio'));
        $renderer = app(NewsletterRenderer::class);
        $recipient = ['email' => $member->email, 'name' => 'Sara Ali', 'user_id' => $member->id];
        $en = $renderer->text($newsletter, 'en', $recipient);
        $ar = $renderer->text($newsletter, 'ar', $recipient);
        $this->assertSame('Pay yearly and save 28%', $renderer->subject($newsletter, 'en'));
        $this->assertSame('ادفع سنوياً ووفّر 28%', $renderer->subject($newsletter, 'ar'));
        $this->assertStringContainsString('Save 28% on Starter', $en);
        $this->assertStringContainsString('28% less: compared with paying every month.', $en);
        $this->assertStringContainsString('أقل بـ28%: مقارنةً بالدفع الشهري.', $ar);
        $this->assertStringNotContainsString('50%', $en.$ar, 'Never the yearly discount itself: it is off a price they do not pay.');
        $this->assertStringNotContainsString('6 months', $en);
        $this->assertStringNotContainsString('6 أشهر', $ar);
    }

    public function test_a_member_on_an_older_price_is_invited_when_they_pay_what_the_saving_counts_on(): void
    {
        $this->standingOffer();
        // The price the plan had before: $9.00 a month, the same as the new price less its offer.
        app(StripePricePlans::class)->rememberPlanPrice($this->starter, 'price_starter_old', 'monthly');
        Cache::put('yearly_invite:price:price_starter_old', ['amount' => 900, 'currency' => 'usd'], 600);
        $this->assertSame(28, YearlyInvite::offer($this->member(price: 'price_starter_old'))['percent'] ?? null);

        // An even older, lower price: a year would save them less than the email says.
        app(StripePricePlans::class)->rememberPlanPrice($this->starter, 'price_starter_older', 'monthly');
        Cache::put('yearly_invite:price:price_starter_older', ['amount' => 700, 'currency' => 'usd'], 600);
        $this->assertNull(YearlyInvite::offer($this->member(price: 'price_starter_older')));
    }

    public function test_the_saving_stays_true_after_the_standing_offer_ends(): void
    {
        $this->standingOffer();
        $member = $this->member();

        // The offer ran out on its date: those who bought under it still pay $9.00, and new
        // buyers pay $12.86. 28% less is true for the first and understated for the second.
        $this->starter->forceFill(['discount_ends_at' => now()->subDay()])->save();
        $this->assertFalse($this->starter->fresh()->hasStandingOffer());
        $this->assertSame(28, Plan::yearlySavingPercent());
        $this->assertSame(28, YearlyInvite::offer($member->fresh())['percent'] ?? null);

        // The offer cleared from the plan: what its holders pay is no longer known, so nobody
        // on that price is told a saving.
        $this->starter->forceFill(['discount_percentage' => 0, 'discount_ends_at' => null])->save();
        $this->assertSame(50, Plan::yearlySavingPercent());
        $this->assertNull(YearlyInvite::offer($member->fresh()), 'The offer was cleared, on the same price.');

        // A new price since then: nobody on it holds that offer.
        $this->starter->forceFill(['price_cents' => 1500])->save();
        $this->assertSame(50, YearlyInvite::offer($member->fresh())['percent'] ?? null);
    }

    public function test_with_no_standing_offer_the_saving_is_the_yearly_discount_itself(): void
    {
        $this->assertSame(50, Plan::yearlySavingPercent());
        SiteSetting::set('billing_yearly_discount_percentage', '0', 'billing');
        $this->assertSame(0, Plan::yearlySavingPercent());
        $this->assertNull(YearlyInvite::offer($this->member()));
    }

    /** Starter as on live: $12.86 less 30% for as long as the buyer stays subscribed, the list kept by the price tool. */
    private function standingOffer(): void
    {
        $this->starter->forceFill(['price_cents' => 1286, 'discount_percentage' => 30,
            'discount_duration' => Plan::DISCOUNT_FOREVER, 'discount_ends_at' => now()->addDays(5)])->save();
        SiteSetting::set(Plan::PRICE_OFFER_MAIN_PRICES, json_encode(['starter' => 1286]), 'billing');
    }

    public function test_nobody_without_a_monthly_card_subscription_in_stripe_is_invited(): void
    {
        $this->assertNull(YearlyInvite::offer($this->manualMember()), 'Paid by manual payment (InstaPay).');
        $this->assertNull(YearlyInvite::offer($this->manualMember(method: 'vodafone_cash')), 'Paid by manual payment (Vodafone Cash).');
        $this->assertNull(YearlyInvite::offer($this->manualMember(paid: false)), 'Assigned by the team.');
        // An older monthly price whose amount cannot be read from Stripe: left out, never guessed.
        app(StripePricePlans::class)->rememberPlanPrice($this->starter, 'price_starter_old_m', 'monthly');
        config(['cashier.secret' => null]);
        $this->assertNull(YearlyInvite::offer($this->member(price: 'price_starter_old_m')), 'An older price not read from Stripe.');
        Cache::put('yearly_invite:price:price_starter_old_m', ['amount' => 700, 'currency' => 'usd'], 60);
        $this->assertNull(YearlyInvite::offer($this->member(price: 'price_starter_old_m')), 'An older price lower than today\'s ($7 against $9).');
        Cache::put('yearly_invite:price:price_starter_old_m', ['amount' => 900, 'currency' => 'usd'], 60);
        $this->assertNotNull(YearlyInvite::offer($this->member(price: 'price_starter_old_m')), 'An older price at today\'s amount.');
        $this->assertNull(YearlyInvite::offer($this->member(price: 'price_starter_y')), 'Already yearly by card.');
        $this->assertNull(YearlyInvite::offer($this->manualMember(cycle: 'yearly')), 'Already yearly by manual payment.');
        $this->assertNull(YearlyInvite::offer($this->member(status: 'trialing', subscription: ['trial_ends_at' => now()->addDays(3)])), 'A free trial: nothing paid yet.');
        $this->assertNull(YearlyInvite::offer($this->member(status: 'past_due')), 'A card renewal still unpaid.');
        $this->assertNull(YearlyInvite::offer($this->manualMember(paid: false)), 'Given by the team: nothing paid.');
        $this->assertNull(YearlyInvite::offer(User::factory()->create()), 'No plan.');

        $ended = $this->manualMember();
        Subscription::query()->where('user_id', $ended->id)->update(['current_period_end' => now()->subDay()]);
        $this->assertNull(YearlyInvite::offer($ended), 'A month paid by hand that has ended.');

        $pack = Plan::create(['slug' => 'pack', 'name' => 'Pack', 'kind' => Plan::KIND_PACK, 'pack_days' => 30, 'price_cents' => 200,
            'monthly_chars' => 20000, 'is_active' => true, 'stripe_price_yearly' => 'price_pack_y']);
        $packMember = $this->manualMember();
        Subscription::query()->where('user_id', $packMember->id)->update(['plan_id' => $pack->id]);
        ManualPaymentRequest::query()->where('user_id', $packMember->id)->update(['plan_id' => $pack->id]);
        $this->assertNull(YearlyInvite::offer($packMember), 'A pack.');

        $this->starter->forceFill(['stripe_price_yearly' => null])->save();
        $this->assertNull(YearlyInvite::offer($this->member()), 'No yearly price to switch to.');
        $this->starter->forceFill(['stripe_price_yearly' => 'price_starter_y', 'is_active' => false])->save();
        $this->assertNull(YearlyInvite::offer($this->member()), 'A plan no longer on sale.');
        $this->starter->forceFill(['is_active' => true])->save();

        SiteSetting::set('billing_yearly_discount_percentage', '0', 'billing');
        $this->assertNull(YearlyInvite::offer($this->member()), 'No yearly saving to offer.');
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
                LocaleSessionRedirect::class,
                LaravelLocalizationRedirectFilter::class,
                LaravelLocalizationViewPath::class,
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

    public function test_the_email_reaches_these_members_when_sent_and_reads_the_discount_set_then(): void
    {
        $card = $this->member(payments: 1);
        $manual = $this->manualMember();
        $this->member(price: 'price_starter_y');
        $this->manualMember(paid: false);
        $this->member(status: 'trialing', subscription: ['trial_ends_at' => now()->addDays(3)]);

        $content = app(YearlyInviteEmail::class)->content('https://listenai.studio');
        $this->assertSame(Newsletter::AUDIENCE_MONTHLY_CARD, $content['audience']);
        $this->assertNull($content['custom_emails'], 'No list fixed when the draft is saved.');
        $this->assertSame('https://listenai.studio/ar/billing?billing_cycle=yearly', $content['cta_url_ar']);
        $this->assertSame('https://listenai.studio/en/billing?billing_cycle=yearly', $content['cta_url_en']);
        $newsletter = Newsletter::create($content);

        // Who it reaches is worked out when it is sent.
        $audience = app(NewsletterAudience::class);
        $emails = [];
        $audience->each($newsletter, function (array $recipient) use (&$emails): void {
            $emails[] = $recipient['email'];
        });
        $this->assertSame([strtolower($card->email)], $emails, 'Card members only: never manual payments or plans assigned by the team.');
        $this->member();
        $this->assertSame(2, $audience->count($newsletter->fresh()), 'A member who starts a monthly card plan later is included.');
        $newsletter->forceFill(['excluded_emails' => $card->email])->save();
        $this->assertSame(1, $audience->count($newsletter->fresh()), 'A member the owner leaves out by hand is not reached.');

        $renderer = app(NewsletterRenderer::class);
        foreach ([$card] as $who) {
            $recipient = ['email' => $who->email, 'name' => 'Sara Ali', 'user_id' => $who->id];
            $en = $renderer->text($newsletter, 'en', $recipient);
            $ar = $renderer->text($newsletter, 'ar', $recipient);
            $this->assertStringContainsString('Save 6 months on Starter', $en);
            $this->assertStringContainsString('Thank you for staying with Listen. You pay for your Starter plan every month', $en);
            $this->assertStringContainsString('50% less: a full year for the price of 6 months.', $en);
            $this->assertStringContainsString("The yearly price, less whatever you haven't used of this month's credits.", $en);
            $this->assertStringContainsString('وفّر 6 أشهر على باقة', $ar);
            $this->assertStringContainsString('أقل بـ50%: سنة كاملة بسعر 6 أشهر.', $ar);
            $this->assertStringContainsString('ما الذي تدفعه اليوم', $ar);
            $this->assertStringNotContainsString('{', $en.$ar);
            $this->assertStringNotContainsString('manual payment', $en, 'No talk of ways of paying.');
            $this->assertStringNotContainsString('بالبطاقة', $ar);
            $this->assertStringContainsString('شكراً لبقائك مع إسمع', $ar);
            $this->assertSame(1, substr_count($en, 'Sara'), 'The greeting once.');
        }
        $this->assertSame('Pay yearly and save 6 months', $renderer->subject($newsletter, 'en'));
        $this->assertSame('ادفع سنوياً ووفّر 6 أشهر', $renderer->subject($newsletter, 'ar'));

        // The yearly discount set in Billing when it is sent.
        SiteSetting::set('billing_yearly_discount_percentage', '20', 'billing');
        $recipient = ['email' => $card->email, 'name' => 'Sara Ali', 'user_id' => $card->id];
        // 20% is not a whole number of months: the percentage, and nothing about months.
        $this->assertSame('Pay yearly and save 20%', $renderer->subject($newsletter, 'en'));
        $twenty = $renderer->text($newsletter, 'en', $recipient);
        $this->assertStringContainsString('Save 20% on Starter', $twenty);
        $this->assertStringContainsString('20% less: compared with paying every month.', $twenty);
        $this->assertStringNotContainsString('months', $twenty);
        $this->assertStringContainsString('أقل بـ20%: مقارنةً بالدفع الشهري.', $renderer->text($newsletter, 'ar', $recipient));
        $this->assertStringContainsString('The same plan, paid once a year, for 20% less.', $renderer->html($newsletter, 'en', $recipient));
        // 25%: three months saved, a year for the price of nine.
        SiteSetting::set('billing_yearly_discount_percentage', '25', 'billing');
        $this->assertSame('ادفع سنوياً ووفّر 3 أشهر', $renderer->subject($newsletter, 'ar'));
        $this->assertStringContainsString('25% less: a full year for the price of 9 months.', $renderer->text($newsletter, 'en', $recipient));
    }

    public function test_the_yearly_link_opens_the_members_own_plan_yearly_by_card(): void
    {
        $this->manualMethodsOn();
        Plan::create([
            'slug' => 'creator', 'name' => 'Creator', 'price_cents' => 2200, 'monthly_chars' => 180000, 'is_active' => true,
            'stripe_price_monthly' => 'price_creator_m', 'stripe_price_yearly' => 'price_creator_y',
        ]);
        $open = fn (User $user) => $this->actingAs($user)->withHeaders(['CF-IPCountry' => 'EG'])->withoutMiddleware([
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
        ])->get($this->localizedRoute('billing.page').'?billing_cycle=yearly')->assertOk()
            ->assertSee('<option value="starter" selected>', false)
            ->assertSee('<option value="yearly" selected>', false);

        $card = $this->member();
        $card->forceFill(['subscription_status_checked_at' => now()])->save();
        $open($card)->assertSee('value="stripe" checked', false);
    }
}
