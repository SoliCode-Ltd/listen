<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ExpenseResource\Pages\CreateExpense;
use App\Filament\Resources\ExpenseResource\Pages\EditExpense;
use App\Filament\Resources\ExpenseResource\Pages\ListExpenses;
use App\Models\Expense;
use App\Support\Acquisition\Channels;
use App\Support\Billing\AdsAtAGlance;
use App\Support\Billing\MetaAdSpend;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response as AccessResponse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Billing → Spending: what the business paid for, so that each month's profit can
 * be worked out (App\Support\Billing\MonthlyProfit). Kept by hand, apart from the
 * advertising cost the Google Ads account sends by itself
 * (App\Support\Billing\AdSpendFeed) and the Facebook ad account is asked for
 * (App\Support\Billing\MetaAdSpend), which can be removed here but not rewritten.
 */
class ExpenseResource extends Resource
{
    protected static ?string $model = Expense::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    protected static string|\UnitEnum|null $navigationGroup = 'Billing';

    // After Income and Profit in the Billing menu.
    protected static ?int $navigationSort = 7;

    protected static ?string $navigationLabel = 'Spending';

    protected static ?string $modelLabel = 'spending';

    protected static ?string $pluralModelLabel = 'spending';

    protected static ?string $slug = 'spending';

    public const CURRENCIES = ['USD' => 'USD', 'EGP' => 'EGP', 'SAR' => 'SAR', 'AED' => 'AED', 'GBP' => 'GBP', 'EUR' => 'EUR'];

    // What arrives by itself is corrected by its sender, not by hand. (Filament asks
    // this for the edit page, its button and canEdit() alike.)
    public static function getEditAuthorizationResponse(Model $record): AccessResponse
    {
        return $record instanceof Expense && $record->isAutomatic()
            ? AccessResponse::deny('It arrives by itself: it is corrected where it comes from.')
            : parent::getEditAuthorizationResponse($record);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('category')
                    ->label('What it is')
                    ->options(Expense::CATEGORIES)
                    ->default(Expense::ADS)
                    ->required()
                    ->live()
                    ->helperText(fn ($get): ?string => $get('category') === Expense::AI_PROVIDER
                        ? 'What the provider\'s own billing page says one month cost (the cost of what was used, not a top-up of credit). One row for each month and billing account. A month with a bill here uses it in place of the site\'s own count.'
                        : null),
                Select::make('ad_network')
                    ->label('Ad network')
                    ->options(fn (?Expense $record): array => self::networksToType($record))
                    ->placeholder('Not an ad network\'s cost')
                    ->live()
                    ->visible(fn ($get): bool => $get('category') === Expense::ADS)
                    // Facebook's own figures stand for the days it is asked for: a cost typed in for them too would count twice.
                    ->rule(fn ($get): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                        if ($value !== Channels::META_ADS || blank($get('spent_on'))) {
                            return;
                        }
                        $first = Carbon::parse((string) $get('spent_on'))->format('Y-m-d');
                        $last = filled($get('ad_until')) ? max($first, Carbon::parse((string) $get('ad_until'))->format('Y-m-d')) : $first;
                        if (MetaAdSpend::covers($first, $last)) {
                            $fail('Facebook\'s cost for these days arrives by itself: typing it too would count it twice. For a tax or a fee on its invoice, leave "Ad network" empty.');
                        }
                    })
                    ->helperText(fn (): string => 'Choose it for what an ad network charged, so its cost shows in "Your ads" on the Spending page. Google Ads is not here: its cost arrives by itself, and typing it too would count it twice.'
                        .(MetaAdSpend::connected() ? ' Facebook\'s arrives by itself too.' : '')),
                TextInput::make('label')
                    ->label('Name')
                    ->placeholder('What was paid for')
                    ->required()
                    ->maxLength(160),
                TextInput::make('amount')
                    ->label('Amount')
                    ->numeric()
                    ->step(0.01)
                    ->required()
                    ->rule(fn ($get): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                        if (self::toMinor($value) === 0) {
                            $fail('Type the amount. For a credit or a refund, put a minus in front.');
                        } elseif (self::toMinor($value) < 0 && $get('category') === Expense::AI_PROVIDER) {
                            $fail('A provider\'s bill is what the month cost, after its credits: it cannot be below zero.');
                        }
                    })
                    ->helperText('As it was charged, in the currency paid. A credit or a refund the supplier gave back: with a minus in front, for example -6.17.'),
                Select::make('currency')
                    ->options(self::CURRENCIES)
                    ->default('USD')
                    ->required()
                    ->helperText('Other currencies are turned into dollars at the rate the site uses for its prices today.'),
                DatePicker::make('spent_on')
                    ->label(fn ($get): string => match (true) {
                        $get('category') === Expense::AI_PROVIDER => 'Any day of the month it is for',
                        self::forAnAdNetwork($get) => 'First day it covers',
                        default => 'Day it was paid',
                    })
                    ->default(fn (): string => now()->format('Y-m-d'))
                    ->required(),
                DatePicker::make('ad_until')
                    ->label('Last day it covers')
                    ->helperText('For a cost that covers several days, such as a week of ads: "Your ads" spreads it evenly from the first day to this one. Leave empty when it is one day\'s cost. The month\'s profit counts the whole of it in the month of its first day.')
                    ->afterOrEqual('spent_on')
                    ->visible(fn ($get): bool => self::forAnAdNetwork($get)),
                Toggle::make('repeats_monthly')
                    ->label('Paid again every month')
                    ->helperText('Counted on the same day of each month after, until the last day below.')
                    ->live()
                    ->hidden(fn ($get): bool => $get('category') === Expense::AI_PROVIDER || self::forAnAdNetwork($get)),
                DatePicker::make('ends_on')
                    ->label('Last day it is paid')
                    ->helperText('Leave empty while it is still being paid.')
                    ->afterOrEqual('spent_on')
                    ->visible(fn ($get): bool => (bool) $get('repeats_monthly') && $get('category') !== Expense::AI_PROVIDER && ! self::forAnAdNetwork($get)),
                Textarea::make('note')
                    ->maxLength(2000)
                    ->columnSpanFull(),
            ]);
    }

    /**
     * The networks a cost can be typed in for. Once Facebook's arrives by itself it is not offered
     * for a new line; a line that already names it keeps it (for days before Facebook was asked).
     *
     * @return array<string, string>
     */
    public static function networksToType(?Expense $editing = null): array
    {
        $networks = AdsAtAGlance::typedNetworks();
        $keeps = $editing !== null && ! $editing->isAutomatic() && ($editing->meta[AdsAtAGlance::NETWORK] ?? null) === Channels::META_ADS;
        if (MetaAdSpend::connected() && ! $keeps) {
            unset($networks[Channels::META_ADS]);
        }

        return $networks;
    }

    /** Whether the form is being filled for what an ad network charged. */
    private static function forAnAdNetwork(callable $get): bool
    {
        return $get('category') === Expense::ADS && filled($get('ad_network'));
    }

    /** The amount as typed, to the currency's hundredths. */
    public static function toMinor(mixed $amount): int
    {
        return (int) round(((float) str_replace(',', '', (string) $amount)) * 100);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('spent_on')
                    ->label('Day')
                    ->date('j M Y')
                    ->sortable(),
                TextColumn::make('category')
                    ->label('What it is')
                    ->formatStateUsing(fn (string $state): string => Expense::categoryLabel($state))
                    ->badge()
                    ->color('gray'),
                TextColumn::make('label')
                    ->label('Name')
                    ->description(fn (Expense $record): ?string => self::adLine($record))
                    ->searchable()
                    ->wrap(),
                TextColumn::make('amount_minor')
                    ->label('Amount')
                    ->formatStateUsing(fn (int $state, Expense $record): string => ($state < 0 ? '−' : '').number_format(abs($state) / 100, 2).' '.strtoupper((string) $record->currency).($state < 0 ? ' (credit)' : ''))
                    ->alignEnd()
                    ->sortable(),
                IconColumn::make('repeats_monthly')
                    ->label('Every month')
                    ->boolean()
                    ->tooltip(fn (Expense $record): ?string => $record->repeats_monthly
                        ? ($record->ends_on ? 'Until '.$record->ends_on->format('j M Y') : 'Still being paid')
                        : null),
                TextColumn::make('source')
                    ->label('Kept')
                    ->formatStateUsing(fn (string $state): string => $state === Expense::SOURCE_MANUAL ? 'By hand' : 'By itself')
                    ->toggleable(),
            ])
            ->defaultSort('spent_on', 'desc')
            ->filters([
                SelectFilter::make('category')->label('What it is')->options(Expense::CATEGORIES),
                SelectFilter::make('source')->label('Kept')->options([
                    Expense::SOURCE_MANUAL => 'By hand',
                    Expense::SOURCE_GOOGLE_ADS => 'By itself (advertising)',
                    Expense::SOURCE_META_ADS => 'By itself (Facebook ads)',
                ]),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    /** Under a typed-in ad cost's name: its network and the days it covers. */
    public static function adLine(Expense $expense): ?string
    {
        $network = AdsAtAGlance::networkOf($expense);
        if ($network === null || $expense->isAutomatic()) {
            return null;
        }
        $last = AdsAtAGlance::lastDayOf($expense);

        return Channels::label($network).($last > $expense->spent_on->format('Y-m-d') ? ', up to '.Carbon::parse($last)->format('j M Y') : '');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListExpenses::route('/'),
            'create' => CreateExpense::route('/create'),
            'edit' => EditExpense::route('/{record}/edit'),
        ];
    }
}
