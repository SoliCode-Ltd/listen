<?php

namespace App\Filament\Resources\ListenRatingResource\Pages;

use App\Filament\Resources\ListenRatingResource;
use App\Filament\Widgets\ListenRatingPanel;
use Filament\Resources\Pages\ListRecords;

class ListListenRatings extends ListRecords
{
    protected static string $resource = ListenRatingResource::class;

    protected ?string $subheading = 'Members rate Listen itself in the studio: one to five stars and an optional comment. Staff and test accounts are listed but never counted. You cannot edit a member\'s stars or words.';

    protected function getHeaderWidgets(): array
    {
        return [ListenRatingPanel::class];
    }
}
