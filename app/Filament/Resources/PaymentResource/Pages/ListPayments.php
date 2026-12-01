<?php

namespace App\Filament\Resources\PaymentResource\Pages;

use Throwable;
use App\Filament\Resources\PaymentResource;
use App\Filament\Resources\PaymentResource\Widgets\MoneyByMonth;
use App\Support\Billing\MonthlyIncome;
use App\Services\Billing\PaymentLedger;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListPayments extends ListRecords
{
    protected static string $resource = PaymentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('downloadMonths')
                ->label('Download money by month')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->tooltip('The "Money by month" table as a CSV file, to open in Excel or Google Sheets.')
                ->action(fn () => response()->streamDownload(
                    fn () => print(MonthlyIncome::csv()),
                    'listen-money-by-month-'.now()->format('Y-m-d').'.csv',
                    ['Content-Type' => 'text/csv']
                )),
            Action::make('importPayments')
                ->label('Fetch past payments')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->tooltip('Adds the payments made before this list began: every paid card, Apple Pay and Google Pay charge of our members in Stripe, and every approved InstaPay / Vodafone Cash payment. New payments are added by themselves; running it again adds nothing twice.')
                ->action(function (): void {
                    try {
                        $added = app(PaymentLedger::class)->importAll();
                    } catch (Throwable $e) {
                        Notification::make()->title('Stripe could not be read')->body($e->getMessage())->danger()->persistent()->send();

                        return;
                    }
                    Notification::make()
                        ->title(($added['stripe'] + $added['manual']).' payments added')
                        ->body($added['stripe'].' from Stripe, '.$added['manual'].' paid by hand.')
                        ->success()
                        ->send();
                }),
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return [
            MoneyByMonth::class,
        ];
    }
}
