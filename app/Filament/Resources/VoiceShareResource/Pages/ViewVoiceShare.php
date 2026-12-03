<?php

namespace App\Filament\Resources\VoiceShareResource\Pages;

use App\Filament\Resources\VoiceShareResource;
use App\Support\VoiceShareStats;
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
        return 'Shared by '.(string) $this->record->user?->name.' · '.VoiceShareStats::state($this->record);
    }
}
