<?php

namespace App\Filament\Resources\VoiceRatingResource\Pages;

use App\Filament\Resources\VoiceRatingResource;
use App\Filament\Widgets\VoiceRatingSummary;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListVoiceRatings extends ListRecords
{
    protected static string $resource = VoiceRatingResource::class;

    protected ?string $subheading = 'One entry per member. Open a member to see every voice they rated and each change they made.';

    public function getTabs(): array
    {
        // Paid: on a paid plan at their latest rating. Free (demo): never paying when they rated.
        $paid = fn (Builder $q): Builder => $q->whereHas('voiceRatings', fn (Builder $r): Builder => $r->whereNotNull('rating')->where('paid', true));

        return [
            'all' => Tab::make('Everyone'),
            'paid' => Tab::make('Paid')->modifyQueryUsing($paid),
            'free' => Tab::make('Free (demo)')->modifyQueryUsing(fn (Builder $q): Builder => $q->whereDoesntHave('voiceRatings', fn (Builder $r): Builder => $r->whereNotNull('rating')->where('paid', true))),
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return [VoiceRatingSummary::class];
    }
}
