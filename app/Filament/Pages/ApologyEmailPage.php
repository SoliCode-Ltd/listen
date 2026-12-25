<?php

namespace App\Filament\Pages;

use App\Filament\Resources\UserResource;
use App\Models\User;
use App\Models\VoiceApology;
use App\Services\Newsletter\ApologyEmail;
use App\Support\LiveServer;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * Emails → Apology: the email a member gets after their voice failed twice on a fault of
 * ours, its words, a preview, a test send, the members owed one now (and what each is
 * waiting for), and everyone who was sent it or left out lately, with the reason.
 */
class ApologyEmailPage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-heart';

    protected static string|\UnitEnum|null $navigationGroup = 'Emails';

    protected static ?string $navigationLabel = 'Apology';

    protected static ?int $navigationSort = 8;

    protected static ?string $title = 'Apology when a voice fails twice';

    protected static ?string $slug = 'apology-email';

    protected string $view = 'filament.pages.apology-email';

    public ?array $data = [];

    public function mount(): void
    {
        $settings = app(ApologyEmail::class)->settings();
        $settings['enabled'] = $settings['enabled'] === '1';
        $this->form->fill($settings);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Sending')
                    ->description('Goes out by itself to a member whose voice failed twice within a day and the fault was ours: the voices were too busy, a limit on our side held them back, or a voice took too long and was stopped. In the studio, the apps and the browser extension, free voices included. Never for a text that was refused or that the voices would not read, never for a translation that could not be made, and never for requests made with a developer key or from an AI app. It waits '.ApologyEmail::WAIT_MINUTES.' minutes after the last failure: a member who got their voice meanwhile gets no email. It also waits until the same kind of voice has been made again by someone, so it is true when it says everything is working. A member gets it at most once in '.ApologyEmail::QUIET_DAYS.' days. No credits are given by it: a failed voice never uses any.')
                    ->columns(2)
                    ->schema([
                        Toggle::make('enabled')
                            ->label('Send the email automatically')
                            ->helperText(fn (): string => match (true) {
                                ! VoiceApology::ready() => 'Run the migrations first: until then nothing is looked for or sent.',
                                ! LiveServer::allowsCustomerActions() => 'This is not the live site, so nothing is ever sent to members from here.',
                                default => 'While it is off, nothing is sent and nothing is recorded. The list below shows who would get it.',
                            })
                            ->columnSpan(2),
                        Select::make('order')
                            ->label('Language order in the email')
                            ->options(['ar_en' => 'Arabic, then English', 'en_ar' => 'English, then Arabic'])
                            ->required(),
                    ]),
                Section::make('English')
                    ->columns(2)
                    ->schema([
                        TextInput::make('subject_en')->label('Subject')->required()->maxLength(200)->columnSpan(2),
                        TextInput::make('headline_en')->label('Headline')->maxLength(200)->helperText('{name} is the member\'s first name.')->columnSpan(2),
                        Textarea::make('body_en')->label('Message')->rows(16)->required()->helperText('A blank line starts a new paragraph, **two stars** make words bold, and lines that start with "- " become a list. {name} works here and in the subject too. The email says the voices were busy and that everything works again: the rules above make sure both are true before it goes.')->columnSpan(2),
                        TextInput::make('cta_label_en')->label('Button text (opens the studio)')->maxLength(80),
                        TextInput::make('footer_en')->label('Small print at the bottom')->maxLength(300),
                    ]),
                Section::make('العربية')
                    ->columns(2)
                    ->schema([
                        TextInput::make('subject_ar')->label('Subject')->required()->maxLength(200)->extraInputAttributes(['dir' => 'rtl'])->columnSpan(2),
                        TextInput::make('headline_ar')->label('Headline')->maxLength(200)->extraInputAttributes(['dir' => 'rtl'])->columnSpan(2),
                        Textarea::make('body_ar')->label('Message')->rows(16)->required()->extraInputAttributes(['dir' => 'rtl'])->columnSpan(2),
                        TextInput::make('cta_label_ar')->label('Button text')->maxLength(80)->extraInputAttributes(['dir' => 'rtl']),
                        TextInput::make('footer_ar')->label('Small print at the bottom')->maxLength(300)->extraInputAttributes(['dir' => 'rtl']),
                    ]),
                Section::make('Members owed an apology now')
                    ->description('Members with two or more failures of ours in the last two days that no apology covers yet, and where each stands. Worked out again each time this page opens; the emails themselves go out every five minutes.')
                    ->schema([
                        Placeholder::make('owed')
                            ->hiddenLabel()
                            ->content(fn (): HtmlString => $this->owedTable()),
                    ]),
                Section::make('Sent and left out')
                    ->description('Every case in the last 30 days: who was sent the email, and who was left out and why.')
                    ->schema([
                        Placeholder::make('kept')
                            ->hiddenLabel()
                            ->content(fn (): HtmlString => $this->keptTable()),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        app(ApologyEmail::class)->save($this->form->getState());

        Notification::make()->title('Email saved')->success()->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('preview')
                ->label('Preview')
                ->icon('heroicon-o-eye')
                ->color('gray')
                ->modalHeading('Preview (a sample member)')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Close')
                ->modalWidth('3xl')
                ->modalContent(fn (): HtmlString => new HtmlString(
                    '<iframe title="Email preview" style="width:100%;height:70vh;border:0;border-radius:12px;background:#fff" srcdoc="'
                    .e(app(ApologyEmail::class)->previewHtml($this->previewSettings())).'"></iframe>'
                )),
            Action::make('sendTest')
                ->label('Send a test')
                ->icon('heroicon-o-paper-airplane')
                ->color('gray')
                ->modalDescription('Saves your changes and sends one copy to the address below, as if your own voice had failed twice. No member gets anything and nothing is recorded.')
                ->schema([
                    TextInput::make('email')
                        ->label('Send the test to')
                        ->email()
                        ->required()
                        ->default(fn (): string => (string) auth()->user()?->email),
                ])
                ->action(function (array $data): void {
                    $this->save();
                    $this->sendTest((string) $data['email']);
                }),
        ];
    }

    private function sendTest(string $to): void
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return;
        }

        try {
            app(ApologyEmail::class)->send($user, $to);
        } catch (Throwable $e) {
            Notification::make()->title('The email was not sent')->body($e->getMessage())->danger()->persistent()->send();

            return;
        }

        Notification::make()->title('Test sent')->body('Sent to '.$to.'.')->success()->send();
    }

    /**
     * @return array<string, string>
     */
    private function previewSettings(): array
    {
        $state = $this->form->getRawState();
        $settings = app(ApologyEmail::class)->settings();
        foreach ($settings as $key => $value) {
            if (isset($state[$key]) && is_scalar($state[$key]) && trim((string) $state[$key]) !== '') {
                $settings[$key] = (string) $state[$key];
            }
        }

        return $settings;
    }

    private const CELL = 'padding:9px 12px;border-bottom:1px solid rgba(128,128,128,0.18);vertical-align:top;';

    private const HEAD = 'padding:8px 12px;text-align:start;font-weight:600;';

    private const SHOWN = 100;

    private static function badge(string $text, string $colour): string
    {
        return '<span style="display:inline-block;padding:2px 9px;border-radius:999px;font-size:12px;font-weight:600;white-space:nowrap;'.$colour.'">'.e($text).'</span>';
    }

    private static function small(string $text): string
    {
        return $text === '' ? '' : '<div style="font-size:12px;opacity:.7;margin-top:3px">'.e($text).'</div>';
    }

    private static function member(?User $user, int $userId): string
    {
        if (! $user) {
            return 'Deleted account';
        }

        return '<a href="'.e(UserResource::getUrl('view', ['record' => $userId])).'" style="font-weight:600;text-decoration:underline;text-underline-offset:2px">'
            .e(filled($user->email) ? (string) $user->email : 'Member '.$userId).'</a>'.self::small((string) $user->name);
    }

    /** What failed, in words: "3 failures: premium voice". */
    private static function whatFailed(int $failures, string $kinds): string
    {
        $labels = array_map(fn (string $kind): string => ApologyEmail::kindLabel($kind), array_filter(explode(',', $kinds)));

        return number_format($failures).' '.($failures === 1 ? 'failure' : 'failures').($labels === [] ? '' : ': '.implode(', ', $labels));
    }

    /** Members owed an apology now, and where each stands (ApologyEmail::cases). */
    private function owedTable(): HtmlString
    {
        $email = app(ApologyEmail::class);
        if (! VoiceApology::ready()) {
            return new HtmlString('Run the migrations first.');
        }

        $cases = $email->cases();
        if ($cases === []) {
            return new HtmlString('<div style="opacity:.75">Nobody is owed an apology right now: no member has had two failures of ours in the last two days that are not already answered.</div>');
        }

        $blocker = $email->blocker();
        $body = '';
        foreach (array_slice($cases, 0, self::SHOWN) as $case) {
            $status = match ($case['state']) {
                ApologyEmail::STATE_DUE => $blocker === null
                    ? self::badge('Goes out within five minutes', 'background:rgba(18,128,79,.14);color:#12804F;')
                    : self::badge('Would be sent', 'background:rgba(232,154,26,.18);color:#B26A00;').self::small('Not sent: '.lcfirst(rtrim($blocker, '.'))),
                ApologyEmail::STATE_WAITING => self::badge('Waiting', 'background:rgba(118,89,250,.14);color:#7659FA;').self::small(ucfirst($case['why'])),
                default => self::badge('Left out', 'background:rgba(128,128,128,.18);color:inherit;').self::small(ucfirst($case['why'])),
            };
            $body .= '<tr>'
                .'<td style="'.self::CELL.'">'.self::member($case['user'], $case['user_id']).'</td>'
                .'<td style="'.self::CELL.'">'.e(self::whatFailed($case['failures'], implode(',', $case['kinds']))).'</td>'
                .'<td style="'.self::CELL.'white-space:nowrap">'.e($case['last_failed_at']->copy()->utc()->format('j M Y, H:i').' UTC').'</td>'
                .'<td style="'.self::CELL.'">'.$status.'</td>'
                .'</tr>';
        }

        return new HtmlString('<div style="overflow-x:auto;"><table style="width:100%;border-collapse:collapse;font-size:14px;">'
            .'<thead><tr style="background:rgba(128,128,128,0.10);">'
            .'<th style="'.self::HEAD.'">Member</th>'
            .'<th style="'.self::HEAD.'">What failed</th>'
            .'<th style="'.self::HEAD.'">Last failure</th>'
            .'<th style="'.self::HEAD.'">This email</th>'
            .'</tr></thead><tbody>'.$body.'</tbody></table></div>'
            .(count($cases) > self::SHOWN ? self::small('The first '.self::SHOWN.' of '.number_format(count($cases)).' are shown.') : ''));
    }

    /** Every case kept in the last 30 days: sent, left out (and why), or not sent. */
    private function keptTable(): HtmlString
    {
        if (! VoiceApology::ready()) {
            return new HtmlString('Run the migrations first.');
        }

        $since = now()->subDays(30);
        $rows = VoiceApology::query()->with('user:id,name,email')->where('created_at', '>=', $since)->latest('id')->limit(self::SHOWN)->get();
        if ($rows->isEmpty()) {
            return new HtmlString('<div style="opacity:.75">No case in the last 30 days.</div>');
        }

        $counts = VoiceApology::query()->where('created_at', '>=', $since)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $summary = number_format((int) ($counts[VoiceApology::SENT] ?? 0)).' sent, '
            .number_format((int) ($counts[VoiceApology::SKIPPED] ?? 0)).' left out, '
            .number_format((int) ($counts[VoiceApology::FAILED] ?? 0) + (int) ($counts[VoiceApology::SENDING] ?? 0)).' not sent, in the last 30 days.';

        $body = '';
        foreach ($rows as $row) {
            $interrupted = $row->status === VoiceApology::SENDING && $row->updated_at?->lt(now()->subMinutes(ApologyEmail::INTERRUPTED_MINUTES));
            $status = match (true) {
                $row->status === VoiceApology::SENT => self::badge('Sent', 'background:rgba(18,128,79,.14);color:#12804F;')
                    .self::small((string) $row->sent_at?->copy()->utc()->format('j M Y, H:i').' UTC'.(filled($row->email) && $row->email !== strtolower((string) $row->user?->email) ? ' to '.$row->email : '')),
                $row->status === VoiceApology::SKIPPED => self::badge('Left out', 'background:rgba(128,128,128,.18);color:inherit;').self::small(ucfirst((string) $row->note)),
                $row->status === VoiceApology::FAILED => self::badge('Could not be sent', 'background:rgba(220,38,38,.14);color:#B91C1C;')
                    .self::small((string) $row->note).self::small($row->tries >= 3 ? 'Tried '.$row->tries.' times: not tried again.' : 'Tried '.$row->tries.' of 3 times; tried again within the hour.'),
                $interrupted => self::badge('Interrupted', 'background:rgba(220,38,38,.14);color:#B91C1C;')
                    .self::small('The server stopped while this one was being sent. It may or may not have gone, so it is not sent again by itself: write to them yourself if you want to be sure.'),
                default => self::badge('Sending', 'background:rgba(118,89,250,.14);color:#7659FA;'),
            };
            $body .= '<tr>'
                .'<td style="'.self::CELL.'white-space:nowrap">'.e((string) $row->created_at?->copy()->utc()->format('j M Y, H:i')).'</td>'
                .'<td style="'.self::CELL.'">'.self::member($row->user, (int) $row->user_id).'</td>'
                .'<td style="'.self::CELL.'">'.e(self::whatFailed((int) $row->failures, (string) $row->kinds)).'</td>'
                .'<td style="'.self::CELL.'">'.$status.'</td>'
                .'</tr>';
        }

        return new HtmlString('<div style="font-weight:600;margin-bottom:8px">'.e($summary).'</div>'
            .'<div style="overflow-x:auto;"><table style="width:100%;border-collapse:collapse;font-size:14px;">'
            .'<thead><tr style="background:rgba(128,128,128,0.10);">'
            .'<th style="'.self::HEAD.'">Looked at (UTC)</th>'
            .'<th style="'.self::HEAD.'">Member</th>'
            .'<th style="'.self::HEAD.'">What failed</th>'
            .'<th style="'.self::HEAD.'">This email</th>'
            .'</tr></thead><tbody>'.$body.'</tbody></table></div>');
    }
}
