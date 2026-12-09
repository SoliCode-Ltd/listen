<?php

namespace App\Filament\Resources\WhatsAppNumberResource\Pages;

use App\Filament\Resources\WhatsAppNumberResource;
use App\Models\WhatsAppNumber;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;

class CreateWhatsAppNumber extends CreateRecord
{
    protected static string $resource = WhatsAppNumberResource::class;

    protected static ?string $title = 'Add a WhatsApp number';

    /** The number belongs to the admin adding it, connected by hand (its id typed here). */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['user_id'] = (int) Auth::id();
        $data['connected_via'] = 'manual';
        $data['waba_id'] = filled($data['waba_id'] ?? null) ? (string) $data['waba_id'] : null;

        return $data;
    }

    /** Meta is asked for the number at once: its display number and name, or why not. */
    protected function afterCreate(): void
    {
        /** @var WhatsAppNumber $number */
        $number = $this->getRecord();
        WhatsAppNumberResource::check($number);
    }

    protected function getRedirectUrl(): string
    {
        return WhatsAppNumberResource::getUrl('index');
    }
}
