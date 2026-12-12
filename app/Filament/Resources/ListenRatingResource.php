<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ListenRatingResource\Pages\ListListenRatings;
use App\Models\ListenRating;
use App\Support\Ratings\ListenRatings;
use App\Support\VoiceRatingStats;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response as AccessResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * Content → Listen ratings: every member's stars and comment for Listen itself
 * (App\Support\Ratings\ListenRatings), the figures, and the owner's switches above them.
 *
 * A member's stars and words are never edited here. A rating can only be left out of the count
 * (spam, abuse) or counted again, and its comment shown on the home page or taken off it.
 */
class ListenRatingResource extends Resource
{
    protected static ?string $model = ListenRating::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-star';

    protected static string|\UnitEnum|null $navigationGroup = 'Content';

    protected static ?string $navigationLabel = 'Listen ratings';

    protected static ?string $modelLabel = 'rating';

    protected static ?string $pluralModelLabel = 'Listen ratings';

    protected static ?string $slug = 'listen-ratings';

    protected static ?int $navigationSort = 7;

    /** Until its migration is run there is nothing to list. */
    public static function shouldRegisterNavigation(): bool
    {
        return ListenRatings::ready();
    }

    public static function canAccess(): bool
    {
        return ListenRatings::ready() && parent::canAccess();
    }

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

    public static function getEloquentQuery(): Builder
    {
        // Only answered ratings: a row for a member who was asked and has not answered is not one.
        return parent::getEloquentQuery()->rated()->with('user:id,name,email');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('rated_at', 'desc')
            ->columns([
                TextColumn::make('user.name')->label('Member')->searchable()
                    ->description(fn (ListenRating $record): string => trim(ucfirst((string) ($record->plan_slug ?: 'no plan')).' · '.self::where($record)))
                    ->url(fn (ListenRating $record): ?string => $record->user ? UserResource::getUrl('view', ['record' => $record->user]) : null),
                TextColumn::make('stars')->label('Stars')->sortable()
                    ->formatStateUsing(fn ($state): HtmlString => self::starsHtml((int) $state)),
                TextColumn::make('comment')->label('Comment')->wrap()->placeholder('No comment')->searchable(),
                TextColumn::make('rated_at')->label('Rated')->dateTime('j M Y, H:i')->sortable(),
                TextColumn::make('status')->label('Status')->badge()
                    ->getStateUsing(fn (ListenRating $record): string => self::status($record))
                    ->color(fn (string $state): string => match ($state) {
                        'On the home page' => 'success',
                        'Counted' => 'info',
                        default => 'gray',
                    }),
            ])
            ->filters([
                SelectFilter::make('stars')->options([5 => '5 stars', 4 => '4 stars', 3 => '3 stars', 2 => '2 stars', 1 => '1 star']),
                TernaryFilter::make('comment')->label('Comment')->placeholder('All')
                    ->trueLabel('With a comment')->falseLabel('Without a comment')
                    ->queries(true: fn (Builder $q): Builder => $q->whereNotNull('comment'), false: fn (Builder $q): Builder => $q->whereNull('comment')),
                TernaryFilter::make('featured')->label('Home page')->placeholder('All')
                    ->trueLabel('On the home page')->falseLabel('Not on the home page')
                    ->queries(true: fn (Builder $q): Builder => $q->whereNotNull('featured_at'), false: fn (Builder $q): Builder => $q->whereNull('featured_at')),
                TernaryFilter::make('left_out')->label('Counted')->placeholder('All')
                    ->trueLabel('Left out by you')->falseLabel('Not left out')
                    ->queries(true: fn (Builder $q): Builder => $q->whereNotNull('left_out_at'), false: fn (Builder $q): Builder => $q->whereNull('left_out_at')),
            ])
            ->recordActions([
                Action::make('feature')->label('Show on home page')->icon('heroicon-o-home')->color('success')
                    ->visible(fn (ListenRating $record): bool => $record->featured_at === null && ListenRatings::canFeature($record))
                    ->action(fn (ListenRating $record) => ListenRatings::feature($record, true)),
                Action::make('unfeature')->label('Take off home page')->icon('heroicon-o-home')->color('gray')
                    ->visible(fn (ListenRating $record): bool => $record->featured_at !== null)
                    ->action(fn (ListenRating $record) => ListenRatings::feature($record, false)),
                Action::make('leave_out')->label('Leave out')->icon('heroicon-o-eye-slash')->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('This rating will not be counted in the average and will not be shown anywhere. Use it for spam or abuse only. You can count it again later.')
                    ->visible(fn (ListenRating $record): bool => $record->left_out_at === null)
                    ->action(fn (ListenRating $record) => ListenRatings::leaveOut($record, true)),
                Action::make('count_again')->label('Count again')->icon('heroicon-o-eye')->color('gray')
                    ->visible(fn (ListenRating $record): bool => $record->left_out_at !== null)
                    ->action(fn (ListenRating $record) => ListenRatings::leaveOut($record, false)),
            ]);
    }

    public static function status(ListenRating $record): string
    {
        return match (true) {
            $record->left_out_at !== null => 'Left out by you',
            VoiceRatingStats::isStaff((int) $record->user_id) => 'Staff / test: not counted',
            $record->featured_at !== null => 'On the home page',
            default => 'Counted',
        };
    }

    private static function where(ListenRating $record): string
    {
        return match ($record->made_in) {
            'ios' => 'iPhone app',
            'android' => 'Android app',
            default => 'Website',
        };
    }

    public static function starsHtml(int $stars): HtmlString
    {
        $stars = max(0, min(5, $stars));

        return new HtmlString('<span style="color:#F5A80B;letter-spacing:1px;white-space:nowrap" aria-label="'.$stars.' out of 5">'.str_repeat('★', $stars)
            .'<span style="color:#C9C9D2">'.str_repeat('★', 5 - $stars).'</span></span>');
    }

    public static function getPages(): array
    {
        return ['index' => ListListenRatings::route('/')];
    }
}
