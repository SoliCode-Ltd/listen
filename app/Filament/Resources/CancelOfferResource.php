<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CancelOfferResource\Pages\ListCancelOffers;
use App\Filament\Widgets\CancelOfferStats;
use App\Models\CancelOffer;
use Filament\Resources\Resource;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response as AccessResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Billing → Cancel offers: every member who pressed "Cancel subscription" and saw the offer
 * to stay (App\Services\Billing\CancelOffers), and what they did: took it, cancelled anyway,
 * or closed the dialog. Read only.
 */
class CancelOfferResource extends Resource
{
    protected static ?string $model = CancelOffer::class;

    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-gift';

    protected static string | \UnitEnum | null $navigationGroup = 'Billing';

    protected static ?string $navigationLabel = 'Cancel offers';

    protected static ?string $modelLabel = 'Cancel offer';

    protected static ?int $navigationSort = 11;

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

    public static function table(Table $table): Table
    {
        $money = fn (int $cents, ?string $currency): string => strtoupper((string) ($currency ?: 'usd')).' '.number_format($cents / 100, 2);

        return $table
            ->columns([
                TextColumn::make('shown_at')->label('Seen')->dateTime('j M Y, H:i')->sortable(),
                TextColumn::make('user.email')->label('Member')->searchable()->copyable(),
                TextColumn::make('plan_name')->label('Plan')->placeholder('—'),
                TextColumn::make('offer')->label('Offer')
                    ->getStateUsing(fn (CancelOffer $record): string => $record->percent.'% off: '
                        .$money($record->price_cents - $record->off_cents, $record->currency).' instead of '.$money($record->price_cents, $record->currency)),
                TextColumn::make('outcome')->label('What they did')->badge()
                    ->getStateUsing(fn (CancelOffer $record): string => CancelOffer::outcomeLabel($record->outcome()))
                    ->color(fn (CancelOffer $record): string => match ($record->outcome()) {
                        CancelOffer::OUTCOME_ACCEPTED => 'success',
                        CancelOffer::OUTCOME_DECLINED => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('accepted_at')->label('Took it on')->date('j M Y')->placeholder('—')->sortable(),
                TextColumn::make('applies_at')->label('Renewal at the lower price')->date('j M Y')->placeholder('—')->toggleable(),
                // For a member who took it: whether that subscription still renews today.
                IconColumn::make('still_subscribed')->label('Still subscribed')->boolean()
                    ->getStateUsing(fn (CancelOffer $record): ?bool => $record->accepted_at ? $record->stillSubscribed() : null),
                TextColumn::make('locale')->label('Language')->badge()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('outcome')->label('What they did')
                    ->options([
                        CancelOffer::OUTCOME_ACCEPTED => CancelOffer::outcomeLabel(CancelOffer::OUTCOME_ACCEPTED),
                        CancelOffer::OUTCOME_DECLINED => CancelOffer::outcomeLabel(CancelOffer::OUTCOME_DECLINED),
                        CancelOffer::OUTCOME_SEEN => CancelOffer::outcomeLabel(CancelOffer::OUTCOME_SEEN),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        CancelOffer::OUTCOME_ACCEPTED => $query->whereNotNull('accepted_at'),
                        CancelOffer::OUTCOME_DECLINED => $query->whereNull('accepted_at')->whereNotNull('declined_at'),
                        CancelOffer::OUTCOME_SEEN => $query->whereNull('accepted_at')->whereNull('declined_at'),
                        default => $query,
                    }),
            ])
            ->defaultSort('shown_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCancelOffers::route('/'),
        ];
    }

    public static function getWidgets(): array
    {
        return [
            CancelOfferStats::class,
        ];
    }
}
