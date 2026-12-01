<?php

namespace App\Filament\Resources\PaymentResource\Widgets;

use App\Support\Billing\MonthlyIncome;
use Filament\Widgets\Widget;
use Illuminate\Support\Carbon;

/** Billing → Payments: how much members paid each month (App\Support\Billing\MonthlyIncome). */
class MoneyByMonth extends Widget
{
    protected string $view = 'filament.widgets.money-by-month';

    protected int|string|array $columnSpan = 'full';

    protected function getViewData(): array
    {
        return [
            'sheet' => MonthlyIncome::sheet(),
            'money' => fn (array $amounts): string => MonthlyIncome::money($amounts),
            'usd' => fn (int $minor): string => '$'.number_format($minor / 100, 2),
            'monthLabel' => fn (string $ym): string => Carbon::createFromFormat('Y-m-d', $ym.'-01')->format('F Y'),
            'change' => fn (?float $ratio): string => $ratio === null ? '—' : ($ratio >= 0 ? '+' : '−').number_format(abs($ratio) * 100, 0).'%',
        ];
    }
}
