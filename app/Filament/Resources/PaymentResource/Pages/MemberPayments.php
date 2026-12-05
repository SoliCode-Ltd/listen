<?php

namespace App\Filament\Resources\PaymentResource\Pages;

use App\Filament\Resources\PaymentResource;
use App\Filament\Resources\UsageCounterResource;
use App\Filament\Resources\UserResource;
use App\Models\Payment;
use App\Models\User;
use App\Support\Countries;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Locked;

/**
 * One member's payments: who they are, how many times they paid and how much (each currency
 * apart), and every payment. Opened from a row of Billing → Payments; a payment opens on its
 * own page. "deleted" in place of a member's id lists the payments kept after their accounts
 * were deleted, which no longer belong to anyone.
 */
class MemberPayments extends Page implements HasTable
{
    use InteractsWithTable;

    public const DELETED = 'deleted';

    protected static string $resource = PaymentResource::class;

    /** The member's id; null for the payments of deleted accounts. */
    #[Locked]
    public ?int $memberId = null;

    private ?User $member = null;

    /** @var Collection<int, Payment>|null */
    private ?Collection $payments = null;

    public function mount(int|string $user): void
    {
        if ((string) $user === self::DELETED) {
            return;
        }
        abort_unless(ctype_digit((string) $user), 404);
        $this->memberId = (int) User::query()->findOrFail((int) $user)->getKey();
    }

    public function member(): ?User
    {
        if ($this->memberId === null) {
            return null;
        }

        return $this->member ??= User::query()->findOrFail($this->memberId);
    }

    public function getTitle(): string
    {
        return $this->member() ? (string) ($this->member()->name ?: $this->member()->email) : 'Deleted accounts';
    }

    public function getSubheading(): ?string
    {
        return $this->member()
            ? 'Every payment this member made, newest first. Click a payment for its card and its details.'
            : 'Payments kept after the accounts that made them were deleted. Click a payment for its card and its details.';
    }

    public function getBreadcrumb(): string
    {
        return $this->member() ? (string) $this->member()->email : 'Deleted accounts';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('openMember')
                ->label('Open member')
                ->icon('heroicon-o-user')
                ->color('gray')
                ->visible(fn (): bool => $this->member() !== null)
                ->url(fn (): string => UserResource::getUrl('edit', ['record' => $this->member()])),
            Action::make('openUsage')
                ->label('Their usage')
                ->icon('heroicon-o-chart-bar')
                ->color('gray')
                ->visible(fn (): bool => $this->member() !== null)
                ->url(fn (): string => UsageCounterResource::getUrl('member', ['user' => $this->memberId])),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedSchema::make('summary'),
            EmbeddedTable::make(),
        ]);
    }

    public function summary(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Member')
                ->visible(fn (): bool => $this->member() !== null)
                ->columns(4)
                ->schema([
                    TextEntry::make('member_name')->label('Name')->state(fn (): ?string => $this->member()?->name)->placeholder('—'),
                    TextEntry::make('member_email')->label('Email')->state(fn (): string => (string) $this->member()?->email)->copyable(),
                    TextEntry::make('member_id')->label('Member id')->state(fn (): ?int => $this->memberId),
                    TextEntry::make('member_country')->label('Country')
                        ->state(fn (): ?string => filled($this->member()?->country_code) ? (string) Countries::label($this->member()->country_code) : null)
                        ->placeholder('—'),
                    TextEntry::make('member_since')->label('Member since')
                        ->state(fn (): ?string => $this->member()?->created_at?->format('j M Y'))->placeholder('—'),
                    TextEntry::make('plan_now')->label('Plan now')->badge()
                        ->state(fn (): string => $this->member() ? PaymentResource::planNow($this->member())['name'] : '—')
                        ->color(fn (): string => $this->member() && PaymentResource::planNow($this->member())['paid'] ? 'success' : 'gray'),
                ]),
            Section::make('All their payments')
                ->description('Each currency is added up apart: they are never added together.')
                ->columns(4)
                ->schema([
                    TextEntry::make('times_paid')->label('Times paid')->state(fn (): string => number_format($this->payments()->count())),
                    TextEntry::make('total_paid')->label('Total paid')->state(fn (): string => Payment::totalsLabel($this->payments()) ?: '—'),
                    TextEntry::make('total_refunded')->label('Refunded')->state(fn (): string => Payment::totalsLabel($this->payments(), 'refunded') ?: 'Nothing'),
                    TextEntry::make('total_kept')->label('Kept after refunds')->state(fn (): string => Payment::totalsLabel($this->payments(), 'net') ?: '—'),
                    TextEntry::make('first_paid')->label('First payment')
                        ->state(fn (): string => $this->payments()->min('paid_at')?->format('j M Y, H:i') ?? '—'),
                    TextEntry::make('last_paid')->label('Last payment')
                        ->state(fn (): string => $this->payments()->max('paid_at')?->format('j M Y, H:i') ?? '—'),
                    TextEntry::make('methods')->label('Paid with')->badge()
                        ->state(fn (): array => $this->payments()->pluck('method')->filter()->unique()->values()->all())
                        ->formatStateUsing(fn (?string $state): string => Payment::methodLabel($state))
                        ->color(fn (?string $state): string => Payment::methodColor($state))
                        ->placeholder('—'),
                    TextEntry::make('cards')->label('Cards used')
                        ->state(fn (): array => $this->payments()->map(fn (Payment $payment): ?string => $payment->cardLabel())->filter()->unique()->values()->all())
                        ->listWithLineBreaks()
                        ->placeholder('—'),
                ]),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->memberPayments())
            ->heading('Every payment')
            ->defaultSort('paid_at', 'desc')
            ->defaultPaginationPageOption(25)
            ->recordUrl(fn (Payment $record): string => PaymentResource::getUrl('view', ['record' => $record]))
            ->columns(PaymentResource::paymentColumns())
            ->recordActions([
                Action::make('open')
                    ->label('View')
                    ->icon('heroicon-m-eye')
                    ->url(fn (Payment $record): string => PaymentResource::getUrl('view', ['record' => $record])),
            ])
            ->filters([
                SelectFilter::make('method')->label('Paid with')->options(Payment::METHODS),
                Filter::make('paid_at')
                    ->form([
                        DatePicker::make('from')->label('Paid from'),
                        DatePicker::make('until')->label('Paid until'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('paid_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('paid_at', '<=', $date))),
            ])
            ->emptyStateHeading('No payments');
    }

    /** The member's payments (or those of deleted accounts). */
    private function memberPayments(): Builder
    {
        return $this->memberId === null
            ? Payment::query()->whereNull('user_id')
            : Payment::query()->where('user_id', $this->memberId);
    }

    /** @return Collection<int, Payment> every payment of the member, for the totals above the table */
    private function payments(): Collection
    {
        return $this->payments ??= $this->memberPayments()->orderByDesc('paid_at')->get();
    }
}
