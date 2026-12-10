<?php

namespace App\Filament\Resources;

use App\Filament\Resources\WhatsAppNumberResource\Pages\CreateWhatsAppNumber;
use App\Filament\Resources\WhatsAppNumberResource\Pages\EditWhatsAppNumber;
use App\Filament\Resources\WhatsAppNumberResource\Pages\ListWhatsAppNumbers;
use App\Models\Agent;
use App\Models\User;
use App\Models\WhatsAppNumber;
use App\Services\WhatsApp\WhatsAppCloud;
use App\Services\WhatsApp\WhatsAppReplies;
use App\Support\Agents\AgentAccess;
use App\Support\WhatsApp\WhatsAppAccess;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

/**
 * Agents → WhatsApp → Numbers: the WhatsApp Business numbers connected to Listen's Meta app, and
 * the agent that answers on each. A number belongs to the admin who added it; it is answered by
 * that admin's own agent or one of Listen's (WhatsAppAccess::agentAllowed), never a member's,
 * whatever "Who can use it" says. Its messages are sent with the site's token (WHATSAPP_TOKEN).
 */
class WhatsAppNumberResource extends Resource
{
    protected static ?string $model = WhatsAppNumber::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-phone';

    protected static string|\UnitEnum|null $navigationGroup = 'Agents';

    protected static ?string $navigationParentItem = 'WhatsApp';

    protected static ?int $navigationSort = 5;

    protected static ?string $navigationLabel = 'Numbers';

    protected static ?string $modelLabel = 'WhatsApp number';

    protected static ?string $pluralModelLabel = 'WhatsApp numbers';

    protected static ?string $slug = 'whatsapp-numbers';

    /** Whether a number is answered now: its label and colour. */
    public const STANDING = [
        'answers' => ['Answers', 'success'],
        'off' => ['Switched off', 'gray'],
        'stopped' => ['All replies stopped', 'danger'],
        'no_agent' => ['No agent', 'warning'],
        'agent_off' => ['Agent not live', 'warning'],
        'access' => ['Not answered: owner or agent not allowed', 'danger'],
        'setup' => ['Not set up: server settings missing', 'danger'],
    ];

    public static function canAccess(): bool
    {
        return WhatsAppAccess::ready() && parent::canAccess();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return WhatsAppAccess::ready() && parent::shouldRegisterNavigation();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('The number')
                ->description('A WhatsApp Business number on Listen\'s Meta app. Until Meta approves the app for other businesses, that is the test number Meta gives (WhatsApp → API Setup in the app) or a number in Listen\'s own Meta business.')
                ->columns(2)
                ->schema([
                    TextInput::make('phone_number_id')
                        ->label('Phone number ID')
                        ->required()
                        ->regex('/^\d{6,30}$/')
                        ->unique(ignoreRecord: true)
                        ->validationMessages(['regex' => 'Meta\'s id for the number: digits only.', 'unique' => 'This number is already connected.'])
                        ->helperText('Meta\'s id for the number, not the number itself: in the Meta app, WhatsApp → API Setup, under the number.')
                        ->extraInputAttributes(['dir' => 'ltr', 'inputmode' => 'numeric']),
                    TextInput::make('waba_id')
                        ->label('WhatsApp Business Account ID')
                        ->regex('/^\d{6,30}$/')
                        ->validationMessages(['regex' => 'Digits only.'])
                        ->helperText('On the same page. For reference only: it can stay empty.')
                        ->extraInputAttributes(['dir' => 'ltr', 'inputmode' => 'numeric']),
                    Select::make('agent_id')
                        ->label('The agent that answers')
                        ->options(fn (?WhatsAppNumber $record): array => self::agentOptions($record))
                        ->required()
                        ->rule(fn (?WhatsAppNumber $record): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($record): void {
                            // The agent it has can stay (to switch the number off, say), even when it
                            // may not answer now: every answer is checked again (WhatsAppReplies::blocked).
                            if ($record !== null && (int) $record->agent_id === (int) $value) {
                                return;
                            }
                            $agent = Agent::query()->find((int) $value);
                            if ($agent === null || ! WhatsAppAccess::agentAllowed(self::ownerOf($record), $agent)) {
                                $fail('Choose one of your own agents or one of Listen\'s.');
                            }
                        })
                        ->helperText('Your own agents and Listen\'s. It answers as it does in its website chat (the same credits a reply), and only while it is live.'),
                    Toggle::make('status')
                        ->label('Answer messages on this number')
                        ->default(true)
                        ->formatStateUsing(fn (mixed $state): bool => $state === true || $state === WhatsAppNumber::ON)
                        ->dehydrateStateUsing(fn (mixed $state): string => $state ? WhatsAppNumber::ON : WhatsAppNumber::OFF)
                        ->helperText('Off: messages are still kept here, and nobody answers them.'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['agent.user', 'user']))
            ->defaultSort('id')
            ->columns([
                TextColumn::make('display_phone_number')->label('Number')
                    ->state(fn (WhatsAppNumber $record): string => $record->label())
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (WhatsAppNumber $record): ?string => $record->verified_name),
                TextColumn::make('agent.name')->label('Agent')
                    ->formatStateUsing(fn (?string $state) => AgentResource::isolate($state))
                    ->url(fn (WhatsAppNumber $record): ?string => $record->agent ? AgentResource::getUrl('view', ['record' => $record->agent]) : null)
                    ->placeholder('None chosen'),
                TextColumn::make('status')->label('Answers now')
                    ->state(fn (WhatsAppNumber $record): string => self::standing($record))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::STANDING[$state][0] ?? $state)
                    ->color(fn (string $state): string => self::STANDING[$state][1] ?? 'gray'),
                TextColumn::make('threads_count')->label('Customers')
                    ->counts('threads')
                    ->url(fn (WhatsAppNumber $record): string => WhatsAppThreadResource::getUrl('index', ['filters' => ['whatsapp_number_id' => ['value' => $record->id]]])),
                TextColumn::make('last_message_at')->label('Last message')
                    ->since()
                    ->placeholder('None yet'),
                TextColumn::make('user.email')->label('Added by')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                Action::make('check')
                    ->label('Check connection')
                    ->icon('heroicon-o-signal')
                    ->color('gray')
                    ->action(fn (WhatsAppNumber $record) => self::check($record)),
                EditAction::make(),
                DeleteAction::make()
                    ->modalDescription('Its chats and their messages are deleted with it. To stop answering and keep them, switch it off instead.'),
            ])
            ->emptyStateHeading('No number connected yet')
            ->emptyStateDescription('Add the number Meta gives in the Meta app (WhatsApp → API Setup), with the agent that answers on it.');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWhatsAppNumbers::route('/'),
            'create' => CreateWhatsAppNumber::route('/create'),
            'edit' => EditWhatsAppNumber::route('/{record}/edit'),
        ];
    }

    /**
     * Asks Meta for the number (its display number and name) with the site's token: it shows the
     * id and the token are right, and the answer is kept for the lists.
     */
    public static function check(WhatsAppNumber $number): void
    {
        $info = app(WhatsAppCloud::class)->numberInfo($number);
        if (! $info['ok']) {
            Notification::make()
                ->title('Meta did not accept the connection')
                ->body(WhatsAppThreadResource::reasonLabel((string) ($info['error'] ?? '')) ?? 'Meta gave no reason.')
                ->danger()
                ->persistent()
                ->send();

            return;
        }
        $number->forceFill(array_filter([
            'display_phone_number' => mb_substr(trim((string) ($info['display_phone_number'] ?? '')), 0, 40),
            'verified_name' => mb_substr(trim((string) ($info['verified_name'] ?? '')), 0, 160),
        ], fn (string $v): bool => $v !== ''))->save();
        Notification::make()
            ->title('Connected: '.$number->label())
            ->body(filled($number->verified_name) ? 'Meta knows it as "'.$number->verified_name.'".' : null)
            ->success()
            ->send();
    }

    /** Whether the number is answered now, and if not, the first reason (a key of STANDING). */
    public static function standing(WhatsAppNumber $number): string
    {
        $agent = $number->agent;

        return match (true) {
            ! WhatsAppAccess::allows($number->user) => 'access',
            WhatsAppAccess::stopped() || AgentAccess::callsStopped() => 'stopped',
            // Without the app secret every message from Meta is refused, and without a token no
            // reply can go (WhatsAppWebhookController::receive, WhatsAppCloud).
            trim((string) config('services.whatsapp.app_secret', '')) === '' || $number->accessToken() === '' => 'setup',
            ! $number->isOn() => 'off',
            $agent === null => 'no_agent',
            ! WhatsAppAccess::agentAllowed($number->user, $agent) => 'access',
            ! WhatsAppReplies::agentSpeaks($agent) => 'agent_off',
            default => 'answers',
        };
    }

    /**
     * The agents that may answer on a number: its owner's (the admin adding it, for a new one)
     * and Listen's own, with an admin behind them.
     *
     * @return array<int, string>
     */
    public static function agentOptions(?WhatsAppNumber $number): array
    {
        $owner = self::ownerOf($number);
        if ($owner === null) {
            return [];
        }

        $options = Agent::query()
            ->where(fn ($q) => $q->where('user_id', $owner->id)->orWhereNotNull('settings->house'))
            ->with('user')
            ->orderBy('name')
            ->get()
            ->filter(fn (Agent $agent): bool => WhatsAppAccess::agentAllowed($owner, $agent))
            ->mapWithKeys(fn (Agent $agent): array => [$agent->id => implode(' · ', array_filter([
                $agent->name,
                $agent->business_name,
                $agent->setting('house') ? 'Listen\'s own' : null,
                $agent->isLive() ? null : 'not live',
            ]))])
            ->all();
        // The agent the number has stays in the list, so the number can still be saved (switched
        // off, say) when its owner is no longer an admin: it does not answer meanwhile.
        $current = $number?->agent;
        if ($current !== null && ! isset($options[$current->id])) {
            $options[$current->id] = implode(' · ', array_filter([$current->name, $current->business_name, 'may not answer now']));
        }

        return $options;
    }

    /** Who a number belongs to: the admin who added it, or the admin adding it now. */
    public static function ownerOf(?WhatsAppNumber $number): ?User
    {
        $owner = $number?->user ?? Auth::user();

        return $owner instanceof User ? $owner : null;
    }
}
