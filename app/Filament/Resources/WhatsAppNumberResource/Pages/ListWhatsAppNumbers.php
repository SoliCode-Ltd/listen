<?php

namespace App\Filament\Resources\WhatsAppNumberResource\Pages;

use App\Filament\Pages\WhatsAppSettings;
use App\Filament\Resources\WhatsAppNumberResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListWhatsAppNumbers extends ListRecords
{
    protected static string $resource = WhatsAppNumberResource::class;

    protected static ?string $title = 'WhatsApp numbers';

    public function getSubheading(): ?string
    {
        return 'The numbers an agent answers on WhatsApp, and which agent. "Check connection" asks Meta for the number with the server\'s token, to see both are right.';
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Add a number'),
            Action::make('settings')
                ->label('Settings')
                ->icon('heroicon-o-cog-6-tooth')
                ->color('gray')
                ->url(fn (): string => WhatsAppSettings::getUrl()),
        ];
    }
}
