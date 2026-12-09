<?php

namespace App\Filament\Resources\WhatsAppThreadResource\Pages;

use App\Filament\Pages\WhatsAppSettings;
use App\Filament\Resources\WhatsAppNumberResource;
use App\Filament\Resources\WhatsAppThreadResource;
use App\Support\WhatsApp\WhatsAppAccess;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListWhatsAppThreads extends ListRecords
{
    protected static string $resource = WhatsAppThreadResource::class;

    protected static ?string $title = 'WhatsApp chats';

    public function getSubheading(): ?string
    {
        $missing = WhatsAppAccess::missingSecrets();

        return implode(' ', array_filter([
            'Customers who wrote to a connected WhatsApp number, and what the agent answered.',
            WhatsAppAccess::audience() === WhatsAppAccess::ADMINS ? 'Only admins\' numbers are answered (WhatsApp → Settings → Who can use it).' : null,
            WhatsAppAccess::stopped() ? 'All WhatsApp replies are stopped now (WhatsApp → Settings).' : null,
            $missing !== [] ? 'Not set up yet: '.implode(', ', $missing).' missing in the server settings.' : null,
        ]));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('numbers')
                ->label('Numbers')
                ->icon('heroicon-o-phone')
                ->color('gray')
                ->url(fn (): string => WhatsAppNumberResource::getUrl('index')),
            Action::make('settings')
                ->label('Settings')
                ->icon('heroicon-o-cog-6-tooth')
                ->color('gray')
                ->url(fn (): string => WhatsAppSettings::getUrl()),
        ];
    }
}
