<?php

namespace App\Filament\Resources\UsageCounterResource\Pages;

use App\Filament\Resources\AudioGenerationResource;
use App\Filament\Resources\PaymentResource;
use App\Filament\Resources\SubscriptionResource;
use App\Filament\Resources\UsageCounterResource;
use App\Filament\Resources\UserResource;
use App\Models\AudioGeneration;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\UsageCounter;
use App\Models\User;
use App\Services\Analytics\UsageInsights;
use App\Support\Countries;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;

/**
 * One member's usage: who they are, their totals, each of their credit periods (months) and
 * what they made. Opened from a row of Billing → Monthly usage; a period opens on its own page.
 */
class MemberUsage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string $resource = UsageCounterResource::class;

    #[Locked]
    public int $memberId = 0;

    private ?User $member = null;

    /** @var array{chars:int, requests:int, seconds:int, gifted:int, periods:int, last:mixed}|null */
    private ?array $totals = null;

    public function mount(int|string $user): void
    {
        abort_unless(ctype_digit((string) $user), 404);
        $this->memberId = (int) User::query()->findOrFail((int) $user)->getKey();
    }

    public function member(): User
    {
        return $this->member ??= User::query()->findOrFail($this->memberId);
    }

    public function getTitle(): string
    {
        return (string) $this->member()->email;
    }

    public function getSubheading(): ?string
    {
        return 'Everything this member used: their credit period now, their totals, each of their months and what they made. Click a month for its details.';
    }

    public function getBreadcrumb(): string
    {
        return (string) $this->member()->email;
    }

    protected function getHeaderActions(): array
    {
        $subscription = fn (): ?Subscription => Subscription::query()->where('user_id', $this->memberId)->latest('id')->first();

        return [
            Action::make('openMember')
                ->label('Open member')
                ->icon('heroicon-o-user')
                ->color('gray')
                ->url(fn (): string => UserResource::getUrl('edit', ['record' => $this->member()])),
            Action::make('openGenerations')
                ->label('Their generations')
                ->icon('heroicon-o-musical-note')
                ->color('gray')
                ->url(fn (): string => AudioGenerationResource::getUrl('index', ['tableSearch' => $this->member()->email])),
            Action::make('openPayments')
                ->label('Their payments')
                ->icon('heroicon-o-banknotes')
                ->color('gray')
                ->visible(fn (): bool => Payment::query()->where('user_id', $this->memberId)->exists())
                ->url(fn (): string => PaymentResource::getUrl('member', ['user' => $this->memberId])),
            Action::make('giftChars')
                ->label('Gift characters')
                ->icon('heroicon-o-gift')
                ->color('success')
                ->visible(fn (): bool => $subscription() !== null)
                ->modalHeading(fn (): string => 'Gift characters to '.$this->member()->email)
                ->modalDescription(fn (): string => SubscriptionResource::giftModalDescription($subscription()))
                ->schema(SubscriptionResource::giftFormSchema())
                ->action(function (array $data) use ($subscription): void {
                    SubscriptionResource::grantGift($subscription(), $data);
                    $this->member = null;
                    $this->totals = null;
                }),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedSchema::make('summary'),
            EmbeddedTable::make(),
            EmbeddedSchema::make('made'),
        ]);
    }

    public function summary(Schema $schema): Schema
    {
        $period = fn (): UsageCounter => UsageCounterResource::currentPeriod($this->member());

        return $schema->components([
            Section::make('Member')
                ->columns(4)
                ->schema([
                    TextEntry::make('member_name')->label('Name')->state(fn (): ?string => $this->member()->name)->placeholder('—'),
                    TextEntry::make('member_email')->label('Email')->state(fn (): string => (string) $this->member()->email)->copyable(),
                    TextEntry::make('member_id')->label('Member id')->state(fn (): int => $this->memberId),
                    TextEntry::make('member_country')->label('Country')
                        ->state(fn (): ?string => filled($this->member()->country_code) ? (string) Countries::label($this->member()->country_code) : null)
                        ->placeholder('—'),
                    TextEntry::make('member_since')->label('Member since')
                        ->state(fn (): ?string => $this->member()->created_at?->format('j M Y'))->placeholder('—'),
                    TextEntry::make('plan_now')->label('Plan now')->badge()
                        ->state(fn (): string => UsageCounterResource::planNow($period())?->name ?? 'Free')
                        ->color(fn (): string => (int) (UsageCounterResource::planNow($period())?->price_cents ?? 0) > 0 ? 'success' : 'gray'),
                    TextEntry::make('plan_until')->label('Plan paid until')
                        ->state(fn (): ?string => $this->paidUntil())->placeholder('—'),
                    TextEntry::make('payments')->label('Payments')
                        ->state(fn (): string => $this->paymentsLabel())
                        ->url(fn (): ?string => Payment::query()->where('user_id', $this->memberId)->exists()
                            ? PaymentResource::getUrl('member', ['user' => $this->memberId])
                            : null),
                ]),
            Section::make('Current period')
                ->description('The credit period running now. A paid plan\'s credits restart on its own dates, not on the 1st.')
                ->columns(4)
                ->schema([
                    TextEntry::make('period_label')->label('Period')->state(fn (): string => $period()->monthLabel()),
                    TextEntry::make('period_credits')->label('Credits used')
                        ->state(fn (): string => UsageCounterResource::creditsLabel($period()))
                        ->color(fn (): ?string => UsageCounterResource::usageColor($period())),
                    TextEntry::make('period_left')->label('Credits left')
                        ->state(fn (): string => UsageCounterResource::allowance($period()) === null
                            ? '—'
                            : number_format(max(0, (int) UsageCounterResource::allowance($period()) - (int) $period()->total_chars))),
                    TextEntry::make('period_requests')->label('Generations')->state(fn (): string => number_format((int) $period()->total_requests)),
                ]),
            Section::make('All time')
                ->description('Every credit period of this member added up.')
                ->columns(4)
                ->schema([
                    TextEntry::make('all_chars')->label('Credits used')->state(fn (): string => number_format($this->totals()['chars'])),
                    TextEntry::make('all_requests')->label('Generations')->state(fn (): string => number_format($this->totals()['requests'])),
                    TextEntry::make('all_seconds')->label('Audio length')->state(fn (): string => UsageCounterResource::audioLabel($this->totals()['seconds'])),
                    TextEntry::make('all_periods')->label('Periods with a generation')->state(fn (): string => number_format($this->totals()['periods'])),
                    TextEntry::make('all_gifted')->label('Gifted credits')->state(fn (): string => number_format($this->totals()['gifted'])),
                    TextEntry::make('all_last')->label('Last generation')
                        ->state(fn (): string => filled($this->totals()['last']) ? Carbon::parse($this->totals()['last'])->format('j M Y, H:i') : 'Never'),
                ]),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => UsageCounter::query()->where('user_id', $this->memberId)->with('user'))
            ->heading('Month by month')
            ->description('One row for each credit period, newest first. Demo generations and premium pack characters are not counted in the rows.')
            ->defaultSort('period_ym', 'desc')
            ->defaultPaginationPageOption(25)
            ->recordUrl(fn (UsageCounter $record): string => UsageCounterResource::getUrl('view', ['record' => $record]))
            ->columns(UsageCounterResource::periodColumns())
            ->recordActions([
                Action::make('open')
                    ->label('Details')
                    ->icon('heroicon-m-eye')
                    ->iconButton()
                    ->tooltip('This month\'s details')
                    ->url(fn (UsageCounter $record): string => UsageCounterResource::getUrl('view', ['record' => $record])),
            ])
            ->emptyStateHeading('Nothing generated yet')
            ->emptyStateDescription('This member has not made a voice from their monthly credits.');
    }

    public function made(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('What they made, all time')
                ->description('Every generation of this member, pack characters included: how often, what they chose and where.')
                ->schema([
                    ViewEntry::make('insights')
                        ->hiddenLabel()
                        ->view('filament.infolists.usage-insights')
                        ->state(function (): array {
                            $generations = AudioGeneration::query()->where('audio_generations.user_id', $this->memberId);
                            $insights = app(UsageInsights::class);

                            return ['summary' => $insights->summary($generations), 'breakdowns' => $insights->breakdowns($generations)];
                        }),
                ]),
        ]);
    }

    /**
     * The member's totals over every credit period: the same sums as their row in the list.
     *
     * @return array{chars:int, requests:int, seconds:int, gifted:int, periods:int, last:mixed}
     */
    public function totals(): array
    {
        if ($this->totals === null) {
            $rows = fn (): Builder => UsageCounter::query()->where('user_id', $this->memberId);
            $used = fn (): Builder => $rows()->where('total_requests', '>', 0);
            $this->totals = [
                'chars' => (int) $rows()->sum('total_chars'),
                'requests' => (int) $rows()->sum('total_requests'),
                'seconds' => (int) $rows()->sum('total_seconds'),
                'gifted' => (int) $rows()->sum('bonus_chars'),
                'periods' => $used()->count(),
                'last' => $used()->max('updated_at'),
            ];
        }

        return $this->totals;
    }

    private function paidUntil(): ?string
    {
        $subscription = Subscription::query()
            ->where('user_id', $this->memberId)
            ->where('status', 'active')
            ->whereHas('plan', fn (Builder $plan) => $plan->where('price_cents', '>', 0))
            ->latest('id')
            ->first();

        return $subscription?->current_period_end?->format('j M Y');
    }

    /** "3 payments · 27.00 USD", or "None". */
    private function paymentsLabel(): string
    {
        $payments = Payment::query()->where('user_id', $this->memberId)->get(['amount_minor', 'refunded_minor', 'currency']);
        if ($payments->isEmpty()) {
            return 'None';
        }

        return number_format($payments->count()).' '.($payments->count() === 1 ? 'payment' : 'payments').' · '.Payment::totalsLabel($payments);
    }
}
