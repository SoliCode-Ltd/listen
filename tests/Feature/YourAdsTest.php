<?php

namespace Tests\Feature;

use App\Filament\Resources\ExpenseResource;
use App\Filament\Resources\ExpenseResource\Pages\CreateExpense;
use App\Filament\Resources\ExpenseResource\Pages\EditExpense;
use App\Filament\Resources\ExpenseResource\Pages\ListExpenses;
use App\Filament\Widgets\YourAds;
use App\Models\Expense;
use App\Models\MemberSource;
use App\Models\Payment;
use App\Models\SiteSetting;
use App\Models\User;
use App\Support\Acquisition\Channels;
use App\Support\Billing\AdsAtAGlance;
use App\Support\Billing\AdSpendFeed;
use App\Support\Billing\MonthlyProfit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Billing → Spending, "Your ads" (App\Support\Billing\AdsAtAGlance, App\Filament\Widgets\YourAds):
 * each ad network's cost in a period beside the site's own count of its new members and new
 * paying members, and the spending form's way to type in a network's cost.
 */
class YourAdsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        // Thursday 10 December 2026, 14:00 in Cairo.
        Carbon::setTestNow('2026-12-10 12:00:00');
        SiteSetting::set('pricing_exchange_rate_EGP', '50', 'billing');
        SiteSetting::set('pricing_exchange_rate_SAR', '3.75', 'billing');
        $this->admin = User::factory()->create(['is_admin' => true, 'created_at' => '2026-01-01 00:00:00']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A member who came from $channel, made at $joined (UTC). */
    private function member(?string $channel, string $joined): User
    {
        $member = User::factory()->create(['created_at' => $joined]);
        if ($channel !== null) {
            MemberSource::query()->create(['user_id' => $member->id, 'signed_up_in' => MemberSource::SIGNED_UP_WEB, 'channel' => $channel, 'detail' => Channels::label($channel)]);
        }

        return $member;
    }

    private function pays(User $member, string $at, int $minor, string $currency = 'USD', int $refunded = 0): void
    {
        Payment::query()->create(['user_id' => $member->id, 'reference' => 'charge:ch_'.(++$this->n), 'method' => Payment::METHOD_CARD,
            'amount_minor' => $minor, 'refunded_minor' => $refunded, 'currency' => $currency, 'paid_at' => $at]);
    }

    /** Google Ads' cost for a day, as its script sends it. */
    private function google(string $day, float $pounds, string $campaign = '9'): void
    {
        $this->postJson('/api/ad-spend', ['account' => '123-456-7890', 'currency' => 'EGP', 'from' => $day, 'to' => $day,
            'rows' => [['date' => $day, 'campaign_id' => $campaign, 'campaign' => 'Gulf', 'cost_micros' => (int) round($pounds * 1_000_000)]],
        ], ['X-Ad-Spend-Token' => AdSpendFeed::token()])->assertOk();
    }

    /** A cost typed in for a network. */
    private function typed(string $network, string $day, float $amount, string $currency = 'USD', ?string $until = null): Expense
    {
        return Expense::query()->create(['category' => Expense::ADS, 'label' => 'Ads', 'amount_minor' => (int) round($amount * 100), 'currency' => $currency,
            'spent_on' => $day, 'meta' => array_filter([AdsAtAGlance::NETWORK => $network, AdsAtAGlance::UNTIL => $until])]);
    }

    /** @return array<string, mixed> */
    private function network(array $figures, string $key): array
    {
        return collect($figures['networks'])->firstWhere('key', $key) ?? [];
    }

    private function figures(string $period): array
    {
        return app(AdsAtAGlance::class)->figures($period);
    }

    public function test_the_periods_are_whole_cairo_days_and_today_is_its_own(): void
    {
        $week = AdsAtAGlance::window('week');
        $this->assertSame(['2026-12-03', '2026-12-09', 7, false, '3 to 9 Dec'], [$week['first'], $week['last'], $week['days'], $week['running'], $week['label']]);
        // Cairo is two hours ahead: its day begins at 22:00 the evening before, as the database keeps time.
        $this->assertSame(['2026-12-02 22:00:00', '2026-12-09 22:00:00'], [$week['from']->format('Y-m-d H:i:s'), $week['to']->format('Y-m-d H:i:s')]);

        $this->assertSame(['2026-11-10', '2026-12-09', 30, '10 Nov to 9 Dec'], array_values(array_intersect_key(AdsAtAGlance::window('month'), array_flip(['first', 'last', 'days', 'label']))));
        $this->assertSame(['2026-12-09', '2026-12-09', 1, '9 Dec'], array_values(array_intersect_key(AdsAtAGlance::window('yesterday'), array_flip(['first', 'last', 'days', 'label']))));
        $today = AdsAtAGlance::window('today');
        $this->assertSame(['2026-12-10', '2026-12-10', true, '10 Dec, so far'], [$today['first'], $today['last'], $today['running'], $today['label']]);
        // Anything else asked for is the week.
        $this->assertSame('week', AdsAtAGlance::window('nonsense')['key']);

        // Half past midnight in Cairo is already the next day there.
        $this->assertSame('2026-12-11', AdsAtAGlance::window('today', Carbon::parse('2026-12-10 22:30:00'))['first']);
    }

    public function test_each_network_is_its_cost_beside_the_sites_own_count(): void
    {
        // Google Ads: E£700 a day for the seven days, and E£900 today.
        foreach (range(3, 9) as $day) {
            $this->google(sprintf('2026-12-%02d', $day), 700);
        }
        $this->google('2026-12-10', 900);
        // Facebook: $35 typed in once for 3 to 9 December.
        $this->typed(Channels::META_ADS, '2026-12-03', 35, 'USD', '2026-12-09');

        // New members in the week: 4 from Google, 2 from Facebook, 1 from a search. One Google member the day before it, one today.
        $g = array_map(fn (string $at) => $this->member(Channels::GOOGLE_ADS, $at), ['2026-12-03 09:00:00', '2026-12-05 09:00:00', '2026-12-07 09:00:00', '2026-12-09 21:59:00']);
        $f = array_map(fn (string $at) => $this->member(Channels::META_ADS, $at), ['2026-12-04 09:00:00', '2026-12-08 09:00:00']);
        $this->member(Channels::SEARCH, '2026-12-06 09:00:00');
        $before = $this->member(Channels::GOOGLE_ADS, '2026-12-02 21:00:00');
        $this->member(Channels::GOOGLE_ADS, '2026-12-10 09:00:00');

        // First payments in the week: two Google members (one in riyals, one who joined before it), one Facebook member.
        $this->pays($g[0], '2026-12-04 10:00:00', 4900);
        $this->pays($g[0], '2026-12-08 10:00:00', 4900);            // a second payment is not a second sale
        $this->pays($g[1], '2026-12-06 10:00:00', 7500, 'SAR');     // 75 riyals = $20
        $this->pays($before, '2026-12-05 10:00:00', 900);
        $this->pays($f[0], '2026-12-05 10:00:00', 1200);
        $this->pays($g[2], '2026-12-08 10:00:00', 900, 'USD', 900); // given back in full: not a sale
        $this->pays($this->member(Channels::SEARCH, '2026-12-04 09:00:00'), '2026-12-04 10:00:00', 4900);

        $week = $this->figures('week');
        $google = $this->network($week, Channels::GOOGLE_ADS);
        // E£4,900 for 4 sign-ups and 3 sales; the sales paid $49 + $20 + $9 = $78 = E£3,900.
        $this->assertSame(['E£4,900', 'E£700 a day', '4', 'E£1,225 each', '3', '75% of the sign-ups', 'E£1,633', 'E£3,900', '80% of the cost'],
            [$google['spent'], $google['spent_a_day'], $google['sign_ups'], $google['per_sign_up'], $google['sales'], $google['sales_share'], $google['per_sale'], $google['money'], $google['back']]);
        $this->assertNull($google['about']);
        $this->assertStringContainsString('All its campaigns together. Their cost arrives by itself', $google['how']);

        $facebook = $this->network($week, Channels::META_ADS);
        $this->assertSame(['$35.00', '$5.00 a day', '2', '$17.50 each', '1', '50% of the sign-ups', '$35.00', '$12.00', '34% of the cost'],
            [$facebook['spent'], $facebook['spent_a_day'], $facebook['sign_ups'], $facebook['per_sign_up'], $facebook['sales'], $facebook['sales_share'], $facebook['per_sale'], $facebook['money'], $facebook['back']]);
        // Beside the dollars, the same in the currency the whole is added up in.
        $this->assertSame(['spent' => 'E£1,750', 'per_sale' => 'E£1,750'], $facebook['about']);
        $this->assertSame('Its cost is typed in by hand.', $facebook['how']);

        // Together, in pounds: 4,900 + 1,750 spent, 6 sign-ups, 4 sales that paid $90 = E£4,500. The search member is no ad's.
        $this->assertSame(['All ads together', 'EGP', 'E£6,650', '6', '4', 'E£1,663', 'E£4,500'],
            [$week['all']['label'], $week['all']['currency'], $week['all']['spent'], $week['all']['sign_ups'], $week['all']['sales'], $week['all']['per_sale'], $week['all']['money']]);
        $this->assertSame([], $week['notes']);
        // Only the two networks the business advertises on, while the others have nothing.
        $this->assertSame([Channels::GOOGLE_ADS, Channels::META_ADS], array_column($week['networks'], 'key'));

        // Today: its own cost and its own member, and the note that the day is not over.
        $today = $this->figures('today');
        $this->assertSame(['E£900', null, '1', '0', null], array_values(array_intersect_key($this->network($today, Channels::GOOGLE_ADS), array_flip(['spent', 'spent_a_day', 'sign_ups', 'sales', 'per_sale']))));
        $this->assertStringContainsString('Today is not over', implode(' ', $today['notes']));
        // Yesterday: one seventh of the week's Facebook cost.
        $this->assertSame('$5.00', $this->network($this->figures('yesterday'), Channels::META_ADS)['spent']);
    }

    public function test_a_cost_that_was_not_typed_in_is_never_shown_as_nothing(): void
    {
        $this->google('2026-12-08', 500);
        $this->member(Channels::META_ADS, '2026-12-08 09:00:00');

        $week = $this->figures('week');
        $facebook = $this->network($week, Channels::META_ADS);
        $this->assertNull($facebook['spent']);
        $this->assertNull($facebook['per_sign_up']);
        $this->assertNull($facebook['per_sale']);
        $this->assertSame('1', $facebook['sign_ups']);
        $this->assertStringContainsString('No cost typed in for these days', $facebook['how']);
        // And the whole says what it is without.
        $this->assertStringContainsString('without the cost of Facebook / Instagram ads', implode(' ', $week['notes']));

        $page = Livewire::actingAs($this->admin)->test(YourAds::class);
        $page->assertSee('Not typed in')->assertSee('E£500');
    }

    public function test_a_stretch_of_days_gives_each_period_its_share(): void
    {
        // $70 for 26 November to 9 December (14 days): the week takes its 7 days, the 30 days take all 14.
        $this->typed(Channels::META_ADS, '2026-11-26', 70, 'USD', '2026-12-09');
        $this->assertSame('$35.00', $this->network($this->figures('week'), Channels::META_ADS)['spent']);
        $this->assertSame('$70.00', $this->network($this->figures('month'), Channels::META_ADS)['spent']);
        $this->assertNull($this->network($this->figures('today'), Channels::META_ADS)['spent']);

        // A line with no last day is one day's cost.
        $this->typed(Channels::TIKTOK_ADS, '2026-12-09', 10);
        $this->assertSame('$10.00', $this->network($this->figures('yesterday'), Channels::TIKTOK_ADS)['spent']);
        // A network with nothing in the period is not shown, unless it is one of the two.
        $this->assertSame([Channels::GOOGLE_ADS, Channels::META_ADS], array_column($this->figures('today')['networks'], 'key'));
    }

    public function test_advertising_that_names_no_network_is_in_the_whole_alone(): void
    {
        $this->google('2026-12-08', 1000);
        Expense::query()->create(['category' => Expense::ADS, 'label' => 'A designer, for the ad', 'amount_minor' => 2000, 'currency' => 'USD', 'spent_on' => '2026-12-07']);
        // Not advertising at all: nowhere in the boxes.
        Expense::query()->create(['category' => Expense::HOSTING, 'label' => 'Server', 'amount_minor' => 9900, 'currency' => 'USD', 'spent_on' => '2026-12-07']);

        $week = $this->figures('week');
        $this->assertSame('E£1,000', $this->network($week, Channels::GOOGLE_ADS)['spent']);
        $this->assertSame('E£2,000', $week['all']['spent']);
        $this->assertStringContainsString('includes E£1,000 of advertising spending that names no ad network', implode(' ', $week['notes']));
    }

    public function test_a_networks_cost_is_typed_in_on_the_spending_form(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(CreateExpense::class)
            ->fillForm(['category' => Expense::ADS, 'ad_network' => Channels::META_ADS, 'label' => 'Video ad', 'amount' => '35', 'currency' => 'USD',
                'spent_on' => '2026-12-03', 'ad_until' => '2026-12-09', 'repeats_monthly' => true])
            ->call('create')->assertHasNoFormErrors();
        $line = Expense::query()->where('label', 'Video ad')->firstOrFail();
        $this->assertSame([AdsAtAGlance::NETWORK => Channels::META_ADS, AdsAtAGlance::UNTIL => '2026-12-09'], $line->meta);
        // An ad network's cost never repeats by itself.
        $this->assertFalse($line->repeats_monthly);
        $this->assertSame('Facebook / Instagram ads, up to 9 Dec 2026', ExpenseResource::adLine($line));
        $this->assertSame('$35.00', $this->network($this->figures('week'), Channels::META_ADS)['spent']);

        // Google Ads is not offered: its cost arrives by itself.
        $this->assertArrayNotHasKey(Channels::GOOGLE_ADS, AdsAtAGlance::typedNetworks());
        Livewire::test(CreateExpense::class)
            ->fillForm(['category' => Expense::ADS, 'ad_network' => Channels::GOOGLE_ADS, 'label' => 'Twice', 'amount' => '5', 'currency' => 'USD', 'spent_on' => '2026-12-03'])
            ->call('create')->assertHasFormErrors(['ad_network']);

        // The last day cannot come before the first.
        Livewire::test(CreateExpense::class)
            ->fillForm(['category' => Expense::ADS, 'ad_network' => Channels::META_ADS, 'label' => 'Backwards', 'amount' => '5', 'currency' => 'USD', 'spent_on' => '2026-12-09', 'ad_until' => '2026-12-03'])
            ->call('create')->assertHasFormErrors(['ad_until']);

        // Opened again it shows what was typed; taking the network off makes it plain advertising.
        Livewire::test(EditExpense::class, ['record' => $line->getKey()])
            ->assertFormSet(['ad_network' => Channels::META_ADS, 'ad_until' => '2026-12-09'])
            ->fillForm(['ad_network' => null])
            ->call('save')->assertHasNoFormErrors();
        $this->assertNull($line->refresh()->meta);
        $this->assertNull(ExpenseResource::adLine($line));
        $this->assertNull($this->network($this->figures('week'), Channels::META_ADS)['spent']);

        // Something that is not advertising keeps no network, whatever the form sent.
        $this->assertNull(CreateExpense::prepared(['category' => Expense::HOSTING, 'ad_network' => Channels::META_ADS, 'ad_until' => '2026-12-09', 'amount' => '5'])['meta']);
    }

    public function test_the_month_s_profit_counts_a_typed_cost_once_whole_on_its_first_day(): void
    {
        $this->typed(Channels::META_ADS, '2026-11-28', 70, 'USD', '2026-12-04');

        $months = MonthlyProfit::expensesByMonth();
        $this->assertSame(['USD' => 7000], $months['2026-11'][Expense::ADS]);
        $this->assertArrayNotHasKey('2026-12', $months);
    }

    public function test_the_boxes_stand_above_the_list_and_change_with_the_period(): void
    {
        $this->google('2026-12-08', 700);
        $this->google('2026-12-10', 300);
        $this->member(Channels::GOOGLE_ADS, '2026-12-08 09:00:00');
        $this->actingAs($this->admin);

        Livewire::test(ListExpenses::class)->assertSeeLivewire(YourAds::class);

        Livewire::test(YourAds::class)
            ->assertSee('Your ads')->assertSee('3 to 9 Dec')->assertSee('E£700')->assertSee('All ads together')->assertSee('Egyptian pounds')
            ->call('show', 'today')->assertSee('10 Dec, so far')->assertSee('E£300')->assertDontSee('E£700')
            ->call('show', 'no such period')->assertSee('3 to 9 Dec');
    }

    public function test_an_admins_own_account_and_a_member_with_no_record_are_no_ads(): void
    {
        $this->google('2026-12-08', 700);
        // One of the team's test members, who came through an ad's link and paid.
        $test = $this->member(Channels::GOOGLE_ADS, '2026-12-08 09:00:00');
        $this->pays($test, '2026-12-08 10:00:00', 4900);
        config(['services.voice_ratings.test_members' => '7, '.$test->id]);
        // An admin who came through an ad's link, and a member the site kept nothing about.
        MemberSource::query()->create(['user_id' => User::factory()->create(['is_admin' => true, 'created_at' => '2026-12-08 09:00:00'])->id,
            'signed_up_in' => MemberSource::SIGNED_UP_WEB, 'channel' => Channels::GOOGLE_ADS, 'detail' => 'Google Ads']);
        $this->pays($this->member(null, '2026-12-08 09:00:00'), '2026-12-08 10:00:00', 4900);

        $google = $this->network($this->figures('week'), Channels::GOOGLE_ADS);
        $this->assertSame(['0', '0'], [$google['sign_ups'], $google['sales']]);
        // No sale: a dash on the page, never a cost for each or an amount of nothing.
        $this->assertNull($google['per_sale']);
        $this->assertNull($google['money']);
    }
}
