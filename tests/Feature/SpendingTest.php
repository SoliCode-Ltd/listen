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
