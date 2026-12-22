<?php

namespace App\Filament\Resources\VoiceShareResource\Pages;

use App\Filament\Resources\VoiceShareResource;
use App\Filament\Widgets\VoiceShareSummary;
use App\Support\VoiceRatingStats;
use App\Support\VoiceShareStats;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListVoiceShares extends ListRecords
{
    protected static string $resource = VoiceShareResource::class;

    protected ?string $subheading = 'One row per voice a member shared; the links admins made (from Audio Generations, and to the site\'s own samples from Voice samples) are under "Shared by admins" and left out of the numbers above. An account counts for a link when it was made after opening it (within the 90 days the site keeps where visitors came from); "Paid" is what those accounts have paid since, less refunds. Times are Saudi time.';

    public function getTabs(): array
    {
        $staff = fn (): array => VoiceRatingStats::staffIds() ?: [0];

        $members = fn (Builder $query): Builder => VoiceShareStats::membersOwn($query->whereNotIn('voice_shares.user_id', $staff()));

        return [
            'all' => Tab::make('Members')->modifyQueryUsing($members),
            'live' => Tab::make('Live links')->modifyQueryUsing(fn (Builder $query): Builder => $members($query)
                ->whereNull('stopped_at')->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))),
            'signups' => Tab::make('Made accounts')->modifyQueryUsing(fn (Builder $query): Builder => $members($query)->where('signups', '>', 0)),
            'admins' => Tab::make('Shared by admins')->modifyQueryUsing(fn (Builder $query): Builder => VoiceShareStats::adminMade($query)),
            'staff' => Tab::make('Staff / test')->modifyQueryUsing(fn (Builder $query): Builder => VoiceShareStats::membersOwn($query->whereIn('voice_shares.user_id', $staff()))),
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return [VoiceShareSummary::class];
    }
}
