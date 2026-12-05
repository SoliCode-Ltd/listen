<?php

namespace Tests\Feature;

use App\Filament\Resources\CancelOfferResource\Pages\ListCancelOffers;
use App\Filament\Widgets\CancelOfferStats;
use App\Models\BillingSubscription;
use App\Models\CancelOffer;
use App\Models\Plan;
use App\Models\PlanChange;
use App\Models\SiteSetting;
use App\Models\SubscriptionCancellation;
use App\Models\User;
use App\Services\Billing\CancelOffers;
use App\Services\PlanAccessService;
use App\Services\Referral\ReferralQualificationService;
use App\Support\FreeAllowance;
use Filament\Facades\Filament;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

/**
 * The one offer a member sees when they press "Cancel subscription" (CancelOffers): 30% off
 * the next renewal, to stay. Who sees it, what taking it does at Stripe, and that cancelling
 * all the same goes on as it always did.
 */
class CancelOfferTest extends TestCase
{
    use RefreshDatabase;

    private Plan $creator;

    private CancelOfferStripeFake $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:00', 'UTC'));

        config([
            'services.stripe.key' => 'pk_test_fake',
            'services.stripe.secret' => 'sk_test_fake',
            'cashier.key' => 'pk_test_fake',
            'cashier.secret' => 'sk_test_fake',
        ]);
        SiteSetting::set('pricing_forced_country_code', 'US', 'billing');

        Plan::create([
            'slug' => 'free', 'name' => 'Free', 'price_cents' => 0, 'monthly_chars' => 10000,
            'monthly_minutes' => 10, 'monthly_requests' => 60, 'max_chars_per_request' => 1200, 'is_active' => true,
        ]);
        Plan::create([
            'slug' => 'starter', 'name' => 'Starter', 'price_cents' => 900, 'monthly_chars' => 90000,
            'monthly_minutes' => 100, 'monthly_requests' => 1000, 'max_chars_per_request' => 3000, 'is_active' => true,
            'stripe_price_monthly' => 'price_starter_m', 'stripe_price_yearly' => 'price_starter_y',
        ]);
        $this->creator = Plan::create([
            'slug' => 'creator', 'name' => 'Creator', 'name_ar' => 'مُبدع', 'price_cents' => 2200, 'monthly_chars' => 270000,
            'monthly_minutes' => 300, 'monthly_requests' => 3000, 'max_chars_per_request' => 5000, 'is_active' => true,
            'stripe_price_monthly' => 'price_creator_m', 'stripe_price_yearly' => 'price_creator_y',
        ]);

        $referrals = Mockery::mock(ReferralQualificationService::class);
        $referrals->shouldReceive('evaluate')->andReturnNull();
        $referrals->shouldReceive('isFirstPaidPlanTransition')->andReturnFalse();
        $this->app->instance(ReferralQualificationService::class, $referrals);

        $this->stripe = new CancelOfferStripeFake(
            Carbon::parse('2026-11-20 08:00:00', 'UTC')->getTimestamp(),
            Carbon::parse('2026-12-20 08:00:00', 'UTC')->getTimestamp(),
        );
        ApiRequestor::setHttpClient($this->stripe);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        Carbon::setTestNow();
        app()->setLocale('en');
        Mockery::close();

        parent::tearDown();
    }

    // ── Who sees the offer ───────────────────────────────────────────────────

    public function test_a_member_paying_monthly_sees_the_offer_first_with_the_real_prices(): void
    {
        $member = $this->member();

        $page = $this->page($member)->assertOk();
        // The plan, then the price: what the month cost (struck through), what it costs now.
        $page->assertSeeInOrder(['Keep your Creator plan', '<s><bdi>$22.00</bdi></s><strong><bdi>$15.40</bdi></strong>'], false)
            ->assertSee('30% off your next month. Nothing is charged today.')
            // Staying on the plan, next to cancelling.
            ->assertSeeInOrder(['Creator', 'If you cancel', 'Voice minutes', '300 min'])
            ->assertSee('Keep my plan with 30% off')
            ->assertSee('Cancel anyway')
            // The reason step waits behind it, with a way back.
            ->assertSee('id="cancelForm" data-cx-step="reason" hidden', false)
            ->assertSee('id="cancelBackBtn"', false);

        // Looking changes nothing at Stripe.
        $this->assertSame([], $this->stripe->writes());
        $this->assertSame(0, CancelOffer::query()->count());
    }

    public function test_the_comparison_lists_only_what_the_plan_has_and_the_free_plan_has_not(): void
    {
        $offers = app(CancelOffers::class);
        $free = Plan::query()->where('slug', 'free')->firstOrFail();
        $this->creator->update(['commercial_use_allowed' => true]);

        $rows = $offers->keeps($this->creator, $free, 'en');

        $this->assertGreaterThanOrEqual(2, count($rows));
        $this->assertContains(['label' => 'Commercial use', 'stay' => 'Allowed', 'leave' => 'Personal only'], $rows);
        $this->assertLessThanOrEqual(5, count($rows));
        $this->assertSame(['label' => 'Voice minutes', 'stay' => '300 min'], Arr::only($rows[0], ['label', 'stay']));
        foreach ($rows as $row) {
            $this->assertNotSame('', $row['label']);
            // A line that reads the same on the free plan is no reason to stay.
            $this->assertNotSame($row['stay'], $row['leave']);
        }

        // The page shows those lines, each plan's side as the pricing page words it.
        $page = $this->page($this->member())->assertOk();
        foreach ($rows as $row) {
            $page->assertSeeInOrder([$row['label'], $row['stay'], $row['leave'] ?? 'Lost on 20 Dec']);
        }

        // No free plan to fall to: nothing of the plan is kept.
        foreach ($offers->keeps($this->creator, null, 'en') as $row) {
            $this->assertNull($row['leave']);
        }
        $this->assertSame([], $offers->keeps(null, $free, 'en'));
        $this->assertCount(1, $offers->keeps($this->creator, $free, 'en', 1));
        $this->assertSame('دقائق الصوت', $offers->keeps($this->creator, $free, 'ar')[0]['label']);
    }

    public function test_a_free_plan_with_no_monthly_minutes_is_shown_as_having_none(): void
    {
        // The free plan is the demo only: cancelling leaves no minutes at all.
        SiteSetting::set(FreeAllowance::NEW_MEMBERS_KEY, '0', 'billing');
        $free = Plan::query()->where('slug', 'free')->firstOrFail();

        $rows = app(CancelOffers::class)->keeps($this->creator, $free, 'en');

        $this->assertSame(['label' => 'Voice minutes', 'stay' => '300 min', 'leave' => null], $rows[0]);
        $this->page($this->member())->assertOk()
            ->assertSeeInOrder(['Voice minutes', '300 min', 'Lost on 20 Dec']);
    }

    public function test_the_offer_reads_right_in_arabic(): void
    {
        app()->setLocale('ar');

        $this->page($this->member())->assertOk()
            ->assertSeeInOrder(['احتفظ بخطة مُبدع', '<s><bdi>$22.00</bdi></s><strong><bdi>$15.40</bdi></strong>'], false)
            ->assertSee('خصم 30% على شهرك القادم. لن يُخصم منك أي مبلغ اليوم.')
            ->assertSee('إذا ألغيت')
            ->assertSee('أبقِ اشتراكي بخصم 30%')
            ->assertSee('إلغاء على أي حال');
    }

    #[DataProvider('membersWithoutAnOffer')]
    public function test_other_members_get_the_dialog_as_it_always_was(array $state, array $row = []): void
    {
        $member = $this->member($state, $row);

        $this->assertNull(app(CancelOffers::class)->termsFor($member));
        $this->accept($member)->assertStatus(409)->assertJson(['ok' => false, 'gone' => true, 'message' => 'This offer is no longer available.']);
        $this->assertSame([], $this->stripe->writes());
        $this->assertSame(0, CancelOffer::query()->count());
    }

    public static function membersWithoutAnOffer(): array
    {
        return [
            'yearly billing (already half price)' => [['interval' => 'year', 'unit_amount' => 13200]],
            'a free trial not paid yet' => [['status' => 'trialing'], ['stripe_status' => 'trialing', 'trial_ends_at' => '2026-12-09 08:00:00']],
            'a renewal still unpaid' => [['status' => 'past_due'], ['stripe_status' => 'past_due']],
            'already set to end' => [['cancel_at_period_end' => true], ['ends_at' => '2026-12-20 08:00:00']],
            'a discount on it already' => [['discounts' => ['di_offer']]],
            'a welcome offer still running' => [['discounts' => [self::discount('di_welcome', ['id' => 'listen_creator_discount_20_m3', 'percent_off' => 20, 'duration' => 'repeating', 'duration_in_months' => 3])]]],
            'a discount the team gave, for good' => [['discounts' => [self::discount('di_team', ['id' => 'team_gift', 'percent_off' => 30, 'duration' => 'forever', 'metadata' => []])]]],
            'a standing offer beside another discount' => [['discounts' => [self::discount('di_standing'), self::discount('di_team', ['id' => 'team_gift', 'metadata' => []])]]],
            'a lower plan booked through a schedule' => [['schedule' => 'sub_sched_1']],
            'renewal collection paused' => [['pause_collection' => ['behavior' => 'void']]],
        ];
    }

    public function test_a_member_whose_page_has_no_offer_sees_the_reason_step_alone(): void
    {
        $page = $this->page($this->member(['interval' => 'year', 'unit_amount' => 13200]))->assertOk();

        $page->assertDontSee('id="cancelOfferTitle"', false)
            ->assertDontSee('id="cancelBackBtn"', false)
            ->assertSee('id="cancelForm" data-cx-step="reason">', false)
            ->assertSee('Why are you cancelling?');
    }

    public function test_a_lower_plan_waiting_for_the_renewal_means_no_offer(): void
    {
        $member = $this->member();
        PlanChange::query()->create([
            'user_id' => $member->id, 'from_plan_id' => $this->creator->id, 'to_plan_id' => Plan::query()->where('slug', 'starter')->value('id'),
            'billing_cycle' => 'monthly', 'source' => PlanChange::SOURCE_CARD, 'status' => PlanChange::STATUS_SCHEDULED,
            'starts_at' => now()->addDays(18),
        ]);

        $this->assertNull(app(CancelOffers::class)->termsFor($member));
    }

    public function test_staging_never_offers_it(): void
    {
        config(['listen.live_actions' => false]);
        $member = $this->member();

        $this->assertNull(app(CancelOffers::class)->termsFor($member));
        $this->accept($member)->assertStatus(409);
        $this->shown($member)->assertOk();
        $this->assertSame([], $this->stripe->writes());
        $this->assertFalse($this->stripe->sent('get', '/v1/subscriptions/sub_co'), 'A server that is not the live site asks Stripe nothing about it.');
        $this->assertSame(0, CancelOffer::query()->count());
    }

    public function test_the_page_opens_as_it_always_did_while_the_offers_table_is_not_there_yet(): void
    {
        // The day it is deployed: the code is on the server before its migration has run.
        $member = $this->member();
        Schema::drop('cancel_offers');

        $this->page($member)->assertOk()
            ->assertDontSee('id="cancelOfferTitle"', false)
            ->assertSee('id="cancelForm" data-cx-step="reason">', false);
        $this->assertSame([], $this->stripe->writes());
    }

    public function test_stripe_not_answering_leaves_the_dialog_as_it_was(): void
    {
        $member = $this->member();
        $this->stripe->failReads = true;

        $this->assertNull(app(CancelOffers::class)->termsFor($member));
    }

    // ── Taking the offer ─────────────────────────────────────────────────────

    public function test_taking_the_offer_lowers_the_next_renewal_and_cancels_nothing(): void
    {
        $member = $this->member();

        $this->accept($member)->assertOk()->assertJson([
            'ok' => true,
            'message' => "Your next renewal on 20 Dec 2026 will be \u{2066}\$15.40\u{2069} instead of \u{2066}\$22.00\u{2069}.",
        ]);

        // A coupon for this one case: a fixed 30% of the price they pay, once, on their plan only.
        $coupon = $this->stripe->last('post', '/v1/coupons');
        $this->assertEquals(660, $coupon['amount_off']);
        $this->assertSame('usd', $coupon['currency']);
        $this->assertSame('once', $coupon['duration']);
        $this->assertEquals(1, $coupon['max_redemptions']);
        $this->assertSame(['prod_creator'], $coupon['applies_to']['products']);
        $this->assertArrayNotHasKey('percent_off', $coupon, 'A share off would also come off a move to yearly billing.');

        // On the subscription, with nothing charged today.
        $update = $this->stripe->last('post', '/v1/subscriptions/sub_co');
        $this->assertSame([['coupon' => 'coupon_1']], $update['discounts']);
        $this->assertSame('none', $update['proration_behavior']);
        $this->assertArrayNotHasKey('cancel_at_period_end', $update);
        $this->assertFalse($this->stripe->subscription['cancel_at_period_end']);
        $this->assertCount(2, $this->stripe->writes());

        $offer = CancelOffer::query()->sole();
        $this->assertSame($member->id, $offer->user_id);
        $this->assertSame('Creator', $offer->plan_name);
        $this->assertSame([30, 2200, 660, 'usd'], [$offer->percent, $offer->price_cents, $offer->off_cents, $offer->currency]);
        $this->assertNotNull($offer->accepted_at);
        $this->assertSame('2026-12-20 08:00:00', $offer->applies_at->toDateTimeString());
        $this->assertSame('coupon_1', $offer->stripe_coupon_id);
        $this->assertSame(CancelOffer::OUTCOME_ACCEPTED, $offer->outcome());
        $this->assertSame(0, SubscriptionCancellation::query()->count());
        $this->assertTrue($member->fresh()->subscription('default')->valid());
    }

    public function test_the_offer_is_30_percent_of_what_this_member_really_pays(): void
    {
        // An older, higher price the member still pays.
        $member = $this->member(['unit_amount' => 2599]);

        $this->accept($member)->assertOk();

        $this->assertEquals(780, $this->stripe->last('post', '/v1/coupons')['amount_off']);
    }

    // ── A member who holds their plan's standing offer ("30% off every month") ──

    public function test_a_member_holding_the_plans_standing_offer_is_offered_30_percent_of_what_they_pay(): void
    {
        // The plan is $31.43 with 30% off for as long as they stay: they pay $22.00 a month.
        $member = $this->member(['unit_amount' => 3143, 'discounts' => [self::discount('di_standing')]]);

        $this->page($member)->assertOk()
            ->assertSeeInOrder(['Keep your Creator plan', '<s><bdi>$22.00</bdi></s><strong><bdi>$15.40</bdi></strong>'], false)
            ->assertSee('Keep my plan with 30% off');

        $this->accept($member)->assertOk()->assertJson([
            'ok' => true,
            'message' => "Your next renewal on 20 Dec 2026 will be \u{2066}\$15.40\u{2069} instead of \u{2066}\$22.00\u{2069}.",
        ]);

        // 30% of the $22.00 they pay, not of the plan's $31.43.
        $this->assertEquals(660, $this->stripe->last('post', '/v1/coupons')['amount_off']);
        // Their standing offer stays on the subscription, ahead of the one-time amount.
        $update = $this->stripe->last('post', '/v1/subscriptions/sub_co');
        $this->assertSame([['discount' => 'di_standing'], ['coupon' => 'coupon_1']], $update['discounts']);
        $this->assertSame('none', $update['proration_behavior']);

        $offer = CancelOffer::query()->sole();
        $this->assertSame([30, 2200, 660, 'usd'], [$offer->percent, $offer->price_cents, $offer->off_cents, $offer->currency]);
        $this->assertSame('coupon_1', $offer->stripe_coupon_id);
    }

    public function test_the_standing_offer_is_known_when_stripe_sends_its_coupon_as_an_id(): void
    {
        $this->stripe->knownCoupons['listen_creator_discount_30_forever'] = self::discount('di_standing')['source']['coupon'];
        $discount = ['source' => ['type' => 'coupon', 'coupon' => 'listen_creator_discount_30_forever']] + self::discount('di_standing');
        $member = $this->member(['unit_amount' => 3143, 'discounts' => [$discount]]);

        $terms = app(CancelOffers::class)->termsFor($member);

        $this->assertSame([2200, 660, 1540, 'di_standing'], [$terms['price_cents'], $terms['off_cents'], $terms['pay_cents'], $terms['standing_discount']]);
    }

    public function test_a_member_with_no_discount_has_none_to_keep(): void
    {
        $terms = app(CancelOffers::class)->termsFor($this->member());

        $this->assertNull($terms['standing_discount']);
        $this->assertSame(2200, $terms['price_cents']);
    }

    public function test_a_second_press_lowers_nothing_more_and_the_offer_is_once_a_year(): void
    {
        $member = $this->member();
        $this->accept($member)->assertOk();
        $writes = count($this->stripe->writes());

        // The same press again, or another tab.
        $this->accept($member)->assertStatus(409)->assertJsonPath('gone', true);
        $this->assertCount($writes, $this->stripe->writes());
        $this->assertSame(1, CancelOffer::query()->count());

        // The renewal has been charged at the lower price: the discount is spent.
        $this->stripe->subscription['discounts'] = [];
        Carbon::setTestNow(now()->addMonths(11));
        $this->stripe->movePeriodTo(now()->addDays(10));
        $this->assertNull(app(CancelOffers::class)->termsFor($member), 'Not again within twelve months.');
        $this->page($member)->assertOk()->assertDontSee('id="cancelOfferTitle"', false);

        Carbon::setTestNow(now()->addMonths(2));
        $this->stripe->movePeriodTo(now()->addDays(10));
        $this->assertNotNull(app(CancelOffers::class)->termsFor($member), 'A year on, it is theirs again.');
    }

    public function test_stripe_refusing_it_tells_the_member_and_leaves_nothing_behind(): void
    {
        $member = $this->member();
        $this->stripe->failDiscount = true;

        $this->accept($member)->assertStatus(422)->assertJson([
            'ok' => false, 'message' => "We couldn't apply the discount. Please try again, or contact us.",
        ]);

        $this->assertSame([], $this->stripe->subscription['discounts']);
        $this->assertTrue($this->stripe->sent('delete', '/v1/coupons/coupon_1'), 'The coupon nobody can use is removed.');
        $this->assertSame(0, CancelOffer::query()->whereNotNull('accepted_at')->count());

        // They can still take it once Stripe answers, or cancel as always.
        $this->stripe->failDiscount = false;
        $this->cancel($member, ['reason' => 'price'])->assertOk()->assertJsonPath('ok', true);
        $this->assertTrue($this->stripe->subscription['cancel_at_period_end']);
    }

    // ── Cancelling all the same ──────────────────────────────────────────────

    public function test_seeing_the_offer_is_noted_once_and_cancelling_anyway_marks_it(): void
    {
        $member = $this->member();

        $this->shown($member)->assertOk()->assertJson(['ok' => true]);
        $this->shown($member)->assertOk();

        $offer = CancelOffer::query()->sole();
        $this->assertSame(CancelOffer::OUTCOME_SEEN, $offer->outcome());
        $this->assertNotNull($offer->shown_at);
        $this->assertSame([], $this->stripe->writes(), 'Seeing it changes nothing at Stripe.');

        $this->cancel($member, ['reason' => 'quality', 'note' => 'The Saudi dialect sounded off.'])->assertOk()->assertJsonPath('ok', true);

        $cancellation = SubscriptionCancellation::query()->sole();
        $this->assertSame('quality', $cancellation->reason);
        $this->assertNotNull($cancellation->cancelled_at);
        $offer->refresh();
        $this->assertSame(CancelOffer::OUTCOME_DECLINED, $offer->outcome());
        $this->assertSame($cancellation->id, $offer->subscription_cancellation_id);
        $this->assertTrue($cancellation->offer()->exists());
        $this->assertTrue($this->stripe->subscription['cancel_at_period_end']);
        $this->assertSame([], $this->stripe->all('post', '/v1/coupons'), 'Cancelling makes no coupon.');
    }

    public function test_a_member_who_took_the_offer_and_cancels_later_goes_straight_to_the_reason(): void
    {
        $member = $this->member();
        $this->accept($member)->assertOk();

        $this->page($member)->assertOk()
            ->assertDontSee('id="cancelOfferTitle"', false)
            ->assertSee('id="cancelForm" data-cx-step="reason">', false);
        $this->cancel($member, ['reason' => 'not_needed'])->assertOk()->assertJsonPath('ok', true);

        // The offer they took stays as taken: it is not turned into a refusal.
        $this->assertSame(CancelOffer::OUTCOME_ACCEPTED, CancelOffer::query()->sole()->outcome());
    }

    public function test_the_note_asks_what_the_reason_calls_for(): void
    {
        $this->page($this->member())->assertOk()
            ->assertSee('data-default="Anything you would like to tell us?"', false)
            ->assertSee('data-quality="Which dialect or voice wasn&#039;t right?"', false)
            ->assertSee('data-technical="What happened?"', false);
    }

    // ── Outside the site's own pages ─────────────────────────────────────────

    public function test_the_apps_cannot_take_it_and_a_guest_is_sent_to_sign_in(): void
    {
        $member = $this->member();

        foreach (['/billing/cancel-offer/accept', '/billing/cancel-offer/shown'] as $path) {
            $this->actingAs($member)->withHeader('User-Agent', 'Mozilla/5.0 (Linux; Android 14) ListenApp/1.0 (Android)')
                ->withoutMiddleware([ValidateCsrfToken::class])->postJson($path)
                ->assertStatus(403)->assertJson(['ok' => false, 'message' => __('app.not_sold_here')]);
        }
        $this->assertSame([], $this->stripe->writes());
        $this->assertSame(0, CancelOffer::query()->count());

        $this->flushHeaders();
        auth()->logout();
        $this->withoutMiddleware([ValidateCsrfToken::class])->postJson('/billing/cancel-offer/accept')->assertUnauthorized();
    }

    // ── The admin ────────────────────────────────────────────────────────────

    public function test_the_admin_sees_who_took_the_offer_and_who_still_subscribes(): void
    {
        $took = $this->member();
        $this->accept($took)->assertOk();
        CancelOffer::query()->update(['accepted_at' => now()->subDays(61), 'shown_at' => now()->subDays(61)]);

        $left = User::factory()->create(['email' => 'left@example.test']);
        $cancellation = SubscriptionCancellation::query()->create([
            'user_id' => $left->id, 'plan_name' => 'Creator', 'reason' => 'price', 'source' => SubscriptionCancellation::SOURCE_SITE,
            'cancelled_at' => now()->subDay(),
        ]);
        CancelOffer::query()->create([
            'user_id' => $left->id, 'plan_name' => 'Creator', 'stripe_subscription_id' => 'sub_left', 'percent' => 30,
            'price_cents' => 2200, 'off_cents' => 660, 'currency' => 'usd', 'shown_at' => now()->subDay(),
            'declined_at' => now()->subDay(), 'subscription_cancellation_id' => $cancellation->id,
        ]);

        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListCancelOffers::class)
            ->assertOk()
            ->assertCanSeeTableRecords(CancelOffer::query()->get())
            ->assertSee('Took the offer')
            ->assertSee('Cancelled anyway')
            ->assertSee('30% off: USD 15.40 instead of USD 22.00');

        Livewire::test(CancelOfferStats::class)
            ->assertSee('Saw the offer, last 90 days')
            ->assertSee('50% of those who saw it')
            ->assertSee('Still subscribed 60 days later')
            ->assertSee('1 of 1');

        // The member who took it has cancelled since: no longer counted as kept.
        BillingSubscription::query()->where('user_id', $took->id)->update(['ends_at' => now()->addDays(3)]);
        Livewire::test(CancelOfferStats::class)->assertSee('0 of 1');
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * A member paying for Creator by card, twelve days into the month.
     *
     * @param  array<string, mixed>  $state  what Stripe says of the subscription
     * @param  array<string, mixed>  $row  our own copy of it
     */
    private function member(array $state = [], array $row = []): User
    {
        $user = User::factory()->create();
        $user->forceFill(['stripe_id' => 'cus_co'])->save();
        app(PlanAccessService::class)->assignPlan($user, $this->creator, 'active',
            Carbon::parse('2026-12-20 08:00:00', 'UTC'), Carbon::parse('2026-11-20 08:00:00', 'UTC'));

        $this->stripe->subscription = $state + $this->stripe->subscription;
        $subscription = BillingSubscription::query()->create($row + [
            'user_id' => $user->id, 'type' => 'default', 'stripe_id' => 'sub_co', 'stripe_status' => 'active',
            'stripe_price' => 'price_creator_m', 'quantity' => 1,
        ]);
        $subscription->items()->create(['stripe_id' => 'si_co', 'stripe_product' => 'prod_creator', 'stripe_price' => 'price_creator_m', 'quantity' => 1]);

        return $user;
    }

    /**
     * A discount on the subscription, as Stripe sends it expanded: by default the plan's standing
     * offer (its own coupon, 30% off for as long as the member stays subscribed).
     */
    private static function discount(string $id, array $coupon = []): array
    {
        return [
            'id' => $id, 'object' => 'discount', 'end' => null,
            'source' => ['type' => 'coupon', 'coupon' => $coupon + [
                'id' => 'listen_creator_discount_30_forever', 'object' => 'coupon', 'percent_off' => 30, 'amount_off' => null,
                'duration' => 'forever', 'metadata' => ['listen_plan_id' => '2', 'listen_plan_slug' => 'creator'],
            ]],
        ];
    }

    private function without(): array
    {
        return [
            ValidateCsrfToken::class,
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
        ];
    }

    private function page(User $user): TestResponse
    {
        return $this->actingAs($user)->getLocalizedRoute('manage-subscription.page');
    }

    private function accept(User $user): TestResponse
    {
        return $this->actingAs($user)->withoutMiddleware($this->without())->postJson($this->localizedRoute('billing.cancel-offer.accept'));
    }

    private function shown(User $user): TestResponse
    {
        return $this->actingAs($user)->withoutMiddleware($this->without())->postJson($this->localizedRoute('billing.cancel-offer.shown'));
    }

    private function cancel(User $user, array $answer): TestResponse
    {
        return $this->actingAs($user)->withoutMiddleware($this->without())->postJson($this->localizedRoute('billing.cancel'), $answer);
    }
}

/**
 * Stripe as far as the cancel offer needs it, with state: one monthly subscription, its
 * discounts, the coupons made, and every request.
 */
class CancelOfferStripeFake implements ClientInterface
{
    /** @var list<array{method:string, path:string, params:array}> */
    public array $requests = [];

    public array $subscription = [
        'status' => 'active', 'interval' => 'month', 'unit_amount' => 2200, 'cancel_at_period_end' => false,
        'schedule' => null, 'discounts' => [], 'pause_collection' => null,
    ];

    /** Putting a discount on the subscription fails. */
    public bool $failDiscount = false;

    /** Stripe cannot be read at all. */
    public bool $failReads = false;

    /** Coupons Stripe can be asked for by id. */
    public array $knownCoupons = [];

    private int $coupons = 0;

    public function __construct(private int $periodStart, private int $periodEnd) {}

    public function movePeriodTo(Carbon $end): void
    {
        $this->periodEnd = $end->getTimestamp();
        $this->periodStart = $end->copy()->subMonth()->getTimestamp();
    }

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $method = strtolower($method);
        $path = (string) parse_url($absUrl, PHP_URL_PATH);
        $params = (array) $params;
        $this->requests[] = ['method' => $method, 'path' => $path, 'params' => $params];

        if ($this->failReads && $method === 'get') {
            return [json_encode(['error' => ['type' => 'api_error', 'message' => 'Try again later.']]), 500, []];
        }
        if ($path === '/v1/subscriptions/sub_co') {
            if ($method === 'post') {
                if ($this->failDiscount && array_key_exists('discounts', $params)) {
                    return [json_encode(['error' => ['type' => 'api_error', 'message' => 'Try again later.']]), 500, []];
                }
                if (array_key_exists('discounts', $params)) {
                    $this->subscription['discounts'] = $params['discounts'] === '' ? [] : array_map(fn ($d) => $d['discount'] ?? 'di_'.($d['coupon'] ?? ''), (array) $params['discounts']);
                }
                if (array_key_exists('cancel_at_period_end', $params)) {
                    $this->subscription['cancel_at_period_end'] = in_array($params['cancel_at_period_end'], [true, 'true', 1, '1'], true);
                }
            }

            return $this->json($this->subscriptionObject());
        }
        if ($path === '/v1/subscriptions' && $method === 'get') {
            return $this->json(['object' => 'list', 'data' => [$this->subscriptionObject()], 'has_more' => false, 'url' => $path]);
        }
        if ($path === '/v1/coupons' && $method === 'post') {
            $this->coupons++;

            return $this->json(['id' => 'coupon_'.$this->coupons, 'object' => 'coupon'] + $params);
        }
        if (str_starts_with($path, '/v1/coupons/') && $method === 'get' && isset($this->knownCoupons[substr($path, 12)])) {
            return $this->json($this->knownCoupons[substr($path, 12)]);
        }
        if (str_starts_with($path, '/v1/coupons/') && $method === 'delete') {
            return $this->json(['id' => substr($path, 12), 'object' => 'coupon', 'deleted' => true]);
        }
        if ($path === '/v1/invoices/create_preview') {
            return $this->json(['object' => 'invoice', 'currency' => 'usd', 'subtotal' => 2200, 'total' => 2200, 'amount_due' => 2200,
                'period_end' => $this->periodEnd, 'total_discount_amounts' => [], 'lines' => ['object' => 'list', 'data' => []]]);
        }
        if (in_array($path, ['/v1/invoices', '/v1/customers/cus_co/payment_methods'], true) && $method === 'get') {
            return $this->json(['object' => 'list', 'data' => [], 'has_more' => false, 'url' => $path]);
        }
        if ($path === '/v1/customers/cus_co') {
            return $this->json(['id' => 'cus_co', 'object' => 'customer', 'invoice_settings' => ['default_payment_method' => null]]);
        }

        return $this->json(['id' => 'obj_fake', 'object' => 'unknown']);
    }

    /** The requests that would have changed something at Stripe. */
    public function writes(): array
    {
        // A preview of the next invoice is asked for with POST, and changes nothing.
        return array_values(array_filter($this->requests, fn (array $request): bool => $request['method'] !== 'get'
            && $request['path'] !== '/v1/invoices/create_preview'));
    }

    public function sent(string $method, string $path): bool
    {
        return array_filter($this->requests, fn ($r) => $r['method'] === $method && $r['path'] === $path) !== [];
    }

    /** @return list<array> */
    public function all(string $method, string $path): array
    {
        return array_values(array_map(fn ($r) => $r['params'], array_filter($this->requests, fn ($r) => $r['method'] === $method && $r['path'] === $path)));
    }

    public function last(string $method, string $path): ?array
    {
        $all = $this->all($method, $path);

        return $all === [] ? null : end($all);
    }

    private function subscriptionObject(): array
    {
        $s = $this->subscription;
        $ending = (bool) $s['cancel_at_period_end'];

        return [
            'id' => 'sub_co', 'object' => 'subscription', 'customer' => 'cus_co', 'status' => (string) $s['status'], 'currency' => 'usd',
            'cancel_at_period_end' => $ending, 'cancel_at' => $ending ? $this->periodEnd : null, 'ended_at' => null,
            'trial_end' => $s['status'] === 'trialing' ? $this->periodEnd : null, 'trial_start' => null,
            'schedule' => $s['schedule'], 'pause_collection' => $s['pause_collection'], 'discounts' => $s['discounts'],
            'default_payment_method' => null, 'latest_invoice' => null, 'metadata' => [],
            'current_period_start' => $this->periodStart, 'current_period_end' => $this->periodEnd,
            'items' => ['object' => 'list', 'data' => [[
                'id' => 'si_co', 'object' => 'subscription_item', 'quantity' => 1,
                'current_period_start' => $this->periodStart, 'current_period_end' => $this->periodEnd,
                'price' => [
                    'id' => 'price_creator_m', 'object' => 'price', 'product' => 'prod_creator', 'currency' => 'usd',
                    'unit_amount' => (int) $s['unit_amount'],
                    'recurring' => ['interval' => (string) $s['interval'], 'interval_count' => 1],
                ],
            ]], 'has_more' => false],
        ];
    }

    private function json(array $body): array
    {
        return [json_encode($body), 200, []];
    }
}
