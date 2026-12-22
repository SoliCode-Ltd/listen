<?php

namespace App\Filament\Resources;

use App\Filament\Resources\VoiceRatingResource\Pages\ListVoiceRatings;
use App\Filament\Resources\VoiceRatingResource\Pages\ViewVoiceRatings;
use App\Models\User;
use App\Models\VoiceRating;
use App\Support\VoiceRatingLabels;
use App\Support\VoiceRatingStats;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response as AccessResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;

/**
 * Content → Voice ratings: "Did this sound right?" (App\Services\Ratings\VoiceRatings), one entry
 * per member who rated, paid or on the free plan using the demo. Opening a member shows every
 * voice they rated, what they said, and each change they made. Read only.
 */
class VoiceRatingResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $slug = 'voice-ratings';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-hand-thumb-up';

    protected static string|\UnitEnum|null $navigationGroup = 'Content';

    protected static ?string $navigationLabel = 'Voice ratings';

    protected static ?string $modelLabel = 'member who rated';

    protected static ?string $pluralModelLabel = 'Voice ratings';

    protected static ?int $navigationSort = 6;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getCreateAuthorizationResponse(): AccessResponse
    {
        return AccessResponse::deny();
    }

    public static function getEditAuthorizationResponse(Model $record): AccessResponse
    {
        return AccessResponse::deny();
    }

    public static function getDeleteAuthorizationResponse(Model $record): AccessResponse
    {
        return AccessResponse::deny();
    }

    /** Members with at least one rating standing, with their counts. */
    public static function getEloquentQuery(): Builder
    {
        $query = User::query();
        if (! VoiceRatingLabels::ready()) {
            return $query->whereRaw('1 = 0');
        }
        $rated = fn (Builder $q): Builder => $q->whereNotNull('rating');

        return $query->whereHas('voiceRatings', $rated)
            ->withCount([
                'voiceRatings as rated_count' => $rated,
                'voiceRatings as up_count' => fn (Builder $q): Builder => $q->where('rating', VoiceRating::UP),
                'voiceRatings as down_count' => fn (Builder $q): Builder => $q->where('rating', VoiceRating::DOWN),
            ])
            ->withMax(['voiceRatings as last_rated_at' => $rated], 'rated_at');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('last_rated_at', 'desc')
            ->columns([
                TextColumn::make('name')->label('Member')->searchable(['name', 'email'])
                    ->description(fn (User $record): string => (string) $record->email),
                TextColumn::make('type')->label('Type')->badge()
                    ->state(fn (User $record): string => self::memberType($record))
                    ->color(fn (User $record): string => VoiceRatingLabels::memberTypeColor(self::memberType($record))),
                TextColumn::make('rated_count')->label('Voices rated (all time)')->numeric()->sortable(),
                TextColumn::make('thumbs')->label('Ratings now (all time)')
                    ->state(fn (User $record): HtmlString => VoiceRatingLabels::thumbsHtml((int) $record->up_count, (int) $record->down_count))
                    ->html(),
                TextColumn::make('main_problem')->label('Main problem')->placeholder('—')
                    ->state(fn (User $record): ?string => self::mainProblem($record)),
                TextColumn::make('last_rated_at')->label('Last rated (Saudi time)')->sortable()
                    ->formatStateUsing(fn ($state): string => VoiceRatingStats::time($state ? Carbon::parse($state, 'UTC') : null)),
            ])
            ->recordActions([ViewAction::make()->label('Open')])
            ->recordUrl(fn (User $record): string => self::getUrl('view', ['record' => $record]));
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->schema([
                ViewEntry::make('voice_ratings')->hiddenLabel()->view('filament.voice-ratings.member'),
            ])->columnSpanFull(),
        ]);
    }

    /** "Paid · Creator", "Free · demo", "Free", or "Staff / test", as the member was at their latest rating. */
    public static function memberType(User $user): string
    {
        return VoiceRatingStats::member($user)['type'];
    }

    /** Their most given reason, with how often: "Wrong dialect (3)", or "No reason given (2)". */
    public static function mainProblem(User $user): ?string
    {
        return VoiceRatingStats::member($user)['main_problem'];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListVoiceRatings::route('/'),
            'view' => ViewVoiceRatings::route('/{record}'),
        ];
    }
}
