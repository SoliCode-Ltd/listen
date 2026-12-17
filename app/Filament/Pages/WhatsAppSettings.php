<?php

namespace App\Filament\Pages;

use App\Models\SiteSetting;
use App\Support\WhatsApp\WhatsAppAccess;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

/**
 * Agents → WhatsApp → WhatsApp settings: who can use it (only admins until Meta approves Listen, or all
 * members), the switch that stops every WhatsApp reply at once, the ceilings on replies (one
 * customer in an hour and a day, every number in a day), how long the agent stays quiet once the
 * business answers a customer itself, and what Meta's app needs to reach Listen (the webhook's
 * address, the server settings by name).
 */
class WhatsAppSettings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static string|\UnitEnum|null $navigationGroup = 'Agents';

    protected static ?string $navigationParentItem = 'WhatsApp';

    protected static ?int $navigationSort = 6;

    // Not "Settings": Agents' own settings sit right under it in the menu.
    protected static ?string $navigationLabel = 'WhatsApp settings';

    protected static ?string $title = 'WhatsApp Settings';

    protected static ?string $slug = 'whatsapp-settings';

    protected string $view = 'filament.pages.whatsapp-settings';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return WhatsAppAccess::ready() && parent::canAccess();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return WhatsAppAccess::ready() && parent::shouldRegisterNavigation();
    }

    public function mount(): void
    {
        $this->form->fill([
            'webhook_url' => self::webhookUrl(),
            'whatsapp_audience' => WhatsAppAccess::audience(),
            'whatsapp_stopped' => WhatsAppAccess::stopped(),
            'whatsapp_customer_hourly_replies' => WhatsAppAccess::customerHourlyReplies(),
            'whatsapp_customer_daily_replies' => WhatsAppAccess::customerDailyReplies(),
            'whatsapp_daily_replies' => WhatsAppAccess::dailyReplies(),
            'whatsapp_pause_hours' => WhatsAppAccess::pauseHours(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Who can use it')
                    ->description('Checked each time a message is answered, not only on these pages.')
                    ->schema([
                        Radio::make('whatsapp_audience')
                            ->hiddenLabel()
                            ->options([
                                WhatsAppAccess::ADMINS => 'Only admins (until Meta approves Listen)',
                                WhatsAppAccess::MEMBERS => 'All members',
                            ])
                            ->descriptions([
                                WhatsAppAccess::ADMINS => 'Only admins\' numbers are answered, each by that admin\'s own agent or one of Listen\'s. Admins see WhatsApp on their own agents\' pages (Go live and Conversations). Members\' agents never answer on WhatsApp, and members see nothing of it.',
                                WhatsAppAccess::MEMBERS => 'Members see WhatsApp on their agents\' pages too: they connect their own WhatsApp Business number on Go live (through Meta\'s sign-up, once its keys are set below) and read its chats in Conversations. A member\'s number is answered only by their own agent, on their own credits.',
                            ])
                            ->default(WhatsAppAccess::ADMINS)
                            ->required(),
                    ]),
                Section::make('Safety')
                    ->description('Ceilings on what the agents send on WhatsApp, whatever happens: a customer who writes without end, or a problem nobody has seen yet. Every reply also uses the agent owner\'s credits, as in the website chat.')
                    ->columns(2)
                    ->schema([
                        Toggle::make('whatsapp_stopped')
                            ->label('Stop all WhatsApp replies now')
                            ->helperText('No agent answers on any number; customers\' messages are still kept, and the business can still write to them from a chat\'s page. Switch it off to answer again, from each customer\'s next message.')
                            ->onColor('danger')
                            ->columnSpan(2),
                        TextInput::make('whatsapp_customer_hourly_replies')
                            ->label('Replies to one customer in an hour')
                            ->numeric()->integer()->minValue(1)->maxValue(500)
                            ->required()
                            ->helperText('Past it, their messages wait for the business (shown in the chat, not answered).'),
                        TextInput::make('whatsapp_customer_daily_replies')
                            ->label('Replies to one customer in 24 hours')
                            ->numeric()->integer()->minValue(1)->maxValue(500)
                            ->required(),
                        TextInput::make('whatsapp_daily_replies')
                            ->label('Replies on all numbers together in 24 hours')
                            ->numeric()->integer()->minValue(1)->maxValue(100000)
                            ->required(),
                        TextInput::make('whatsapp_pause_hours')
                            ->label('Hours the agent stays quiet once the business answers')
                            ->numeric()->integer()->minValue(1)->maxValue(168)
                            ->suffix('hours')
                            ->required()
                            ->helperText('When the business writes to a customer (from Conversations, from a chat\'s page here, or from the WhatsApp Business app on its phone), the agent leaves that customer to them for this long, counted from their latest message. Then it answers what the customer wrote after the business, if no one has and WhatsApp still allows a reply.'),
                    ]),
                Section::make('Connection with Meta')
                    ->description('What Meta\'s app needs to send customers\' messages here. Set in the Meta app: WhatsApp → Configuration.')
                    ->schema([
                        TextInput::make('webhook_url')
                            ->label('Callback URL')
                            ->readOnly()
                            ->dehydrated(false)
                            ->extraInputAttributes(['dir' => 'ltr', 'onclick' => 'this.select()'])
                            ->helperText('With the verify token from the server settings (WHATSAPP_VERIFY_TOKEN). Then subscribe to the "messages" field, and for members who keep the WhatsApp Business app on their phone also to "smb_message_echoes", "history", "smb_app_state_sync" and "account_update".'),
                        Placeholder::make('secrets')
                            ->label('Server settings')
                            ->content(fn (): HtmlString => self::secretsLine()),
                        Placeholder::make('signup')
                            ->label('Members\' sign-up')
                            ->content(fn (): HtmlString => self::signupLine()),
                    ]),
            ])
            ->statePath('data');
    }

    public static function webhookUrl(): string
    {
        return url('/api/whatsapp/webhook');
    }

    /** Each server setting WhatsApp needs, set or missing (never its value). */
    private static function secretsLine(): HtmlString
    {
        $missing = WhatsAppAccess::missingSecrets();
        $lines = [];
        foreach (['WHATSAPP_APP_SECRET' => 'the Meta app\'s secret, to check each message comes from Meta', 'WHATSAPP_VERIFY_TOKEN' => 'the verify token typed in the Meta app', 'WHATSAPP_TOKEN' => 'the access token replies are sent with'] as $name => $what) {
            $lines[] = '<b>'.e($name).'</b>: '.(in_array($name, $missing, true) ? '<span style="color:var(--danger-600)">missing</span>' : 'set').' <span style="opacity:.7">('.e($what).')</span>';
        }

        // In one block: Filament draws an entry's value in a box that drops the bare spaces
        // between its tags ("missing(the…" instead of "missing (the…").
        return new HtmlString('<div>'.implode('<br>', $lines).'<br><span style="opacity:.7">Added in System → Environment Editor, never in a chat or an email.</span></div>');
    }

    /** What Meta's sign-up needs, for members to connect their own number on Go live (never a value). */
    private static function signupLine(): HtmlString
    {
        $missing = WhatsAppAccess::missingSignup();
        $lines = [];
        foreach (['WHATSAPP_APP_ID' => 'the Meta app\'s id (App settings → Basic)', 'WHATSAPP_SIGNUP_CONFIG_ID' => 'the id of the sign-up\'s configuration (Facebook Login for Business → Configurations, login variation "WhatsApp Embedded Signup")', 'WHATSAPP_APP_SECRET' => 'the Meta app\'s secret, above'] as $name => $what) {
            $lines[] = '<b>'.e($name).'</b>: '.(in_array($name, $missing, true) ? '<span style="color:var(--danger-600)">missing</span>' : 'set').' <span style="opacity:.7">('.e($what).')</span>';
        }
        $state = $missing === []
            ? 'Members see "Connect WhatsApp" on their agents\' Go live once "All members" is chosen above.'
            : 'Until these are set, members cannot connect a number, and admins see the button greyed out.';

        return new HtmlString('<div>'.implode('<br>', $lines).'<br><span style="opacity:.7">'.e($state).' Each domain the button is on goes in the Meta app\'s Facebook Login for Business → Settings → Allowed domains.</span></div>');
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $daily = max(1, min(500, (int) ($state['whatsapp_customer_daily_replies'] ?? 40)));
        SiteSetting::set('whatsapp_audience', ($state['whatsapp_audience'] ?? null) === WhatsAppAccess::MEMBERS ? WhatsAppAccess::MEMBERS : WhatsAppAccess::ADMINS, WhatsAppAccess::GROUP);
        SiteSetting::set('whatsapp_stopped', ! empty($state['whatsapp_stopped']) ? '1' : '0', WhatsAppAccess::GROUP);
        SiteSetting::set('whatsapp_customer_daily_replies', (string) $daily, WhatsAppAccess::GROUP);
        SiteSetting::set('whatsapp_customer_hourly_replies', (string) max(1, min($daily, (int) ($state['whatsapp_customer_hourly_replies'] ?? 20))), WhatsAppAccess::GROUP);
        SiteSetting::set('whatsapp_daily_replies', (string) max(1, min(100000, (int) ($state['whatsapp_daily_replies'] ?? 1000))), WhatsAppAccess::GROUP);
        SiteSetting::set('whatsapp_pause_hours', (string) max(1, min(168, (int) ($state['whatsapp_pause_hours'] ?? 12))), WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);

        Notification::make()->title('WhatsApp settings saved.')->success()->send();
    }
}
