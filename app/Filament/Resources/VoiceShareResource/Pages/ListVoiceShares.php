<?php

namespace App\Filament\Resources\VoiceShareResource\Pages;

use App\Filament\Resources\VoiceShareResource;
use App\Filament\Widgets\VoiceShareSummary;
use App\Support\VoiceRatingStats;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListVoiceShares extends ListRecords
{
    protected static string $resource = VoiceShareResource::class;

    protected ?string $subheading = 'One row per voice a member shared. An account counts for a link when it was made after opening it (within the 90 days the site keeps where visitors came from); "Paid" is what those accounts have paid since, less refunds. Times are Saudi time.';

    public function getTabs(): array
    {
        $staff = fn (): array => VoiceRatingStats::staffIds() ?: [0];

        return [
            'all' => Tab::make('Members')->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNotIn('voice_shares.user_id', $staff())),
            'live' => Tab::make('Live links')->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNotIn('voice_shares.user_id', $staff())
                ->whereNull('stopped_at')->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))),
            'signups' => Tab::make('Made accounts')->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNotIn('voice_shares.user_id', $staff())->where('signups', '>', 0)),
            'staff' => Tab::make('Staff / test')->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('voice_shares.user_id', $staff())),
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return [VoiceShareSummary::class];
    }
}
