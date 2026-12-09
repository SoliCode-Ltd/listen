<?php

namespace App\Filament\Resources\WhatsAppNumberResource\Pages;

use App\Filament\Resources\WhatsAppNumberResource;
use App\Models\WhatsAppNumber;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;

class EditWhatsAppNumber extends EditRecord
{
    protected static string $resource = WhatsAppNumberResource::class;

    public function getTitle(): string|Htmlable
    {
        /** @var WhatsAppNumber $number */
        $number = $this->getRecord();

        return 'WhatsApp number '.$number->label();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('check')
                ->label('Check connection')
                ->icon('heroicon-o-signal')
                ->color('gray')
                ->action(function (): void {
                    /** @var WhatsAppNumber $number */
                    $number = $this->getRecord();
                    WhatsAppNumberResource::check($number);
                }),
            DeleteAction::make()
                ->modalDescription('Its chats and their messages are deleted with it. To stop answering and keep them, switch it off instead.'),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['waba_id'] = filled($data['waba_id'] ?? null) ? (string) $data['waba_id'] : null;

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return WhatsAppNumberResource::getUrl('index');
    }
}
