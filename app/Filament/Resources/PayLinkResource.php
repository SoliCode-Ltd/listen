<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PayLinkResource\Pages\ListPayLinks;
use App\Models\PayLink;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response as AccessResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Laravel\Cashier\Cashier;

/**
 * Billing → Pay links: every "Pay now" link Listen's own agents sent (App\Services\Billing\PayLinks)
 * and what became of it: open, being paid, paid, the account made, or a payment no account could be
 * made for. Read only. The rows the team must act on are under "Needs the team": a payment with no
 * account (paid_unclaimed), a second paid subscription on one link, or a claimed account on another
 * plan. Those are refunded and cancelled by hand in Stripe; nothing here changes Stripe.
 *
 * Never shown: the link's token, what was read from the payer's request, the paying session's
 * hash or the password check.
 */
class PayLinkResource extends Resource
{
    protected static ?string $model = PayLink::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-link';

    protected static string|\UnitEnum|null $navigationGroup = 'Billing';

    protected static ?string $navigationLabel = 'Pay links';

    protected static ?string $modelLabel = 'pay link';

    protected static ?string $pluralModelLabel = 'Pay links';

    protected static ?string $slug = 'pay-links';

    protected static ?int $navigationSort = 12;

    /** The reasons that put a claimed (or paid) row in "Needs the team" too. */
    private const TEAM_REASONS = ['two_subscriptions', 'mismatch', 'paid_not_found'];

    private const NEEDS_TEAM_HEADING = 'Refund the payment and cancel the subscription in Stripe by hand: no account was made, or a second subscription was paid. '
        ."A claimed row marked 'mismatch' has an account on another plan: check it before you refund anything. "
        ."A row marked 'paid_not_found' was paid, but Stripe no longer shows a paid subscription for it: look in Stripe";

    /** Until its migration is run there is nothing to list (and no link is made). */
    public static function shouldRegisterNavigation(): bool
    {
        return PayLink::ready();
    }

    public static function canAccess(): bool
    {
        return PayLink::ready() && parent::canAccess();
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

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('user:id,email'))
            ->description(fn ($livewire): ?string => ($livewire->getTableFilterState('needs_team')['isActive'] ?? false) ? self::NEEDS_TEAM_HEADING : null)
            ->columns([
                TextColumn::make('created_at')->label('Sent')->dateTime('j M Y, H:i')->sortable(),
                TextColumn::make('plan_slug')->label('Plan')
                    ->formatStateUsing(fn (PayLink $record): string => ucfirst((string) $record->plan_slug).' · '.($record->billing_cycle === 'yearly' ? 'yearly' : 'monthly')),
                TextColumn::make('channel')->label('Where')
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        'chat' => 'Website chat',
                        'chat_link' => 'Link page',
                        'whatsapp' => 'WhatsApp',
                        default => (string) $state,
                    }),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (?string $state): string => self::statusLabel((string) $state))
                    ->color(fn (?string $state): string => match ($state) {
                        PayLink::CLAIMED => 'success',
                        PayLink::PAID, PayLink::PAYING => 'warning',
                        PayLink::UNCLAIMED, PayLink::LOCKED => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('email')->label('Email')->searchable()->copyable()->placeholder('—'),
                TextColumn::make('user.email')->label('Member')->placeholder('—')
                    ->url(fn (PayLink $record): ?string => $record->user ? UserResource::getUrl('view', ['record' => $record->user]) : null),
                TextColumn::make('amount_cents')->label('Amount (USD)')->placeholder('—')
                    ->formatStateUsing(fn ($state): string => '$'.number_format(((int) $state) / 100, 2)),
                TextColumn::make('attempts')->label('Attempts'),
                TextColumn::make('declines')->label('Declines'),
                TextColumn::make('paid_at')->label('Paid')->dateTime('j M Y, H:i')->placeholder('—')->sortable(),
                TextColumn::make('claimed_via')->label('Made by')->placeholder('—')
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        'browser' => 'The payer\'s page',
                        'webhook' => 'Stripe\'s webhook',
                        'sweep' => 'The minute sweep',
                        default => (string) $state,
                    }),
                TextColumn::make('reason')->label('Reason')->placeholder('—'),
                TextColumn::make('renewals')->label('Renewals'),
                // Asked of Stripe only for the few rows the team must act on, kept 10 minutes.
                TextColumn::make('stripe_status')->label('Stripe subscription')->placeholder('—')
                    ->getStateUsing(fn (PayLink $record): ?string => self::needsTeam($record) ? self::stripeState($record)['status'] : null),
                TextColumn::make('stripe_renews')->label('Next renewal')->placeholder('—')
                    ->getStateUsing(fn (PayLink $record): ?string => self::needsTeam($record) ? self::stripeState($record)['renews'] : null),
                TextColumn::make('stripe_customer_id')->label('Stripe customer')->copyable()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('stripe_subscription_id')->label('Stripe subscription id')->copyable()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('stripe_payment_method_id')->label('Stripe card')->copyable()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->label('Status')
                    ->options(collect([PayLink::OPEN, PayLink::PAYING, PayLink::PAID, PayLink::CLAIMED, PayLink::UNCLAIMED, PayLink::EXPIRED, PayLink::LOCKED])
                        ->mapWithKeys(fn (string $status): array => [$status => self::statusLabel($status)])
                        ->all()),
                Filter::make('needs_team')->label('Needs the team')->toggle()
                    ->query(fn (Builder $query): Builder => $query->where(fn (Builder $q): Builder => $q
                        ->where('status', PayLink::UNCLAIMED)
                        ->orWhereIn('reason', self::TEAM_REASONS)))
                    ->indicator('Needs the team'),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPayLinks::route('/'),
        ];
    }

    private static function statusLabel(string $status): string
    {
        return match ($status) {
            PayLink::OPEN => 'Open',
            PayLink::PAYING => 'Being paid',
            PayLink::PAID => 'Paid, no account yet',
            PayLink::CLAIMED => 'Account made',
            PayLink::UNCLAIMED => 'Paid, no account',
            PayLink::EXPIRED => 'Expired',
            PayLink::LOCKED => 'Locked',
            default => $status,
        };
    }

    /** A payment the team must refund by hand, or a claimed row to check first. */
    private static function needsTeam(PayLink $link): bool
    {
        return $link->status === PayLink::UNCLAIMED || in_array((string) $link->reason, self::TEAM_REASONS, true);
    }

    /**
     * The link subscription's status in Stripe and when it renews next, kept 10 minutes; "—" when
     * the row names none or Stripe cannot be asked (that answer is not kept).
     *
     * @return array{status: string, renews: ?string}
     */
    private static function stripeState(PayLink $link): array
    {
        $none = ['status' => '—', 'renews' => null];
        $id = trim((string) $link->stripe_subscription_id);
        if ($id === '') {
            return $none;
        }

        $key = 'pay-link-admin:subscription:'.$id;
        $known = Cache::get($key);
        if (is_array($known)) {
            return $known;
        }

        $state = rescue(function () use ($id): array {
            $subscription = Cashier::stripe()->subscriptions->retrieve($id, []);
            $status = (string) ($subscription->status ?? '');
            // Since 2025 Stripe keeps the period on the subscription's items.
            $end = $subscription->items->data[0]->current_period_end ?? $subscription->current_period_end ?? null;
            $renews = in_array($status, ['active', 'trialing', 'past_due'], true) && ! ($subscription->cancel_at_period_end ?? false) && is_numeric($end)
                ? Carbon::createFromTimestamp((int) $end)->format('j M Y')
                : null;

            return ['status' => $status !== '' ? $status : '—', 'renews' => $renews];
        }, null, false);
        if ($state === null) {
            return $none;
        }
        Cache::put($key, $state, now()->addMinutes(10));

        return $state;
    }
}
