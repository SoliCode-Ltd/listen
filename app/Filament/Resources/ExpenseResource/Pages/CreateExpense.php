<?php

namespace App\Filament\Resources\ExpenseResource\Pages;

use App\Filament\Resources\ExpenseResource;
use App\Models\Expense;
use App\Support\Billing\AdsAtAGlance;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Carbon;

class CreateExpense extends CreateRecord
{
    protected static string $resource = ExpenseResource::class;

    protected static ?string $title = 'Add spending';

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return self::prepared($data);
    }

    /**
     * The form's amount to the stored one; a provider's bill never repeats, nor does an ad network's cost.
     *
     * @param  array<string, mixed>  $kept  what the line already keeps beside its fields (Expense::meta)
     */
    public static function prepared(array $data, array $kept = []): array
    {
        $data['amount_minor'] = ExpenseResource::toMinor($data['amount'] ?? 0);
        unset($data['amount']);
        $data['currency'] = strtoupper((string) ($data['currency'] ?? 'USD'));
        $data['source'] = Expense::SOURCE_MANUAL;
        // What an ad network charged: its network and the last day it covers are kept on the line itself.
        $network = ($data['category'] ?? null) === Expense::ADS ? (string) ($data['ad_network'] ?? '') : '';
        $network = isset(AdsAtAGlance::typedNetworks()[$network]) ? $network : null;
        $until = $network !== null && filled($data['ad_until'] ?? null) ? Carbon::parse((string) $data['ad_until'])->format('Y-m-d') : null;
        $meta = array_diff_key((array) ($data['meta'] ?? $kept), [AdsAtAGlance::NETWORK => true, AdsAtAGlance::UNTIL => true]);
        $meta += array_filter([AdsAtAGlance::NETWORK => $network, AdsAtAGlance::UNTIL => $until]);
        $data['meta'] = $meta === [] ? null : $meta;
        unset($data['ad_network'], $data['ad_until']);

        if (($data['category'] ?? null) === Expense::AI_PROVIDER || empty($data['repeats_monthly']) || $network !== null) {
            $data['repeats_monthly'] = false;
            $data['ends_on'] = null;
        }

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return ExpenseResource::getUrl('index');
    }
}
