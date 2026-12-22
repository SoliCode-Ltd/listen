<?php

namespace Tests\Feature;

use App\Filament\Resources\AudioGenerationResource;
use App\Filament\Resources\AudioGenerationResource\Pages\ListAudioGenerations;
use App\Filament\Resources\UsageCounterResource;
use App\Filament\Resources\UsageCounterResource\Pages\ListUsageCounters;
use App\Filament\Resources\UsageCounterResource\Pages\MemberUsage;
use App\Filament\Resources\UsageCounterResource\Pages\ViewUsageCounter;
use App\Filament\Widgets\MonthlyUsageBreakdown;
use App\Filament\Widgets\MonthlyUsageChart;
use App\Filament\Widgets\MonthlyUsageStats;
use App\Models\AudioGeneration;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\Subscription;
use App\Models\TextItem;
use App\Models\UsageCounter;
use App\Models\User;
use App\Services\Billing\CharGiftService;
use App\Services\PlanAccessService;
use App\Support\CreditPeriod;
use App\Support\GenerationChoiceLabels;
use App\Support\TtsStudioConfig;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Admin → Billing → Monthly usage: one row per member, then each of their months, then a month's details.
 */
class MonthlyUsageAdminTest extends TestCase
{
    use RefreshDatabase;

    private Plan $starter;

    protected function setUp(): void
    {
        parent::setUp();

        Plan::factory()->create(['slug' => 'free', 'name' => 'Free', 'price_cents' => 0, 'monthly_chars' => 10000]);
        $this->starter = Plan::factory()->create(['slug' => 'starter', 'name' => 'Starter', 'price_cents' => 900, 'monthly_chars' => 500000, 'monthly_requests' => 0]);

        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_each_member_has_one_row_with_their_period_now_and_their_totals(): void
    {
        $member = User::factory()->create(['email' => 'sara@example.test', 'name' => 'Sara']);
        app(PlanAccessService::class)->assignPlan($member, $this->starter);
        UsageCounter::query()->create(['user_id' => $member->id, 'period_ym' => now()->format('Y-m'), 'total_chars' => 125000, 'total_requests' => 40, 'total_seconds' => 9600]);
        UsageCounter::query()->create(['user_id' => $member->id, 'period_ym' => now()->subMonthNoOverflow()->format('Y-m'), 'total_chars' => 250000, 'total_requests' => 9, 'total_seconds' => 400]);
        UsageCounter::query()->create(['user_id' => $member->id, 'period_ym' => now()->subMonthsNoOverflow(2)->format('Y-m'), 'total_chars' => 1111, 'total_requests' => 1, 'total_seconds' => 5]);

        Livewire::test(ListUsageCounters::class)
            ->assertCanSeeTableRecords([$member])
            ->assertCountTableRecords(1)
            ->assertSee('sara@example.test')
            ->assertSee('Sara')
            ->assertSee('Starter')
            // The period running now, against its allowance.
            ->assertSee('125,000 of 500,000 (25%)')
            ->assertSee(now()->format('F Y'))
            // Every period added up: credits, generations, audio and how many periods.
            ->assertTableColumnStateSet('usage_chars', 376111, $member)
            ->assertTableColumnStateSet('usage_requests', 50, $member)
            ->assertTableColumnStateSet('usage_periods', 3, $member)
            ->assertSee('376,111')
            ->assertSee('2 h 46 min');

        $this->generation($member, ['billable_chars' => 125000]);
        Livewire::test(MonthlyUsageStats::class)
            ->assertSee('Members who generated')
            ->assertSee('125,000');
    }

    public function test_a_member_page_lists_each_of_their_months_and_adds_up_to_their_row(): void
    {
        $member = User::factory()->create(['email' => 'months@example.test', 'name' => 'Mona']);
        app(PlanAccessService::class)->assignPlan($member, $this->starter);
        $now = UsageCounter::query()->create(['user_id' => $member->id, 'period_ym' => now()->format('Y-m'), 'total_chars' => 125000, 'total_requests' => 40, 'total_seconds' => 600, 'bonus_chars' => 5000]);
        $old = UsageCounter::query()->create(['user_id' => $member->id, 'period_ym' => now()->subMonthNoOverflow()->format('Y-m'), 'total_chars' => 250000, 'total_requests' => 9, 'total_seconds' => 65]);
        // A period with gifts but nothing generated: counted in the credits, not as a period used.
        $idle = UsageCounter::query()->create(['user_id' => $member->id, 'period_ym' => now()->subMonthsNoOverflow(2)->format('Y-m'), 'total_chars' => 0, 'total_requests' => 0, 'bonus_chars' => 700]);
        $other = UsageCounter::query()->create(['user_id' => User::factory()->create()->id, 'period_ym' => now()->format('Y-m'), 'total_chars' => 999999, 'total_requests' => 3]);
        Payment::query()->create(['user_id' => $member->id, 'reference' => 'charge:ch_m1', 'method' => Payment::METHOD_CARD, 'amount_minor' => 900, 'currency' => 'USD', 'paid_at' => now()->subMonth()]);
        Payment::query()->create(['user_id' => $member->id, 'reference' => 'charge:ch_m2', 'method' => Payment::METHOD_CARD, 'amount_minor' => 900, 'currency' => 'USD', 'paid_at' => now()]);
        $this->generation($member, ['dialect' => 'ar-EG', 'duration_seconds' => 12]);

        $page = Livewire::test(MemberUsage::class, ['user' => $member->id])
            ->assertOk()
            ->assertSee('months@example.test')
            ->assertSee('Mona')
            ->assertSee('Starter')
            ->assertSee('Month by month')
            ->assertCanSeeTableRecords([$now, $old, $idle], inOrder: true)
            ->assertCanNotSeeTableRecords([$other])
            ->assertCountTableRecords(3)
            ->assertSee('125,000 of 505,000 (25%)')
            ->assertSee('250,000 of 500,000 (50%)')
            ->assertSee('Current period')
            ->assertSee('Ended')
            ->assertSee(now()->subMonthNoOverflow()->format('F Y'))
            // All time: the same sums as the member's row in the list.
            ->assertSee('375,000')
            ->assertSee('5,700')
            ->assertSee('Periods with a generation')
            ->assertSee('2 payments · 18.00 USD')
            ->assertSee('What they made, all time')
            ->assertSee('Egyptian')
            ->assertSee('Their generations')
            ->assertSee('Their payments');
        $totals = $page->instance()->totals();

        $row = UsageCounterResource::members()->where('users.id', $member->id)->firstOrFail();
        $this->assertSame([375000, 49, 665, 5700, 2], [$totals['chars'], $totals['requests'], $totals['seconds'], $totals['gifted'], $totals['periods']]);
        $this->assertSame(
            [$totals['chars'], $totals['requests'], $totals['seconds'], $totals['gifted'], $totals['periods']],
            [(int) $row->usage_chars, (int) $row->usage_requests, (int) $row->usage_seconds, (int) $row->usage_gifted, (int) $row->usage_periods],
        );
        // And both equal the member's own rows.
        $rows = UsageCounter::query()->where('user_id', $member->id)->get();
        $this->assertSame([375000, 49, 665, 5700], [$rows->sum('total_chars'), $rows->sum('total_requests'), $rows->sum('total_seconds'), $rows->sum('bonus_chars')]);

        // The list's row leads to this page, and a month to its own page.
        $this->assertStringEndsWith('/admin/usage-counters/member/'.$member->id, UsageCounterResource::getUrl('member', ['user' => $member->id]));
        $this->get(UsageCounterResource::getUrl('member', ['user' => $member->id]))->assertOk()->assertSee('months@example.test');
        $this->get(UsageCounterResource::getUrl('view', ['record' => $old]))->assertOk()->assertSee('All their months');
        $this->get('/admin/usage-counters/member/0')->assertNotFound();
        $this->get('/admin/usage-counters/member/abc')->assertNotFound();
    }

    public function test_a_gift_in_the_same_second_changes_what_the_period_allows(): void
    {
        // The page remembers a period's allowance while it draws. A gift added in the very second
        // the row was last saved must not be answered with the allowance from before it.
        $this->freezeSecond();
        $member = User::factory()->create();
        app(PlanAccessService::class)->assignPlan($member, $this->starter);
        $row = UsageCounter::query()->create(['user_id' => $member->id, 'period_ym' => CreditPeriod::current($member->id)['key'], 'total_chars' => 1000]);
        $this->assertSame(500000, UsageCounterResource::allowance($row));

        app(CharGiftService::class)->grant(Subscription::query()->where('user_id', $member->id)->latest('id')->firstOrFail(), 2500, null, $member);

        $this->assertSame(502500, UsageCounterResource::allowance($row->fresh()));
    }

    public function test_a_gift_from_the_member_page_is_added_and_shown_at_once(): void
    {
        $member = User::factory()->create(['email' => 'gifted@example.test']);
        app(PlanAccessService::class)->assignPlan($member, $this->starter);
        UsageCounter::query()->create(['user_id' => $member->id, 'period_ym' => CreditPeriod::current($member->id)['key'], 'total_chars' => 1000, 'total_requests' => 2, 'total_seconds' => 60]);

        Livewire::test(MemberUsage::class, ['user' => $member->id])
            ->assertSee('1,000 of 500,000')
            ->callAction('giftChars', data: ['chars' => 2500, 'note' => 'Thank you'])
            ->assertHasNoActionErrors()
            ->assertNotified('2,500 characters gifted')
            // The period now allows the gift too, and the totals count it, without a reload.
            ->assertSee('1,000 of 502,500')
            ->assertSee('2,500');

        $this->assertSame(2500, app(CharGiftService::class)->activeGiftChars($member->id));
        $this->assertSame(2500, (int) UsageCounter::query()->where('user_id', $member->id)->sum('bonus_chars'));

        // A gift that is not a number of characters changes nothing.
        Livewire::test(MemberUsage::class, ['user' => $member->id])
            ->callAction('giftChars', data: ['chars' => 0])
            ->assertHasActionErrors(['chars']);
        $this->assertSame(2500, (int) UsageCounter::query()->where('user_id', $member->id)->sum('bonus_chars'));
    }

    public function test_their_generations_opens_the_list_on_that_member_only(): void
    {
        $member = User::factory()->create(['email' => 'sara@example.test']);
        // An email that holds the member's own: a search by email would mix the two.
        $other = User::factory()->create(['email' => 'xsara@example.test']);
        UsageCounter::query()->create(['user_id' => $member->id, 'period_ym' => now()->format('Y-m'), 'total_chars' => 100, 'total_requests' => 2, 'total_seconds' => 6]);
        $mine = [$this->generation($member), $this->generation($member)];
        $theirs = $this->generation($other);

        $url = AudioGenerationResource::memberUrl($member->id);
        Livewire::test(MemberUsage::class, ['user' => $member->id])->assertActionHasUrl('openGenerations', $url);
        $period = UsageCounter::query()->where('user_id', $member->id)->firstOrFail();
        Livewire::test(ViewUsageCounter::class, ['record' => $period->getRouteKey()])->assertActionHasUrl('openGenerations', $url);

        // The address itself, as the browser opens it: the list reads it and shows that member only.
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame((string) $member->id, (string) ($query['filters']['user_id']['value'] ?? ''));
        Livewire::withQueryParams($query)
            ->test(ListAudioGenerations::class)
            ->assertCanSeeTableRecords($mine)
            ->assertCanNotSeeTableRecords([$theirs])
            ->assertCountTableRecords(2);
        $this->get($url)->assertOk()->assertSee('sara@example.test');

        // Without it, the list shows everyone's.
        Livewire::withQueryParams([])->test(ListAudioGenerations::class)->assertCountTableRecords(3);
    }

    public function test_an_ended_month_also_shows_its_percentage(): void
    {
        $member = User::factory()->create();
        app(PlanAccessService::class)->assignPlan($member, $this->starter);
        $old = UsageCounter::query()->create(['user_id' => $member->id, 'period_ym' => now()->subMonthNoOverflow()->format('Y-m'), 'total_chars' => 250000, 'total_requests' => 9]);

        Livewire::test(MemberUsage::class, ['user' => $member->id])
            ->assertCanSeeTableRecords([$old])
            ->assertSee('250,000 of 500,000 (50%)')
            ->assertSee('Ended');

        Livewire::test(ViewUsageCounter::class, ['record' => $old->getRouteKey()])
            ->assertSee('250,000 of 500,000 (50%)')
            ->assertDontSee('Left this month');
    }

    public function test_it_opens_on_every_paying_member_and_a_month_is_a_filter_away(): void
    {
        $paying = User::factory()->create(['email' => 'paying@example.test']);
        app(PlanAccessService::class)->assignPlan($paying, $this->starter);
        UsageCounter::query()->create(['user_id' => $paying->id, 'period_ym' => now()->format('Y-m'), 'total_chars' => 10, 'total_requests' => 1]);
        UsageCounter::query()->create(['user_id' => $paying->id, 'period_ym' => now()->subMonthNoOverflow()->format('Y-m'), 'total_chars' => 20, 'total_requests' => 2]);
        // Pays and has made nothing: still in the list, with nothing used.
        $idle = User::factory()->create(['email' => 'idle@example.test']);
        app(PlanAccessService::class)->assignPlan($idle, $this->starter);
        // On the free plan: a filter away.
        $free = User::factory()->create(['email' => 'free@example.test']);
        UsageCounter::query()->create(['user_id' => $free->id, 'period_ym' => now()->format('Y-m'), 'total_chars' => 5, 'total_requests' => 1]);
        // Never generated and not paying: in no list.
        $nothing = User::factory()->create();
        UsageCounter::query()->create(['user_id' => $nothing->id, 'period_ym' => now()->format('Y-m'), 'total_chars' => 0, 'total_requests' => 0]);

        Livewire::test(ListUsageCounters::class)
            ->assertCanSeeTableRecords([$paying, $idle])
            ->assertCanNotSeeTableRecords([$free, $nothing])
            ->assertCountTableRecords(2)
            ->assertTableColumnStateSet('usage_chars', 30, $paying)
            ->assertTableColumnStateSet('usage_periods', 2, $paying)
            ->assertTableColumnStateSet('usage_chars', 0, $idle)
            // A month: who generated in a period that started in it, and those totals only.
            ->filterTable('period_ym', now()->subMonthNoOverflow()->format('Y-m'))
            ->assertCanSeeTableRecords([$paying])
            ->assertCanNotSeeTableRecords([$idle, $free])
            ->assertTableColumnStateSet('usage_chars', 20, $paying)
            ->assertTableColumnStateSet('usage_requests', 2, $paying)
            ->assertTableColumnStateSet('usage_periods', 1, $paying)
            // Everyone who generated, whatever their plan.
            ->removeTableFilter('period_ym')
            ->removeTableFilter('plan')
            ->assertCanSeeTableRecords([$paying, $idle, $free])
            ->assertCanNotSeeTableRecords([$nothing])
            ->sortTable('usage_chars', 'desc')
            ->assertCanSeeTableRecords([$paying, $free, $idle], inOrder: true)
            ->sortTable('usage_periods')
            ->sortTable('usage_requests')
            ->sortTable('usage_seconds')
            ->sortTable('usage_gifted')
            ->sortTable('usage_last')
            ->sortTable('email')
            ->assertCanSeeTableRecords([$free, $idle, $paying], inOrder: true);
    }

    public function test_a_paying_member_whose_period_began_last_month_is_not_hidden(): void
    {
        SiteSetting::set(CreditPeriod::SWITCH_SETTING, now()->subYear()->format('Y-m-d H:i:s'), 'billing');
        $member = User::factory()->create(['email' => 'renews@example.test']);
        Subscription::query()->create(['user_id' => $member->id, 'plan_id' => $this->starter->id, 'status' => 'active', 'billing_payment_state' => 'paid',
            'current_period_start' => now()->subDays(20), 'current_period_end' => now()->addDays(10)]);
        $period = CreditPeriod::counter($member->id);
        $this->assertTrue(CreditPeriod::followsPlan((string) $period->period_ym));
        $period->update(['total_chars' => 50000, 'total_requests' => 4]);

        Livewire::test(ListUsageCounters::class)
            ->assertCanSeeTableRecords([$member])
            ->assertSee('50,000 of 500,000 (10%)')
            ->assertSee('From '.now()->subDays(20)->utc()->format('j M Y'));

        Livewire::test(MemberUsage::class, ['user' => $member->id])
            ->assertCanSeeTableRecords([$period])
            ->assertSee('Current period')
            ->assertSee('50,000 of 500,000 (10%)')
            ->assertSee('450,000')
            ->assertSee(now()->addDays(10)->format('j M Y'));
    }

    public function test_members_can_be_found_by_email_and_filtered_by_plan(): void
    {
        $paid = User::factory()->create(['email' => 'paid@example.test']);
        app(PlanAccessService::class)->assignPlan($paid, $this->starter);
        $free = User::factory()->create(['email' => 'free@example.test', 'name' => 'Farida Free']);
        UsageCounter::query()->create(['user_id' => $paid->id, 'period_ym' => now()->format('Y-m'), 'total_chars' => 10, 'total_requests' => 1]);
        UsageCounter::query()->create(['user_id' => $free->id, 'period_ym' => now()->format('Y-m'), 'total_chars' => 10, 'total_requests' => 1, 'bonus_chars' => 300]);

        Livewire::test(ListUsageCounters::class)
            ->removeTableFilter('plan')
            ->searchTable('paid@')
            ->assertCanSeeTableRecords([$paid])
            ->assertCanNotSeeTableRecords([$free])
            ->searchTable('Farida')
            ->assertCanSeeTableRecords([$free])
            ->assertCanNotSeeTableRecords([$paid]);

        Livewire::test(ListUsageCounters::class)
            ->filterTable('plan', 'free')
            ->assertCanSeeTableRecords([$free])
            ->assertCanNotSeeTableRecords([$paid])
            ->filterTable('plan', (string) $this->starter->id)
            ->assertCanSeeTableRecords([$paid])
            ->assertCanNotSeeTableRecords([$free])
            ->removeTableFilter('plan')
            ->filterTable('gifted')
            ->assertCanSeeTableRecords([$free])
            ->assertCanNotSeeTableRecords([$paid]);
    }

    public function test_the_details_page_lists_the_month_and_its_gifts(): void
    {
        $member = User::factory()->create(['email' => 'gifted@example.test']);
        app(PlanAccessService::class)->assignPlan($member, $this->starter);
        $subscription = Subscription::query()->where('user_id', $member->id)->latest('id')->first();
        app(CharGiftService::class)->grant($subscription, 5000, 'Sorry for the outage');
        $row = UsageCounter::query()->where('user_id', $member->id)->firstOrFail();
        $row->update(['total_chars' => 1000, 'total_requests' => 3]);

        Livewire::test(ViewUsageCounter::class, ['record' => $row->getRouteKey()])
            ->assertOk()
            ->assertSee('gifted@example.test')
            ->assertSee('1,000 of 505,000')
            ->assertSee('504,000')
            ->assertSee('Sorry for the outage');
    }

    public function test_the_numbers_follow_the_month_picked_and_compare_with_the_month_before(): void
    {
        $member = User::factory()->create();
        $last = now()->subMonthNoOverflow()->format('Y-m');
        foreach ([1000, 1000, 1000] as $chars) {
            $this->generation($member, ['billable_chars' => $chars]);
        }
        $this->generation($member, ['billable_chars' => 700000, 'created_at' => now()->subMonthNoOverflow()->startOfMonth()->addDay()]);
        $this->generation($member, ['billable_chars' => 77777, 'created_at' => now()->subMonthNoOverflow()->startOfMonth()->addDays(2)]);

        Livewire::test(MonthlyUsageStats::class)
            ->assertSee('3,000')
            ->assertSee('+50% vs '.now()->subMonthNoOverflow()->format('F Y'));

        Livewire::test(MonthlyUsageStats::class, ['tableFilters' => ['period_ym' => ['value' => $last]]])
            ->assertSee('777,777')
            ->assertDontSee('3,000');

        // The list opens on every month: the numbers then stay on this month, never on all time.
        Livewire::test(MonthlyUsageStats::class, ['tableFilters' => ['period_ym' => ['value' => null]]])
            ->assertSee('3,000')
            ->assertSee('+50% vs '.now()->subMonthNoOverflow()->format('F Y'))
            ->assertDontSee('777,777');
    }

    public function test_admin_accounts_are_left_out_unless_asked_for(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'email' => 'boss@example.test']);
        UsageCounter::query()->create(['user_id' => $admin->id, 'period_ym' => now()->format('Y-m'), 'total_chars' => 10, 'total_requests' => 1]);

        Livewire::test(ListUsageCounters::class)
            ->removeTableFilter('plan')
            ->assertCanNotSeeTableRecords([$admin])
            ->removeTableFilter('members_only')
            ->assertCanSeeTableRecords([$admin]);
    }

    public function test_the_month_shows_what_members_chose_and_where(): void
    {
        $member = User::factory()->create();
        $emotion = (string) TtsStudioConfig::emotionCatalog()[0]['value'];
        $studio = TextItem::create(['user_id' => $member->id, 'source_type' => 'message', 'content' => 'Hi', 'status' => 'done']);
        $extension = TextItem::create(['user_id' => $member->id, 'source_type' => 'extension', 'content' => 'Hi', 'status' => 'done']);
        $this->generation($member, ['text_item_id' => $studio->id, 'dialect' => 'ar-EG', 'emotion' => $emotion, 'is_dialogue' => true]);
        $this->generation($member, ['text_item_id' => $extension->id, 'translate' => true]);
        $this->generation($member, ['status' => 'failed']);
        $this->generation(User::factory()->create(['is_admin' => true]), ['text_item_id' => $extension->id]);

        Livewire::test(MonthlyUsageBreakdown::class)
            ->assertSee('What members made in '.now()->format('F Y'))
            ->assertSee('2 generations made')
            ->assertSee('Studio')
            ->assertSee('Browser extension')
            ->assertSee('Dialogue (several speakers)')
            ->assertSee('Translated, then read')
            ->assertSee('Egyptian')
            ->assertSee(GenerationChoiceLabels::emotion($emotion));

        Livewire::test(MonthlyUsageChart::class)->assertOk();

        Livewire::test(MonthlyUsageStats::class)
            ->assertSee('Failed generations')
            ->assertSee('33.3% of 3 tries')
            ->assertSee('First-time creators');
    }

    public function test_paying_members_who_made_nothing_are_listed(): void
    {
        $busy = User::factory()->create(['email' => 'busy@example.test']);
        $idle = User::factory()->create(['email' => 'idle@example.test']);
        app(PlanAccessService::class)->assignPlan($busy, $this->starter);
        app(PlanAccessService::class)->assignPlan($idle, $this->starter);
        $this->generation($busy);

        Livewire::test(MonthlyUsageStats::class)
            ->assertSee('1 of 2')
            ->assertSee('1 paying now made nothing');

        // Filament 4 draws an action's modal apart from the page: read the modal itself.
        Livewire::test(ListUsageCounters::class)
            ->assertCanSeeTableRecords([$busy, $idle])
            ->mountAction('idlePaying')
            ->assertMountedActionModalSee('idle@example.test')
            ->assertMountedActionModalDontSee('busy@example.test');
    }

    public function test_the_details_page_shows_what_the_member_made_in_the_period(): void
    {
        $member = User::factory()->create(['email' => 'maker@example.test']);
        $row = UsageCounter::query()->create(['user_id' => $member->id, 'period_ym' => now()->format('Y-m'), 'total_chars' => 50, 'total_requests' => 2]);
        $this->generation($member, ['dialect' => 'ar-EG', 'duration_seconds' => 12]);
        $this->generation($member, ['duration_seconds' => 8]);
        $this->generation($member, ['created_at' => now()->subMonthsNoOverflow(2)]);

        Livewire::test(ViewUsageCounter::class, ['record' => $row->getRouteKey()])
            ->assertSee('What they made')
            ->assertSee('Days with a generation')
            ->assertSee('10.0 s')
            ->assertSee('Egyptian')
            ->assertSee('Their generations');
    }

    public function test_rows_cannot_be_created_or_edited_by_hand(): void
    {
        $this->assertFalse(UsageCounterResource::canCreate());
    }

    /** @param  array<string, mixed>  $overrides */
    private function generation(User $user, array $overrides = []): AudioGeneration
    {
        $generation = AudioGeneration::query()->create(array_merge([
            'user_id' => $user->id,
            'input_text' => 'Hello there',
            'source_language' => 'en',
            'target_language' => 'en',
            'voice_tier' => 'standard',
            'voice_name' => 'en-US-Wavenet-C',
            'translate' => false,
            'status' => 'done',
            'billable_chars' => 11,
            'duration_seconds' => 3,
        ], array_diff_key($overrides, ['created_at' => true])));
        if (isset($overrides['created_at'])) {
            $generation->forceFill(['created_at' => $overrides['created_at']])->save();
        }

        return $generation;
    }
}
