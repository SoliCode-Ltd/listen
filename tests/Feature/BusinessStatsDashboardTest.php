<?php

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\ApiCostChart;
use App\Filament\Widgets\ApiUsageBreakdown;
use App\Filament\Widgets\ApiUsageKpis;
use App\Filament\Widgets\BusinessBreakdowns;
use App\Filament\Widgets\BusinessGrowthChart;
use App\Filament\Widgets\BusinessGrowthKpis;
use App\Filament\Widgets\BusinessProductKpis;
use App\Filament\Widgets\BusinessRevenueChart;
use App\Filament\Widgets\BusinessRevenueKpis;
use App\Filament\Widgets\BusinessSources;
use App\Filament\Widgets\BusinessUsageChart;
use App\Filament\Widgets\ExpectedIncome;
use App\Filament\Widgets\MoneyInAndOut;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\Analytics\BusinessReportPdf;
use App\Services\Analytics\BusinessStatsExporter;
use App\Services\Analytics\BusinessStatsService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

class BusinessStatsDashboardTest extends TestCase
{
    use RefreshDatabase;

    private function seedBusinessData(): array
    {
        $free = DB::table('plans')->insertGetId([
            'slug' => 'free-test', 'name' => 'Free Test', 'price_cents' => 0, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $starter = DB::table('plans')->insertGetId([
            'slug' => 'starter-test', 'name' => 'Starter Test', 'price_cents' => 900, 'is_active' => true,
            'stripe_price_monthly' => 'price_starter_test_m', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $admin = User::factory()->create(['is_admin' => true, 'created_at' => now()->subDays(3)]);
        $active = User::factory()->create(['created_at' => now()->subDays(40)]);
        $idle = User::factory()->create(['created_at' => now()->subDays(2)]);
        $paying = User::factory()->create(['created_at' => now()->subDays(10)]);

        foreach ([$admin, $active, $idle] as $user) {
            DB::table('subscriptions')->insert(['user_id' => $user->id, 'plan_id' => $free, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('subscriptions')->insert(['user_id' => $paying->id, 'plan_id' => $starter, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('billing_subscriptions')->insert([
            'user_id' => $paying->id, 'type' => 'default', 'stripe_id' => 'sub_test_1', 'stripe_status' => 'active',
            'stripe_price' => 'price_starter_test_m', 'created_at' => now()->subDays(10), 'updated_at' => now(),
        ]);

        $generation = fn (User $user, string $status, $when) => DB::table('audio_generations')->insert([
            'user_id' => $user->id, 'input_text' => 'hello', 'target_language' => 'ar', 'status' => $status,
            'tts_provider' => 'google_cloud', 'tts_latency_ms' => 1500, 'billable_chars' => 100,
            'duration_seconds' => 60, 'tts_cost_estimate_usd' => 0.01, 'created_at' => $when, 'updated_at' => $when,
        ]);
        $generation($active, 'done', now()->subDays(5));
        $generation($active, 'failed', now()->subDays(4));
        $generation($paying, 'done', now()->subDays(1));
        $generation($admin, 'done', now()->subDays(1));

        // Gemini logs no cost: 60 s of audio and 400 characters are priced from config/analytics.php.
        DB::table('audio_generations')->insert([
            'user_id' => $paying->id, 'input_text' => 'hello', 'target_language' => 'ar', 'status' => 'done',
            'tts_provider' => 'gemini', 'tts_model' => 'gemini-2.5-flash-preview-tts', 'tts_latency_ms' => 20000,
            'billable_chars' => 400, 'duration_seconds' => 60, 'tts_cost_estimate_usd' => 0,
            'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2),
        ]);
        DB::table('demo_voice_generations')->insert([
            'primary_identity_hash' => 'demo-1', 'input_text' => 'hi', 'target_language' => 'ar',
            'voice_provider' => 'google_cloud', 'voice_name' => 'ar-XA-Wavenet-A', 'billable_chars' => 1000,
            'duration_seconds' => 30, 'created_at' => now()->subDays(3), 'updated_at' => now()->subDays(3),
        ]);

        return compact('admin');
    }

    public function test_the_twelve_months_are_whole_calendar_months_on_the_last_days_of_a_month(): void
    {
        // From the 29th-31st, going back months before the month's start overflows into the next month.
        foreach (['2026-10-31 12:00' => '2025-11', '2027-03-29 08:00' => '2026-04', '2026-12-31 23:30' => '2026-01'] as $now => $first) {
            $this->travelTo($now);

            $s = app(BusinessStatsService::class)->build(12);

            $this->assertCount(12, $s['monthly'], $now);
            $this->assertSame($first, array_values($s['monthly'])[0]['month'], $now);
            $this->assertSame(substr($now, 0, 7), array_values($s['monthly'])[11]['month'], $now);
        }
    }

    public function test_snapshot_counts_members_and_excludes_admins(): void
    {
        $this->seedBusinessData();

        $s = app(BusinessStatsService::class)->build(12);

        $this->assertSame([], $s['errors']);
        $this->assertSame(3, $s['members']['total']);
        $this->assertSame(1, $s['members']['admins']);
        $this->assertSame(2, $s['members']['new_30d']);
        $this->assertSame(2, $s['engagement']['activated']);
        $this->assertSame(2, $s['engagement']['active_30d']);
        $this->assertSame(4, $s['generations']['last_30d']);
        $this->assertSame(1, $s['generations']['failed_30d']);
        $this->assertSame(1, $s['revenue']['paying_stripe']);
        $this->assertSame(900, $s['revenue']['mrr_cents']);
        $this->assertSame(1, $s['revenue']['members_on_paid_plans']);
        $this->assertCount(12, $s['monthly']);
        $this->assertSame(3, array_sum(array_column($s['monthly'], 'signups')));
        $this->assertSame('google_cloud', $s['providers'][0]['provider']);
        $this->assertSame(3, $s['providers'][0]['generations']);
    }

    public function test_a_plan_sold_with_a_standing_offer_counts_at_what_its_members_pay(): void
    {
        $this->seedBusinessData();
        // "$12.86 less 30% for as long as they stay subscribed": the member pays $9.00 a month.
        $starter = Plan::query()->where('slug', 'starter-test')->sole();
        $starter->forceFill(['price_cents' => 1286, 'discount_percentage' => 30, 'discount_duration' => Plan::DISCOUNT_FOREVER,
            'discount_ends_at' => now()->addDays(5)])->save();
        SiteSetting::set(Plan::PRICE_OFFER_MAIN_PRICES, json_encode(['starter-test' => 1286]), 'billing');

        $s = app(BusinessStatsService::class)->build(12);
        $row = collect($s['plans'])->firstWhere('plan', 'Starter Test');

        // Stripe is not read in tests: the estimate, never the $12.86 nobody pays.
        $this->assertSame('list_price', $s['revenue']['mrr_source']);
        $this->assertSame(900, $s['revenue']['mrr_cents']);
        $this->assertSame(9.0, (float) $row['price_monthly_usd']);
        $this->assertSame(9.0, (float) $row['mrr_usd']);

        // The offer run out: its holders still pay $9.00, and a new buyer pays $12.86.
        $starter->forceFill(['discount_ends_at' => now()->subDay()])->save();
        $s = app(BusinessStatsService::class)->build(12);
        $this->assertSame(900, $s['revenue']['mrr_cents']);
        $this->assertSame(12.86, (float) collect($s['plans'])->firstWhere('plan', 'Starter Test')['price_monthly_usd']);
    }

    public function test_api_usage_includes_demo_and_admins_and_estimates_missing_costs(): void
    {
        $this->seedBusinessData();

        $api = app(BusinessStatsService::class)->build(12)['api_usage'];
        $t = $api['totals_30d'];

        // 4 Google member/admin generations logged at $0.01, Gemini estimated at its model's list
        // price (25 audio tokens a second at $10, 100 text tokens at $0.50), demo WaveNet estimated.
        $gemini = (60 * 25 * 10.0 + 400 / 4 * 0.5) / 1_000_000;
        $demo = 1000 / 1_000_000 * 16;
        $this->assertSame(6, $t['requests']);
        $this->assertSame(400 + 1000 + 4 * 100, $t['chars']);
        $this->assertSame(round(0.04 + $gemini + $demo, 2), $t['cost']);
        // Delivered audio only: the failed generation's reserved minute is not audio.
        $this->assertSame(round((3 * 60 + 60 + 30) / 60, 1), $t['audio_minutes']);
        $this->assertEqualsWithDelta(0.01, $t['admin_cost'], 0.0001);
        $this->assertEqualsWithDelta($demo, $t['demo_cost'], 0.006);

        $models = collect($api['by_model_30d'])->keyBy('model');
        $this->assertTrue($models->has('Gemini · gemini-2.5-flash-preview-tts'));
        $this->assertSame(round($gemini, 2), $models['Gemini · gemini-2.5-flash-preview-tts']['cost_usd']);
        $this->assertSame(round($gemini / 400 * 1000, 4), $models['Gemini · gemini-2.5-flash-preview-tts']['cost_per_1k_chars']);
        $this->assertSame('estimated', $models['Gemini · gemini-2.5-flash-preview-tts']['cost_basis']);
        $this->assertTrue($models->has('Google Cloud TTS · Wavenet'));

        config(['analytics.gemini_tts.free_tier' => true]);
        $free = app(BusinessStatsService::class)->build(12)['api_usage']['by_model_30d'];
        $this->assertSame(0.0, (float) collect($free)->firstWhere('model', 'Gemini · gemini-2.5-flash-preview-tts')['cost_usd']);
    }

    public function test_period_is_limited_to_known_values(): void
    {
        $this->assertSame(6, BusinessStatsService::normalizeMonths('6'));
        $this->assertSame(BusinessStatsService::DEFAULT_MONTHS, BusinessStatsService::normalizeMonths('999'));
        $this->assertSame(BusinessStatsService::DEFAULT_MONTHS, BusinessStatsService::normalizeMonths(null));
    }

    public function test_excel_report_has_every_sheet(): void
    {
        $this->seedBusinessData();
        $path = tempnam(sys_get_temp_dir(), 'report-test-');

        app(BusinessStatsExporter::class)->toXlsx(app(BusinessStatsService::class)->build(6), $path);

        $reader = new Reader;
        $reader->open($path);
        $names = [];
        $summary = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            $names[] = $sheet->getName();
            if ($sheet->getName() === 'Summary') {
                foreach ($sheet->getRowIterator() as $row) {
                    $values = $row->toArray();
                    $summary[$values[1]] = $values[2];
                }
            }
        }
        $reader->close();
        unlink($path);

        $this->assertSame(['Summary', 'Monthly', 'Cohorts', 'Plans', 'Profit by month', 'AI cost by part', 'API usage', 'API by model (30d)', 'API by model (period)', 'API monthly', 'Plan quota usage', 'Countries', 'Regions', 'Member sources', 'Payments by source', 'Breakdowns'], $names);
        $this->assertEquals(3, $summary['Total members (excl. admins)']);
        // No Stripe key in tests: the list-price estimate, and the sheet says which.
        $this->assertSame('List-price estimate (Stripe not read)', $summary['MRR source']);
        $this->assertEquals(9, $summary['MRR (USD)']);
        $this->assertEquals(1, $summary['Paying by card']);
    }

    public function test_admin_dashboard_renders_and_downloads_report(): void
    {
        ['admin' => $admin] = $this->seedBusinessData();

        $this->actingAs($admin)->get('/admin')->assertOk()->assertSee('Investor report (PDF)')->assertSee('Raw data (Excel)');
        $this->assertSame(
            ['ApiCostChart', 'ApiUsageBreakdown', 'ApiUsageKpis', 'BusinessBreakdowns', 'BusinessGrowthChart', 'BusinessGrowthKpis', 'BusinessPaymentMethods', 'BusinessProductKpis', 'BusinessRevenueChart', 'BusinessRevenueKpis', 'BusinessSources', 'BusinessUsageChart', 'ExpectedIncome', 'MoneyInAndOut'],
            collect(Filament::getPanel('admin')->getWidgets())->map(fn ($w) => class_basename($w))->sort()->values()->all(),
            'Only the business widgets should be on the dashboard.'
        );

        Livewire::actingAs($admin)
            ->test(Dashboard::class)
            ->callAction('downloadReport')
            ->assertFileDownloaded();

        Livewire::actingAs($admin)
            ->test(Dashboard::class)
            ->callAction('downloadInvestorReport')
            ->assertFileDownloaded('listen-studio-business-report-'.now()->format('Y-m-d').'.pdf');
    }

    public function test_no_report_is_made_when_a_part_of_the_figures_could_not_be_worked_out(): void
    {
        ['admin' => $admin] = $this->seedBusinessData();
        $snapshot = app(BusinessStatsService::class)->build(6);
        $this->assertSame([], $snapshot['errors']);
        $snapshot['errors'] = ['profit' => 'The database went away.'];
        $snapshot['profit'] = [];
        $this->mock(BusinessStatsService::class, fn ($mock) => $mock->shouldReceive('snapshot')->andReturn($snapshot));

        foreach (['downloadInvestorReport', 'downloadReport'] as $action) {
            Livewire::actingAs($admin)
                ->test(Dashboard::class)
                ->callAction($action)
                ->assertNotified('The report was not made')
                ->assertNoFileDownloaded();
        }
    }

    public function test_investor_pdf_is_a_real_pdf_with_the_headline_numbers(): void
    {
        $this->seedBusinessData();
        $snapshot = app(BusinessStatsService::class)->build(6);
        $report = app(BusinessReportPdf::class);

        $pdf = $report->render($snapshot);
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertGreaterThan(10_000, strlen($pdf));

        $data = $report->viewData($snapshot);
        $this->assertSame('3', $data['kpis'][0]['value'], 'members exclude admins');
        $this->assertSame('$9', $data['kpis'][5]['value'], 'MRR from the Starter card subscription');
        $this->assertNotEmpty($data['highlights']);
        $html = view('reports.business-analytics', $data)->render();
        $this->assertStringNotContainsString('Blocked', $html, 'internal moderation figures stay out of the investor report');
        $this->assertStringNotContainsString('@example', $html, 'no personal data');
    }

    public function test_investor_pdf_renders_for_a_brand_new_site(): void
    {
        $pdf = app(BusinessReportPdf::class)->render(app(BusinessStatsService::class)->build(3));

        $this->assertStringStartsWith('%PDF-', $pdf);
    }

    public function test_dashboard_widgets_render(): void
    {
        ['admin' => $admin] = $this->seedBusinessData();
        $this->actingAs($admin);

        foreach ([
            BusinessGrowthKpis::class => 'Members',
            BusinessRevenueKpis::class => 'MRR (estimate)',
            ExpectedIncome::class => 'Expected monthly income',
            BusinessProductKpis::class => 'Failure rate',
            BusinessBreakdowns::class => 'Signup cohorts',
            BusinessSources::class => 'Where members come from',
            BusinessGrowthChart::class => 'Growth',
            BusinessUsageChart::class => 'Usage',
            BusinessRevenueChart::class => 'Monetisation',
            ApiUsageKpis::class => 'Every part of the site',
            MoneyInAndOut::class => 'Money in and out',
            ApiCostChart::class => 'API cost',
            ApiUsageBreakdown::class => 'Gemini · gemini-2.5-flash-preview-tts',
        ] as $widget => $text) {
            Livewire::test($widget, ['filters' => ['months' => 6]])->assertSee($text);
        }
    }
}
