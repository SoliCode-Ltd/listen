<?php

namespace App\Filament\Resources\ExpenseResource\Pages;

use App\Filament\Resources\ExpenseResource;
use App\Models\Expense;
use App\Services\Analytics\BusinessStatsService;
use Filament\Resources\Pages\CreateRecord;

class CreateExpense extends CreateRecord
{
    protected static string $resource = ExpenseResource::class;

    protected static ?string $title = 'Add spending';

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return self::prepared($data);
    }

    /** The form's amount to the stored one; a provider's bill never repeats. */
    public static function prepared(array $data): array
    {
        $data['amount_minor'] = ExpenseResource::toMinor($data['amount'] ?? 0);
        unset($data['amount']);
        $data['currency'] = strtoupper((string) ($data['currency'] ?? 'USD'));
        $data['source'] = Expense::SOURCE_MANUAL;
        if (($data['category'] ?? null) === Expense::AI_PROVIDER || empty($data['repeats_monthly'])) {
            $data['repeats_monthly'] = false;
            $data['ends_on'] = null;
        }

        return $data;
    }

    protected function afterCreate(): void
    {
        rescue(fn () => app(BusinessStatsService::class)->forget(), null, false);
    }

    protected function getRedirectUrl(): string
    {
        return ExpenseResource::getUrl('index');
    }
}
