<?php

namespace App\Filament\Pages;

use App\Support\Billing\MonthlyIncome;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;

/**
 * Billing → Income: what members paid each month of a chosen year, after refunds and Stripe's
 * fees, in US dollars (App\Support\Billing\MonthlyIncome), with the year's totals. Opens without
 * waiting for Stripe: its fees are kept (App\Support\Billing\StripeFeesByMonth).
 */
class Income extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-presentation-chart-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Billing';

    // Right after Payments in the Billing menu.
    protected static ?int $navigationSort = 5;

    protected static ?string $title = 'Income';

    protected static ?string $slug = 'income';

    protected string $view = 'filament.pages.income';

    #[Url]
    public ?int $year = null;

    public function mount(): void
    {
        $this->year ??= (int) now()->format('Y');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('downloadYear')
                ->label(fn (): string => 'Download '.$this->year)
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->tooltip('This year\'s months as a CSV file, for Excel or Google Sheets.')
                ->action(fn () => response()->streamDownload(
                    fn () => print (MonthlyIncome::csv((int) $this->year)),
                    'listen-income-'.$this->year.'.csv',
                    ['Content-Type' => 'text/csv']
                )),
            Action::make('downloadAll')
                ->label('Download all years')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->action(fn () => response()->streamDownload(
                    fn () => print (MonthlyIncome::csv()),
                    'listen-income-all-'.now()->format('Y-m-d').'.csv',
                    ['Content-Type' => 'text/csv']
                )),
        ];
    }

    protected function getViewData(): array
    {
        $sheet = MonthlyIncome::sheet();
        $years = MonthlyIncome::years($sheet);
        if (! in_array((int) $this->year, $years, true)) {
            $this->year = $years[0];
        }
        $chosen = MonthlyIncome::year($sheet, (int) $this->year);
        $previous = MonthlyIncome::year($sheet, (int) $this->year - 1);
        $best = collect($chosen['months'])->where('current', false)->sortByDesc('net_usd_minor')->first();

        return [
            'sheet' => $sheet,
            'years' => $years,
            'chosen' => $chosen,
            'previousNet' => $previous['months'] === [] ? null : $previous['totals']['net_usd_minor'],
            'best' => $best && $best['net_usd_minor'] > 0 ? $best : null,
            'money' => fn (array $amounts): string => MonthlyIncome::money($amounts),
            'usd' => fn (int $minor): string => '$'.number_format($minor / 100, 2),
            'monthLabel' => fn (string $ym): string => Carbon::createFromFormat('Y-m-d', $ym.'-01')->format('F'),
            'change' => fn (?float $ratio): string => $ratio === null ? '—' : ($ratio >= 0 ? '+' : '−').number_format(abs($ratio) * 100, 0).'%',
        ];
    }
}
