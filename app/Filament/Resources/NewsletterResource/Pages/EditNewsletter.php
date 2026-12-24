<?php

namespace App\Filament\Resources\NewsletterResource\Pages;

use App\Filament\Resources\NewsletterResource;
use App\Filament\Resources\NewsletterResource\Pages\Concerns\PreviewsNewsletter;
use App\Models\Newsletter;
use App\Services\Newsletter\AmazonShare;
use App\Services\Newsletter\NewsletterAudience;
use App\Services\Newsletter\NewsletterPace;
use App\Services\Newsletter\NewsletterSender;
use App\Support\TitanMailbox;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Component;
use Illuminate\Support\HtmlString;
use Throwable;

class EditNewsletter extends EditRecord
{
    use PreviewsNewsletter;

    protected static string $resource = NewsletterResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $state = is_array($this->data ?? null) ? $this->data : $this->form->getRawState();
        $state['preview_locale'] = $this->record->language ?: Newsletter::LANGUAGE_BOTH;
        $this->form->fill($state);
        $this->refreshPreview();
    }

    /**
     * The "Send next batch" window while newsletters have a part that leaves through Amazon: two
     * numbers, one for each service, because each has its own room. A proved address only ever
     * counts in Amazon's number, everyone else only in the mailbox's.
     *
     * @return array<int, Component>
     */
    private function twoShares(string $summary, int $room, int $amazonRoom, NewsletterPace $pace, AmazonShare $share): array
    {
        $held = $share->holdReason();
        $intro = 'This newsletter leaves two ways. Addresses a person has proved or pays with go through Amazon: lined up now, sent by themselves in the background at up to '.$share->perSecond().' a second, and not held to the mailbox\'s daily limit. Every other address goes through the mailbox, before this page finishes, inside Titan\'s limits ('.$pace->hourlyLimit().' an hour, '.$pace->dailyLimit().' a day). People who already received this newsletter are skipped. Spam reports arrive hours or days after an email: the first time, send a small number through Amazon and look at Emails → Mailbox the next day before sending the rest.';

        return [
            Placeholder::make('audience_count')
                ->label('This newsletter')
                ->content(new HtmlString(e($summary).'<br><br>'.e($intro))),
            TextInput::make('amazon_size')
                ->label('How many through Amazon this time')
                ->integer()
                ->required()
                ->default($amazonRoom)
                ->minValue(0)
                ->maxValue($amazonRoom)
                ->helperText($held !== null
                    ? 'Held, so 0 for now: '.$held
                    : 'Maximum '.number_format($amazonRoom).' right now: what is left of '.number_format($share->dailyLimit()).' in 24 hours (Emails → Mailbox). Fewer are lined up if fewer proved addresses are waiting.'),
            TextInput::make('batch_size')
                ->label('How many through the mailbox this time')
                ->integer()
                ->required()
                ->default($room)
                ->minValue(0)
                ->maxValue($room)
                ->helperText($room > 0
                    ? 'Maximum '.$room.' right now. That is what Titan still allows ('.$pace->hourlyLimit().' per hour, '.$pace->dailyLimit().' per day). Keep this page open until these have gone.'
                    : 'Titan\'s hourly or daily limit is already used, so 0 for now.'),
            Checkbox::make('confirm')
                ->label('I checked the preview and I want to send these now')
                ->accepted(),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->refreshPreviewAction(),
            Action::make('countAudience')
                ->label('Count audience')
                ->icon('heroicon-o-users')
                ->color('gray')
                ->action(function (): void {
                    $count = app(NewsletterAudience::class)->count($this->draftFromForm());
                    Notification::make()
                        ->title($count === 1 ? '1 person matches' : $count.' people match')
                        ->body('No email was sent.')
                        ->success()
                        ->send();
                }),
            Action::make('sendExample')
                ->label('Send example to my email')
                ->icon('heroicon-o-paper-airplane')
                ->color('primary')
                ->modalHeading('Send an example')
                ->modalDescription('This emails only the address you type. It does not email the audience.')
                ->modalSubmitActionLabel('Send example only')
                ->schema([
                    TextInput::make('email')
                        ->label('Your email')
                        ->email()
                        ->required()
                        ->helperText('One address. The audience is not included.'),
                    Select::make('language')
                        ->label('Language of this example')
                        ->options([
                            Newsletter::LANGUAGE_EN => 'English',
                            Newsletter::LANGUAGE_AR => 'Arabic',
                            Newsletter::LANGUAGE_BOTH => 'English and Arabic in one email',
                        ])
                        ->default(fn (): string => (string) ($this->record->language ?: Newsletter::LANGUAGE_BOTH))
                        ->required()
                        ->native(false),
                ])
                ->action(function (array $data): void {
                    try {
                        $newsletter = $this->persistDraft();
                        app(NewsletterSender::class)->sendExample(
                            $newsletter,
                            (string) $data['email'],
                            (string) $data['language'],
                        );
                    } catch (Throwable $exception) {
                        Notification::make()
                            ->title('Example was not sent')
                            ->body(TitanMailbox::explainFailure($exception->getMessage()))
                            ->danger()
                            ->persistent()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title('Example sent')
                        ->body('Only '.$data['email'].' was emailed.')
                        ->success()
                        ->send();

                    $this->redirect(NewsletterResource::getUrl('edit', ['record' => $this->record]));
                }),
            Action::make('sendToAudience')
                ->label('Send next batch')
                ->icon('heroicon-o-paper-airplane')
                ->color('danger')
                ->modalHeading('Send the next batch')
                ->modalSubmitActionLabel('Send next batch')
                ->schema(function (): array {
                    $draft = $this->draftFromForm();
                    $progress = app(NewsletterSender::class)->progress($this->record);
                    $waiting = app(NewsletterAudience::class)->waitingCount($draft);
                    $pace = app(NewsletterPace::class);
                    $hold = $pace->holdReason();
                    // What waits for Amazon goes out by itself: the mailbox's room is for the mailbox's own part.
                    $share = app(AmazonShare::class);
                    $amazonOpen = $share->open();
                    $amazonRoom = $share->roomToQueue();
                    $forAmazon = $share->queued((int) $this->record->getKey());
                    $forMailbox = max(0, $progress['queued'] - $forAmazon);
                    $room = $forMailbox > 0
                        ? min($forMailbox, $pace->hourlyRemaining())
                        : $pace->availableNow();

                    $summary = 'Already sent: '.$progress['sent'].'.'
                        .' Failed, still waiting: '.$progress['failed'].'.'
                        .' Queued: '.$progress['queued'].'.'
                        .' Still waiting: '.$waiting.'.'
                        .' Mailbox this hour: '.$pace->sentThisHour().' of '.$pace->hourlyLimit().'.'
                        .' Mailbox today: '.$pace->sentToday().' of '.$pace->dailyLimit().'.';

                    if ($hold !== null) {
                        $summary .= ' Paused: '.$hold;
                    }
                    $summary .= NewsletterResource::amazonSummary($share, $forAmazon);

                    if ($amazonOpen) {
                        return $this->twoShares($summary, $room, $amazonRoom, $pace, $share);
                    }

                    $limitNote = 'Titan allows '.$pace->hourlyLimit().' an hour and '.$pace->dailyLimit().' a day from this mailbox.';
                    $intro = $room > 0
                        ? 'This click sends the number you enter before the page finishes, the same way an example email is sent. '.$limitNote.' You can send up to '.$room.' right now. Keep this page open until it finishes. People who already received this newsletter are skipped. Nothing is sent until you confirm.'
                        : 'This mailbox has used Titan\'s limit for this hour or for today. '.$limitNote.' Nothing is sent until that room opens up again.';

                    return [
                        Placeholder::make('audience_count')
                            ->label('This newsletter')
                            ->content(new HtmlString(e($summary).'<br><br>'.e($intro))),
                        TextInput::make('batch_size')
                            ->label('How many to send this time')
                            ->numeric()
                            ->required()
                            ->default($room > 0 ? $room : 1)
                            ->minValue(1)
                            ->maxValue($room > 0 ? $room : 1)
                            ->helperText($room > 0
                                ? 'Maximum '.$room.' right now. That is what Titan still allows ('.$pace->hourlyLimit().' per hour, '.$pace->dailyLimit().' per day).'
                                : 'Titan\'s hourly or daily limit is already used. Wait, then send again.'),
                        Checkbox::make('confirm')
                            ->label('I checked the preview and I want to send these now')
                            ->accepted(),
                    ];
                })
                ->action(function (array $data): void {
                    $forMailbox = (int) ($data['batch_size'] ?? app(NewsletterPace::class)->availableNow());
                    // Only asked while newsletters have a part that leaves through Amazon.
                    $forAmazon = (int) ($data['amazon_size'] ?? 0);
                    if ($forMailbox < 1 && $forAmazon < 1) {
                        Notification::make()->title('Nothing to send')->body('Both numbers are 0.')->warning()->send();

                        return;
                    }

                    try {
                        $newsletter = $this->persistDraft();
                        $result = app(NewsletterSender::class)->sendNow($newsletter, $forMailbox, true, $forAmazon);
                    } catch (Throwable $exception) {
                        Notification::make()
                            ->title('Emails were not sent')
                            ->body(TitanMailbox::explainFailure($exception->getMessage()))
                            ->danger()
                            ->persistent()
                            ->send();

                        return;
                    }

                    if ($result['sent'] === 0 && $result['queued'] === 0) {
                        Notification::make()
                            ->title('No one to email')
                            ->body($result['hold'] !== null
                                ? $result['hold']
                                : 'Everyone in this audience has already received this newsletter, or the list is empty.')
                            ->warning()
                            ->persistent()
                            ->send();

                        return;
                    }

                    // What waits for Amazon is not this page's to finish: it goes out by itself.
                    $forAmazon = (int) ($result['amazon_queued'] ?? 0);
                    $stillQueued = max(0, $result['queued'] - $forAmazon);
                    $body = 'Sent '.$result['sent'].'. Failed '.$result['failed'].'. Still queued: '.$stillQueued.'. Still waiting: '.$result['waiting'].'.';
                    $left = app(NewsletterPace::class)->availableNow();
                    if ($stillQueued > 0) {
                        $body .= ' Press send again to finish the queued mail.';
                    } elseif ($result['waiting'] > 0 && $left > 0) {
                        $body .= ' Press send again. Titan still allows '.$left.' more right now.';
                    }
                    if ($result['hold'] !== null) {
                        $body .= ' Paused: '.$result['hold'];
                    }
                    if ($forAmazon > 0) {
                        $body .= ' Queued for Amazon: '.number_format($forAmazon).'. '.(($result['amazon_hold'] ?? null) !== null
                            ? 'They wait because: '.$result['amazon_hold']
                            : 'They go out by themselves in the background, starting within a minute. This page shows how far they are.');
                    }

                    $went = $result['sent'] > 0 || ($forAmazon > 0 && ($result['amazon_hold'] ?? null) === null);
                    $notification = Notification::make()
                        ->title($result['sent'] > 0 ? 'Sent '.$result['sent'] : ($forAmazon > 0 ? 'Queued for Amazon: '.number_format($forAmazon) : 'Nothing was sent'))
                        ->body($body)
                        ->persistent();
                    if ($went) {
                        $notification->success();
                    } else {
                        $notification->danger();
                    }
                    $notification->send();

                    $this->redirect(NewsletterResource::getUrl('edit', ['record' => $this->record]));
                }),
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
                    $this->redirect(NewsletterResource::getUrl('edit', ['record' => $this->record]));
                }),
            Action::make('resumeSending')
                ->label('Resume sending')
                ->icon('heroicon-o-play')
                ->color('warning')
                ->visible(fn (): bool => app(NewsletterPace::class)->holdReason() !== null)
                ->requiresConfirmation()
                ->modalDescription(fn (): string => (string) app(NewsletterPace::class)->holdReason())
                ->modalSubmitActionLabel('Resume sending')
                ->action(function (): void {
                    app(NewsletterPace::class)->clearHold();
                    Notification::make()
                        ->title('Sending resumed')
                        ->body('Press Send next batch. You can send up to '.app(NewsletterPace::class)->availableNow().' right now.')
                        ->success()
                        ->send();
                }),
            Action::make('unlockDraft')
                ->label('Stop this batch')
                ->icon('heroicon-o-lock-open')
                ->color('warning')
                ->visible(fn (): bool => $this->record->status === Newsletter::STATUS_SENDING)
                ->requiresConfirmation()
                ->modalHeading('Stop this batch')
                ->modalDescription('People who already received this newsletter stay sent. Everyone still queued goes back to waiting, and a batch going out right now stops before its next email. Nothing new is emailed.')
                ->modalSubmitActionLabel('Stop this batch')
                ->action(function (): void {
                    $stopped = app(NewsletterSender::class)->cancelQueued($this->record);
                    Notification::make()
                        ->title('Batch stopped')
                        ->body($stopped.' queued '.($stopped === 1 ? 'address was' : 'addresses were').' returned to waiting.')
                        ->success()
                        ->send();
                    $this->redirect(NewsletterResource::getUrl('edit', ['record' => $this->record]));
                }),
            DeleteAction::make()
                ->modalDescription('Deletes this newsletter and its send log. Mail that already went out stays sent.'),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return NewsletterResource::cleanAttributes($data);
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Draft saved. Nothing was sent.';
    }

    private function persistDraft(): Newsletter
    {
        $this->record->update(NewsletterResource::cleanAttributes($this->form->getState()));

        return $this->record->refresh();
    }

    private function draftFromForm(): Newsletter
    {
        $newsletter = new Newsletter;
        $state = is_array($this->data ?? null) ? $this->data : [];
        $newsletter->forceFill(NewsletterResource::cleanAttributes(array_merge(
            $this->record->attributesToArray(),
            $state,
        )));
        $newsletter->exists = true;
        $newsletter->id = $this->record->id;

        return $newsletter;
    }
}
