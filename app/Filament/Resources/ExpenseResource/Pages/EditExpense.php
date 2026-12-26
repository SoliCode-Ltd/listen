<?php

namespace App\Filament\Resources\ExpenseResource\Pages;

use App\Filament\Resources\ExpenseResource;
use App\Support\Billing\AdsAtAGlance;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditExpense extends EditRecord
{
    protected static string $resource = ExpenseResource::class;

    protected static ?string $title = 'Edit spending';

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['amount'] = number_format(((int) ($data['amount_minor'] ?? 0)) / 100, 2, '.', '');
        $data['ad_network'] = $data['meta'][AdsAtAGlance::NETWORK] ?? null;
        $data['ad_until'] = $data['meta'][AdsAtAGlance::UNTIL] ?? null;

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return CreateExpense::prepared($data, (array) ($this->getRecord()->meta ?? []));
    }

    protected function getRedirectUrl(): string
    {
        return ExpenseResource::getUrl('index');
    }
}
