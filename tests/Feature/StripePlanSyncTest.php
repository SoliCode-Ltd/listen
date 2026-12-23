<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\SiteSetting;
use App\Services\StripeProductSyncService;
use App\Support\OfferRollover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripePlanSyncClient;
use Tests\TestCase;

/**
 * Plans are synced to Stripe (products, prices and coupons) from the live site
 * only: staging runs the live Stripe keys on a copy of live plans, so a sync
 * there could archive the price live checkouts use.
 */
class StripePlanSyncTest extends TestCase
{
    use RefreshDatabase;

    private FakeStripePlanSyncClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.secret' => 'sk_test_fake', 'cashier.secret' => 'sk_test_fake']);
        $this->stripe = new FakeStripePlanSyncClient;
        ApiRequestor::setHttpClient($this->stripe);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);

        parent::tearDown();
    }

    public function test_the_live_site_syncs_a_plans_product_and_prices(): void
    {
        $plan = $this->plan();

        $result = app(StripeProductSyncService::class)->syncPlan($plan);

        $this->assertTrue($result['success']);
        $plan->refresh();
        $this->assertSame('prod_synced', $plan->stripe_product_id);
        $this->assertSame('price_month_900', $plan->stripe_price_monthly);
        // Twelve months less the yearly discount (20% unless set otherwise).
        $this->assertSame('price_year_8640', $plan->stripe_price_yearly);
    }

    public function test_off_the_live_site_nothing_is_changed_in_stripe(): void
    {
        config(['listen.live_actions' => false]);
        $plan = $this->plan(['stripe_product_id' => 'prod_live', 'stripe_price_monthly' => 'price_live_m', 'stripe_price_yearly' => 'price_live_y']);
        $plan->update(['price_cents' => 1200]);

        $result = app(StripeProductSyncService::class)->syncPlan($plan);

        $this->assertFalse($result['success']);
        $this->assertTrue($result['skipped']);
        $this->assertStringStartsWith('Skipped: not the live site', $result['message']);
        $this->assertSame([], $this->stripe->requests);
        $this->assertSame('price_live_m', $plan->fresh()->stripe_price_monthly);

        $all = app(StripeProductSyncService::class)->syncAllPlans();
        $this->assertSame(['synced' => 0, 'failed' => 0, 'skipped' => 1], array_intersect_key($all, array_flip(['synced', 'failed', 'skipped'])));
        $this->assertSame([], $this->stripe->requests);
    }

    public function test_an_expired_discount_ends_here_while_stripe_is_left_alone_off_the_live_site(): void
    {
        config(['listen.live_actions' => false]);
        $plan = $this->plan(['discount_percentage' => 30, 'discount_ends_at' => now()->subMinute(), 'stripe_coupon_id' => 'listen_starter_discount_30']);

        $this->artisan('plans:expire-discounts')
            ->expectsOutputToContain('Stripe not changed for starter: Skipped: not the live site')
            ->assertSuccessful();

        $plan->refresh();
        $this->assertNull($plan->discount_percentage);
        $this->assertNull($plan->discount_ends_at);
        $this->assertSame([], $this->stripe->requests);
    }

    public function test_on_the_live_site_an_expired_discount_is_cleaned_up_in_stripe(): void
    {
        $plan = $this->plan(['discount_percentage' => 30, 'discount_ends_at' => now()->subMinute()]);

        $this->artisan('plans:expire-discounts')
            ->expectsOutputToContain('Stripe coupon cleaned up for: starter')
            ->assertSuccessful();

        $this->assertNull($plan->fresh()->discount_percentage);
        $this->assertNotSame([], $this->stripe->writes());
    }

    public function test_an_offers_coupon_carries_no_end_date_so_an_extended_offer_keeps_working(): void
    {
        $plan = $this->plan([
            'price_cents' => 1286, 'discount_percentage' => 30, 'discount_duration' => Plan::DISCOUNT_FOREVER,
            'discount_ends_at' => now()->addDays(5),
        ]);

        $this->assertTrue(app(StripeProductSyncService::class)->syncPlan($plan)['success']);

        $coupon = $this->stripe->coupons['listen_starter_discount_30_forever'] ?? null;
        $this->assertNotNull($coupon, 'The standing offer has its own coupon.');
        $this->assertSame('forever', $coupon['duration']);
        $this->assertEquals(30, $coupon['percent_off']);
        $this->assertArrayNotHasKey('redeem_by', array_filter($coupon, fn ($value) => $value !== null),
            'The site ends an offer itself: a date on the coupon would stop an extended offer at the checkout.');
        $this->assertSame('listen_starter_discount_30_forever', $plan->fresh()->stripe_coupon_id);

        // The owner moves the last day on: the same coupon goes on working, nothing is made again.
        $plan->refresh()->update(['discount_ends_at' => now()->addDays(15)]);
        $pricesAndCoupons = fn (): int => count(array_filter($this->stripe->writes(), fn (array $r): bool => ! str_starts_with($r['path'], '/v1/products')));
        $before = $pricesAndCoupons();
        $this->assertTrue(app(StripeProductSyncService::class)->syncPlan($plan->fresh())['success']);
        $this->assertSame($before, $pricesAndCoupons(), 'No price and no coupon is made or deleted for a later last day.');
        $this->assertSame('listen_starter_discount_30_forever', $plan->fresh()->stripe_coupon_id);
    }

    public function test_a_standing_offer_that_ran_out_leaves_its_coupon_for_the_moves_booked_with_it(): void
    {
        $plan = $this->plan([
            'price_cents' => 1286, 'discount_percentage' => 30, 'discount_duration' => Plan::DISCOUNT_FOREVER,
            'discount_ends_at' => now()->addDays(5),
        ]);
        $this->assertTrue(app(StripeProductSyncService::class)->syncPlan($plan)['success']);

        // The offer runs out (the owner switched off moving its last day on): it is no longer
        // given, but a move down booked at $9.00 names the coupon for a renewal still to come,
        // so Stripe keeps it.
        SiteSetting::set(OfferRollover::ENABLED, '0', OfferRollover::GROUP);
        $this->travel(6)->days();
        $this->artisan('plans:expire-discounts')->assertSuccessful();

        $plan->refresh();
        $this->assertNull($plan->discount_percentage);
        $this->assertNull($plan->stripe_coupon_id);
        $this->assertFalse($plan->hasStandingOffer());
        $this->assertArrayHasKey('listen_starter_discount_30_forever', $this->stripe->coupons);

        // The offer is on again: the same coupon is used, none is deleted or made.
        $plan->update(['discount_percentage' => 30, 'discount_ends_at' => now()->addDays(5)]);
        $coupons = fn (): int => count(array_filter($this->stripe->writes(), fn (array $r): bool => str_starts_with($r['path'], '/v1/coupons')));
        $before = $coupons();
        $this->assertTrue(app(StripeProductSyncService::class)->syncPlan($plan->fresh())['success']);
        $this->assertSame($before, $coupons());
        $this->assertSame('listen_starter_discount_30_forever', $plan->fresh()->stripe_coupon_id);

        // Another standing offer (40%): its own coupon, and the 30% one stays.
        $plan->refresh()->update(['discount_percentage' => 40]);
        $this->assertTrue(app(StripeProductSyncService::class)->syncPlan($plan->fresh())['success']);
        $this->assertSame('listen_starter_discount_40_forever', $plan->fresh()->stripe_coupon_id);
        $this->assertArrayHasKey('listen_starter_discount_30_forever', $this->stripe->coupons);
    }

    public function test_a_first_payment_offer_that_ran_out_has_its_coupon_removed(): void
    {
        $plan = $this->plan(['discount_percentage' => 30, 'discount_ends_at' => now()->addDays(5)]);
        $this->assertTrue(app(StripeProductSyncService::class)->syncPlan($plan)['success']);
        $this->assertArrayHasKey('listen_starter_discount_30', $this->stripe->coupons);

        $this->travel(6)->days();
        $this->artisan('plans:expire-discounts')->assertSuccessful();

        $this->assertSame([], $this->stripe->coupons);
    }

    public function test_a_coupon_made_with_an_end_date_is_replaced_by_one_without(): void
    {
        $plan = $this->plan(['discount_percentage' => 30, 'discount_duration' => Plan::DISCOUNT_FOREVER, 'stripe_coupon_id' => 'listen_starter_discount_30_forever']);
        $this->stripe->coupons['listen_starter_discount_30_forever'] = [
            'id' => 'listen_starter_discount_30_forever', 'object' => 'coupon', 'valid' => true, 'percent_off' => 30,
            'duration' => 'forever', 'redeem_by' => now()->addDay()->getTimestamp(),
        ];

        $this->assertTrue(app(StripeProductSyncService::class)->syncPlan($plan)['success']);

        $this->assertNull($this->stripe->coupons['listen_starter_discount_30_forever']['redeem_by']);
    }

    public function test_prices_made_without_the_offers_coupon_are_not_a_success(): void
    {
        $plan = $this->plan(['price_cents' => 1286, 'discount_percentage' => 30, 'discount_duration' => Plan::DISCOUNT_FOREVER]);
        $this->stripe->failCoupons = true;

        $result = app(StripeProductSyncService::class)->syncPlan($plan);

        // The page would show $9 while the checkout charged $12.86: whoever synced must know.
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('coupon', $result['message']);
        $this->assertNull($plan->fresh()->stripe_coupon_id);
    }

    public function test_the_sync_command_says_it_changed_nothing_off_the_live_site(): void
    {
        config(['listen.live_actions' => false]);
        $this->plan();

        $this->artisan('stripe:sync-plans', ['--all' => true])
            ->expectsOutputToContain(StripeProductSyncService::SKIPPED_MESSAGE)
            ->expectsOutputToContain('Nothing was synced')
            ->assertSuccessful();

        $this->assertSame([], $this->stripe->requests);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function plan(array $overrides = []): Plan
    {
        return Plan::factory()->create(array_merge([
            'slug' => 'starter',
            'name' => 'Starter',
            'price_cents' => 900,
            'monthly_chars' => 225000,
            'is_active' => true,
        ], $overrides));
    }
}
