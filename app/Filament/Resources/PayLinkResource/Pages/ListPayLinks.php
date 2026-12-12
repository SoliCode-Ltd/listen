<?php

namespace App\Filament\Resources\PayLinkResource\Pages;

use App\Filament\Resources\PayLinkResource;
use Filament\Resources\Pages\ListRecords;

/** Billing → Pay links: the list, read only (no create, edit or delete). */
class ListPayLinks extends ListRecords
{
    protected static string $resource = PayLinkResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
