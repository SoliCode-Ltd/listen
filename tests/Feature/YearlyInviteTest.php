<?php

namespace Tests\Feature;

use App\Models\BillingSubscription;
use App\Models\ManualPaymentRequest;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PlanChange;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\ManualPaymentService;
use App\Services\PlanAccessService;
use App\Support\YearlyInvite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The email inviting members to pay yearly goes to everyone on a paid plan they pay monthly, by
 * card or manual payment (never a yearly plan, a free trial, a plan given by the team, a pack or
 * an unpaid card renewal); its button opens their own plan, yearly, with their own way of paying.
 * Paying by manual payment monthly, the billing page offers yearly in one click. A manual yearly
 * payment for the same plan starts when the month already paid ends. Nothing is shown in the studio.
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

    public function test_everyone_paying_monthly_for_a_plan_is_invited_to_their_own_plan_yearly(): void
    {
        $once = YearlyInvite::offer($this->member(payments: 1));
        $this->assertNotNull($once, 'One payment is enough: everyone on a monthly plan.');
        $this->assertSame('starter', $once['plan']->slug);
        $this->assertSame(YearlyInvite::WAY_CARD, $once['way']);
        $this->assertSame(50, $once['percent']);
        $this->assertStringContainsString('billing_cycle=yearly', $once['url']);

        $this->assertNotNull(YearlyInvite::offer($this->member(subscription: ['ends_at' => now()->addDays(20)])), 'Asked to cancel: still on the plan.');
        $manual = YearlyInvite::offer($this->manualMember());
        $this->assertNotNull($manual, 'Paying by manual payment monthly.');
        $this->assertSame(YearlyInvite::WAY_MANUAL, $manual['way']);
        $this->assertNotNull(YearlyInvite::offer($this->manualMember(method: 'vodafone_cash')));
    }

    public function test_nobody_the_email_would_not_be_true_for_is_invited(): void
    {
        $this->assertNull(YearlyInvite::offer($this->member(price: 'price_starter_y')), 'Already yearly by card.');
        $this->assertNull(YearlyInvite::offer($this->manualMember(cycle: 'yearly')), 'Already yearly by manual payment.');
        $this->assertNull(YearlyInvite::offer($this->member(status: 'trialing', subscription: ['trial_ends_at' => now()->addDays(3)])), 'A free trial: nothing paid yet.');
        $this->assertNull(YearlyInvite::offer($this->member(status: 'past_due')), 'A card renewal still unpaid.');
        $this->assertNull(YearlyInvite::offer($this->manualMember(paid: false)), 'Given by the team: nothing paid.');
        $this->assertNull(YearlyInvite::offer(User::factory()->create()), 'No plan.');

        $ended = $this->manualMember();
        \App\Models\Subscription::query()->where('user_id', $ended->id)->update(['current_period_end' => now()->subDay()]);
        $this->assertNull(YearlyInvite::offer($ended), 'A month paid by hand that has ended.');

        $pack = Plan::create(['slug' => 'pack', 'name' => 'Pack', 'kind' => Plan::KIND_PACK, 'pack_days' => 30, 'price_cents' => 200,
            'monthly_chars' => 20000, 'is_active' => true, 'stripe_price_yearly' => 'price_pack_y']);
        $packMember = $this->manualMember();
        \App\Models\Subscription::query()->where('user_id', $packMember->id)->update(['plan_id' => $pack->id]);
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

    public function test_a_manual_yearly_payment_for_the_same_plan_starts_when_the_paid_month_ends_at_the_full_price(): void
    {
        $this->manualMethodsOn();
        $user = $this->manualMember();
        $paidUntil = \App\Models\Subscription::query()->where('user_id', $user->id)->latest('id')->value('current_period_end');

        $this->withoutMiddleware([
            \Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect::class,
            \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter::class,
            \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath::class,
            \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
        ])->actingAs($user)->withHeaders(['CF-IPCountry' => 'EG'])
            ->post($this->localizedRoute('billing.manual.confirm'), ['plan' => 'starter', 'billing_cycle' => 'yearly', 'payment_method' => 'instapay'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $request = ManualPaymentRequest::query()->where('user_id', $user->id)->where('billing_cycle', 'yearly')->sole();
        $yearly = (int) app(\App\Services\LocalizedPricingService::class)->egpPriceQuote($this->starter, 'yearly')['amount_minor'];
        $this->assertSame($yearly, (int) $request->expected_amount_minor, 'The full yearly price: nothing is taken off a renewal.');
        $this->assertArrayNotHasKey('upgrade', (array) $request->price_snapshot);

        app(ManualPaymentService::class)->approve($request, User::factory()->create(['is_admin' => true]));

        $row = \App\Models\Subscription::query()->where('user_id', $user->id)->latest('id')->first();
        $this->assertSame('starter', $row->plan->slug);
        $this->assertSame($paidUntil->copy()->addYear()->toDateTimeString(), $row->current_period_end->toDateTimeString(), 'The year starts when the paid month ends: no day lost.');
        $this->assertSame('yearly', app(\App\Services\Billing\PlanChanges::class)->currentCycle($user->fresh()));
        $this->assertNull(YearlyInvite::offer($user->fresh()), 'Now yearly: not invited again.');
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

    public function test_the_email_reaches_these_members_when_sent_and_reads_the_discount_set_then(): void
    {
        $card = $this->member(payments: 1);
        $manual = $this->manualMember();
        $this->member(price: 'price_starter_y');
        $this->manualMember(paid: false);
        $this->member(status: 'trialing', subscription: ['trial_ends_at' => now()->addDays(3)]);

        $content = app(\App\Services\Newsletter\YearlyInviteEmail::class)->content('https://listenai.studio');
        $this->assertSame(\App\Models\Newsletter::AUDIENCE_MONTHLY_CARD, $content['audience']);
        $this->assertNull($content['custom_emails'], 'No list fixed when the draft is saved.');
        $this->assertSame('https://listenai.studio/ar/billing?billing_cycle=yearly', $content['cta_url_ar']);
        $this->assertSame('https://listenai.studio/en/billing?billing_cycle=yearly', $content['cta_url_en']);
        $newsletter = \App\Models\Newsletter::create($content);

        // Who it reaches is worked out when it is sent: card and manual payment alike.
        $audience = app(\App\Services\Newsletter\NewsletterAudience::class);
        $emails = [];
        $audience->each($newsletter, function (array $recipient) use (&$emails): void {
            $emails[] = $recipient['email'];
        });
        sort($emails);
        $expected = [strtolower($card->email), strtolower($manual->email)];
        sort($expected);
        $this->assertSame($expected, $emails);
        $this->member();
        $this->assertSame(3, $audience->count($newsletter->fresh()), 'A member who joins a monthly plan later is included.');

        $renderer = app(\App\Services\Newsletter\NewsletterRenderer::class);
        foreach ([$card, $manual] as $who) {
            $recipient = ['email' => $who->email, 'name' => 'Sara Ali', 'user_id' => $who->id];
            $en = $renderer->text($newsletter, 'en', $recipient);
            $ar = $renderer->text($newsletter, 'ar', $recipient);
            $this->assertStringContainsString('Save 50% on Starter', $en);
            $this->assertStringContainsString('Thank you for being a Listen member. You pay for your Starter plan every month', $en);
            $this->assertStringContainsString('Paying by card:', $en);
            $this->assertStringContainsString('Paying by manual payment:', $en);
            $this->assertStringContainsString('so you lose no day', $en);
            $this->assertStringNotContainsString('{', $en.$ar);
            $this->assertStringContainsString('شكراً لأنك من أعضاء إسمع', $ar);
            $this->assertStringContainsString('بالدفع اليدوي', $ar);
            $this->assertSame(1, substr_count($en, 'Sara'), 'The greeting once.');
        }
        $this->assertSame('Pay yearly and save 50%', $renderer->subject($newsletter, 'en'));
        $this->assertSame('ادفع سنوياً ووفّر 50%', $renderer->subject($newsletter, 'ar'));

        // The yearly discount set in Billing when it is sent.
        SiteSetting::set('billing_yearly_discount_percentage', '20', 'billing');
        $recipient = ['email' => $card->email, 'name' => 'Sara Ali', 'user_id' => $card->id];
        $this->assertSame('Pay yearly and save 20%', $renderer->subject($newsletter, 'en'));
        $this->assertStringContainsString('Save 20% on Starter', $renderer->text($newsletter, 'en', $recipient));
        $this->assertStringContainsString('The same plan, paid once a year, for 20% less.', $renderer->html($newsletter, 'en', $recipient));
    }

    public function test_the_yearly_link_opens_the_members_own_plan_yearly_with_their_own_way_of_paying(): void
    {
        $this->manualMethodsOn();
        Plan::create([
            'slug' => 'creator', 'name' => 'Creator', 'price_cents' => 2200, 'monthly_chars' => 180000, 'is_active' => true,
            'stripe_price_monthly' => 'price_creator_m', 'stripe_price_yearly' => 'price_creator_y',
        ]);
        $open = fn (User $user) => $this->actingAs($user)->withHeaders(['CF-IPCountry' => 'EG'])->withoutMiddleware([
            \Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect::class,
            \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter::class,
            \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath::class,
        ])->get($this->localizedRoute('billing.page').'?billing_cycle=yearly')->assertOk()
            ->assertSee('<option value="starter" selected>', false)
            ->assertSee('<option value="yearly" selected>', false);

        // By card: the card, as always.
        $card = $this->member();
        $card->forceFill(['subscription_status_checked_at' => now()])->save();
        $open($card)->assertSee('const initialPaymentMethod = "";', false)
            ->assertSee('value="stripe" checked', false);

        // By manual payment: their own way, so the year follows the month already paid.
        $open($this->manualMember())->assertSee('const initialPaymentMethod = "instapay";', false);
        $open($this->manualMember(method: 'vodafone_cash'))->assertSee('const initialPaymentMethod = "vodafone_cash";', false);
    }

}
