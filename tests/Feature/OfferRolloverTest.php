<?php

namespace Tests\Feature;

use App\Filament\Pages\BillingSettings;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\User;
use App\Support\OfferRollover;
use App\Support\YearlyOfferBanner;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The offers keep running until the owner ends them (App\Support\OfferRollover): the plans'
 * standing offer moves its last day on by five days when it comes due, the yearly offer bar by
 * ten, with never a moment where a buyer meets the plan without its offer.
 */
class OfferRolloverTest extends TestCase
{
    use RefreshDatabase;

    private Plan $starter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-05 12:00:00');
        // As on live: $12.86 less 30% for as long as the buyer stays, until the end of 10 December.
        $this->starter = Plan::query()->firstOrNew(['slug' => 'starter']);
        $this->starter->forceFill(array_merge(Plan::factory()->raw(), ['slug' => 'starter', 'name' => 'Starter', 'kind' => Plan::KIND_SUBSCRIPTION,
            'price_cents' => 1286, 'is_active' => true, 'discount_percentage' => 30, 'discount_duration' => Plan::DISCOUNT_FOREVER,
            'discount_ends_at' => '2026-12-10 23:59:59']))->save();
        SiteSetting::set('billing_yearly_discount_percentage', '50', 'billing');
        SiteSetting::set(YearlyOfferBanner::ENABLED, '1', YearlyOfferBanner::GROUP);
        SiteSetting::set(YearlyOfferBanner::ENDS_ON, '2026-12-15', YearlyOfferBanner::GROUP);
    }

    public function test_the_plans_offer_moves_on_five_days_when_its_last_day_comes_due(): void
    {
        // Days before, and most of the last day: nothing moves.
        $this->artisan('plans:expire-discounts')->assertSuccessful();
        $this->travelTo('2026-12-10 23:40:00');
        $this->artisan('plans:expire-discounts')->assertSuccessful();
        $this->assertSame('2026-12-10 23:59:59', $this->starter->fresh()->discount_ends_at->toDateTimeString());

        // The last quarter of an hour: 10 December becomes 15 December, before the offer ever ends.
        $this->travelTo('2026-12-10 23:46:00');
        $this->artisan('plans:expire-discounts')->assertSuccessful();
        $plan = $this->starter->fresh();
        $this->assertSame('2026-12-15 23:59:59', $plan->discount_ends_at->toDateTimeString());
        $this->assertTrue($plan->hasStandingOffer());
        $this->assertSame(900, $plan->getEffectivePriceCents());

        // Run again and again: it stays 15 December, and the offer is on right through midnight.
        foreach (['2026-12-10 23:51:00', '2026-12-11 00:01:00', '2026-12-13 09:00:00'] as $moment) {
            $this->travelTo($moment);
            $this->artisan('plans:expire-discounts')->assertSuccessful();
            $this->assertSame('2026-12-15 23:59:59', $this->starter->fresh()->discount_ends_at->toDateTimeString(), $moment);
            $this->assertSame(900, $this->starter->fresh()->getEffectivePriceCents(), $moment);
        }

        // And on: 15 December becomes 20 December.
        $this->travelTo('2026-12-15 23:50:00');
        $this->artisan('plans:expire-discounts')->assertSuccessful();
        $this->assertSame('2026-12-20 23:59:59', $this->starter->fresh()->discount_ends_at->toDateTimeString());
    }

    public function test_the_yearly_bar_moves_on_ten_days(): void
    {
        $this->travelTo('2026-12-15 23:40:00');
        $this->artisan('plans:expire-discounts')->assertSuccessful();
        $this->assertSame('2026-12-15', SiteSetting::get(YearlyOfferBanner::ENDS_ON));

        $this->travelTo('2026-12-15 23:50:00');
        $this->artisan('plans:expire-discounts')->assertSuccessful();
        $this->assertSame('2026-12-25', SiteSetting::get(YearlyOfferBanner::ENDS_ON));
        $this->travelTo('2026-12-16 08:00:00');
        $this->assertFalse(YearlyOfferBanner::ended());

        // A bar the owner switched off, or one with no last day, is left as it is.
        SiteSetting::set(YearlyOfferBanner::ENABLED, '0', YearlyOfferBanner::GROUP);
        $this->travelTo('2026-12-25 23:55:00');
        $this->assertNull(OfferRollover::roll()['yearly']);
        $this->assertSame('2026-12-25', SiteSetting::get(YearlyOfferBanner::ENDS_ON));
        SiteSetting::set(YearlyOfferBanner::ENABLED, '1', YearlyOfferBanner::GROUP);
        SiteSetting::set(YearlyOfferBanner::ENDS_ON, '', YearlyOfferBanner::GROUP);
        $this->assertNull(OfferRollover::roll()['yearly']);
    }

    public function test_an_offer_whose_day_was_missed_is_moved_on_not_ended(): void
    {
        // The scheduled command did not run for two days: the offer is still on the plan, past its day.
        $this->travelTo('2026-12-12 10:00:00');
        $this->artisan('plans:expire-discounts')->assertSuccessful();

        $plan = $this->starter->fresh();
        $this->assertSame(30, (int) $plan->discount_percentage);
        $this->assertSame('2026-12-15 23:59:59', $plan->discount_ends_at->toDateTimeString());
        $this->assertSame('2026-12-15', SiteSetting::get(YearlyOfferBanner::ENDS_ON), 'Not due yet.');

        // Missed for longer than one step: whole steps of five days, to the next day still ahead.
        $plan->forceFill(['discount_ends_at' => '2026-12-10 23:59:59'])->save();
        $this->travelTo('2026-12-22 10:00:00');
        $this->artisan('plans:expire-discounts')->assertSuccessful();
        $this->assertSame('2026-12-25 23:59:59', $this->starter->fresh()->discount_ends_at->toDateTimeString());
        $this->assertSame('2026-12-25', SiteSetting::get(YearlyOfferBanner::ENDS_ON));
    }

    public function test_switched_off_the_offers_end_on_their_dates(): void
    {
        SiteSetting::set(OfferRollover::ENABLED, '0', OfferRollover::GROUP);

        $this->travelTo('2026-12-16 00:05:00');
        $this->artisan('plans:expire-discounts')->assertSuccessful();

        $this->assertFalse($this->starter->fresh()->hasActiveDiscount());
        $this->assertSame(1286, $this->starter->fresh()->getEffectivePriceCents());
        $this->assertSame('2026-12-15', SiteSetting::get(YearlyOfferBanner::ENDS_ON));
        $this->assertTrue(YearlyOfferBanner::ended());
    }

    public function test_only_a_standing_offer_moves_on(): void
    {
        // An offer for the first month ends on its date, as before; one with no last day has none to move.
        $first = Plan::factory()->create(['slug' => 'creator-roll', 'price_cents' => 2200, 'is_active' => true,
            'discount_percentage' => 20, 'discount_duration' => 'once', 'discount_ends_at' => '2026-12-10 23:59:59']);
        $open = Plan::factory()->create(['slug' => 'pro-roll', 'price_cents' => 7000, 'is_active' => true,
            'discount_percentage' => 30, 'discount_duration' => Plan::DISCOUNT_FOREVER, 'discount_ends_at' => null]);

        $this->travelTo('2026-12-11 00:05:00');
        $this->artisan('plans:expire-discounts')->assertSuccessful();

        $this->assertFalse($first->fresh()->hasActiveDiscount());
        $this->assertNull($open->fresh()->discount_ends_at);
        $this->assertTrue($open->fresh()->hasStandingOffer());
        $this->assertSame('2026-12-15 23:59:59', $this->starter->fresh()->discount_ends_at->toDateTimeString());
    }

    public function test_the_owner_sets_the_days_and_the_switch_in_billing_settings(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        config(['listen.live_actions' => false]);

        // On, with five and ten days, until the owner says otherwise.
        Livewire::test(BillingSettings::class)
            ->assertFormSet(['offer_auto_extend' => true, 'offer_auto_extend_days' => 5, 'offer_auto_extend_yearly_days' => 10])
            ->fillForm(['offer_auto_extend_days' => 7, 'offer_auto_extend_yearly_days' => 14])
            ->call('save')
            ->assertHasNoFormErrors();
        Cache::flush();
        $this->assertTrue(OfferRollover::enabled());
        $this->assertSame(7, OfferRollover::monthlyDays());
        $this->assertSame(14, OfferRollover::yearlyDays());

        $this->travelTo('2026-12-10 23:50:00');
        OfferRollover::roll();
        $this->assertSame('2026-12-17 23:59:59', $this->starter->fresh()->discount_ends_at->toDateTimeString());

        Livewire::test(BillingSettings::class)->fillForm(['offer_auto_extend' => false])->call('save')->assertHasNoFormErrors();
        Cache::flush();
        $this->assertFalse(OfferRollover::enabled());
        $this->travelTo('2026-12-17 23:50:00');
        $this->assertSame(['plans' => [], 'yearly' => null], OfferRollover::roll());
    }
}
