<?php

/*
 * Read-only: the profit sheet as Billing → Profit shows it (App\Support\Billing\MonthlyProfit),
 * month by month in US cents, with how long it took to build, how far the site's record of
 * every provider reply goes back (provider_spend) and how much is kept in Billing → Spending.
 * Amounts and counts only. Nothing is written: on MySQL the session is READ ONLY before any query.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/stats/profit_months.php
 */

use App\Models\Expense;
use App\Services\Analytics\BusinessStatsService;
use App\Services\Analytics\ProviderCosts;
use App\Support\Billing\AdSpendFeed;
use App\Support\Billing\MonthlyProfit;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

ini_set('display_errors', 'stderr');

$root = getcwd();
if (! is_file($root.'/artisan')) {
    fwrite(STDERR, "Run this from the Laravel app root (no artisan file in {$root}).\n");
    exit(1);
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// An error anywhere stops the check as FAILED (left to Laravel, it would be shown and the run would still pass).
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'The check stopped on an error: '.$e::class.' ('.basename($e->getFile()).':'.$e->getLine().', code '.$e->getCode().")\nFAILED\n");
    exit(1);
});

$driver = DB::connection()->getDriverName();
if (in_array($driver, ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}

$out = ['generated_at' => now()->toIso8601String(), 'driver' => $driver];

foreach (['provider_spend', 'expenses'] as $table) {
    $out['tables'][$table] = Schema::hasTable($table) ? DB::table($table)->count() : 'missing';
}
// What the income side has to read: an empty payments table gives months with no income.
if (Schema::hasTable('payments')) {
    $out['payments'] = [
        'rows' => DB::table('payments')->count(),
        'with_a_paid_day' => DB::table('payments')->whereNotNull('paid_at')->count(),
        'first_paid' => substr((string) DB::table('payments')->min('paid_at'), 0, 10),
        'last_paid' => substr((string) DB::table('payments')->max('paid_at'), 0, 10),
    ];
}
if (! class_exists(MonthlyProfit::class) || in_array('missing', $out['tables'], true)) {
    $out['error'] = 'The profit sheet is not on this server yet (code or tables missing).';
    echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}

$out['ledger'] = [
    'counts_from' => ProviderCosts::ledgerFrom(),
    'first_hour' => DB::table('provider_spend')->min('hour'),
    'last_hour' => DB::table('provider_spend')->max('hour'),
    'by_provider_usd' => DB::table('provider_spend')->selectRaw('provider, sum(calls) as calls, sum(cost_usd) as cost_usd, sum(fallback_priced_calls) as fallback_priced_calls')
        ->groupBy('provider')->orderBy('provider')->get()
        ->map(fn ($row): array => ['provider' => $row->provider, 'calls' => (int) $row->calls, 'cost_usd' => round((float) $row->cost_usd, 4), 'fallback_priced_calls' => (int) $row->fallback_priced_calls])->all(),
    // Where in the site the replies were asked from (a job, a page, a command): a part of the
    // site missing here that members are using means its code is not recording.
    'by_source' => DB::table('provider_spend')->selectRaw('source, sum(calls) as calls, sum(cost_usd) as cost_usd, min(hour) as first_hour, max(hour) as last_hour')
        ->groupBy('source')->orderBy('source')->get()
        ->map(fn ($row): array => ['source' => $row->source, 'calls' => (int) $row->calls, 'cost_usd' => round((float) $row->cost_usd, 4), 'first_hour' => $row->first_hour, 'last_hour' => $row->last_hour])->all(),
];
$out['spending'] = Expense::query()->selectRaw('category, source, currency, count(*) as entries, sum(amount_minor) as amount_minor, min(spent_on) as first_day, max(spent_on) as last_day')
    ->groupBy('category', 'source', 'currency')->orderBy('category')->orderBy('source')->get()
    ->map(fn ($row): array => ['category' => $row->category, 'source' => $row->source, 'currency' => $row->currency, 'entries' => (int) $row->entries,
        'amount_minor' => (int) $row->amount_minor, 'first_day' => substr((string) $row->first_day, 0, 10), 'last_day' => substr((string) $row->last_day, 0, 10)])->all();
$last = AdSpendFeed::lastReceived();
$out['advertising_last_arrived'] = $last ? ['at' => $last['at'], 'from' => $last['from'], 'to' => $last['to'], 'rows' => $last['rows'], 'total_minor' => $last['total_minor'], 'currency' => $last['currency']] : null;

try {
    $started = microtime(true);
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    $sheet = MonthlyProfit::sheet();
    $out['built_in_ms'] = (int) round((microtime(true) - $started) * 1000);
    $out['queries'] = $queries;
    $out['fees_known'] = $sheet['fees_known'] ?? null;
    $out['ledger_from'] = $sheet['ledger_from'] ?? null;
    $out['rates'] = $sheet['rates'] ?? [];
    $out['unconverted'] = $sheet['unconverted'] ?? [];
    $out['months'] = $sheet['months'] ?? [];
    $out['totals'] = $sheet['totals'] ?? [];
} catch (Throwable $e) {
    $out['error'] = class_basename($e).': '.mb_substr($e->getMessage(), 0, 300);
}

// The dashboard's cards, the investor PDF and the Excel file read one snapshot of figures,
// not the sheet above: build it here as they do (kept nowhere) and set its money beside the sheet.
try {
    $started = microtime(true);
    $snapshot = app(BusinessStatsService::class)->build(12);
    $period = $snapshot['profit']['period'] ?? [];
    $out['dashboard'] = [
        'built_in_ms' => (int) round((microtime(true) - $started) * 1000),
        'errors' => array_map(fn ($message): string => mb_substr((string) $message, 0, 300), $snapshot['errors'] ?? []),
        // Built a moment after the sheet: a payment or a reply in between is the only honest difference.
        'all_time_same_as_sheet' => ($snapshot['profit']['all_time'] ?? null) == ($out['totals'] ?? []),
        'all_time' => array_intersect_key($snapshot['profit']['all_time'] ?? [], array_flip(['income_usd_minor', 'fees_usd_minor', 'providers_usd_minor', 'spending_usd_minor', 'profit_usd_minor'])),
        'period_months' => count($period['months'] ?? []),
        'period_totals' => $period['totals'] ?? null,
        'cost_30d' => $snapshot['unit_economics']['api_cost_30d'] ?? null,
        'cost_30d_complete' => $snapshot['unit_economics']['api_cost_30d_complete'] ?? null,
        'last_month' => $snapshot['unit_economics']['last_month'] ?? null,
        'this_month' => $snapshot['unit_economics']['this_month'] ?? null,
    ];
} catch (Throwable $e) {
    $out['dashboard'] = ['error' => class_basename($e).': '.mb_substr($e->getMessage(), 0, 300)];
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
