<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PaymentResource\Pages;
use App\Filament\Resources\PaymentResource\Pages\ListPayments;
use App\Filament\Resources\PaymentResource\Pages\MemberPayments;
use App\Filament\Resources\PaymentResource\Pages\ViewPayment;
use App\Models\Payment;
use App\Models\User;
use App\Services\PlanAccessService;
use App\Support\Countries;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response as AccessResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Every payment members made, and how: card, Apple Pay, Google Pay, InstaPay or
 * Vodafone Cash (App\Services\Billing\PaymentLedger). The list has one row per member:
 * how many times they paid and how much; a member's page lists each of their payments
 * (Pages\MemberPayments), and a payment opens on its own page.
 */
class PaymentResource extends Resource
{
    protected static ?string $model = Payment::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    protected static string|\UnitEnum|null $navigationGroup = 'Billing';

    protected static ?int $navigationSort = 4;

    // Filament 4 checks this (pages, buttons and canCreate() alike): never allowed here.
    public static function getCreateAuthorizationResponse(): AccessResponse
    {
        return AccessResponse::deny();
    }

    // Filament 4 checks this (pages, buttons and canEdit() alike): never allowed here.
    public static function getEditAuthorizationResponse(Model $record): AccessResponse
    {
        return AccessResponse::deny();
    }

    // Filament 4 checks this (pages, buttons and canDelete() alike): never allowed here.
    public static function getDeleteAuthorizationResponse(Model $record): AccessResponse
    {
        return AccessResponse::deny();
    }

    /** One row per member who paid: how many times, how much (each currency apart) and how. */
    public static function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => self::members())
            ->defaultSort('last_paid_at', 'desc')
            ->recordUrl(fn (User $record): string => self::getUrl('member', ['user' => $record->getKey()]))
            ->recordAction(null)
            ->columns([
                TextColumn::make('name')->label('Member')->placeholder('—')
                    ->searchable(['name', 'email'])
                    ->description(fn (User $record): string => (string) $record->email),
                TextColumn::make('country_code')->label('Country')
                    ->formatStateUsing(fn (?string $state) => Countries::label($state))->placeholder('—')->toggleable(),
                TextColumn::make('plan_now')->label('Plan now')->badge()
                    ->state(fn (User $record): string => self::planNow($record)['name'])
                    ->color(fn (User $record): string => self::planNow($record)['paid'] ? 'success' : 'gray')
                    ->toggleable(),
                TextColumn::make('payments_count')->label('Times paid')->numeric()->sortable()
                    ->tooltip('How many payments the member made. Open the member to see each one.'),
                TextColumn::make('total_paid')->label('Total paid')
                    ->state(fn (User $record): string => Payment::totalsLabel($record->payments))
                    ->description(fn (User $record): string => ($refunded = Payment::totalsLabel($record->payments, 'refunded')) !== '' ? $refunded.' refunded' : '')
                    ->tooltip('Everything the member paid, each currency apart.'),
                TextColumn::make('methods')->label('Paid with')->badge()
                    ->state(fn (User $record): array => $record->payments->pluck('method')->filter()->unique()->values()->all())
                    ->formatStateUsing(fn (?string $state): string => Payment::methodLabel($state))
                    ->color(fn (?string $state): string => Payment::methodColor($state)),
                TextColumn::make('first_paid_at')->label('First payment')
                    ->formatStateUsing(fn ($state): string => filled($state) ? Carbon::parse($state)->format('j M Y') : '—')
                    ->sortable()->toggleable(),
                TextColumn::make('last_paid_at')->label('Last payment')
                    ->formatStateUsing(fn ($state): string => filled($state) ? Carbon::parse($state)->format('j M Y') : '—')
                    ->sortable(),
            ])
            ->recordActions([
                Action::make('open')
                    ->label('Payments')
                    ->icon('heroicon-m-eye')
                    ->iconButton()
                    ->tooltip('Every payment of this member')
                    ->url(fn (User $record): string => self::getUrl('member', ['user' => $record->getKey()])),
            ])
            ->filters([
                SelectFilter::make('method')->label('Paid with')->options(Payment::METHODS)
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereExists(self::paymentsOf()->where('payments.method', $data['value']))
                        : $query),
                SelectFilter::make('times')->label('Times paid')
                    ->options(['once' => 'Paid once', 'repeat' => 'Paid more than once'])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'once' => $query->whereRaw('(select count(*) from payments where payments.user_id = users.id) = 1'),
                        'repeat' => $query->whereRaw('(select count(*) from payments where payments.user_id = users.id) > 1'),
                        default => $query,
                    }),
                TernaryFilter::make('refunded')->label('Refunds')
                    ->placeholder('Everyone')
                    ->trueLabel('Had a refund')
                    ->falseLabel('Never refunded')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereExists(self::paymentsOf()->where('payments.refunded_minor', '>', 0)),
                        false: fn (Builder $query): Builder => $query->whereNotExists(self::paymentsOf()->where('payments.refunded_minor', '>', 0)),
                    ),
                Filter::make('paid_at')
                    ->form([
                        DatePicker::make('from')->label('Paid at least once from'),
                        DatePicker::make('until')->label('Paid at least once until'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => filled($data['from'] ?? null) || filled($data['until'] ?? null)
                        ? $query->whereExists(self::paymentsOf()
                            ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('payments.paid_at', '>=', $date))
                            ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('payments.paid_at', '<=', $date)))
                        : $query),
            ])
            ->emptyStateHeading('No payments for this selection');
    }

    /**
     * The members who paid at least once, each with how many times and when, and their
     * payments loaded for the totals (a member's payments are few).
     */
    public static function members(): Builder
    {
        return User::query()
            ->select('users.*')
            ->selectSub(self::paymentsOf('count(*)'), 'payments_count')
            ->selectSub(self::paymentsOf('min(payments.paid_at)'), 'first_paid_at')
            ->selectSub(self::paymentsOf('max(payments.paid_at)'), 'last_paid_at')
            ->whereExists(self::paymentsOf())
            ->with(['payments' => fn ($payments) => $payments
                ->select(['id', 'user_id', 'method', 'amount_minor', 'refunded_minor', 'currency', 'paid_at'])
                ->orderByDesc('paid_at')]);
    }

    /** A member's payments as a subquery of the members list ("1" to ask whether there are any). */
    private static function paymentsOf(string $select = '1'): Builder
    {
        return Payment::query()->selectRaw($select)->whereColumn('payments.user_id', 'users.id');
    }

    /**
     * The plan a member is on now, looked up once for each member shown.
     *
     * @return array{name:string, paid:bool}
     */
    public static function planNow(User $user): array
    {
        if (! $user->relationLoaded('planNow')) {
            $user->setRelation('planNow', app(PlanAccessService::class)->resolveActivePlanForUserId((int) $user->getKey()));
        }
        $plan = $user->getRelation('planNow');

        return ['name' => (string) ($plan?->name ?? 'Free'), 'paid' => (int) ($plan?->price_cents ?? 0) > 0];
    }

    /**
     * One member's payments, newest first, for their own page (Pages\MemberPayments).
     *
     * @return array<int, TextColumn>
     */
    public static function paymentColumns(): array
    {
        return [
            TextColumn::make('paid_at')->label('Paid')->dateTime()->sortable(),
            TextColumn::make('method')->label('Paid with')->badge()
                ->formatStateUsing(fn (?string $state): string => Payment::methodLabel($state))
                ->color(fn (?string $state): string => Payment::methodColor($state))
                ->description(fn (Payment $record): string => (string) $record->cardLabel()),
            TextColumn::make('amount_minor')->label('Amount')->sortable()
                ->formatStateUsing(fn (Payment $record): string => number_format($record->amount_minor / 100, 2).' '.$record->currency)
                ->description(fn (Payment $record): string => match (true) {
                    $record->refunded_minor <= 0 => '',
                    $record->refunded_minor >= $record->amount_minor => 'Refunded',
                    default => number_format($record->refunded_minor / 100, 2).' refunded',
                }),
            TextColumn::make('description')->label('For')->placeholder('—')->limit(50)->toggleable(),
            TextColumn::make('card_expiry')->label('Card expires')
                ->state(fn (Payment $record): ?string => self::expiry($record))->placeholder('—')
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('card_funding')->label('Funding')
                ->formatStateUsing(fn (?string $state): string => Str::headline((string) $state))->placeholder('—')
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('reference')->label('Reference')->fontFamily('mono')->copyable()
                ->toggleable(isToggledHiddenByDefault: true),
        ];
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Payment')
                ->columns(3)
                ->schema([
                    TextEntry::make('paid_at')->label('Paid')->dateTime(),
                    TextEntry::make('user.name')->label('Member')->placeholder('—'),
                    TextEntry::make('user.email')->label('Email')->copyable()->placeholder('—'),
                    TextEntry::make('user_id')->label('Member id')->placeholder('—'),
                    TextEntry::make('method')->label('Paid with')->badge()
                        ->formatStateUsing(fn (?string $state): string => Payment::methodLabel($state))
                        ->color(fn (?string $state): string => Payment::methodColor($state)),
                    TextEntry::make('amount_minor')->label('Amount')
                        ->formatStateUsing(fn (Payment $record): string => number_format($record->amount_minor / 100, 2).' '.$record->currency),
                    TextEntry::make('refunded_minor')->label('Refunded')
                        ->formatStateUsing(fn (Payment $record): string => $record->refunded_minor > 0 ? number_format($record->refunded_minor / 100, 2).' '.$record->currency : 'Nothing'),
                    TextEntry::make('description')->label('For')->placeholder('—'),
                    TextEntry::make('reference')->label('Reference')->copyable()->fontFamily('mono'),
                ]),
            Section::make('Card')
                ->description('The full card number and CVC are never stored. Stripe keeps those.')
                ->visible(fn (Payment $record): bool => (bool) ($record->card_brand || $record->card_last4))
                ->columns(3)
                ->schema([
                    TextEntry::make('card_brand')->label('Brand')->formatStateUsing(fn (?string $state): string => Str::headline((string) $state)),
                    TextEntry::make('card_last4')->label('Last 4'),
                    TextEntry::make('card_expiry')->label('Expires')
                        ->state(fn (Payment $record): ?string => self::expiry($record))->placeholder('—'),
                    TextEntry::make('card_funding')->label('Funding')
                        ->formatStateUsing(fn (?string $state): string => Str::headline((string) $state))->placeholder('—'),
                    TextEntry::make('card_country')->label('Issued in')
                        ->formatStateUsing(fn (?string $state) => Countries::label($state))->placeholder('—'),
                    TextEntry::make('card_cvc_check')->label('CVC check')
                        ->formatStateUsing(fn (?string $state): string => Str::headline((string) $state))->placeholder('Not checked'),
                    TextEntry::make('card_fingerprint')->label('Fingerprint')
                        ->helperText('The same card always has the same fingerprint, on any account.')
                        ->copyable()->fontFamily('mono')->placeholder('—'),
                    TextEntry::make('stripe_customer_id')->label('Stripe customer')->copyable()->fontFamily('mono')->placeholder('—'),
                    TextEntry::make('stripe_payment_method_id')->label('Stripe payment method')->copyable()->fontFamily('mono')->placeholder('—'),
                ]),
            Section::make('Card on file')
                ->description('This card is kept for the member\'s renewals and trials.')
                ->visible(fn (Payment $record): bool => $record->savedCard !== null)
                ->columns(3)
                ->schema([
                    TextEntry::make('savedCard.purpose')->label('Saved for')->badge()
                        ->formatStateUsing(fn (?string $state): string => Str::headline((string) $state)),
                    IconEntry::make('savedCard.is_default')->label('Default card')->boolean(),
                    IconEntry::make('savedCard.off_session_ready')->label('Can be charged without the member (off-session)')->boolean(),
                    TextEntry::make('savedCard.setup_intent_id')->label('Setup intent')->copyable()->fontFamily('mono')->placeholder('—'),
                    TextEntry::make('savedCard.created_at')->label('Saved')->dateTime(),
                ]),
        ]);
    }

    private static function expiry(Payment $record): ?string
    {
        return $record->card_exp_month && $record->card_exp_year
            ? str_pad((string) $record->card_exp_month, 2, '0', STR_PAD_LEFT).' / '.$record->card_exp_year
            : null;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPayments::route('/'),
            'member' => MemberPayments::route('/member/{user}'),
            'view' => ViewPayment::route('/{record}'),
        ];
    }
}
