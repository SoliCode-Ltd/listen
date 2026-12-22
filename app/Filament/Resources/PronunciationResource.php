<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PronunciationResource\Pages\ListPronunciations;
use App\Models\Pronunciation;
use App\Support\PronunciationStats;
use App\Support\VoiceRatingStats;
use Filament\Resources\Resource;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response as AccessResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Content → Pronunciations: every word a member saved with the studio's «النُطق» button
 * (App\Support\Pronunciations), newest first, under a summary of how much the button is used
 * (App\Filament\Widgets\PronunciationSummary). A word a member removes leaves this list.
 * Read only: a member's words are theirs to change, in the studio.
 */
class PronunciationResource extends Resource
{
    protected static ?string $model = Pronunciation::class;

    protected static ?string $slug = 'pronunciations';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-language';

    protected static string|\UnitEnum|null $navigationGroup = 'Content';

    protected static ?string $navigationLabel = 'Pronunciations';

    protected static ?string $modelLabel = 'saved word';

    protected static ?string $pluralModelLabel = 'Pronunciations';

    protected static ?int $navigationSort = 6;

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
        $query = Pronunciation::query()->with('user:id,name,email');

        return PronunciationStats::ready() ? $query : $query->whereRaw('1 = 0');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('word')->label('Word')->searchable(),
                TextColumn::make('spoken')->label('Said as')->searchable()->weight('semibold'),
                TextColumn::make('user.name')->label('Member')->searchable(['name', 'email'])
                    ->description(fn (Pronunciation $record): string => (string) ($record->user?->email ?? ''))
                    ->url(fn (Pronunciation $record): ?string => $record->user ? UserResource::getUrl('view', ['record' => $record->user_id]) : null),
                TextColumn::make('created_at')->label('Saved (Saudi time)')->sortable()
                    ->formatStateUsing(fn ($state): string => VoiceRatingStats::time($state)),
                TextColumn::make('updated_at')->label('Last changed (Saudi time)')->sortable()->toggleable(isToggledHiddenByDefault: true)
                    ->formatStateUsing(fn ($state): string => VoiceRatingStats::time($state)),
                // Also said this way when a letter is joined to its start, as in «و» + the word.
                IconColumn::make('with_prefixes')->label('With a joined letter too')->boolean()
                    ->falseIcon('heroicon-o-minus')->falseColor('gray')->toggleable(isToggledHiddenByDefault: true),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPronunciations::route('/'),
        ];
    }
}
