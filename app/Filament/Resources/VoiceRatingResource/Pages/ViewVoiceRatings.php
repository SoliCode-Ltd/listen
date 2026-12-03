<?php

namespace App\Filament\Resources\VoiceRatingResource\Pages;

use App\Filament\Resources\VoiceRatingResource;
use Filament\Resources\Pages\ViewRecord;

class ViewVoiceRatings extends ViewRecord
{
    protected static string $resource = VoiceRatingResource::class;

    public function getSubheading(): ?string
    {
        return (string) $this->record->email.' · '.VoiceRatingResource::memberType($this->record);
    }
}
