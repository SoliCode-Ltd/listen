<?php

namespace App\Filament\Resources\PronunciationResource\Pages;

use App\Filament\Resources\PronunciationResource;
use App\Filament\Widgets\PronunciationSummary;
use App\Support\PronunciationStats;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListPronunciations extends ListRecords
{
    protected static string $resource = PronunciationResource::class;

    protected ?string $subheading = 'One row per word a member saved with the «النُطق» button, newest first. A word a member removes leaves this list. Staff and test accounts are in their own tab and left out of the figures.';

    public function getTabs(): array
    {
        $staff = fn (): array => PronunciationStats::staffIds() ?: [0];

        return [
            'members' => Tab::make('Members')->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNotIn('pronunciations.user_id', $staff())),
            'staff' => Tab::make('Staff / test')->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('pronunciations.user_id', $staff())),
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return [PronunciationSummary::class];
    }
}
