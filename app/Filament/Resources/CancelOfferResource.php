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
 * to stay, and what they did: took it, cancelled anyway, or closed the dialog. Read only. Two
 * kinds: before a renewal (App\Services\Billing\CancelOffers), and with the renewal unpaid in
 * its grace days (App\Services\Billing\UnpaidRenewalOffers), where taking it means paying.
 */
class CancelOfferResource extends Resource
{
    protected static ?string $model = CancelOffer::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-gift';

    protected static string|\UnitEnum|null $navigationGroup = 'Billing';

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
                TextColumn::make('kind')->label('When')->badge()
                    ->getStateUsing(fn (CancelOffer $record): string => $record->isUnpaid() ? 'Renewal unpaid' : 'Before the renewal')
                    ->color(fn (CancelOffer $record): string => $record->isUnpaid() ? 'warning' : 'gray'),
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
                // An unpaid renewal's offer is taken once the lower amount is paid.
                TextColumn::make('accepted_at')->label('Took it on')->date('j M Y')->placeholder('—')->sortable()
                    ->getStateUsing(fn (CancelOffer $record) => $record->isUnpaid() ? $record->paid_at : $record->accepted_at),
                TextColumn::make('applies_at')->label('Renewal at the lower price')->date('j M Y')->placeholder('—')->toggleable(),
                // For a member who took it: whether that subscription still renews today.
                IconColumn::make('still_subscribed')->label('Still subscribed')->boolean()
                    ->getStateUsing(fn (CancelOffer $record): ?bool => $record->outcome() === CancelOffer::OUTCOME_ACCEPTED ? $record->stillSubscribed() : null),
                TextColumn::make('locale')->label('Language')->badge()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters(array_values(array_filter([
                // Only once the table knows the second kind (its migration run).
                CancelOffer::kindsReady() ? SelectFilter::make('kind')->label('When')
                    ->options([CancelOffer::KIND_RENEWAL => 'Before the renewal', CancelOffer::KIND_UNPAID => 'Renewal unpaid']) : null,
                SelectFilter::make('outcome')->label('What they did')
                    ->options([
                        CancelOffer::OUTCOME_ACCEPTED => CancelOffer::outcomeLabel(CancelOffer::OUTCOME_ACCEPTED),
                        CancelOffer::OUTCOME_DECLINED => CancelOffer::outcomeLabel(CancelOffer::OUTCOME_DECLINED),
                        CancelOffer::OUTCOME_SEEN => CancelOffer::outcomeLabel(CancelOffer::OUTCOME_SEEN),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => self::whereOutcome($query, $data['value'] ?? null)),
            ])))
            ->defaultSort('shown_at', 'desc');
    }

    /** The offers with this outcome, as CancelOffer::outcome() reads it for each kind. */
    private static function whereOutcome(Builder $query, ?string $outcome): Builder
    {
        $renewal = fn (Builder $q): Builder => match ($outcome) {
            CancelOffer::OUTCOME_ACCEPTED => $q->whereNotNull('accepted_at'),
            CancelOffer::OUTCOME_DECLINED => $q->whereNull('accepted_at')->whereNotNull('declined_at'),
            default => $q->whereNull('accepted_at')->whereNull('declined_at'),
        };
        if (! in_array($outcome, [CancelOffer::OUTCOME_ACCEPTED, CancelOffer::OUTCOME_DECLINED, CancelOffer::OUTCOME_SEEN], true)) {
            return $query;
        }
        if (! CancelOffer::kindsReady()) {
            return $renewal($query);
        }
        $unpaid = fn (Builder $q): Builder => match ($outcome) {
            CancelOffer::OUTCOME_ACCEPTED => $q->whereNotNull('paid_at'),
            CancelOffer::OUTCOME_DECLINED => $q->whereNull('paid_at')->whereNotNull('declined_at'),
            default => $q->whereNull('paid_at')->whereNull('declined_at'),
        };

        return $query->where(fn (Builder $q) => $q
            ->where(fn (Builder $r) => $renewal($r->where('kind', CancelOffer::KIND_RENEWAL)))
            ->orWhere(fn (Builder $u) => $unpaid($u->where('kind', CancelOffer::KIND_UNPAID))));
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
