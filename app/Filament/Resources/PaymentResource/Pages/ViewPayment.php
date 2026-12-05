<?php

namespace App\Filament\Resources\PaymentResource\Pages;

use App\Filament\Resources\PaymentResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

class ViewPayment extends ViewRecord
{
    protected static string $resource = PaymentResource::class;

    /** Payments → the member (or the deleted accounts) → this payment. */
    public function getBreadcrumbs(): array
    {
        $crumbs = $this->getResourceBreadcrumbs();
        $crumbs[$this->memberUrl()] = (string) ($this->record->user?->email ?? 'Deleted accounts');
        $crumbs[] = $this->getBreadcrumb();

        return $crumbs;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('allPayments')
                ->label(fn (): string => $this->record->user_id ? 'All their payments' : 'All payments of deleted accounts')
                ->icon('heroicon-o-banknotes')
                ->color('gray')
                ->url(fn (): string => $this->memberUrl()),
        ];
    }

    private function memberUrl(): string
    {
        return PaymentResource::getUrl('member', ['user' => $this->record->user_id ?? MemberPayments::DELETED]);
    }
}
