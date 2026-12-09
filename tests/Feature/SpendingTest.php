<?php

namespace Tests\Feature;

use App\Filament\Resources\ExpenseResource;
use App\Filament\Resources\ExpenseResource\Pages\CreateExpense;
use App\Filament\Resources\ExpenseResource\Pages\EditExpense;
use App\Filament\Resources\ExpenseResource\Pages\ListExpenses;
use App\Models\Expense;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\Analytics\BusinessStatsService;
use App\Support\Billing\AdSpendFeed;
use App\Support\Billing\MonthlyProfit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Billing → Spending (App\Filament\Resources\ExpenseResource) and the advertising
 * cost that arrives by itself from the Google Ads account (App\Support\Billing\AdSpendFeed,
 * POST /api/ad-spend).
 */
class SpendingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow('2026-12-10 12:00:00');
        SiteSetting::set('pricing_exchange_rate_EGP', '50', 'billing');
        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function send(array $rows, string $from = '2026-11-05', string $to = '2026-12-10', ?string $token = null, string $account = '123-456-7890')
    {
        return $this->postJson('/api/ad-spend', [
            'account' => $account, 'currency' => 'EGP', 'from' => $from, 'to' => $to, 'rows' => $rows,
        ], ['X-Ad-Spend-Token' => $token ?? AdSpendFeed::token()]);
    }

    private function day(string $date, int $micros, string $campaign = '9', string $name = 'Search Egypt'): array
    {
        return ['date' => $date, 'campaign_id' => $campaign, 'campaign' => $name, 'cost_micros' => $micros, 'clicks' => 12, 'impressions' => 340, 'conversions' => 1.5];
    }

    public function test_only_the_sites_own_secret_is_taken(): void
    {
        // No secret made yet: nothing is accepted, an empty one included.
        $this->postJson('/api/ad-spend', ['account' => '1', 'currency' => 'EGP', 'from' => '2026-12-01', 'to' => '2026-12-02', 'rows' => []])->assertStatus(403);
        $this->postJson('/api/ad-spend', ['account' => '1', 'currency' => 'EGP', 'from' => '2026-12-01', 'to' => '2026-12-02', 'rows' => []], ['X-Ad-Spend-Token' => ''])->assertStatus(403);

        $token = AdSpendFeed::token();
        $this->assertSame(48, strlen($token));
        $this->assertSame($token, AdSpendFeed::token(), 'the same secret each time it is asked for');
        $this->send([$this->day('2026-12-01', 1_000_000)], token: 'wrong')->assertStatus(403);
        $this->assertSame(0, Expense::query()->count());

        $this->send([$this->day('2026-12-01', 1_000_000)])->assertOk();
        $this->assertSame(1, Expense::query()->count());

        // A new secret: the old script is refused.
        $new = AdSpendFeed::renewToken();
        $this->assertNotSame($token, $new);
        $this->send([$this->day('2026-12-02', 1_000_000)], token: $token)->assertStatus(403);
        $this->send([$this->day('2026-12-02', 1_000_000)], token: $new)->assertOk();
    }

    public function test_each_campaigns_day_is_kept_once_and_a_day_sent_again_replaces_itself(): void
    {
        // A day kept by hand, and another account's day: neither is the script's to touch.
        Expense::query()->create(['category' => Expense::ADS, 'label' => 'A poster', 'amount_minor' => 5000, 'currency' => 'USD', 'spent_on' => '2026-11-20']);
        $this->send([$this->day('2026-11-20', 9_000_000)], account: '999-999-9999')->assertOk();

        $this->send([
            $this->day('2026-11-05', 5_000_000_000),            // EGP 5,000.00
            $this->day('2026-11-06', 2_500_504_999),            // EGP 2,500.504999: to the piastre, 2,500.50
            $this->day('2026-11-06', 120_000_000, '10', 'Brand'), // a second campaign the same day
            $this->day('2026-12-01', 1_000_000_000),
            $this->day('2026-10-01', 7_000_000),                // outside the days it says it covers: not taken
            $this->day('2026-12-02', 0),                        // nothing spent: no row
        ])->assertOk()->assertJson(['ok' => true, 'kept' => 4, 'removed' => 0, 'total_minor' => 500000 + 250050 + 12000 + 100000, 'currency' => 'EGP']);

        $kept = Expense::query()->where('reference', 'like', 'google_ads:123-456-7890:%')->orderBy('reference')->get();
        $this->assertSame([
            'google_ads:123-456-7890:2026-11-05:9' => 500000,
            'google_ads:123-456-7890:2026-11-06:10' => 12000,
            'google_ads:123-456-7890:2026-11-06:9' => 250050,
            'google_ads:123-456-7890:2026-12-01:9' => 100000,
        ], $kept->pluck('amount_minor', 'reference')->all());
        $first = $kept->first();
        $this->assertSame([Expense::ADS, 'Google Ads · Search Egypt', 'EGP', '2026-11-05', Expense::SOURCE_GOOGLE_ADS, false],
            [$first->category, $first->label, $first->currency, $first->spent_on->format('Y-m-d'), $first->source, $first->repeats_monthly]);
        $this->assertSame(['account' => '123-456-7890', 'campaign_id' => '9', 'clicks' => 12, 'impressions' => 340, 'conversions' => 1.5], $first->meta);
        $this->assertTrue($first->isAutomatic());

        // The profit sheet takes them, in dollars at the site's rate: EGP 7,620.50 and EGP 1,000 at 50.
        // (The other account's EGP 9.00 and the poster's $50.00 are November's too.)
        $months = collect(MonthlyProfit::sheet()['months'])->keyBy('month');
        $this->assertSame(15241 + 18 + 5000, $months['2026-11']['spending']['ads']);
        $this->assertSame(2000, $months['2026-12']['spending']['ads']);

        // The next day's run sends the same days again, one corrected by Google, one campaign's day gone.
        $this->send([
            $this->day('2026-11-05', 4_900_000_000),
            $this->day('2026-11-06', 2_500_504_999),
            $this->day('2026-12-01', 1_000_000_000),
            $this->day('2026-12-09', 300_000_000),
        ])->assertOk()->assertJson(['kept' => 4, 'changed' => 2, 'removed' => 1]);

        $this->assertSame([
            'google_ads:123-456-7890:2026-11-05:9' => 490000,
            'google_ads:123-456-7890:2026-11-06:9' => 250050,
            'google_ads:123-456-7890:2026-12-01:9' => 100000,
            'google_ads:123-456-7890:2026-12-09:9' => 30000,
        ], Expense::query()->where('reference', 'like', 'google_ads:123-456-7890:%')->orderBy('reference')->pluck('amount_minor', 'reference')->all());
        $this->assertSame(1, Expense::query()->where('source', Expense::SOURCE_MANUAL)->count(), 'what was kept by hand stays');
        $this->assertSame(1, Expense::query()->where('reference', 'like', 'google_ads:999-999-9999:%')->count(), 'another account\'s days stay');

        // A later run covering fewer days leaves the earlier ones as they are.
        $this->send([$this->day('2026-12-09', 310_000_000)], from: '2026-12-05')->assertOk()->assertJson(['kept' => 1, 'removed' => 0]);
        $this->assertSame(4, Expense::query()->where('reference', 'like', 'google_ads:123-456-7890:%')->count());
        $this->assertSame(31000, Expense::query()->where('reference', 'google_ads:123-456-7890:2026-12-09:9')->value('amount_minor'));

        // Sent again with nothing changed: nothing is written.
        $before = Expense::query()->orderBy('id')->get(['id', 'updated_at'])->toArray();
        Carbon::setTestNow('2026-12-11 12:00:00');
        $this->send([$this->day('2026-12-09', 310_000_000)], from: '2026-12-05')->assertOk()->assertJson(['kept' => 1, 'changed' => 0, 'removed' => 0]);
        $this->assertSame($before, Expense::query()->orderBy('id')->get(['id', 'updated_at'])->toArray());
        Carbon::setTestNow('2026-12-10 12:00:00');

        $last = AdSpendFeed::lastReceived();
        $this->assertSame(['123-456-7890', 'EGP', '2026-12-05', '2026-12-10', 1, 31000], [$last['account'], $last['currency'], $last['from'], $last['to'], $last['rows'], $last['total_minor']]);
    }

    public function test_a_run_that_sends_no_cost_cannot_empty_the_months(): void
    {
        $this->send([$this->day('2026-11-05', 5_000_000_000), $this->day('2026-12-01', 1_000_000_000)], from: '2026-01-01')->assertOk();
        $before = Expense::query()->orderBy('id')->get()->toArray();
        $last = AdSpendFeed::lastReceived();

        // Google does not take a whole account's cost back: a run with nothing in it went wrong.
        $this->send([], from: '2026-01-01')->assertStatus(409)->assertJson(['ok' => false, 'error' => 'nothing_sent']);
        $this->send([$this->day('2026-11-05', 0)], from: '2026-01-01')->assertStatus(409);
        $this->assertSame($before, Expense::query()->orderBy('id')->get()->toArray());
        $this->assertSame($last, AdSpendFeed::lastReceived());

        // Where there is nothing to lose it is taken: days the site holds nothing for, an account that never spent.
        $this->send([], from: '2026-12-05')->assertOk()->assertJson(['kept' => 0, 'removed' => 0]);
        $this->send([], from: '2026-01-01', account: '555-555-5555')->assertOk()->assertJson(['kept' => 0, 'removed' => 0]);
        $this->assertSame($before, Expense::query()->orderBy('id')->get()->toArray());
    }

    /**
     * The script itself, run as Google Ads runs it (tests/Support/google-ads-account.mjs
     * stands in for the account), and what it sends given to the site.
     */
    public function test_the_script_run_as_google_ads_runs_it_fills_every_month_to_the_cent(): void
    {
        if (! Process::run(['node', '--version'])->successful()) {
            $this->markTestSkipped('node is not installed here');
        }
        config(['app.url' => 'https://example.test']);

        // Every day since the first of January for 15 campaigns: 5,160 rows, more than one part.
        // In Cairo it is already the 10th; one day before the first of January is not asked for.
        $rows = [['date' => '2025-12-31', 'id' => 1, 'name' => 'Before the start', 'micros' => 5_000_000, 'clicks' => 1, 'impressions' => 1, 'conversions' => 0]];
        $monthMicros = [];
        for ($day = Carbon::parse('2026-01-01'); $day->lte('2026-12-10'); $day = $day->copy()->addDay()) {
            for ($campaign = 1; $campaign <= 15; $campaign++) {
                // A cost is not always a whole piastre: Google counts in millionths.
                $micros = (100 + (($day->dayOfYear * 31 + $campaign * 7) % 977)) * 10_000 + (($day->dayOfYear * 1_313 + $campaign * 577) % 10_000);
                $rows[] = ['date' => $day->format('Y-m-d'), 'id' => $campaign, 'name' => 'Campaign '.$campaign, 'micros' => $micros, 'clicks' => $campaign, 'impressions' => 100, 'conversions' => 0.5];
                $monthMicros[$day->format('Y-m')] = ($monthMicros[$day->format('Y-m')] ?? 0) + $micros;
            }
        }
        // A campaign since removed: in the account's own cost for two days in March, but not in the list of campaigns.
        foreach ([['2026-03-14', 30_004_100], ['2026-03-20', 486_550_000]] as [$date, $micros]) {
            $rows[] = ['date' => $date, 'id' => 99, 'name' => 'Removed', 'micros' => $micros, 'clicks' => 3, 'impressions' => 30, 'conversions' => 0, 'unlisted' => true];
            $monthMicros['2026-03'] += $micros;
        }
        // A month on the site is the month's own cost rounded once to the piastre: never each row
        // rounded and then added (the real account's March differs by a piastre between the two).
        $whole = fn (array $micros): array => array_map(fn (int $month): int => (int) round($month / 10_000), $micros);
        $months = $whole($monthMicros);
        $eachRounded = [];
        foreach (array_slice($rows, 1) as $row) {
            $eachRounded[substr($row['date'], 0, 7)] = ($eachRounded[substr($row['date'], 0, 7)] ?? 0) + (int) round($row['micros'] / 10_000);
        }
        $this->assertNotSame([], array_diff_assoc($months, $eachRounded), 'in this account, rounding each row would not give every month');
        $account = function (array $rows, array $more = []) {
            $script = tempnam(sys_get_temp_dir(), 'ads-script');
            $scenario = tempnam(sys_get_temp_dir(), 'ads-account');
            file_put_contents($script, AdSpendFeed::script());
            file_put_contents($scenario, json_encode($more + ['now' => '2026-12-09T22:30:00Z', 'timezone' => 'Africa/Cairo', 'rows' => $rows]));
            $result = Process::run(['node', base_path('tests/Support/google-ads-account.mjs'), $script, $scenario]);
            @unlink($script);
            @unlink($scenario);

            return $result;
        };
        $run = function (array $rows, array $more = []) use ($account): array {
            $result = $account($rows, $more);
            $this->assertTrue($result->successful(), $result->errorOutput());

            return json_decode($result->output(), true);
        };

        // If Google Ads ever gives the cost under a name the script does not know, the run fails and
        // says so, before anything is sent: a cost is never taken for nothing.
        $unread = $account(array_slice($rows, 0, 40), ['cost_field' => 'none']);
        $this->assertFalse($unread->successful());
        $this->assertStringContainsString('without its cost. Nothing was sent to the site.', $unread->errorOutput());
        $this->assertSame([], json_decode($unread->output(), true));
        // The same when it is the account's own cost of a day that cannot be read.
        $unread = $account(array_slice($rows, 0, 40), ['account_cost_field' => 'none']);
        $this->assertFalse($unread->successful());
        $this->assertStringContainsString('without the account\'s cost. Nothing was sent to the site.', $unread->errorOutput());
        $this->assertSame([], json_decode($unread->output(), true));
        // Under its other spelling it is read all the same.
        $spelled = $run(array_slice($rows, 0, 40), ['cost_field' => 'cost_micros']);
        $this->assertSame((int) round(array_sum(array_column(array_slice($rows, 1, 39), 'micros')) / 10_000) * 10_000, array_sum(array_column($spelled[0]['body']['rows'], 'cost_micros')));

        $give = function (array $requests): array {
            $replies = [];
            foreach ($requests as $request) {
                $this->assertSame(['https://example.test/api/ad-spend', 'post', 'application/json'], [$request['url'], $request['method'], $request['type']]);
                $replies[] = $this->postJson('/api/ad-spend', $request['body'], $request['headers'])->assertOk()->json();
            }

            return $replies;
        };

        $requests = $run($rows);
        $this->assertGreaterThan(1, count($requests), 'sent in parts');
        $this->assertSame(AdSpendFeed::SINCE, $requests[0]['body']['from']);
        $this->assertSame('2026-12-10', end($requests)['body']['to']);
        foreach ($requests as $i => $request) {
            if ($i > 0) {
                $this->assertSame(Carbon::parse($requests[$i - 1]['body']['to'])->addDay()->format('Y-m-d'), $request['body']['from'], 'each part starts the day after the one before');
            }
        }
        $replies = $give($requests);
        $this->assertSame(count($rows) - 1, array_sum(array_column($replies, 'kept')));

        $kept = fn (): array => Expense::query()->where('source', Expense::SOURCE_GOOGLE_ADS)->get()
            ->groupBy(fn (Expense $expense): string => $expense->spent_on->format('Y-m'))
            ->map(fn ($month): int => (int) $month->sum('amount_minor'))->sortKeys()->all();
        $this->assertSame($months, $kept(), 'every month, to the piastre');
        // What no listed campaign explains is kept under its own name: March is the account's March.
        $other = Expense::query()->where('reference', 'like', '%:other')->orderBy('spent_on')->get();
        $this->assertSame([['2026-03-14', 'Google Ads · Not under a campaign listed'], ['2026-03-20', 'Google Ads · Not under a campaign listed']],
            $other->map(fn (Expense $expense): array => [$expense->spent_on->format('Y-m-d'), $expense->label])->all());
        // Each within a piastre of its own cost: what is carried from row to row is never more.
        $this->assertEqualsWithDelta(3000, $other[0]->amount_minor, 1);
        $this->assertEqualsWithDelta(48655, $other[1]->amount_minor, 1);
        // The run writes down each month's cost, to set beside the account's own pages.
        $shown = json_decode($account($rows, ['show_log' => true])->output(), true);
        $this->assertContains('2026-03: '.number_format($months['2026-03'] / 100, 2, '.', '').' EGP', $shown['log']);
        $this->assertContains('2026-12: '.number_format($months['2026-12'] / 100, 2, '.', '').' EGP', $shown['log']);
        $this->assertSame([], array_values(array_filter($shown['log'], fn (string $line): bool => str_contains($line, 'more than the account'))));
        $this->assertSame(count($rows) - 1, Expense::query()->count());
        $this->assertSame(0, Expense::query()->whereDate('spent_on', '<', '2026-01-01')->count());

        // The next run sends it all again: nothing is written, nothing removed.
        $again = $give($run($rows));
        $this->assertSame([0, 0], [array_sum(array_column($again, 'changed')), array_sum(array_column($again, 'removed'))]);
        $this->assertSame($months, $kept());

        // Then Google corrects one day down by EGP 1.00 and takes another campaign's day away.
        $corrected = array_values(array_filter($rows, fn (array $row): bool => ! ($row['date'] === '2026-03-15' && $row['id'] === 4)));
        $taken = collect($rows)->first(fn (array $row): bool => $row['date'] === '2026-03-15' && $row['id'] === 4)['micros'];
        foreach ($corrected as &$row) {
            if ($row['date'] === '2026-07-01' && $row['id'] === 2) {
                $row['micros'] -= 1_000_000;
            }
        }
        unset($row);
        $after = $give($run($corrected));
        $this->assertSame(1, array_sum(array_column($after, 'removed')));
        // July's day moved by whole piastres: that row alone. March's rows after the one taken away may each move by a piastre.
        $this->assertGreaterThanOrEqual(1, array_sum(array_column($after, 'changed')));
        $monthMicros['2026-03'] -= $taken;
        $monthMicros['2026-07'] -= 1_000_000;
        $this->assertSame($whole($monthMicros), $kept());
    }

    public function test_what_is_sent_has_to_make_sense(): void
    {
        $this->send([['date' => 'yesterday', 'cost_micros' => 5]])->assertStatus(422);
        $this->send([$this->day('2026-12-01', -5)])->assertStatus(422);
        $this->send([], from: '2026-12-10', to: '2026-12-01')->assertStatus(422);
        $this->postJson('/api/ad-spend', ['account' => '1', 'currency' => 'POUNDS', 'from' => '2026-12-01', 'to' => '2026-12-02', 'rows' => []], ['X-Ad-Spend-Token' => AdSpendFeed::token()])->assertStatus(422);
        $this->assertSame(0, Expense::query()->count());
    }

    public function test_the_script_to_paste_holds_this_sites_address_and_secret_and_only_reads(): void
    {
        config(['app.url' => 'https://example.test']);
        $script = AdSpendFeed::script();

        $this->assertStringContainsString("var SITE_URL = 'https://example.test/api/ad-spend';", $script);
        $this->assertStringContainsString("var SITE_TOKEN = '".AdSpendFeed::token()."';", $script);
        $this->assertStringContainsString("'X-Ad-Spend-Token': SITE_TOKEN", $script);
        $this->assertStringContainsString('metrics.cost_micros', $script);
        $this->assertStringContainsString('metrics.costMicros', $script, 'rows come back with their names in camel case');
        // Every day since before the first advertisement, each run: earlier months are never left empty.
        $this->assertStringContainsString("var SINCE = '2026-01-01';", $script);
        $this->assertStringContainsString("BETWEEN '\" + SINCE + \"' AND '", $script);
        foreach (['.pause(', '.enable(', '.remove(', 'mutate', '.setBudget', '.bidding('] as $change) {
            $this->assertStringNotContainsString($change, $script, 'it changes nothing in the account');
        }
    }

    public function test_spending_is_added_by_hand_in_the_currency_paid(): void
    {
        $this->actingAs($this->admin);
        $this->get(ExpenseResource::getUrl('index'))->assertOk()->assertSee('Spending')->assertSee('Automatic Google Ads spend');

        Livewire::test(CreateExpense::class)
            ->fillForm(['category' => Expense::SOFTWARE, 'label' => 'A design tool', 'amount' => '250.00', 'currency' => 'USD', 'spent_on' => '2026-10-28', 'repeats_monthly' => true])
            ->call('create')
            ->assertHasNoFormErrors();
        $tool = Expense::query()->where('label', 'A design tool')->firstOrFail();
        $this->assertSame([25000, 'USD', true, Expense::SOURCE_MANUAL], [$tool->amount_minor, $tool->currency, $tool->repeats_monthly, $tool->source]);

        // A provider's bill is one month's: it never repeats, whatever is sent.
        Livewire::test(CreateExpense::class)
            ->fillForm(['category' => Expense::AI_PROVIDER, 'label' => 'November, prepaid account', 'amount' => '60.07', 'currency' => 'USD', 'spent_on' => '2026-11-30', 'repeats_monthly' => true])
            ->call('create')
            ->assertHasNoFormErrors();
        $bill = Expense::query()->where('category', Expense::AI_PROVIDER)->firstOrFail();
        $this->assertSame([6007, false], [$bill->amount_minor, $bill->repeats_monthly]);

        Livewire::test(CreateExpense::class)
            ->fillForm(['category' => Expense::ADS, 'label' => '', 'amount' => '0', 'currency' => 'USD', 'spent_on' => '2026-11-30'])
            ->call('create')
            ->assertHasFormErrors(['label', 'amount']);

        // Changing it: the amount is shown as it was typed, and saved to the cent.
        Livewire::test(EditExpense::class, ['record' => $tool->getKey()])
            ->assertFormSet(['amount' => '250.00'])
            ->fillForm(['amount' => '199.99', 'ends_on' => '2026-11-28'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(19999, $tool->refresh()->amount_minor);

        $months = collect(MonthlyProfit::sheet()['months'])->keyBy('month');
        $this->assertSame(19999, $months['2026-10']['spending']['software']);
        $this->assertSame(19999, $months['2026-11']['spending']['software']);
        $this->assertSame(0, $months['2026-12']['spending']['software'], 'it ended in November');
        $this->assertSame(6007, $months['2026-11']['providers_billed_usd_minor']);

        Livewire::test(ListExpenses::class)->assertCanSeeTableRecords([$tool, $bill])->assertSee('199.99 USD');
    }

    public function test_a_credit_or_a_refund_is_kept_with_a_minus_and_taken_off_its_month(): void
    {
        $this->actingAs($this->admin);
        // November's advertising: EGP 9,880.03 of clicks, EGP 26.49 of taxes and fees, EGP 5.86 given back.
        Expense::query()->create(['category' => Expense::ADS, 'label' => 'Clicks', 'amount_minor' => 988003, 'currency' => 'EGP', 'spent_on' => '2026-11-30']);
        foreach ([['Taxes and fees', '26.49'], ['Credits from the advertiser', '-5.86']] as [$label, $amount]) {
            Livewire::test(CreateExpense::class)
                ->fillForm(['category' => Expense::ADS, 'label' => $label, 'amount' => $amount, 'currency' => 'EGP', 'spent_on' => '2026-11-30'])
                ->call('create')
                ->assertHasNoFormErrors();
        }
        $credit = Expense::query()->where('label', 'Credits from the advertiser')->firstOrFail();
        $this->assertSame(-586, $credit->amount_minor);

        // The month is what was really paid: EGP 9,900.66, at 50 to the dollar $198.01 (198.0132).
        $months = collect(MonthlyProfit::sheet()['months'])->keyBy('month');
        $this->assertSame(['EGP' => 988003 + 2649 - 586], $months['2026-11']['ads_paid']);
        $this->assertSame(19801, $months['2026-11']['spending']['ads']);
        $this->assertSame('EGP 9,900.66', MonthlyProfit::paid($months['2026-11']['ads_paid']));

        // It is shown as a credit, and changed like any other.
        Livewire::test(ListExpenses::class)->assertSee('−5.86 EGP (credit)');
        Livewire::test(EditExpense::class, ['record' => $credit->getKey()])
            ->assertFormSet(['amount' => '-5.86'])
            ->fillForm(['amount' => '-6.00'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(-600, $credit->refresh()->amount_minor);

        // A month with nothing but a credit: money back, shown with a plus on the Profit page.
        Expense::query()->create(['category' => Expense::STORES, 'label' => 'A refund', 'amount_minor' => -2500, 'currency' => 'USD', 'spent_on' => '2026-12-02']);
        $sheet = MonthlyProfit::sheet();
        $december = collect($sheet['months'])->firstWhere('month', '2026-12');
        $this->assertSame([-2500, -2500, 2500], [$december['spending']['stores'], $december['spending_usd_minor'], $december['profit_usd_minor']]);
        $this->get('/admin/profit')->assertOk()->assertSee('+$25.00');

        // A provider's bill is a cost, never a credit by itself: a minus is refused there.
        Livewire::test(CreateExpense::class)
            ->fillForm(['category' => Expense::AI_PROVIDER, 'label' => 'Courtesy credit', 'amount' => '-22.80', 'currency' => 'USD', 'spent_on' => '2026-11-30'])
            ->call('create')
            ->assertHasFormErrors(['amount']);
        $this->assertSame(0, Expense::query()->where('category', Expense::AI_PROVIDER)->count());

        // Nothing at all is still refused.
        Livewire::test(CreateExpense::class)
            ->fillForm(['category' => Expense::ADS, 'label' => 'Nothing', 'amount' => '0.00', 'currency' => 'USD', 'spent_on' => '2026-11-30'])
            ->call('create')
            ->assertHasFormErrors(['amount']);
    }

    public function test_what_arrives_by_itself_can_be_removed_but_not_rewritten(): void
    {
        $this->send([$this->day('2026-12-01', 1_000_000_000)])->assertOk();
        $sent = Expense::query()->firstOrFail();
        $byHand = Expense::query()->create(['category' => Expense::OTHER, 'label' => 'x', 'amount_minor' => 100, 'currency' => 'USD', 'spent_on' => '2026-12-01']);

        $this->actingAs($this->admin);
        $this->assertFalse(ExpenseResource::canEdit($sent));
        $this->assertTrue(ExpenseResource::canEdit($byHand));
        $this->get(ExpenseResource::getUrl('edit', ['record' => $sent]))->assertForbidden();
        $this->get(ExpenseResource::getUrl('edit', ['record' => $byHand]))->assertOk();
    }

    public function test_any_change_to_spending_throws_the_dashboards_kept_figures_away(): void
    {
        $key = BusinessStatsService::cacheKey(BusinessStatsService::DEFAULT_MONTHS);
        $kept = fn () => Cache::put($key, ['kept' => true], 600);

        $kept();
        $expense = Expense::query()->create(['category' => Expense::OTHER, 'label' => 'x', 'amount_minor' => 100, 'currency' => 'USD', 'spent_on' => '2026-12-01']);
        $this->assertFalse(Cache::has($key), 'added');

        $kept();
        $expense->update(['amount_minor' => 200]);
        $this->assertFalse(Cache::has($key), 'changed');

        $kept();
        $expense->delete();
        $this->assertFalse(Cache::has($key), 'removed');

        $kept();
        $this->send([$this->day('2026-12-01', 1_000_000_000)])->assertOk();
        $this->assertFalse(Cache::has($key), 'arrived by itself');

        $kept();
        $this->send([$this->day('2026-12-01', 1_000_000_000)])->assertOk()->assertJson(['changed' => 0]);
        $this->assertTrue(Cache::has($key), 'the same again changes nothing');
    }

    public function test_the_pages_are_the_admins_alone(): void
    {
        $this->actingAs(User::factory()->create());
        $this->get('/admin/spending')->assertForbidden();
        $this->get('/admin/profit')->assertForbidden();
    }
}
