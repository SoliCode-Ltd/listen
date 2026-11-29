<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\SiteSetting;
use App\Support\Agents\AgentAccess;
use App\Support\Agents\AgentCost;
use App\Support\PlanPricingLines;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Tests\TestCase;

class PricingBusinessPlanTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_17_090000_add_business_plan_and_more_pro_minutes.php';

    private const RATE_MIGRATION = 'database/migrations/2026_12_17_090100_keep_the_agents_call_rate.php';

    private function migrate(): void
    {
        (require base_path(self::MIGRATION))->up();
    }

    private function keepTheCallRate(): void
    {
        (require base_path(self::RATE_MIGRATION))->up();
        Once::flush();
    }

    /** Studio Max and Pro as they are on the live site when the migration runs. */
    private function livePlans(): void
    {
        DB::table('plans')->whereIn('slug', ['business', 'studio_max', 'pro'])->delete();
        Plan::factory()->create([
            'slug' => 'studio_max', 'name' => 'Studio Max', 'price_cents' => 12000, 'monthly_chars' => 1800000,
            'monthly_minutes' => 2000, 'daily_requests' => 400, 'max_chars_per_request' => 8000,
            'stripe_product_id' => 'prod_studio', 'stripe_price_monthly' => 'price_studio_m', 'stripe_price_yearly' => 'price_studio_y',
            'is_active' => true,
        ]);
        Plan::factory()->create(['slug' => 'pro', 'name' => 'Pro', 'price_cents' => 4900, 'monthly_chars' => 450000, 'monthly_minutes' => 500]);
    }

    /**
     * The Business plan is made from Studio Max with more of what a company uses, switched off and
     * without Stripe prices until the admin saves it; running the migration again adds nothing.
     */
    public function test_the_business_plan_arrives_switched_off_without_stripe_prices(): void
    {
        $this->livePlans();

        $this->migrate();
        $this->migrate();

        $this->assertSame(1, DB::table('plans')->where('slug', 'business')->count());
        $business = DB::table('plans')->where('slug', 'business')->first();
        $this->assertSame(19900, (int) $business->price_cents);
        $this->assertSame(3150000, (int) $business->monthly_chars);
        $this->assertSame(3500, (int) $business->monthly_minutes);
        $this->assertSame(600, (int) $business->daily_requests);
        $this->assertSame(15, (int) $business->voice_cloning_max_voices);
        $this->assertSame(15, (int) $business->agents_max);
        $this->assertSame(1500, (int) $business->transcription_minutes_month);
        $this->assertSame('شركات', $business->name_ar);
        $this->assertFalse((bool) $business->is_active);
        $this->assertNull($business->stripe_product_id);
        $this->assertNull($business->stripe_price_monthly);
        $this->assertNull($business->stripe_price_yearly);
        $this->assertStringContainsString('"600"', (string) $business->features_ar);
        $this->assertStringContainsString('15 voices', (string) $business->features_en);

        // Studio Max itself is left as it was.
        $studio = DB::table('plans')->where('slug', 'studio_max')->first();
        $this->assertSame(12000, (int) $studio->price_cents);
        $this->assertSame('price_studio_m', $studio->stripe_price_monthly);
    }

    /**
     * The voice agents' call rate stays as it was: it is saved before Business is switched on, so
     * the cheaper credits Business sells do not raise it, and members keep their call minutes.
     */
    public function test_the_agents_call_rate_stays_as_it_was_once_business_is_switched_on(): void
    {
        SiteSetting::set('agents_credits_per_minute', '', 'agents');
        SiteSetting::set('billing_yearly_discount_percentage', '50', 'billing');
        $this->livePlans();
        $before = AgentAccess::creditsPerMinute();
        $this->assertFalse(AgentAccess::rateIsSet());

        $this->migrate();
        $this->keepTheCallRate();

        $this->assertTrue(AgentAccess::rateIsSet());
        $this->assertSame($before, AgentAccess::creditsPerMinute());

        // Business switched on, with its Stripe prices: the plans alone would now call for more.
        DB::table('plans')->where('slug', 'business')->update(['is_active' => true, 'stripe_price_monthly' => 'price_business_m', 'stripe_price_yearly' => 'price_business_y']);
        Once::flush();
        $this->assertGreaterThan($before, AgentCost::recommendedRate());
        $this->assertSame($before, AgentAccess::creditsPerMinute());
    }

    /** A rate the admin fixed is left as it is, and a site with no paid plan yet saves none. */
    public function test_a_fixed_rate_is_left_alone_and_a_site_without_paid_plans_saves_none(): void
    {
        SiteSetting::set('agents_credits_per_minute', '', 'agents');
        DB::table('plans')->update(['is_active' => false]);
        $this->keepTheCallRate();
        $this->assertFalse(AgentAccess::rateIsSet());

        $this->livePlans();
        SiteSetting::set('agents_credits_per_minute', '3100', 'agents');
        $this->keepTheCallRate();
        $this->assertSame(3100, AgentAccess::creditsPerMinute());
    }

    /** Pro gets 700 minutes for the same price, only where it still has the 500 it was set with. */
    public function test_pro_gets_700_minutes_only_from_its_old_500(): void
    {
        $this->livePlans();
        $this->migrate();

        $pro = DB::table('plans')->where('slug', 'pro')->first();
        $this->assertSame(630000, (int) $pro->monthly_chars);
        $this->assertSame(700, (int) $pro->monthly_minutes);
        $this->assertSame(4900, (int) $pro->price_cents);

        // Changed by hand in the meantime: left alone.
        DB::table('plans')->where('slug', 'pro')->update(['monthly_chars' => 540000, 'monthly_minutes' => 600]);
        $this->migrate();
        $this->assertSame(540000, (int) DB::table('plans')->where('slug', 'pro')->value('monthly_chars'));
    }

    /**
     * A line that reads the same on every plan (premium voices, full control) leaves the cards and
     * the comparison table; when one plan reads differently, it stays on every card.
     */
    public function test_lines_every_plan_shares_are_said_once(): void
    {
        $line = fn (string $label, string $value) => ['label' => $label, 'value' => $value, 'icon' => 'check'];
        $plan = fn (string $slug, string $quality) => [
            'slug' => $slug,
            'is_pack' => false,
            'features' => [$line('Generations per day', '100'), $line('Voice quality', $quality), $line('Emotion, style & accent', 'Full control')],
            'compare_lines' => [$line('Generations per day', '100'), $line('Voice quality', $quality), $line('Emotion, style & accent', 'Full control')],
        ];

        $same = PlanPricingLines::withoutShared([$plan('starter', 'Premium'), $plan('pro', 'Premium')], 'en');
        foreach ($same as $p) {
            $this->assertSame(['Generations per day'], array_column($p['features'], 'label'));
            $this->assertSame(['Generations per day'], array_column($p['compare_lines'], 'label'));
        }

        $differ = PlanPricingLines::withoutShared([$plan('free', 'Standard'), $plan('pro', 'Premium')], 'en');
        foreach ($differ as $p) {
            $this->assertSame(['Generations per day', 'Voice quality'], array_column($p['features'], 'label'));
        }
    }

    /** The band under the cards speaks to companies and leads to the developer docs. */
    public function test_the_band_under_the_cards_leads_to_the_developer_docs(): void
    {
        $page = $this->getLocalizedRoute('pricing');

        $page->assertOk();
        $page->assertSee(__('ui.pricing.team_title'));
        $page->assertSee(__('ui.pricing.team_cta'));
        $page->assertSee('href="'.route('developers').'"', false);
    }
}
