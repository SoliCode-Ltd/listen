<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Concerns\ReadOnlyResource;
use App\Filament\Resources\WhatsAppThreadResource\Pages\ListWhatsAppThreads;
use App\Filament\Resources\WhatsAppThreadResource\Pages\ViewWhatsAppThread;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppNumber;
use App\Models\WhatsAppThread;
use App\Services\WhatsApp\WhatsAppReplies;
use App\Support\WhatsApp\WhatsAppAccess;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Agents → WhatsApp: the customers who wrote to a connected WhatsApp number, every message
 * either way, and where each chat stands (answered by the agent, waiting, not answered and why).
 * From a chat's page the admin writes to the customer themselves, which keeps the agent quiet for
 * that customer (WhatsAppReplies::ownerReply), and lets the agent answer again.
 *
 * Nothing here exists until the WhatsApp tables do: migrations are run by hand after an upload.
 */
class WhatsAppThreadResource extends Resource
{
    use ReadOnlyResource;

    protected static ?string $model = WhatsAppThread::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chat-bubble-oval-left-ellipsis';

    protected static string|\UnitEnum|null $navigationGroup = 'Agents';

    // After Customers; its numbers and settings sit under it.
    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'WhatsApp';

    protected static ?string $modelLabel = 'WhatsApp chat';

    protected static ?string $pluralModelLabel = 'WhatsApp chats';

    protected static ?string $slug = 'whatsapp-chats';

    /** Where a chat stands: its label and colour. */
    public const STATES = [
        'answered' => ['Answered', 'success'],
        'answering' => ['Being answered', 'info'],
        'sending' => ['Reply waiting to go', 'info'],
        'not_answered' => ['Not answered', 'warning'],
        'not_sent' => ['Reply not sent', 'danger'],
        'nothing' => ['Nothing to answer', 'gray'],
        'empty' => ['No messages', 'gray'],
    ];

    /** What the customer sent that never waits for an answer. */
    public const NOTHING_TO_ANSWER = WhatsAppMessage::NOT_ANSWERED;

    /**
     * Reasons that are no fault (the business took over, the messages were answered together, a
     * stop switch the admin chose): shown grey, never red like a failure.
     */
    public const EXPECTED = ['paused', 'many', 'empty', 'stopped'];

    /** In the list, under "Where it stands": why, in a few words (a phone has no tooltip). */
    public const SHORT_REASONS = [
        'stopped' => 'Replies were stopped',
        'off' => 'Number or agent off',
        'access' => 'Not allowed (Who can use it)',
        'no_agent' => 'No agent chosen',
        'agent_off' => 'Agent not live',
        'paused' => 'The business took over',
        'late' => 'Too late (24 hours)',
        'window' => 'Too late (24 hours)',
        '131047' => 'Too late (24 hours)',
        'customer_hourly' => 'Customer\'s hourly limit',
        'customer_daily' => 'Customer\'s daily limit',
        'daily' => 'Daily limit of all numbers',
        'no_answer' => 'The agent could not answer',
        'suspended' => 'Owner suspended',
        'plan' => 'Plan without agents',
        'credits' => 'Credits used up',
        'limit' => 'Reply limit reached',
        'gone' => 'Chat or number removed',
        'no_token' => 'No access token',
        'many' => 'Answered with later ones',
        'empty' => 'No words to answer',
        'closed' => 'Conversation closed',
        'busy' => 'The agent was busy',
        'timeout' => 'Meta did not answer in time',
        'unreachable' => 'Meta could not be reached',
        'interrupted' => 'Cut off while sent',
        'superseded' => 'Left for the next reply',
    ];

    /**
     * Why a customer's message was not answered, or a reply not sent, in plain words. Each is kept
     * with the message, so it says how things stood then, not now (a switch may be off again).
     */
    public const REASONS = [
        // Held back on Listen's side (WhatsAppReplies::blocked, ::send).
        'stopped' => 'Replies were stopped at the time (a stop switch was on: WhatsApp settings, or "Stop all calls now" in Agents → Settings)',
        'off' => 'The number was switched off, or the agent could not chat at the time',
        'access' => 'The number\'s owner or its agent was not allowed to answer on WhatsApp (WhatsApp settings → Who can use it)',
        'no_agent' => 'No agent was chosen for this number',
        'agent_off' => 'The agent was not live: paused, suspended or deleted',
        'paused' => 'The business had taken over: the agent was leaving this customer to it',
        'late' => 'Too late: more than 24 hours after the customer wrote',
        'window' => 'More than 24 hours since the customer last wrote: WhatsApp allows no reply',
        'customer_hourly' => 'This customer had all the replies allowed in an hour',
        'customer_daily' => 'This customer had all the replies allowed in a day',
        'daily' => 'All numbers together had the replies allowed in a day',
        'many' => 'One of many messages sent at once: the newest were answered together',
        'empty' => 'No words in it to answer',
        'no_answer' => 'The agent could not answer it (tried 3 times)',
        'gone' => 'The chat or the number was removed',
        'interrupted' => 'Cut off while it was being sent: not sent again, in case it arrived',
        'superseded' => 'Meta could not take it, and the customer wrote again before it went out: it was left so that the agent\'s next reply answers both, and it is not charged',
        // The agent's written chat (AgentChats::start, ::reply).
        'suspended' => 'The agent\'s owner account was suspended',
        'plan' => 'The owner\'s plan did not include agents',
        'credits' => 'The owner\'s credits were used up',
        'limit' => 'The conversation reached its reply limit',
        'closed' => 'The conversation closed while it was answered',
        'busy' => 'The agent was busy',
        // What the customer sent that is never answered (WhatsAppInbox).
        'reaction' => 'A reaction: never answered',
        'sticker' => 'A sticker: never answered',
        'system' => 'A notice from WhatsApp: never answered',
        'ephemeral' => 'A disappearing message: never answered',
        'request_welcome' => 'The customer opened the chat: nothing to answer',
        // Meta (WhatsAppCloud).
        'timeout' => 'Meta did not answer in time: not sent again, in case it arrived',
        'http_502' => 'Meta\'s server gave no clear answer (HTTP 502): not sent again, in case it arrived',
        'http_504' => 'Meta\'s server did not answer in time (HTTP 504): not sent again, in case it arrived',
        'unreachable' => 'Meta could not be reached',
        'no_token' => 'No access token: WHATSAPP_TOKEN is missing in the server settings',
        '0' => 'Meta could not check the access token (Meta error 0)',
        '10' => 'A permission is missing on the access token (Meta error 10)',
        '100' => 'Meta refused the message: a field was wrong (Meta error 100)',
        '190' => 'The access token expired or is wrong (Meta error 190)',
        '368' => 'The WhatsApp account is restricted for a policy breach (Meta error 368)',
        '130403' => 'The business blocked this customer on WhatsApp (Meta error 130403)',
        '130429' => 'Too many messages a second for Meta (Meta error 130429)',
        '131000' => 'Meta could not send it, for an unknown reason (Meta error 131000)',
        '131005' => 'A permission is missing on the access token (Meta error 131005)',
        '131008' => 'Meta refused the message: something was missing (Meta error 131008)',
        '131009' => 'Meta refused the message: a value was wrong (Meta error 131009)',
        '131021' => 'The customer\'s number is the business\'s own (Meta error 131021)',
        '131026' => 'WhatsApp could not deliver it to this customer: their WhatsApp may be an old version, or they have not accepted WhatsApp\'s new terms (Meta error 131026)',
        '131030' => 'Not on the test number\'s list of allowed recipients (Meta error 131030)',
        '131031' => 'The WhatsApp account is locked (Meta error 131031)',
        '131042' => 'A payment problem on the WhatsApp account (Meta error 131042)',
        '131045' => 'The number is not registered on WhatsApp\'s platform (Meta error 131045)',
        '131047' => 'More than 24 hours since the customer last wrote (Meta error 131047)',
        '131048' => 'Meta limits this number: too many messages were marked as spam (Meta error 131048)',
        '131051' => 'Meta does not take this kind of message (Meta error 131051)',
        '131056' => 'Too many messages to this customer in a short time (Meta error 131056)',
        '131057' => 'The WhatsApp account is in maintenance (Meta error 131057)',
    ];

    /** What a message is, when it is not words alone. */
    public const TYPES = WhatsAppMessage::KINDS;

    public static function canAccess(): bool
    {
        return WhatsAppAccess::ready() && parent::canAccess();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return WhatsAppAccess::ready() && parent::shouldRegisterNavigation();
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'number:id,user_id,agent_id,phone_number_id,display_phone_number,verified_name,status',
            'latestMessage',
            'latestStanding',
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('last_in_at', 'desc')
            ->columns([
                TextColumn::make('name')->label('Customer')
                    ->state(fn (WhatsAppThread $record): string => $record->label())
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (WhatsAppThread $record): ?string => self::idLine($record))
                    ->searchable(['name', 'username', 'wa_id']),
                TextColumn::make('latest')->label('Last message')
                    // Cut here, not by the column, so the words keep their own direction (an Arabic
                    // message reads right to left, its "…" on its left).
                    ->state(fn (WhatsAppThread $record): string => $record->latestMessage ? Str::limit(self::preview($record->latestMessage), 90) : '—')
                    ->formatStateUsing(fn (string $state): HtmlString => new HtmlString('<bdi>'.e($state).'</bdi>'))
                    ->description(fn (WhatsAppThread $record): ?string => $record->latestMessage
                        ? self::who($record->latestMessage).' · '.$record->latestMessage->created_at?->diffForHumans()
                        : null)
                    ->wrap(),
                TextColumn::make('state')->label('Where it stands')
                    ->state(fn (WhatsAppThread $record): string => self::state($record))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::STATES[$state][0] ?? Str::headline($state))
                    ->color(fn (string $state): string => self::STATES[$state][1] ?? 'gray')
                    // Why, under the badge as well as on hover: a phone has no hover.
                    ->description(fn (WhatsAppThread $record): ?string => in_array(self::state($record), ['not_answered', 'not_sent'], true)
                        ? self::shortReason($record->latestStanding?->reason)
                        : null)
                    ->tooltip(fn (WhatsAppThread $record): ?string => self::reasonLabel($record->latestStanding?->reason)),
                TextColumn::make('paused_until')->label('The agent')
                    ->state(fn (WhatsAppThread $record): string => $record->isPaused() ? 'quiet' : 'answers')
                    ->badge()
                    ->formatStateUsing(fn (string $state, WhatsAppThread $record): string => $state === 'quiet'
                        ? 'Quiet until '.$record->paused_until?->format('j M, H:i')
                        : 'Answers this customer')
                    ->color(fn (string $state): string => $state === 'quiet' ? 'warning' : 'success'),
                TextColumn::make('last_in_at')->label('Customer last wrote')
                    ->since()
                    ->sortable()
                    ->description(fn (WhatsAppThread $record): string => $record->windowOpen()
                        ? 'Replies allowed until '.$record->last_in_at?->copy()->addHours(WhatsAppThread::WINDOW_HOURS)->format('j M, H:i')
                        : 'No reply allowed now (24 hours passed)')
                    ->placeholder('—')
                    ->visibleFrom('md'),
                TextColumn::make('number.display_phone_number')->label('Your number')
                    ->state(fn (WhatsAppThread $record): string => $record->number?->label() ?? '—')
                    ->toggleable()
                    ->visibleFrom('md'),
            ])
            ->filters([
                SelectFilter::make('whatsapp_number_id')->label('Number')
                    ->options(fn (): array => WhatsAppNumber::query()->orderBy('id')->get()
                        ->mapWithKeys(fn (WhatsAppNumber $n): array => [$n->id => $n->label()])->all()),
                Filter::make('open')->label('Replies still allowed (wrote in the last 24 hours)')
                    ->query(fn (Builder $query): Builder => $query->where('last_in_at', '>', now()->subHours(WhatsAppThread::WINDOW_HOURS))),
                Filter::make('paused')->label('The agent is quiet (the business took over)')
                    ->query(fn (Builder $query): Builder => $query->where('paused_until', '>', now())),
            ])
            ->recordUrl(fn (WhatsAppThread $record): string => self::getUrl('view', ['record' => $record]))
            ->emptyStateHeading('No WhatsApp chats yet')
            ->emptyStateDescription('Customers who write to a connected number appear here. Numbers are added under WhatsApp → Numbers.');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Customer')
                ->columns(4)
                ->schema([
                    TextEntry::make('name')->label('Name on WhatsApp')
                        ->formatStateUsing(fn (?string $state) => AgentResource::isolate($state))
                        ->placeholder('Not given'),
                    TextEntry::make('wa_id')->label('Their number')
                        ->formatStateUsing(fn (?string $state): ?string => filled($state) ? '+'.$state : null)
                        ->copyable()
                        ->placeholder('Not shared (they use a username)'),
                    TextEntry::make('username')->label('Username')
                        ->formatStateUsing(fn (?string $state): ?string => filled($state) ? '@'.$state : null)
                        ->placeholder('—'),
                    TextEntry::make('bsuid')->label('WhatsApp\'s id for them')
                        ->fontFamily('mono')
                        ->copyable()
                        ->placeholder('—'),
                    TextEntry::make('number')->label('Wrote to')
                        ->state(fn (WhatsAppThread $record): string => $record->number?->label() ?? '—')
                        ->helperText(fn (WhatsAppThread $record): ?string => $record->number?->verified_name)
                        ->url(fn (WhatsAppThread $record): ?string => $record->number ? WhatsAppNumberResource::getUrl('edit', ['record' => $record->number]) : null),
                    // The agent chosen for the number now, which is not always the one that answered.
                    TextEntry::make('agent')->label('Agent chosen for that number')
                        ->state(fn (WhatsAppThread $record): ?string => $record->number?->agent?->name)
                        ->formatStateUsing(fn (?string $state) => AgentResource::isolate($state))
                        ->url(fn (WhatsAppThread $record): ?string => $record->number?->agent ? AgentResource::getUrl('view', ['record' => $record->number->agent]) : null)
                        ->placeholder('No agent chosen'),
                    TextEntry::make('last_in_at')->label('They last wrote')
                        ->dateTime('j M Y, H:i')
                        ->helperText(fn (WhatsAppThread $record): string => $record->windowOpen()
                            ? 'Replies allowed until '.$record->last_in_at?->copy()->addHours(WhatsAppThread::WINDOW_HOURS)->format('j M, H:i')
                            : 'More than 24 hours ago: WhatsApp allows no reply until they write again')
                        ->placeholder('—'),
                    TextEntry::make('paused_until')->label('The agent')
                        ->state(fn (WhatsAppThread $record): string => $record->isPaused()
                            ? 'Quiet until '.$record->paused_until?->format('j M, H:i')
                            : 'Answers this customer')
                        ->helperText(fn (WhatsAppThread $record): ?string => $record->isPaused()
                            ? match ($record->paused_by) {
                                WhatsAppReplies::PHONE => 'The business answered from its own phone.',
                                WhatsAppReplies::OWNER => 'The business answered from here.',
                                WhatsAppReplies::QUIET => 'Kept quiet from here.',
                                default => null,
                            }
                            : null)
                        ->badge()
                        ->color(fn (WhatsAppThread $record): string => $record->isPaused() ? 'warning' : 'success'),
                ]),
            Section::make('Messages')
                ->description('The newest 200, oldest first. The agent reads the same messages: what the business writes here or from its phone is shown to it as the business\'s own words.')
                ->schema([
                    ViewEntry::make('messages')->hiddenLabel()->view('filament.whatsapp.messages'),
                ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWhatsAppThreads::route('/'),
            'view' => ViewWhatsAppThread::route('/{record}'),
        ];
    }

    /**
     * Where the chat stands, from its newest message that asks or answers something (a key of
     * STATES): a reaction after an unanswered question still shows it unanswered.
     */
    public static function state(WhatsAppThread $thread): string
    {
        $last = $thread->latestStanding;
        if ($last === null) {
            return $thread->latestMessage === null ? 'empty' : 'nothing';
        }
        if ($last->direction === WhatsAppMessage::OUT) {
            return match ($last->status) {
                WhatsAppMessage::FAILED => 'not_sent',
                WhatsAppMessage::QUEUED => 'sending',
                default => 'answered',
            };
        }

        return match ($last->status) {
            WhatsAppMessage::PENDING, WhatsAppMessage::ANSWERING => 'answering',
            WhatsAppMessage::ANSWERED => 'answered',
            default => in_array((string) $last->reason, self::NOTHING_TO_ANSWER, true) ? 'nothing' : 'not_answered',
        };
    }

    public static function reasonLabel(?string $reason): ?string
    {
        $reason = trim((string) $reason);
        if ($reason === '') {
            return null;
        }
        if (isset(self::REASONS[$reason])) {
            return self::REASONS[$reason];
        }
        if (preg_match('/^http_(\d{3})$/', $reason, $m) === 1) {
            return 'Meta\'s server answered with an error (HTTP '.$m[1].')';
        }

        return preg_match('/^\d+$/', $reason) === 1 ? 'Meta error '.$reason : Str::headline($reason);
    }

    /** The reason in a few words, for the list; a Meta error by its number. */
    public static function shortReason(?string $reason): ?string
    {
        $reason = trim((string) $reason);
        if ($reason === '') {
            return null;
        }
        if (isset(self::SHORT_REASONS[$reason])) {
            return self::SHORT_REASONS[$reason];
        }
        if (preg_match('/^http_(\d{3})$/', $reason, $m) === 1) {
            return 'Meta\'s server: HTTP '.$m[1];
        }

        return preg_match('/^\d+$/', $reason) === 1 ? 'Meta error '.$reason : Str::limit((string) self::reasonLabel($reason), 32);
    }

    /** Whether a message's reason is a failure to look at (red), not an expected skip. */
    public static function isFailure(WhatsAppMessage $message): bool
    {
        return in_array($message->status, [WhatsAppMessage::FAILED, WhatsAppMessage::SKIPPED], true)
            && ! in_array((string) $message->reason, self::NOTHING_TO_ANSWER, true)
            && ! in_array((string) $message->reason, self::EXPECTED, true);
    }

    /** Who wrote a message, as the admin reads it. */
    public static function who(WhatsAppMessage $message): string
    {
        if ($message->direction === WhatsAppMessage::IN) {
            return 'Customer';
        }

        return match ($message->sent_by) {
            WhatsAppReplies::AGENT => 'Agent',
            WhatsAppReplies::OWNER => 'The business, from here',
            WhatsAppReplies::PHONE => 'The business, from its phone',
            WhatsAppReplies::LISTEN => 'Listen, after a payment',
            default => 'The business',
        };
    }

    /** One line for a message: its words, after what it is when it is not only words. */
    public static function preview(WhatsAppMessage $message): string
    {
        return $message->preview();
    }

    /** Under the customer's name: their number or username, when the name is shown above it. */
    private static function idLine(WhatsAppThread $thread): ?string
    {
        $parts = array_filter([
            filled($thread->name) && filled($thread->wa_id) ? '+'.$thread->wa_id : null,
            filled($thread->username) && (filled($thread->name) || filled($thread->wa_id)) ? '@'.$thread->username : null,
        ]);

        return $parts !== [] ? implode(' · ', $parts) : null;
    }
}
