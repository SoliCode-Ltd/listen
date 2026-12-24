<?php

namespace App\Filament\Pages;

use App\Models\SiteSetting;
use App\Services\Newsletter\AmazonShare;
use App\Support\Mail\AmazonNotices;
use App\Support\Mail\AmazonSes;
use App\Support\Mail\AutomaticNeverEmail;
use App\Support\Mail\NeverEmail;
use App\Support\Mail\SendingService;
use App\Support\TitanMailbox;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * How the site's email leaves, on one page.
 *
 * Part 1 is the help@ mailbox: where replies arrive, and what sends every email the site sends by
 * itself unless a kind of email is ticked for Amazon.
 *
 * Part 2 is Amazon's sending service (App\Support\Mail\SendingService, AmazonSes): the kinds ticked
 * there leave through Amazon under the same sender. Email sent through Amazon comes back to Amazon
 * when an address is dead, so it no longer counts against the mailbox, whose provider closes
 * sending for the day after ten returned emails. Nothing is ticked until the owner ticks it.
 *
 * Part 2 also holds what Amazon's returned-email notices need (App\Support\Mail\AmazonNotices: the
 * topic's address, the address to give Amazon, whether Amazon's subscription is confirmed, the
 * last seven days' counts) and the limits of newsletters through Amazon with their stop rule
 * (App\Services\Newsletter\AmazonShare). Newsletters can be ticked only while the site is reading
 * those notices.
 *
 * Both passwords are typed here and nowhere else, kept encrypted, and never shown again.
 */
class NewsletterMailbox extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-inbox';

    protected static string|\UnitEnum|null $navigationGroup = 'Emails';

    protected static ?string $navigationLabel = 'Mailbox';

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'Mailbox and sending service';

    protected string $view = 'filament.pages.newsletter-mailbox';

    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill([
            'host' => TitanMailbox::host(),
            'port' => TitanMailbox::port(),
            'username' => TitanMailbox::username(),
            'from_name' => TitanMailbox::fromName(),
            'password' => '',
            'password_saved' => TitanMailbox::hasPassword(),
            'amazon_kinds' => SendingService::kinds(),
            'amazon_region' => AmazonSes::region(),
            'amazon_username' => AmazonSes::username(),
            // Never filled in: a saved password is not sent back to the browser.
            'amazon_password' => '',
            'amazon_notices_topic' => AmazonNotices::topic(),
            'amazon_newsletter_daily' => app(AmazonShare::class)->dailyLimit(),
            'amazon_newsletter_per_second' => app(AmazonShare::class)->perSecond(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('1. The help@ mailbox (Titan)')
                    ->description('Where members\' replies arrive, and where you read and answer. It also sends every email the site sends by itself, unless a kind of email is ticked for Amazon in part 2. Use the password for help@listenai.studio. Before the first send, sign in at https://app.titan.email/mail/ as that mailbox, open Settings, and turn on Enable Titan on other apps. Two-factor authentication on the mailbox blocks SMTP even when the password is correct.')
                    ->schema([
                        TextInput::make('host')
                            ->label('SMTP host')
                            ->required()
                            ->default(TitanMailbox::HOST),
                        TextInput::make('port')
                            ->label('SMTP port')
                            ->numeric()
                            ->required()
                            ->default(TitanMailbox::PORT),
                        TextInput::make('username')
                            ->label('Mailbox')
                            ->email()
                            ->required()
                            ->default(TitanMailbox::ADDRESS)
                            ->helperText('Titan only lets this address appear in the From line.'),
                        TextInput::make('from_name')
                            ->label('From name')
                            ->required()
                            ->default('Listen'),
                        TextInput::make('password')
                            ->label('Mailbox password')
                            ->password()
                            ->revealable()
                            ->helperText(fn (): string => TitanMailbox::hasPassword()
                                ? 'A password is already saved. Leave this blank to keep it, or paste a new one to replace it.'
                                : 'Paste the Titan password for help@listenai.studio. Nothing can be sent until this is saved.'),
                        Placeholder::make('password_saved')
                            ->label('Status')
                            ->content(fn (): string => TitanMailbox::hasPassword()
                                ? 'Ready to send from '.TitanMailbox::username().'.'
                                : 'Waiting for the Titan password.'),
                    ])
                    ->columns(2),
                Section::make('2. Amazon sending service')
                    ->description('Optional. Tick a kind of email to send it through Amazon instead of the mailbox. With nothing ticked, every email is sent by the mailbox in part 1, as always. Members see the same sender either way, and their replies still arrive in the mailbox. The mailbox\'s provider closes sending for the day after ten emails come back; email sent through Amazon comes back to Amazon instead. Send a test through Amazon before you tick anything. If Amazon answers that an address is not verified, its account is still in test mode, where it only sends to addresses confirmed in Amazon: tick nothing until Amazon has allowed sending to everyone.')
                    ->schema([
                        CheckboxList::make('amazon_kinds')
                            ->label('What goes through Amazon')
                            ->options([
                                SendingService::SIGN_IN => 'Sign-in emails',
                                SendingService::ACCOUNT => 'Account emails',
                                SendingService::NEWSLETTER => 'Newsletters',
                            ])
                            ->descriptions(fn (): array => [
                                SendingService::SIGN_IN => 'The link that confirms an address, and the link to choose a new password. If Amazon does not take one, that email is sent by the mailbox instead, so a member can always get in.',
                                SendingService::ACCOUNT => 'About a member\'s own plan or payment: welcome after paying, plan change, cancellation, reminders before a plan ends, credits ended, a declined payment or renewal, billing notices, and the apology after a voice failed. The reminder to someone who opened the checkout and left is always sent by the mailbox: it is not an email they asked for.',
                                SendingService::NEWSLETTER => $this->newsletterChoice(),
                            ])
                            ->disableOptionWhen(fn (string $value): bool => ! SendingService::offers($value))
                            ->columnSpanFull(),
                        Select::make('amazon_region')
                            ->label('Amazon region')
                            ->options(AmazonSes::REGIONS)
                            ->required()
                            ->native(false)
                            ->helperText(fn ($state): string => 'The region the domain is confirmed in. The site connects to '.AmazonSes::host(is_string($state) ? $state : null).', port '.AmazonSes::PORT.'.'),
                        TextInput::make('amazon_username')
                            ->label('Amazon SMTP username')
                            ->autocomplete('off')
                            ->maxLength(200)
                            ->helperText('Made in Amazon SES, under SMTP settings. Not the email used to sign in to Amazon.'),
                        TextInput::make('amazon_password')
                            ->label('Amazon SMTP password')
                            ->password()
                            ->autocomplete('new-password')
                            ->maxLength(200)
                            ->helperText(fn (): string => AmazonSes::hasPassword()
                                ? 'A password is saved. Leave this empty to keep it, or type a new one to replace it.'
                                : 'Amazon shows this once, when the SMTP username is made. Type it here.'),
                        Placeholder::make('amazon_status')
                            ->label('Amazon status')
                            ->content(fn (): string => $this->amazonStatus()),
                        TextInput::make('amazon_notices_topic')
                            ->label('Topic for Amazon\'s returned-email notices')
                            ->autocomplete('off')
                            ->maxLength(400)
                            ->disabled(fn (): bool => ! AutomaticNeverEmail::ready())
                            ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                                if (trim((string) $value) !== '' && ! AmazonNotices::validTopic(trim((string) $value))) {
                                    $fail('This is not a topic\'s address. Copy the topic\'s ARN from Amazon SNS: it starts with arn:aws:sns: and ends with the topic\'s name.');
                                }
                            })
                            ->helperText('From Amazon SNS: the ARN of the topic that Amazon SES sends its bounce and complaint notices to. It starts with arn:aws:sns:. With this, the site stops writing by itself to an address whose email came back for good or whose reader reported it as spam (Emails → Never email). Empty: the site reads nothing from Amazon.')
                            ->columnSpanFull(),
                        Placeholder::make('amazon_notices_endpoint')
                            ->label('Address to give Amazon')
                            ->content(fn (): string => AmazonNotices::endpoint())
                            ->helperText('In Amazon SNS, add a subscription to that topic: protocol HTTPS, this address as the endpoint, "raw message delivery" left off.'),
                        Placeholder::make('amazon_notices_status')
                            ->label('Returned-email notices')
                            ->content(fn (): string => $this->noticesStatus()),
                        TextInput::make('amazon_newsletter_daily')
                            ->label('Newsletter emails through Amazon in 24 hours')
                            ->integer()
                            ->required()
                            ->minValue(1)
                            ->maxValue(AmazonShare::MOST_DAILY)
                            ->helperText('The most newsletter emails the site sends through Amazon in any 24 hours, counted as Amazon counts: the last 24 hours, not a calendar day. Keep it under the daily sending quota on Amazon\'s account dashboard, with room left for sign-in and account emails, which share that quota. The site cannot read Amazon\'s quota, so it goes by this number.'),
                        TextInput::make('amazon_newsletter_per_second')
                            ->label('Newsletter emails through Amazon a second')
                            ->integer()
                            ->required()
                            ->minValue(1)
                            ->maxValue(AmazonShare::MOST_A_SECOND)
                            ->helperText('The most in one second: '.AmazonShare::MOST_A_SECOND.' at most. Keep it under the "maximum send rate" on Amazon\'s account dashboard, with room left for sign-in and account emails. It is a ceiling: the real speed is what Amazon takes over one connection.'),
                        Placeholder::make('amazon_newsletter_status')
                            ->label('Newsletters through Amazon')
                            ->content(fn (): string => $this->shareStatus())
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
            ])
            ->statePath('data');
    }

    /** What the Newsletters tick does, or why it cannot be used yet. */
    public function newsletterChoice(): string
    {
        if (SendingService::offers(SendingService::NEWSLETTER)) {
            return 'Only to addresses a person has proved or pays with: the email was confirmed by its link, the account signs in with Google or Apple, or the member has paid. Those are not held to the mailbox\'s daily limit: they have the two limits typed below, and a stop rule. Every other address (an older account that was never asked to confirm, an address typed by hand) still gets its newsletter from the mailbox, slowly, inside the mailbox\'s own limits (a minute, an hour, a day). An example leaves the way its address would.';
        }
        if (! config('mail.amazon_newsletters', true)) {
            return 'Cannot be ticked: newsletters through Amazon are switched off on this server. Newsletters are sent by the mailbox.';
        }

        return 'Cannot be ticked yet: the site must be reading Amazon\'s returned-email notices first. Save the topic below, give Amazon the address shown, and wait until "Returned-email notices" says the site is reading them. Until then newsletters are sent by the mailbox.';
    }

    /** Whether the site is reading Amazon's notices, since when, and what came in these seven days. */
    public function noticesStatus(): string
    {
        if (! AutomaticNeverEmail::ready()) {
            return 'Not available yet: the database step for this has not been run on this server. Until it has, nothing is read from Amazon and newsletters are sent by the mailbox.';
        }
        if (AmazonNotices::topic() === '') {
            return 'No topic is saved: the site refuses everything posted to that address, and reads nothing from Amazon.';
        }

        $removed = AmazonNotices::removedAt();
        if ($removed !== null) {
            return 'Amazon said '.$removed->diffForHumans().' that its subscription was removed. The site is no longer reading its notices, and newsletters are sent by the mailbox again. Add the subscription again in Amazon SNS.';
        }

        $confirmed = AmazonNotices::confirmedAt();
        if ($confirmed === null) {
            return 'Not confirmed yet. After the subscription is added in Amazon SNS, Amazon asks the site to confirm it, and the site answers by itself: this line changes within a minute or two. If it does not, press "Request confirmation" on the subscription in Amazon SNS.';
        }

        $counts = AmazonNotices::counts();
        $held = AutomaticNeverEmail::count();
        $last = AmazonNotices::lastNoticeAt();
        $lines = [
            'The site is reading Amazon\'s notices (confirmed '.$confirmed->diffForHumans().').',
            'In the last 7 days: '
                .$counts['permanent'].' '.($counts['permanent'] === 1 ? 'email' : 'emails').' came back for good, '
                .$counts['complaints'].' spam '.($counts['complaints'] === 1 ? 'report' : 'reports').', '
                .$counts['temporary'].' came back for now (a full inbox, an automatic reply), '
                .$counts['other'].' other '.($counts['other'] === 1 ? 'notice' : 'notices').'.',
            $held === 1 ? '1 address is held because of them (Emails → Never email).' : $held.' addresses are held because of them (Emails → Never email).',
        ];
        if ($last !== null) {
            $lines[] = 'Last notice: '.$last->diffForHumans().'.';
        }

        return implode(' ', $lines);
    }

    /** Where newsletters through Amazon stand: what went, what waits and why, and what the stop rule does. */
    public function shareStatus(): string
    {
        $share = app(AmazonShare::class);
        $rule = 'The stop rule: when '.AmazonShare::MIN_BOUNCES.' or more of these emails have come back for good and that is '.(AmazonShare::BOUNCE_RATE * 100).'% of them or more, or '.AmazonShare::MIN_COMPLAINTS.' or more were reported as spam and that is '.(AmazonShare::COMPLAINT_RATE * 100).'% or more (1 in '.number_format((int) round(1 / AmazonShare::COMPLAINT_RATE)).'), the site stops sending newsletters through Amazon until you release it, here or on the newsletter. Sign-in and account emails are never stopped by it. Spam reports can take days to arrive, so for those the rule protects the next send more than the one going out.';

        if (! AmazonShare::routesKnown()) {
            return 'Not available yet: the database step for this has not been run on this server.';
        }

        $lines = [];
        $waiting = $share->queued();
        if (in_array(SendingService::NEWSLETTER, SendingService::kinds(), true)) {
            $lines[] = 'In the last 24 hours '.number_format($share->sentLastDay()).' of '.number_format($share->dailyLimit()).' went through Amazon. Waiting for Amazon: '.number_format($waiting).'.';
        } else {
            $lines[] = 'Newsletters is not ticked: every newsletter email is sent by the mailbox.'.($waiting > 0 ? ' '.number_format($waiting).' queued earlier still wait for Amazon.' : '');
        }

        $hold = $share->holdReason();
        if ($hold !== null) {
            $lines[] = 'HELD: '.$hold.' What waits for Amazon stays waiting: it is not sent by the mailbox instead.';
        } elseif ($waiting > 0 && ($why = $share->waitingReason()) !== null) {
            $lines[] = 'Waiting because: '.$why.' Those emails are not sent by the mailbox instead; "Stop this batch" on the newsletter takes them out of the queue.';
        }
        $lines[] = $rule;

        return implode(' ', $lines);
    }

    /** What is saved for Amazon, and whether anything went wrong lately. Never the password, and no part of it. */
    public function amazonStatus(): string
    {
        $lines = [];
        if (AmazonSes::ready()) {
            $lines[] = 'Ready: a username and a password are saved for '.AmazonSes::REGIONS[AmazonSes::region()].'.';
        } elseif (AmazonSes::unreadable()) {
            $lines[] = 'Not ready: the saved details can no longer be read. Type the username and the password again.';
        } else {
            $lines[] = 'Not ready: the username and the password are not saved yet.';
        }

        if (SendingService::kinds() === []) {
            $lines[] = 'Nothing is ticked: every email is sent by the mailbox.';
        } elseif (! AmazonSes::ready()) {
            $lines[] = 'Until it is ready, the ticked emails are sent by the mailbox.';
        }

        $today = SendingService::fallbacksToday();
        if ($today > 0) {
            $lines[] = $today === 1
                ? 'Today 1 sign-in email was sent by the mailbox because Amazon did not take it.'
                : "Today {$today} sign-in emails were sent by the mailbox because Amazon did not take them.";
        }
        $last = SendingService::lastFallback();
        if ($last !== null) {
            $when = rescue(fn () => Carbon::parse($last['at'])->diffForHumans(), 'lately', false);
            $lines[] = 'Last time that happened: '.$when.'. '.AmazonSes::say($last['reason']);
        }

        return implode(' ', $lines);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('releaseAmazonShare')
                ->label('Release newsletters through Amazon')
                ->icon('heroicon-o-play')
                ->color('warning')
                ->visible(fn (): bool => app(AmazonShare::class)->holdReason() !== null)
                ->requiresConfirmation()
                ->modalHeading('Send newsletters through Amazon again')
                ->modalDescription(fn (): string => (string) app(AmazonShare::class)->holdReason().' Releasing lets what waits for Amazon go on within a minute. What came back before now is not counted against it again.')
                ->modalSubmitActionLabel('Release')
                ->action(function (): void {
                    app(AmazonShare::class)->release();
                    Notification::make()
                        ->title('Released')
                        ->body('Newsletters go through Amazon again. What waits for Amazon goes on within a minute.')
                        ->success()
                        ->send();
                }),
            Action::make('sendMailboxTest')
                ->label('Send a mailbox test')
                ->icon('heroicon-o-paper-airplane')
                ->modalDescription('Sends one plain message through Titan. It does not email your users.')
                ->modalSubmitActionLabel('Send test')
                ->schema([
                    TextInput::make('email')
                        ->label('Send the test to')
                        ->email()
                        ->required()
                        ->default(TitanMailbox::ADDRESS),
                ])
                ->action(function (array $data): void {
                    $this->saveSettings();

                    try {
                        TitanMailbox::apply();
                        TitanMailbox::requirePassword();
                        Mail::mailer('titan')->raw(
                            'This is a Listen mailbox test from '.TitanMailbox::username().'.',
                            function ($message) use ($data): void {
                                $message->to($data['email'])
                                    ->from(TitanMailbox::username(), TitanMailbox::fromName())
                                    ->subject('Listen mailbox test');
                            }
                        );
                    } catch (Throwable $exception) {
                        Notification::make()
                            ->title('Mailbox test was not sent')
                            ->body(TitanMailbox::explainFailure($exception->getMessage()))
                            ->danger()
                            ->persistent()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title('Mailbox test sent')
                        ->body('Check '.$data['email'].'.')
                        ->success()
                        ->send();
                }),
            Action::make('sendAmazonTest')
                ->label('Send a test through Amazon')
                ->icon('heroicon-o-paper-airplane')
                ->color('gray')
                ->modalDescription('Saves Amazon\'s region, username and password as typed in part 2, then sends one plain message through Amazon. It works whatever is ticked, it does not change the ticks, and it does not email your members. A test to help@ passes even while Amazon is in test mode, so try an address outside the domain too: if Amazon refuses that one, it is not yet sending to everyone.')
                ->modalSubmitActionLabel('Send test')
                ->schema([
                    TextInput::make('email')
                        ->label('Send the test to')
                        ->email()
                        ->required()
                        ->default(TitanMailbox::ADDRESS),
                ])
                ->action(function (array $data): void {
                    $to = strtolower(trim((string) $data['email']));
                    $this->saveAmazonDetails($this->form->getState());
                    SiteSetting::flushGroupCache(AmazonSes::GROUP);

                    $refusal = match (true) {
                        ! AmazonSes::ready() => 'Type Amazon\'s SMTP username and SMTP password in part 2 first.',
                        NeverEmail::holds($to) => 'This address is on the Never email list, so the site writes nothing to it.',
                        default => null,
                    };
                    if ($refusal !== null) {
                        Notification::make()->title('The Amazon test was not sent')->body($refusal)->danger()->send();

                        return;
                    }

                    try {
                        AmazonSes::mailer()->raw(
                            'This is a Listen test sent through Amazon ('.AmazonSes::host().').',
                            function ($message) use ($to): void {
                                $message->to($to)->subject('Listen test through Amazon');
                            }
                        );
                    } catch (Throwable $exception) {
                        Notification::make()
                            ->title('The Amazon test was not sent')
                            ->body(AmazonSes::explain($exception->getMessage()))
                            ->danger()
                            ->persistent()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title('Amazon took the test')
                        ->body('Check '.$to.'. If it does not arrive, look in spam, then in Amazon SES.')
                        ->success()
                        ->send();

                    // The password field is emptied again, and the status says what is saved now.
                    $this->mount();
                }),
        ];
    }

    public function save(): void
    {
        $data = $this->form->getState();
        $this->saveSettings();
        $this->saveAmazonDetails($data);
        // The topic first: with another topic the site is not listening, and then a Newsletters
        // tick is not kept by the line after.
        if (AutomaticNeverEmail::ready() && array_key_exists('amazon_notices_topic', $data)) {
            AmazonNotices::saveTopic((string) $data['amazon_notices_topic']);
        }
        app(AmazonShare::class)->saveLimits(
            (int) ($data['amazon_newsletter_daily'] ?? AmazonShare::DEFAULT_DAILY),
            (int) ($data['amazon_newsletter_per_second'] ?? AmazonShare::DEFAULT_A_SECOND),
        );
        SendingService::saveKinds((array) ($data['amazon_kinds'] ?? []));
        SiteSetting::flushGroupCache(AmazonSes::GROUP);

        $mailbox = TitanMailbox::hasPassword()
            ? 'The mailbox sends from '.TitanMailbox::username().'.'
            : 'Add the Titan password before the mailbox can send.';

        $notice = Notification::make()->title('Saved');
        if (SendingService::kinds() === []) {
            $notice->body($mailbox.' Nothing is ticked for Amazon: every email is sent by the mailbox.')->success();
        } elseif (! AmazonSes::ready()) {
            $notice->body($mailbox.' Amazon is not ready yet (its username or its password is missing), so the ticked emails are still sent by the mailbox.')->warning();
        } else {
            $notice->body($mailbox.' The ticked emails now go through Amazon. Send a test through Amazon to see that it takes them.')->success();
        }
        $notice->send();

        // Fills the form again from what is saved, with both password fields empty.
        $this->mount();
    }

    private function saveSettings(): void
    {
        $data = $this->form->getState();

        SiteSetting::set('titan_mail_host', (string) $data['host'], 'mail');
        SiteSetting::set('titan_mail_port', (string) $data['port'], 'mail');
        SiteSetting::set('titan_mail_username', strtolower(trim((string) $data['username'])), 'mail');
        SiteSetting::set('titan_mail_from_name', (string) $data['from_name'], 'mail');

        $password = trim((string) ($data['password'] ?? ''));
        if ($password !== '') {
            TitanMailbox::storePassword($password);
        }

        SiteSetting::flushGroupCache('mail');
    }

    /**
     * Amazon's region, username and password, not the ticks. The saved username is shown in its
     * field: sent back unchanged it is not written again, and an empty password keeps the saved one.
     *
     * @param  array<string, mixed>  $data
     */
    private function saveAmazonDetails(array $data): void
    {
        $username = trim((string) ($data['amazon_username'] ?? ''));
        $password = trim((string) ($data['amazon_password'] ?? ''));

        AmazonSes::store(
            (string) ($data['amazon_region'] ?? ''),
            $username !== '' && $username !== AmazonSes::username() ? $username : null,
            $password !== '' ? $password : null,
        );
    }
}
