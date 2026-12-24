<?php

namespace App\Filament\Pages;

use App\Models\SiteSetting;
use App\Support\Mail\AmazonSes;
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
                            ->descriptions([
                                SendingService::SIGN_IN => 'The link that confirms an address, and the link to choose a new password. If Amazon does not take one, that email is sent by the mailbox instead, so a member can always get in.',
                                SendingService::ACCOUNT => 'About a member\'s own plan or payment: welcome after paying, plan change, cancellation, reminders before a plan ends, credits ended, a declined payment or renewal, billing notices, and the apology after a voice failed. The reminder to someone who opened the checkout and left is always sent by the mailbox: it is not an email they asked for.',
                                SendingService::NEWSLETTER => SendingService::offers(SendingService::NEWSLETTER)
                                    ? 'Every newsletter and its examples. The newsletter\'s own limits (a minute, an hour, a day) stay as they are.'
                                    : 'Not available yet: newsletters are sent by the mailbox. Amazon was told that its email goes only to people who asked for it, and members cannot yet ask for news emails.',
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
                    ])
                    ->columns(2),
            ])
            ->statePath('data');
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
