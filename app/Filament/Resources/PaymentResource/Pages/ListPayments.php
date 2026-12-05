<?php

namespace App\Filament\Resources\PaymentResource\Pages;

use App\Filament\Resources\PaymentResource;
use App\Models\Payment;
use App\Services\Billing\PaymentLedger;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Throwable;

class ListPayments extends ListRecords
{
    protected static string $resource = PaymentResource::class;

    public function getSubheading(): ?string
    {
        $payments = Payment::query()->count();
        $members = Payment::query()->whereNotNull('user_id')->distinct()->count('user_id');

        return 'One row per member: how many times they paid and how much. Click a member to see every payment and its details. '
            .number_format($members).' '.($members === 1 ? 'member has' : 'members have').' made '
            .number_format($payments).' '.($payments === 1 ? 'payment' : 'payments').' so far.';
    }

    protected function getHeaderActions(): array
    {
        return [
            // Payments kept after their accounts were deleted belong to no member's row.
            Action::make('deletedAccounts')
                ->label(fn (): string => 'Deleted accounts ('.number_format(Payment::query()->whereNull('user_id')->count()).')')
                ->icon('heroicon-o-user-minus')
                ->color('gray')
                ->tooltip('Payments kept after the accounts that made them were deleted.')
                ->visible(fn (): bool => Payment::query()->whereNull('user_id')->exists())
                ->url(fn (): string => PaymentResource::getUrl('member', ['user' => MemberPayments::DELETED])),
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
}
