<?php

namespace Tests\Feature;

use App\Filament\Pages\Profit;
use App\Filament\Widgets\MoneyInAndOut;
use App\Models\Expense;
use App\Models\Payment;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\Analytics\ApiUsageStats;
use App\Services\Analytics\BusinessReportPdf;
use App\Services\Analytics\BusinessStatsExporter;
use App\Services\Analytics\BusinessStatsService;
use App\Services\Analytics\ProviderCosts;
use App\Support\Billing\MonthlyProfit;
use App\Support\Billing\StripeFeesByMonth;
use App\Support\ProviderSpendLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Money in and out by month (App\Support\Billing\MonthlyProfit) and the site's
 * count of what its AI providers cost (App\Services\Analytics\ProviderCosts):
 * every figure is worked out here by hand, to the cent.
 */
class MonthlyProfitTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private User $admin;

    private int $agentId;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        ProviderSpendLedger::forgetTable();
        Carbon::setTestNow('2026-12-10 12:00:00');
        SiteSetting::set('pricing_exchange_rate_EGP', '50', 'billing');
        $this->member = User::factory()->create();
        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->agentId = (int) DB::table('agents')->insertGetId([
            'user_id' => $this->member->id, 'public_id' => 'agent_1', 'name' => 'A', 'business_name' => 'B',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        ProviderSpendLedger::forgetTable();
        parent::tearDown();
    }

    private function voice(float $cost, string $when, ?User $by = null): void
    {
        DB::table('audio_generations')->insert([
            'user_id' => ($by ?? $this->member)->id, 'input_text' => 'x', 'target_language' => 'ar', 'status' => 'done',
            'tts_provider' => 'gemini', 'tts_model' => 'gemini-3.8-flash-tts', 'tts_cost_estimate_usd' => $cost,
            'api_calls' => 1, 'api_input_tokens' => 10, 'api_output_tokens' => 100, 'duration_seconds' => 4,
            'created_at' => $when, 'updated_at' => $when,
        ]);
    }

    private function demoVoice(float $cost, string $when): void
    {
        DB::table('demo_voice_generations')->insert([
            'primary_identity_hash' => 'demo-'.uniqid(), 'input_text' => 'hi', 'target_language' => 'ar',
            'voice_provider' => 'gemini', 'tts_model' => 'gemini-3.8-flash-tts', 'voice_name' => 'v', 'billable_chars' => 10,
            'duration_seconds' => 3, 'tts_cost_estimate_usd' => $cost, 'api_calls' => 1,
            'created_at' => $when, 'updated_at' => $when,
        ]);
    }

    private function conversation(string $channel, float $cost, string $when): void
    {
        DB::table('agent_conversations')->insert([
            'agent_id' => $this->agentId, 'user_id' => $this->member->id, 'public_id' => 'c_'.uniqid(), 'channel' => $channel,
            'status' => 'ended', 'started_at' => $when, 'cost_usd' => $cost, 'created_at' => $when, 'updated_at' => $when,
        ]);
    }

    private function transcript(float $cost, string $when): void
    {
        DB::table('transcriptions')->insert([
            'user_id' => $this->member->id, 'code' => 't_'.uniqid(), 'title' => 'T', 'cost_usd' => $cost,
            'created_at' => $when, 'updated_at' => $when,
        ]);
    }

    private function dub(string $when, string $status = 'ready'): void
    {
        DB::table('video_dubs')->insert([
            'user_id' => $this->member->id, 'status' => $status, 'dialect' => 'eg', 'voice' => 'v',
            // (2,000 text at $0.50 + 8,000 audio at $1 + 1,000 out at $3) / 1M = $0.012; 60 s of voice at 25 tokens and $9 = $0.0135.
            'report' => json_encode(['transcribe' => ['input_tokens' => 10000, 'audio_tokens' => 8000, 'output_tokens' => 1000], 'voicing' => ['voiced_seconds' => 60]]),
            'created_at' => $when, 'updated_at' => $when,
        ]);
    }

    private function ledger(string $hour, string $source, float $cost, string $model = 'gemini-3.8-flash-tts', int $fallback = 0): void
    {
        DB::table('provider_spend')->insert([
            'hour' => $hour, 'provider' => 'gemini', 'model' => $model, 'source' => $source, 'calls' => 3,
            'cost_usd' => $cost, 'fallback_priced_calls' => $fallback, 'created_at' => $hour, 'updated_at' => $hour,
        ]);
    }

    private function pay(string $method, int $minor, string $currency, string $when, int $refunded = 0, ?User $by = null): void
    {
        Payment::query()->create([
            'user_id' => ($by ?? $this->member)->id, 'reference' => 'ref_'.uniqid('', true), 'method' => $method,
            'amount_minor' => $minor, 'refunded_minor' => $refunded, 'currency' => $currency, 'paid_at' => $when,
        ]);
    }

    private function spend(string $category, int $minor, string $currency, string $on, array $more = []): void
    {
        Expense::query()->create($more + ['category' => $category, 'label' => 'x', 'amount_minor' => $minor, 'currency' => $currency, 'spent_on' => $on]);
    }

    private function seedEverything(): void
    {
        // What each feature kept for itself, before the record of every reply.
        $this->voice(19.41, '2026-10-15 10:00:00');
        $this->voice(27.30, '2026-11-10 10:00:00');
        $this->voice(0.02, '2026-11-10 11:00:00', $this->admin);
        $this->demoVoice(12.35, '2026-11-11 10:00:00');
        $this->conversation('widget', 6.71, '2026-11-12 10:00:00');
        $this->conversation('chat', 2.19, '2026-11-13 10:00:00');
        $this->transcript(0.27, '2026-11-14 10:00:00');
        $this->dub('2026-11-15 10:00:00');
        $this->dub('2026-11-15 11:00:00', 'failed'); // a failed dub has no cost worked out

        // December: the record starts on the 3rd in the afternoon, so it counts from the 4th.
        $this->voice(2.00, '2026-12-02 10:00:00');
        $this->voice(1.50, '2026-12-03 09:00:00');
        $this->ledger('2026-12-03 15:00:00', 'job:GenerateAudioJob', 1.00); // a part day: left to the voices' own figure
        $this->ledger('2026-12-04 08:00:00', 'job:GenerateAudioJob', 5.00);
        $this->ledger('2026-12-05 08:00:00', 'route:voice-design.design', 0.50);
        $this->ledger('2026-12-06 08:00:00', 'command:tts:showcase', 0.25, 'gemini-2.5-flash', 3);
        $this->ledger('2026-12-06 09:00:00', 'route:agent-api.chat-message', 0.30, 'gemini-3.8-flash');
        $this->ledger('2026-12-06 09:00:00', 'route:something.new', 0.05, 'gemini-3.8-flash');
        // Already in the record: never counted a second time from their own tables.
        $this->voice(9.99, '2026-12-05 10:00:00');
        $this->conversation('chat_link', 0.30, '2026-12-06 09:05:00');
        $this->transcript(0.40, '2026-12-08 10:00:00');
        $this->dub('2026-12-08 10:00:00');
        // The real-time voice of a call never passes through the site: its own count stays.
        $this->conversation('link', 0.80, '2026-12-07 10:00:00');
    }

    /** What was paid in and what was spent, for the scenario every figure below is worked out from. */
    private function seedMoney(): void
    {
        $this->pay(Payment::METHOD_CARD, 24000, 'usd', '2026-10-20 10:00:00', 300);
        $this->pay(Payment::METHOD_CARD, 100260, 'usd', '2026-11-15 10:00:00');
        $this->pay(Payment::METHOD_INSTAPAY, 176700, 'EGP', '2026-11-16 10:00:00');
        $this->pay(Payment::METHOD_GOOGLE_PAY, 38361, 'usd', '2026-12-02 10:00:00');
        $this->pay(Payment::METHOD_CARD, 999900, 'usd', '2026-11-17 10:00:00', 0, $this->admin); // an admin's own: never income

        // What Google's own bills say: one account in October, two in November, none yet for December.
        $this->spend(Expense::AI_PROVIDER, 4500, 'USD', '2026-10-31');
        $this->spend(Expense::AI_PROVIDER, 6000, 'USD', '2026-11-30');
        $this->spend(Expense::AI_PROVIDER, 726, 'USD', '2026-11-30');
        // Advertising, paid in pounds, a day at a time.
        $this->spend(Expense::ADS, 500000, 'EGP', '2026-11-05', ['source' => Expense::SOURCE_GOOGLE_ADS, 'reference' => 'google_ads:1:2026-11-05:9']);
        $this->spend(Expense::ADS, 250050, 'EGP', '2026-11-06', ['source' => Expense::SOURCE_GOOGLE_ADS, 'reference' => 'google_ads:1:2026-11-06:9']);
        $this->spend(Expense::ADS, 100000, 'egp', '2026-12-01', ['source' => Expense::SOURCE_GOOGLE_ADS, 'reference' => 'google_ads:1:2026-12-01:9']);
        // A subscription paid on the 28th of each month: October and November so far.
        $this->spend(Expense::SOFTWARE, 25000, 'USD', '2026-10-28', ['repeats_monthly' => true]);
        $this->spend(Expense::STORES, 9900, 'USD', '2026-10-01');
        $this->spend(Expense::STORES, 2500, 'USD', '2026-11-09');
        // A server paid on the 15th from September, stopped after November's.
        $this->spend(Expense::HOSTING, 1400, 'USD', '2026-09-15', ['repeats_monthly' => true, 'ends_on' => '2026-11-15']);
        // Dated later this month: not spent yet.
        $this->spend(Expense::OTHER, 1000, 'USD', '2026-12-25');
    }

    public function test_the_sites_count_uses_each_features_figure_before_the_record_and_the_record_after_never_both(): void
    {
        $this->seedEverything();

        $costs = (new ProviderCosts(new ApiUsageStats(DB::connection()->getDriverName(), now(), now()->startOfMonth()), now()))->build();
        $months = collect($costs['monthly'])->keyBy('month');

        $this->assertSame('2026-12-04', $costs['ledger_from']);
        $this->assertSame(['2026-10', '2026-11', '2026-12'], $months->keys()->all());

        $this->assertSame('features', $months['2026-10']['basis']);
        $this->assertSame(19.41, $months['2026-10']['total']);

        $november = $months['2026-11'];
        $this->assertSame('features', $november['basis']);
        $this->assertSame(27.30, $november['by_feature'][ProviderCosts::MEMBER_VOICES]);
        $this->assertSame(0.02, $november['by_feature'][ProviderCosts::TEAM]);
        $this->assertSame(12.35, $november['by_feature'][ProviderCosts::DEMO]);
        $this->assertSame(8.90, $november['by_feature'][ProviderCosts::AGENTS], 'the call and the chat');
        $this->assertSame(0.27, $november['by_feature'][ProviderCosts::SPEECH_TO_TEXT]);
        $this->assertSame(0.0255, $november['by_feature'][ProviderCosts::DUBBING]);
        $this->assertSame(0.0, $november['by_feature'][ProviderCosts::DESIGN], 'not counted before the record');
        $this->assertSame(48.8655, $november['total']);

        $december = $months['2026-12'];
        $this->assertSame('both', $december['basis']);
        $this->assertSame(8.50, $december['by_feature'][ProviderCosts::MEMBER_VOICES], '2.00 + 1.50 of its own, then 5.00 of the record');
        $this->assertSame(0.50, $december['by_feature'][ProviderCosts::DESIGN]);
        $this->assertSame(0.25, $december['by_feature'][ProviderCosts::TEAM]);
        $this->assertSame(1.10, $december['by_feature'][ProviderCosts::AGENTS], 'the chat in the record and the call the browser counted');
        $this->assertSame(0.0, $december['by_feature'][ProviderCosts::SPEECH_TO_TEXT]);
        $this->assertSame(0.0, $december['by_feature'][ProviderCosts::DUBBING]);
        $this->assertSame(0.05, $december['by_feature'][ProviderCosts::OTHER]);
        $this->assertSame(10.40, $december['total']);

        $this->assertSame(round(19.41 + 48.8655 + 10.40, 6), $costs['all_time']['total']);
        // The last 30 days start on 10 November.
        $this->assertSame(round(48.8655 + 10.40, 6), $costs['last_30d']['total']);

        // What the record holds for the last 30 days, the part day left out.
        $this->assertSame(15, $costs['ledger']['calls_30d']);
        $this->assertSame(3, $costs['ledger']['fallback_priced_calls_30d']);
        $this->assertSame('job:GenerateAudioJob', $costs['ledger']['sources_30d'][0]['source']);
        $this->assertSame(5.0, $costs['ledger']['sources_30d'][0]['cost_usd']);
    }

    public function test_with_no_record_yet_every_month_is_each_features_own_figure(): void
    {
        $this->voice(3.00, '2026-12-05 10:00:00');
        $this->conversation('chat', 0.30, '2026-12-06 09:05:00');
        // A record that started today has no whole day yet.
        $this->ledger('2026-12-10 08:00:00', 'job:GenerateAudioJob', 5.00);

        $costs = (new ProviderCosts(new ApiUsageStats(DB::connection()->getDriverName(), now(), now()->startOfMonth()), now()))->build();

        $this->assertNull($costs['ledger_from']);
        $this->assertSame(3.30, $costs['monthly'][0]['total']);
        $this->assertSame('features', $costs['monthly'][0]['basis']);
    }

    public function test_each_month_is_income_less_fees_providers_and_spending_and_columns_add_up_to_their_totals(): void
    {
        $this->seedEverything();

        $this->seedMoney();

        $sheet = MonthlyProfit::sheet();
        $months = collect($sheet['months'])->keyBy('month');

        $this->assertSame(['2026-12', '2026-11', '2026-10', '2026-09'], array_column($sheet['months'], 'month'));
        $this->assertSame('2026-12-04', $sheet['ledger_from']);
        $this->assertSame(['EGP' => 50.0], $sheet['rates']);
        $this->assertSame([], $sheet['unconverted']);

        $september = $months['2026-09'];
        $this->assertSame(0, $september['income_usd_minor']);
        $this->assertSame(1400, $september['spending']['hosting']);
        $this->assertSame(-1400, $september['profit_usd_minor']);

        $october = $months['2026-10'];
        $this->assertSame(23700, $october['income_usd_minor'], '$240.00 less $3.00 refunded');
        $this->assertSame('bill', $october['providers_basis']);
        $this->assertSame(4500, $october['providers_usd_minor']);
        $this->assertSame(4500, $october['providers_billed_usd_minor']);
        $this->assertSame(1941, $october['providers_counted_usd_minor']);
        $this->assertSame(['ads' => 0, 'software' => 25000, 'stores' => 9900, 'hosting' => 1400, 'other' => 0], $october['spending']);
        $this->assertSame(4500 + 25000 + 9900 + 1400, $october['spending_usd_minor']);
        $this->assertSame(23700 - 40800, $october['profit_usd_minor']);

        $november = $months['2026-11'];
        $this->assertSame(100260 + 3534, $november['income_usd_minor'], '$1,002.60 and EGP 1,767 at 50 to the dollar');
        $this->assertSame(6726, $november['providers_usd_minor'], 'the two bills');
        $this->assertSame(4887, $november['providers_counted_usd_minor'], '$48.8655 to the cent');
        $this->assertSame(15001, $november['spending']['ads'], 'EGP 7,500.50 at 50 to the dollar');
        $this->assertSame(25000, $november['spending']['software']);
        $this->assertSame(2500, $november['spending']['stores']);
        $this->assertSame(1400, $november['spending']['hosting']);
        $this->assertSame(6726 + 15001 + 25000 + 2500 + 1400, $november['spending_usd_minor']);
        $this->assertSame(103794 - 50627, $november['profit_usd_minor']);
        $this->assertFalse($november['current']);

        $december = $months['2026-12'];
        $this->assertTrue($december['current']);
        $this->assertSame(38361, $december['income_usd_minor']);
        $this->assertSame('count', $december['providers_basis'], 'no bill kept yet: the site\'s own count');
        $this->assertNull($december['providers_billed_usd_minor']);
        $this->assertSame(1040, $december['providers_usd_minor']);
        $this->assertSame('both', $december['providers_count_basis']);
        $this->assertSame(2000, $december['spending']['ads']);
        $this->assertSame(0, $december['spending']['software'], 'the 28th has not come');
        $this->assertSame(0, $december['spending']['hosting'], 'it ended in November');
        $this->assertSame(0, $december['spending']['other'], 'dated the 25th');
        $this->assertSame(38361 - 3040, $december['profit_usd_minor']);

        // Every column adds up to its total, to the cent.
        $t = $sheet['totals'];
        foreach (['income_usd_minor', 'fees_usd_minor', 'providers_usd_minor', 'providers_counted_usd_minor', 'spending_usd_minor', 'profit_usd_minor'] as $column) {
            $this->assertSame(array_sum(array_column($sheet['months'], $column)), $t[$column], $column);
        }
        foreach (MonthlyProfit::SPENDING as $category) {
            $this->assertSame(array_sum(array_map(fn (array $row): int => $row['spending'][$category], $sheet['months'])), $t['spending'][$category], $category);
        }
        $this->assertSame(165855, $t['income_usd_minor']);
        $this->assertSame(4500 + 6726 + 1040, $t['providers_usd_minor']);
        $this->assertSame(11226, $t['providers_billed_usd_minor']);
        $this->assertSame(2, $t['months_with_a_bill']);
        $this->assertSame(17001, $t['spending']['ads']);
        $this->assertSame(['EGP' => 850050], $t['ads_paid'], 'as it was paid: EGP 8,500.50');
        $this->assertSame(['EGP' => 750050], $november['ads_paid']);
        $this->assertSame('EGP 8,500.50', MonthlyProfit::paid($t['ads_paid']));
        $this->assertSame(50000, $t['spending']['software']);
        $this->assertSame(12400, $t['spending']['stores']);
        $this->assertSame(4200, $t['spending']['hosting']);
        $this->assertSame($t['income_usd_minor'] - $t['spending_usd_minor'], $t['profit_usd_minor']);
        $this->assertSame(165855 - (12266 + 17001 + 50000 + 12400 + 4200), $t['profit_usd_minor']);

        // A part of the sheet has its own totals.
        $autumn = MonthlyProfit::since($sheet, '2026-11');
        $this->assertSame(['2026-12', '2026-11'], array_column($autumn['months'], 'month'));
        $this->assertSame(103794 + 38361, $autumn['totals']['income_usd_minor']);
        $this->assertSame(53167 + 35321, $autumn['totals']['profit_usd_minor']);

        // The dashboard's figures are these.
        $build = app(BusinessStatsService::class)->build(3);
        $this->assertSame([], $build['errors']);
        $this->assertSame(['2026-12', '2026-11', '2026-10'], array_column($build['profit']['period']['months'], 'month'));
        $this->assertSame($t['profit_usd_minor'], $build['profit']['all_time']['profit_usd_minor']);
        $unit = $build['unit_economics'];
        $this->assertSame(round(48.8655 + 10.40, 2), $unit['api_cost_30d'], 'every part of the site, not the voices alone');
        $this->assertSame('2026-11', $unit['last_month']['month']);
        $this->assertSame(1037.94, $unit['last_month']['income_usd']);
        $this->assertSame(67.26, $unit['last_month']['providers_usd']);
        $this->assertSame('bill', $unit['last_month']['providers_basis']);
        $this->assertSame(round((103794 - 6726) / 103794, 4), $unit['last_month']['margin_after_providers']);
        $this->assertSame(531.67, $unit['last_month']['profit_usd']);
        $this->assertSame(round(53167 / 103794, 4), $unit['last_month']['profit_margin']);
        $this->assertSame('2026-12', $unit['this_month']['month']);
        $this->assertSame('count', $unit['this_month']['providers_basis']);
    }

    public function test_the_report_the_spreadsheet_and_the_admin_pages_show_exactly_these_figures(): void
    {
        $this->seedEverything();
        $this->seedMoney();
        // Stripe's fees as they were last read: card fees each month, and its own fee in November.
        config(['cashier.secret' => 'sk_test_reading']);
        Cache::forever(StripeFeesByMonth::CACHE_KEY, ['months' => [
            '2026-10' => ['card' => ['USD' => 696], 'stripe' => [], 'complete' => true],
            '2026-11' => ['card' => ['USD' => 2938], 'stripe' => ['USD' => 300], 'complete' => true],
            '2026-12' => ['card' => ['USD' => 1142], 'stripe' => [], 'complete' => true],
        ], 'settled' => [], 'read_at' => now()->toIso8601String(), 'error' => null]);
        $snapshot = app(BusinessStatsService::class)->build(3);
        $this->assertSame([], $snapshot['errors']);

        // The investor PDF's Income and spending page: whole cents, oldest month first.
        $report = app(BusinessReportPdf::class);
        $data = $report->viewData($snapshot);
        $rows = collect($data['profit']['rows'])->keyBy('label');
        $only = fn (array $row): array => array_intersect_key($row, array_flip(['income', 'fees', 'providers', 'ads', 'other', 'profit', 'counted', 'partial']));
        $this->assertSame(['October 2026', 'November 2026', 'December 2026'], array_column($data['profit']['rows'], 'label'));
        $this->assertEquals(['income' => 23700, 'fees' => 696, 'providers' => 4500, 'ads' => 0, 'other' => 36300, 'profit' => -17796, 'counted' => false, 'partial' => false], $only($rows['October 2026']));
        $this->assertEquals(['income' => 103794, 'fees' => 3238, 'providers' => 6726, 'ads' => 15001, 'other' => 28900, 'profit' => 49929, 'counted' => false, 'partial' => false], $only($rows['November 2026']));
        $this->assertEquals(['income' => 38361, 'fees' => 1142, 'providers' => 1040, 'ads' => 2000, 'other' => 0, 'profit' => 34179, 'counted' => true, 'partial' => true], $only($rows['December 2026']));
        $this->assertSame(['income' => 165855, 'fees' => 5076, 'providers' => 12266, 'ads' => 17001, 'other' => 65200, 'profit' => 66312], $data['profit']['totals']);
        foreach ($data['profit']['rows'] as $row) {
            $this->assertSame($row['income'] - $row['fees'] - $row['providers'] - $row['ads'] - $row['other'], $row['profit'], $row['label'].': a row\'s own arithmetic');
        }
        $this->assertTrue($data['profit']['fees_known']);
        $totals = $data['profit']['totals'];
        $this->assertSame($totals['income'] - $totals['fees'] - $totals['providers'] - $totals['ads'] - $totals['other'], $totals['profit']);

        $kpi = collect($data['kpis'])->firstWhere('label', 'Margin after AI costs');
        $this->assertSame('93.5%', $kpi['value'], '($1,037.94 − $67.26) / $1,037.94');
        $this->assertSame('November 2026: income after AI provider costs', $kpi['note']);
        $this->assertNull(collect($data['kpis'])->firstWhere('label', 'Gross margin'));

        $html = view('reports.business-analytics', $data)->render();
        foreach (['$1,037.94', '$32.38', '$67.26', '$150.01', '$289.00', '$499.29', '−$177.96', '$10.40*', '$1,658.55', '$50.76', '$122.66', '$170.01', '$652.00', '$663.12', '$59.27', '08 · Income and spending', '09 · Notes'] as $shown) {
            $this->assertStringContainsString($shown, $html, $shown);
        }
        $this->assertStringNotContainsString('Gross margin', $html);
        $this->assertStringNotContainsString('not read', $html);
        // The last 30 days start before the site recorded every reply, and a count is never the bill: both are said.
        $this->assertFalse($snapshot['unit_economics']['api_cost_30d_complete']);
        $this->assertStringContainsString('AI provider cost, all features, as counted*', $html);
        $this->assertStringContainsString('Its record of every request does not cover all of the 30 days yet.', $html);
        $this->assertStringContainsString('the providers\' bills can differ either way', $html);
        // Voices are a part of the whole: $27.30 + $12.35 in November, $3.50 before the record and $5.00 in it.
        $this->assertSame(48.15, $snapshot['unit_economics']['voices_cost_30d']);
        $this->assertLessThanOrEqual($snapshot['unit_economics']['api_cost_30d'], $snapshot['unit_economics']['voices_cost_30d']);
        $pdf = $report->render($snapshot);
        $this->assertStringStartsWith('%PDF-', $pdf);
        // The cover and nine numbered pages: none runs over onto a page of its own.
        $this->assertSame(10, preg_match_all('#/Type\s*/Page\b(?!s)#', $pdf));

        // An amount with cents shows them at any size, so rows add up to their total.
        $this->assertSame('$1,234.56', $report->money(1234.56));
        $this->assertSame('$1,234', $report->money(1234));
        $this->assertSame('$9', $report->money(9.0));
        $this->assertSame('−$0.50', $report->money(-0.5));

        // The spreadsheet: the same months, in dollars from the same cents.
        $sheets = app(BusinessStatsExporter::class)->sheets($snapshot);
        $profit = collect($sheets['Profit by month'])->keyBy(0);
        $this->assertSame(['Month', 'Paid by members (after refunds)', 'Payments', 'Stripe fees', 'AI providers', 'AI providers figure used', 'AI providers: counted by the site', 'AI providers: the provider\'s bill',
            'Advertising', 'Subscriptions and tools', 'App store accounts', 'Servers and domains', 'Other', 'All spending', 'Profit'], $sheets['Profit by month'][0]);
        $this->assertEquals(['2026-11', 1037.94, 2, 32.38, 67.26, 'the provider\'s bill', 48.87, 67.26, 150.01, 250.0, 25.0, 14.0, 0.0, 538.65, 499.29], $profit['2026-11']);
        $this->assertEquals(['2026-12 (so far)', 383.61, 1, 11.42, 10.4, 'the site\'s count', 10.4, '', 20.0, 0.0, 0.0, 0.0, 0.0, 41.82, 341.79], $profit['2026-12 (so far)']);
        $this->assertEquals(663.12, $profit['Total, selected period'][14]);
        $this->assertEquals(649.12, $profit['Total since the start'][14], 'September\'s $14.00 server is before the period');
        $byPart = collect($sheets['AI cost by part'])->keyBy(0);
        $this->assertSame(array_merge(['Month', 'How it was counted'], ProviderCosts::FEATURES, ['Counted (USD)']), $sheets['AI cost by part'][0]);
        foreach (['2026-10', '2026-11', '2026-12'] as $month) {
            $this->assertEqualsWithDelta($byPart[$month][count($byPart[$month]) - 1], array_sum(array_slice($byPart[$month], 2, count(ProviderCosts::FEATURES))), 0.000001, $month.': the parts add up to the month');
        }
        $this->assertEquals(48.87, $byPart['2026-11'][count($byPart['2026-11']) - 1]);
        // The last whole month comes first on the sheet, then this month so far.
        $unitRows = collect($sheets['API usage'])->filter(fn ($row) => isset($row[0]));
        $this->assertEquals(59.27, $unitRows->firstWhere(0, 'Every part of the site, as the site counted it (USD)')[1]);
        $this->assertSame([499.29, 341.79], $unitRows->where(0, 'Profit (USD)')->pluck(1)->all());
        $this->assertSame(['93.5%', '≈ 97.3% (by the site\'s count)'], $unitRows->where(0, 'Left after AI providers')->pluck(1)->all());

        // The file to download from Billing → Profit.
        $csv = array_map('str_getcsv', explode("\n", trim(substr(MonthlyProfit::csv(), 3))));
        $this->assertSame('2026-09', $csv[1][0]);
        $this->assertSame(['2026-11', '1037.94', '2', '32.38', '67.26', 'the provider\'s bill', '48.87', '67.26', '150.01', '250.00', '25.00', '14.00', '0.00', '538.65', '499.29'], $csv[3]);
        // Counted by the site: $19.41 + $48.87 + $10.40.
        $this->assertSame(['Total', '1658.55', '4', '50.76', '122.66', '', '78.68', '112.26', '170.01', '500.00', '124.00', '42.00', '0.00', '1009.43', '649.12'], $csv[5]);

        // Billing → Profit and the dashboard's card.
        $this->actingAs($this->admin);
        Livewire::test(Profit::class)
            ->assertSee('November 2026')
            ->assertSee('$499.29')
            ->assertSee('−$177.96')
            ->assertSee('$649.12')
            ->assertSee('$112.26')
            ->assertSee('2 of 4 months')
            ->assertSee('EGP 8,500.50')
            ->assertSee('From 4 December 2026 the site records every reply');
        Livewire::test(MoneyInAndOut::class, ['filters' => ['months' => 3]])
            ->assertSee('Profit in Nov 2026')
            ->assertSee('$499.29')
            ->assertSee('$1,037.94 in − $538.65 out')
            ->assertSee('Dec 2026 so far')
            ->assertSee('$341.79')
            ->assertSee('$649.12')
            ->assertSee('93.5%')
            ->assertDontSee('≈')
            ->assertDontSee('fees are missing')
            ->assertSee('Stripe $50.76');
        Livewire::test(Profit::class)->assertDontSee('fees are missing')->assertSee('Stripe $50.76');
    }

    public function test_what_is_not_known_is_said_never_shown_as_nothing_or_as_a_whole_figure(): void
    {
        $this->seedEverything();
        $this->seedMoney();
        // No bill kept for November, and Stripe never read.
        Expense::query()->where('category', Expense::AI_PROVIDER)->where('spent_on', '>=', '2026-11-01')->delete();
        $snapshot = app(BusinessStatsService::class)->build(3);
        $this->assertSame([], $snapshot['errors']);

        // November's AI cost is the site's count, not what the provider charged: no margin is printed on it.
        $last = $snapshot['unit_economics']['last_month'];
        $this->assertSame(['2026-11', 'count', false], [$last['month'], $last['providers_basis'], $last['providers_billed']]);
        $report = app(BusinessReportPdf::class);
        $data = $report->viewData($snapshot);
        $kpi = collect($data['kpis'])->firstWhere('label', 'Margin after AI costs');
        $this->assertSame(['—', 'November 2026: provider bill not recorded yet'], [$kpi['value'], $kpi['note']]);
        $this->assertNull($data['lastMonth']['margin_after_providers']);

        // Fees Stripe was never asked for are "not read" in every file, and the totals say so.
        $this->assertFalse($data['profit']['fees_known']);
        $rows = collect($data['profit']['rows'])->keyBy('label');
        $this->assertFalse($rows['November 2026']['fees_known']);
        $this->assertTrue($rows['November 2026']['counted']);
        $html = view('reports.business-analytics', $data)->render();
        // The three months paid by card and the total: none of them is printed as $0.00.
        $this->assertSame(4, substr_count($html, 'not read†'));
        $this->assertStringContainsString('$48.87*', $html);
        $this->assertStringContainsString('† Payment fees could not be read in full', $html);
        $this->assertStringContainsString('Margin after AI costs (November 2026)</td><td class="num">—</td>', $html);

        $sheets = app(BusinessStatsExporter::class)->sheets($snapshot);
        $november = collect($sheets['Profit by month'])->firstWhere(0, '2026-11');
        $this->assertSame('not read', $november[3]);
        $this->assertSame('not read', collect($sheets['Profit by month'])->firstWhere(0, 'Total since the start')[3]);
        $this->assertSame('the site\'s count', $november[5]);
        $this->assertStringContainsString('could not be read in full', (string) collect($sheets['Profit by month'])->last()[0]);
        $this->assertStringContainsString('2026-11,1037.94,2,"not read",48.87', MonthlyProfit::csv());
        $this->assertStringContainsString('Total,1658.55,4,"not read",', MonthlyProfit::csv());

        $this->actingAs($this->admin);
        Livewire::test(MoneyInAndOut::class, ['filters' => ['months' => 3]])
            ->assertSee('≈ 95.3%')
            ->assertSee('add the bill for the true figure')
            ->assertSee('fees are missing for some months, so profit there is before them')
            ->assertSee('Stripe not read');
        // The Profit page marks the months whose fees are missing and says what that does to the profit.
        Livewire::test(Profit::class)
            ->assertSee('fees are missing for some months (marked —): there, the profit is before')
            ->assertSee('Stripe not read')
            ->assertSee('$48.87');
    }

    public function test_the_bill_can_be_above_the_sites_count_or_below_it_and_only_a_bill_gives_the_investors_margin(): void
    {
        // The site counts each reply at the list price; the provider charges after its own free allowance,
        // discounts and tax. Three months as Google charged them, beside what the site counted.
        $this->voice(8.11, '2026-04-10 10:00:00');
        $this->voice(4.70, '2026-06-10 10:00:00');
        $this->voice(25.77, '2026-10-10 10:00:00');
        $this->spend(Expense::AI_PROVIDER, 642, 'USD', '2026-04-30');
        $this->spend(Expense::AI_PROVIDER, 470, 'USD', '2026-06-30');
        $this->spend(Expense::AI_PROVIDER, 4868, 'USD', '2026-10-31');
        // A whole month in the record of every reply, with no bill yet: still a count.
        $this->ledger('2026-10-31 08:00:00', 'job:GenerateAudioJob', 0.01);
        $this->ledger('2026-11-10 08:00:00', 'job:GenerateAudioJob', 40.00);
        $this->pay(Payment::METHOD_CARD, 20000, 'usd', '2026-11-15 10:00:00');
        // A credit kept by mistake as a month's bill is not a bill: May stays on the count.
        $this->voice(3.33, '2026-05-10 10:00:00');
        $this->spend(Expense::AI_PROVIDER, -2280, 'USD', '2026-05-31');

        $months = collect(MonthlyProfit::sheet()['months'])->keyBy('month');
        $this->assertSame([642, 811, 'bill'], [$months['2026-04']['providers_usd_minor'], $months['2026-04']['providers_counted_usd_minor'], $months['2026-04']['providers_basis']]);
        $this->assertSame([4868, 2577], [$months['2026-10']['providers_usd_minor'], $months['2026-10']['providers_counted_usd_minor']]);
        $this->assertSame([333, 'count', null], [$months['2026-05']['providers_usd_minor'], $months['2026-05']['providers_basis'], $months['2026-05']['providers_billed_usd_minor']]);
        $this->assertSame(333, $months['2026-05']['spending_usd_minor'], 'the credit is not taken off anything else either');
        $this->assertSame(['count', 'record', 4000], [$months['2026-11']['providers_basis'], $months['2026-11']['providers_count_basis'], $months['2026-11']['providers_usd_minor']]);
        $this->assertSame(642 + 470 + 4868, MonthlyProfit::sheet()['totals']['providers_billed_usd_minor']);

        // The page says which way each month differs, and never calls the difference "not counted".
        $this->actingAs($this->admin);
        $page = $this->get('/admin/profit')->assertOk()
            ->assertSee('Bill above (+) or below (−) the count')
            ->assertSee('−$1.69')
            ->assertSee('(26% of the bill)')
            ->assertSee('+$22.91')
            ->assertSee('(47% of the bill)')
            ->assertSee('the same')
            ->assertSee('It can be above it')
            ->assertDontSee('Not counted by the site')
            ->assertDontSee('read low');
        $this->assertSame(1, substr_count($page->getContent(), 'the same'), 'June alone: $4.70 billed, $4.70 counted');

        // November was recorded in full, but a count at list prices is not what was charged:
        // the investors' margin waits for the bill, and the admin's card says "about".
        $snapshot = app(BusinessStatsService::class)->build(3);
        $this->assertSame([], $snapshot['errors']);
        $last = $snapshot['unit_economics']['last_month'];
        $this->assertSame(['2026-11', 'count', false, 0.8], [$last['month'], $last['providers_basis'], $last['providers_billed'], $last['margin_after_providers']]);
        $data = app(BusinessReportPdf::class)->viewData($snapshot);
        $kpi = collect($data['kpis'])->firstWhere('label', 'Margin after AI costs');
        $this->assertSame(['—', 'November 2026: provider bill not recorded yet'], [$kpi['value'], $kpi['note']]);
        $html = view('reports.business-analytics', $data)->render();
        $this->assertStringContainsString('Margin after AI costs (November 2026)</td><td class="num">—</td>', $html);
        $this->assertStringContainsString('the two can differ either way', $html);
        $this->assertStringNotContainsString('can be lower than', $html);
        Livewire::test(MoneyInAndOut::class, ['filters' => ['months' => 3]])
            ->assertSee('≈ 80.0%')
            ->assertSee('which can differ from the bill either way')
            ->assertDontSee('at most');

        // With November's bill kept, the margin is printed from it.
        $this->spend(Expense::AI_PROVIDER, 6107, 'USD', '2026-11-30');
        $data = app(BusinessReportPdf::class)->viewData(app(BusinessStatsService::class)->build(3));
        $this->assertSame('69.5%', collect($data['kpis'])->firstWhere('label', 'Margin after AI costs')['value'], '($200.00 − $61.07) / $200.00');
    }

    public function test_cents_are_shared_between_parts_so_they_add_up_to_the_total(): void
    {
        $this->assertSame(['a' => 34, 'b' => 33, 'c' => 33], MonthlyProfit::split(['a' => 1.0, 'b' => 1.0, 'c' => 1.0], 100));
        $this->assertSame(['a' => 1, 'b' => 0], MonthlyProfit::split(['a' => 0.006, 'b' => 0.004], 1));
        $this->assertSame(['a' => 0, 'b' => 0], MonthlyProfit::split(['a' => 0.0, 'b' => 0.0], 0));
        $shares = MonthlyProfit::split(['a' => 27.32, 'b' => 12.35, 'c' => 6.71, 'd' => 2.19, 'e' => 0.27, 'f' => 0.0255], 4887);
        $this->assertSame(4887, array_sum($shares));
        $this->assertSame(['a' => 2732, 'b' => 1235, 'c' => 671, 'd' => 219, 'e' => 27, 'f' => 3], $shares);
    }

    public function test_a_currency_with_no_rate_is_said_and_left_out_and_a_month_with_nothing_paid_has_no_margin(): void
    {
        $this->spend(Expense::ADS, 500000, 'XTS', '2026-11-05');
        $this->spend(Expense::ADS, 1000, 'USD', '2026-11-05');

        $sheet = MonthlyProfit::sheet();

        $this->assertContains('XTS', $sheet['unconverted']);
        $this->assertSame(1000, $sheet['months'][1]['spending']['ads']);
        $this->assertSame('$10.00', MonthlyProfit::usd(1000));
        $this->assertSame('−$10.00', MonthlyProfit::usd(-1000));

        $unit = app(BusinessStatsService::class)->build(3)['unit_economics'];
        $this->assertNull($unit['last_month']['margin_after_providers']);
        $this->assertSame(-10.0, $unit['last_month']['profit_usd']);
    }

    public function test_one_that_repeats_is_paid_on_the_same_day_each_month_or_the_months_last_day(): void
    {
        $rent = new Expense(['spent_on' => '2026-08-31', 'repeats_monthly' => true]);
        $this->assertSame(['2026-08-31', '2026-09-30', '2026-10-31', '2026-11-30'], $rent->paidOn(Carbon::parse('2026-12-10')));

        $ended = new Expense(['spent_on' => '2026-08-31', 'repeats_monthly' => true, 'ends_on' => '2026-09-30']);
        $this->assertSame(['2026-08-31', '2026-09-30'], $ended->paidOn(Carbon::parse('2026-12-10')));

        $once = new Expense(['spent_on' => '2026-12-10', 'repeats_monthly' => false]);
        $this->assertSame(['2026-12-10'], $once->paidOn(Carbon::parse('2026-12-10 00:00:01')));
        $this->assertSame([], $once->paidOn(Carbon::parse('2026-12-09')));
    }
}
