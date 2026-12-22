<?php

namespace App\Filament\Resources\CancelOfferResource\Pages;

use App\Filament\Resources\CancelOfferResource;
use App\Filament\Widgets\CancelOfferStats;
use Filament\Resources\Pages\ListRecords;

class ListCancelOffers extends ListRecords
{
    protected static string $resource = CancelOfferResource::class;

    protected function getHeaderWidgets(): array
    {
        return [
            CancelOfferStats::class,
        ];
    }
}
