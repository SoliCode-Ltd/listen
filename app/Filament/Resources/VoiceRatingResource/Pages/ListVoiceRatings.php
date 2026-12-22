<?php

namespace App\Filament\Resources\VoiceRatingResource\Pages;

use App\Filament\Resources\VoiceRatingResource;
use App\Filament\Widgets\VoiceRatingSummary;
use App\Support\VoiceRatingStats;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListVoiceRatings extends ListRecords
{
    protected static string $resource = VoiceRatingResource::class;

    protected ?string $subheading = 'One entry per member. Open a member to see every voice they rated and each change they made. Times are Saudi time. Staff and test accounts are listed but never counted.';

    public function getTabs(): array
    {
        // As the badge reads: paying or not at the member's latest rating. Staff in their own tab.
        $staff = fn (): array => VoiceRatingStats::staffIds() ?: [0];
        $paid = fn (): array => array_values(array_diff(VoiceRatingStats::paidNow(), VoiceRatingStats::staffIds())) ?: [0];

        return [
            'all' => Tab::make('Everyone'),
            'paid' => Tab::make('Paid')->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('users.id', $paid())),
            'free' => Tab::make('Free (demo)')->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNotIn('users.id', array_merge($paid(), $staff()))),
            'staff' => Tab::make('Staff / test')->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('users.id', $staff())),
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return [VoiceRatingSummary::class];
    }
}
