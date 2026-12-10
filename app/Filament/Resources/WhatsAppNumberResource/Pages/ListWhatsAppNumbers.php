<?php

namespace App\Filament\Resources\WhatsAppNumberResource\Pages;

use App\Filament\Pages\WhatsAppSettings;
use App\Filament\Resources\WhatsAppNumberResource;
use App\Support\WhatsApp\WhatsAppAccess;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListWhatsAppNumbers extends ListRecords
{
    protected static string $resource = WhatsAppNumberResource::class;

    protected static ?string $title = 'WhatsApp numbers';

    public function getSubheading(): ?string
    {
        $missing = WhatsAppAccess::missingSecrets();

        return implode(' ', array_filter([
            'The numbers an agent answers on WhatsApp, and which agent. "Check connection" asks Meta for the number with the server\'s token, to see both are right.',
            $missing !== [] ? 'Not set up yet: '.implode(', ', $missing).' missing in the server settings.' : null,
        ]));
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
