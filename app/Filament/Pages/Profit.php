<?php

namespace App\Filament\Pages;

use App\Filament\Resources\ExpenseResource;
use App\Models\Expense;
use App\Services\Analytics\ApiUsageStats;
use App\Services\Analytics\ProviderCosts;
use App\Support\Billing\MonthlyProfit;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Billing → Profit: every month's money in and money out, and what is left
 * (App\Support\Billing\MonthlyProfit), with the totals since the start. Below it,
 * the AI providers' cost two ways, never mixed: what the provider's own bill says
 * (kept in Billing → Spending) beside what the site counted, and the site's count
 * by part of the site (App\Services\Analytics\ProviderCosts).
 */
class Profit extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-scale';

    protected static string|\UnitEnum|null $navigationGroup = 'Billing';

    // Right after Income in the Billing menu.
    protected static ?int $navigationSort = 6;

    protected static ?string $title = 'Profit';

    protected static ?string $slug = 'profit';

    protected string $view = 'filament.pages.profit';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('spending')
                ->label('Add or change spending')
                ->icon('heroicon-o-banknotes')
                ->url(fn (): string => ExpenseResource::getUrl('index')),
            Action::make('download')
                ->label('Download all months')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->tooltip('Every month and the totals as a CSV file, for Excel or Google Sheets.')
                ->action(fn () => response()->streamDownload(
                    fn () => print (MonthlyProfit::csv()),
                    'listen-profit-'.now()->format('Y-m-d').'.csv',
                    ['Content-Type' => 'text/csv']
                )),
        ];
    }

    protected function getViewData(): array
    {
        $now = now();
        $costs = (new ProviderCosts(new ApiUsageStats(DB::connection()->getDriverName(), $now->copy(), $now->copy()->startOfMonth()), $now->copy()))->build();
        $sheet = MonthlyProfit::sheet($now, $costs);
        $lastWhole = collect($sheet['months'])->firstWhere('current', false);
        $thisMonth = collect($sheet['months'])->firstWhere('current', true);

        return [
            'sheet' => $sheet,
            'totals' => $sheet['totals'],
            'lastWhole' => $lastWhole,
            'thisMonth' => $thisMonth,
            'costs' => $costs,
            'features' => ProviderCosts::FEATURES,
            'categories' => collect(MonthlyProfit::SPENDING)->mapWithKeys(fn (string $c): array => [$c => Expense::categoryLabel($c)])->all(),
            'usd' => fn (int $minor): string => MonthlyProfit::usd($minor),
            // Money out with a minus; a month where the credits were more than the spending, with a plus.
            'out' => fn (int $minor): string => $minor === 0 ? '—' : ($minor > 0 ? '−' : '+').MonthlyProfit::usd(abs($minor)),
            'dollars' => fn (float $usd): string => abs($usd) < 0.005 ? '—' : '$'.number_format($usd, 2),
            'monthLabel' => fn (string $ym): string => Carbon::createFromFormat('Y-m-d', $ym.'-01')->format('F Y'),
            'spendingUrl' => ExpenseResource::getUrl('index'),
        ];
    }
}
