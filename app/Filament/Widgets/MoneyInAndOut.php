<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\Profit;
use App\Filament\Widgets\Concerns\UsesBusinessStats;
use App\Models\Expense;
use App\Support\Billing\MonthlyProfit;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * What is left each month after everything spent: what members paid after refunds,
 * less Stripe's fees, the AI providers and what is kept in Billing → Spending
 * (App\Support\Billing\MonthlyProfit). The full table is Billing → Profit.
 */
class MoneyInAndOut extends BaseWidget
{
    use UsesBusinessStats;

    protected static ?int $sort = -31;

    protected ?string $pollingInterval = null;

    protected ?string $heading = 'Money in and out';

    protected function getColumns(): int
    {
        return 4;
    }

    protected function getDescription(): ?string
    {
        $profit = $this->stats()['profit'] ?? [];
        $notes = [];
        if (! ($profit['fees_known'] ?? true)) {
            $notes[] = 'Stripe\'s fees are missing for some months, so profit there is before them.';
        }
        if (($profit['unconverted'] ?? []) !== []) {
            $notes[] = 'No exchange rate for '.implode(', ', $profit['unconverted']).': amounts in it are not counted.';
        }

        return trim('What members paid after refunds, less Stripe\'s fees, the AI providers and what is kept in Billing → Spending. Whole months in UTC, in US dollars. '.implode(' ', $notes));
    }

    protected function getStats(): array
    {
        $s = $this->stats();
        $profit = $s['profit'] ?? null;
        if (! $profit) {
            return [
                Stat::make('Profit', '—')
                    ->description('Could not be worked out just now. Press Refresh numbers.')
                    ->color('gray'),
            ];
        }
        $months = collect($profit['period']['months'] ?? []);
        $last = $months->firstWhere('current', false);
        $this_ = $months->firstWhere('current', true);
        $all = $profit['all_time'] ?? [];
        $url = Profit::getUrl();
        $usd = fn (int $minor): string => MonthlyProfit::usd($minor);
        $inOut = fn (array $row): string => $usd($row['income_usd_minor']).' in − '.$usd($row['spending_usd_minor']).' out';
        $colour = fn (int $minor): string => $minor > 0 ? 'success' : ($minor < 0 ? 'danger' : 'gray');
        $providers = fn (array $row): string => $usd($row['providers_usd_minor']).($row['providers_basis'] === 'bill' ? ' (the provider\'s bill)' : ' (counted by the site, no bill kept yet)');
        $leftAfterProviders = $last && $last['income_usd_minor'] > 0
            ? ($last['income_usd_minor'] - $last['providers_usd_minor']) / $last['income_usd_minor']
            : null;
        // A count from before the site recorded every reply left features out: the true figure is lower.
        $whole = $last && ($last['providers_basis'] === 'bill' || $last['providers_count_basis'] === 'record');

        return [
            Stat::make($last ? 'Profit in '.static::monthLabel($last['month']) : 'Profit last month', $last ? $usd($last['profit_usd_minor']) : '—')
                ->description($last ? $inOut($last) : 'No whole month in this period')
                ->descriptionIcon('heroicon-m-scale')
                ->color($last ? $colour($last['profit_usd_minor']) : 'gray')
                ->url($url),
            Stat::make($this_ ? static::monthLabel($this_['month']).' so far' : 'This month so far', $this_ ? $usd($this_['profit_usd_minor']) : '—')
                ->description($this_ ? $inOut($this_) : '')
                ->descriptionIcon('heroicon-m-calendar')
                ->color($this_ ? $colour($this_['profit_usd_minor']) : 'gray')
                ->url($url),
            Stat::make('Profit since the start', $usd((int) ($all['profit_usd_minor'] ?? 0)))
                ->description($usd((int) ($all['income_usd_minor'] ?? 0)).' in − '.$usd((int) ($all['spending_usd_minor'] ?? 0)).' out, '.(int) ($all['months'] ?? 0).' months')
                ->descriptionIcon('heroicon-m-banknotes')
                ->color($colour((int) ($all['profit_usd_minor'] ?? 0)))
                ->url($url),
            Stat::make('Spent since the start', $usd((int) ($all['spending_usd_minor'] ?? 0)))
                ->description('Advertising '.$usd((int) ($all['spending'][Expense::ADS] ?? 0)).' · AI providers '.$usd((int) ($all['providers_usd_minor'] ?? 0)).' · Stripe '.$usd((int) ($all['fees_usd_minor'] ?? 0)))
                ->descriptionIcon('heroicon-m-arrow-trending-down')
                ->url($url),
            Stat::make($last ? 'Advertising in '.static::monthLabel($last['month']) : 'Advertising last month', $last ? $usd((int) ($last['spending'][Expense::ADS] ?? 0)) : '—')
                ->description($this_ ? $usd((int) ($this_['spending'][Expense::ADS] ?? 0)).' so far this month' : '')
                ->descriptionIcon('heroicon-m-megaphone'),
            Stat::make($last ? 'AI providers in '.static::monthLabel($last['month']) : 'AI providers last month', $last ? $usd($last['providers_usd_minor']) : '—')
                ->description($last ? ($last['providers_basis'] === 'bill' ? 'The provider\'s own bill · the site counted '.$usd($last['providers_counted_usd_minor']) : 'Counted by the site: add the provider\'s bill in Spending') : '')
                ->descriptionIcon('heroicon-m-cpu-chip')
                ->color($last && $last['providers_basis'] !== 'bill' && $last['providers_usd_minor'] > 0 ? 'warning' : 'gray'),
            Stat::make('Left after AI providers', $leftAfterProviders === null ? '—' : ($whole ? '' : 'at most ').static::percent($leftAfterProviders))
                ->description($last ? 'Of what members paid in '.static::monthLabel($last['month']).', after '.$providers($last).($whole ? '' : '. The count left features out then: add the bill for the true figure') : '')
                ->descriptionIcon('heroicon-m-chart-pie')
                ->color($leftAfterProviders === null ? 'gray' : (! $whole ? 'warning' : ($leftAfterProviders >= 0.5 ? 'success' : 'danger'))),
            Stat::make('AI providers so far this month', $this_ ? $usd($this_['providers_usd_minor']) : '—')
                ->description($this_ ? ($this_['providers_basis'] === 'bill' ? 'The provider\'s own bill' : 'Counted by the site') : '')
                ->descriptionIcon('heroicon-m-cpu-chip'),
        ];
    }
}
