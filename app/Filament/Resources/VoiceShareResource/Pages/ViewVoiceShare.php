<?php

namespace App\Filament\Resources\VoiceShareResource\Pages;

use App\Filament\Resources\VoiceShareResource;
use App\Services\Sharing\VoiceShares;
use App\Support\VoiceShareStats;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewVoiceShare extends ViewRecord
{
    protected static string $resource = VoiceShareResource::class;

    public function getTitle(): string
    {
        return VoiceShareStats::voiceLabel($this->record);
    }

    public function getSubheading(): ?string
    {
        return 'Voice of '.(string) $this->record->user?->name.VoiceShareResource::madeByText($this->record).' · '.VoiceShareStats::state($this->record);
    }

    protected function getHeaderActions(): array
    {
        return [
            // Only a link an admin made (Audio Generations → Share link): a member's own is theirs to stop.
            Action::make('stopLink')
                ->label('Stop link')
                ->icon('heroicon-o-link-slash')
                ->color('danger')
                ->visible(fn (): bool => $this->record->made_by !== null && $this->record->isLive())
                ->requiresConfirmation()
                ->modalHeading('Stop this voice\'s link?')
                ->modalDescription('The page stops opening for everyone, for good. Making a link again gives a new address.')
                ->modalSubmitActionLabel('Stop it')
                ->action(function (): void {
                    app(VoiceShares::class)->stopAsAdmin($this->record);
                    $this->record->refresh();
                    Notification::make()->success()->title('The link no longer opens')->send();
                }),
        ];
    }
}
