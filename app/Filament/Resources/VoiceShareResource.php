<?php

namespace App\Filament\Resources;

use App\Filament\Resources\VoiceShareResource\Pages\ListVoiceShares;
use App\Filament\Resources\VoiceShareResource\Pages\ViewVoiceShare;
use App\Models\VoiceShare;
use App\Services\Acquisition\SourceReport;
use App\Services\Sharing\VoiceShares;
use App\Support\VoiceRatingStats;
use App\Support\VoiceShareStats;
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

/**
 * Content → Shared voices: every link a member made to one of their voices ("Share this voice",
 * App\Services\Sharing\VoiceShares), with how they sent it, how often people opened and played
 * it, how many different people played it, the accounts made after opening it, and what those
 * accounts have paid. Opening a link lists those accounts. Read only.
 */
class VoiceShareResource extends Resource
{
    protected static ?string $model = VoiceShare::class;

    protected static ?string $slug = 'shared-voices';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-share';

    protected static string|\UnitEnum|null $navigationGroup = 'Content';

    protected static ?string $navigationLabel = 'Shared voices';

    protected static ?string $modelLabel = 'shared voice';

    protected static ?string $pluralModelLabel = 'Shared voices';

    protected static ?int $navigationSort = 7;

    /** @var array<int, array{paying: int, money: array<string, int>}>|null the page's links' sales, read once */
    private static ?array $sales = null;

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
        $query = VoiceShare::query()->with(VoiceShares::adminReady() ? ['user:id,name,email', 'maker:id,name,email'] : ['user:id,name,email']);
        if (! VoiceShares::ready()) {
            return $query->whereRaw('1 = 0');
        }

        return VoiceShares::statsReady() ? $query->withCount(['listeners', 'signupRows']) : $query;
    }

    public static function table(Table $table): Table
    {
        $stats = VoiceShares::statsReady();

        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('user.name')->label('Member')->searchable(['name', 'email'])
                    ->description(fn (VoiceShare $record): string => (string) $record->user?->email.(VoiceRatingStats::isStaff((int) $record->user_id) ? ' · staff / test' : '').self::madeByText($record)),
                TextColumn::make('voice')->label('Voice')
                    ->state(fn (VoiceShare $record): string => VoiceShareStats::voiceLabel($record))
                    ->description(fn (VoiceShare $record): string => match ($record->clip_kind) {
                        VoiceShare::KIND_DEMO => 'Free demo', VoiceShare::KIND_SAMPLE => 'Site sample', default => 'Studio'
                    }
                        .($record->duration_seconds ? ' · '.VoiceShares::clock((int) $record->duration_seconds) : '').' · '.strtoupper((string) $record->locale).' page'),
                TextColumn::make('state')->label('Link')->badge()
                    ->state(fn (VoiceShare $record): string => VoiceShareStats::state($record))
                    ->color(fn (string $state): string => match ($state) {
                        'Live' => 'success', 'Ended' => 'gray', default => 'danger'
                    })
                    ->description(fn (VoiceShare $record): string => $record->expires_at ? 'until '.VoiceRatingStats::time($record->expires_at, 'j M Y') : 'no end date'),
                TextColumn::make('created_at')->label('Shared (Saudi time)')->sortable()->toggleable()
                    ->formatStateUsing(fn ($state): string => VoiceRatingStats::time($state)),
                TextColumn::make('sent')->label('Sent by')->visible($stats)->toggleable()
                    ->state(fn (VoiceShare $record): string => self::sentText($record)),
                TextColumn::make('opens')->label('Opened')->numeric()->sortable()->visible($stats)
                    ->tooltip('Times people opened the page (chat apps reading the link and the member themselves are not counted).'),
                TextColumn::make('plays')->label('Played')->numeric()->sortable()
                    ->tooltip('Real plays: a visitor listened for a while or to the end. The member\'s own plays are not counted.'),
                TextColumn::make('listeners_count')->label('People who played')->numeric()->sortable()->visible($stats)
                    ->tooltip('Different people, about: members by their account, visitors by their connection and browser. Visitors from the UK, the EEA and Switzerland are counted in plays only.'),
                TextColumn::make('signups')->label('Accounts made')->numeric()->sortable()
                    ->tooltip('Accounts made after opening this link, within the 90 days the site keeps where visitors came from.'),
                TextColumn::make('paying')->label('Paid')->visible($stats)
                    ->state(fn (VoiceShare $record): string => self::salesText($record))
                    ->tooltip('Of those accounts, how many have paid, and how much in all (less refunds).'),
            ])
            ->recordActions([ViewAction::make()->label('Open')])
            ->recordUrl(fn (VoiceShare $record): string => self::getUrl('view', ['record' => $record]));
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->schema([
                ViewEntry::make('voice_share')->hiddenLabel()->view('filament.voice-shares.link'),
            ])->columnSpanFull(),
        ]);
    }

    /** " · link by admin@example.com" for a link an admin made, else "". */
    public static function madeByText(VoiceShare $share): string
    {
        if ($share->made_by === null) {
            return '';
        }

        return ($share->clip_kind === VoiceShare::KIND_SAMPLE ? ' · a sample of the site\'s own' : '').' · link by '.($share->maker?->email ?? 'an admin');
    }

    /** "Copied 2 · Share sheet 1 · File 1", or "—" when nothing was counted. */
    public static function sentText(VoiceShare $share): string
    {
        $parts = array_filter([
            'Copied' => (int) $share->copies,
            'Share sheet' => (int) $share->sheet_shares,
            'File' => (int) $share->file_sends,
        ]);

        return $parts === [] ? '—' : implode(' · ', array_map(fn (string $how, int $n) => $how.' '.$n, array_keys($parts), $parts));
    }

    /** "2 · USD 18.00", or "—". */
    public static function salesText(VoiceShare $share): string
    {
        $sale = self::sales()[(int) $share->id] ?? null;
        if ($sale === null || $sale['paying'] === 0) {
            return '—';
        }

        return $sale['paying'].' · '.SourceReport::money($sale['money']);
    }

    /** @return array<int, array{paying: int, money: array<string, int>}> */
    private static function sales(): array
    {
        // Every link with an account made from it (few), read once for the page.
        return self::$sales ??= VoiceShareStats::sales(
            VoiceShare::query()->where('signups', '>', 0)->select('id')
        );
    }

    public static function forgetSales(): void
    {
        self::$sales = null;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListVoiceShares::route('/'),
            'view' => ViewVoiceShare::route('/{record}'),
        ];
    }
}
