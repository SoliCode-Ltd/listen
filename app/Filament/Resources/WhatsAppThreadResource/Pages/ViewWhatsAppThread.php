<?php

namespace App\Filament\Resources\WhatsAppThreadResource\Pages;

use App\Filament\Resources\AgentConversationResource;
use App\Filament\Resources\WhatsAppThreadResource;
use App\Models\AgentConversation;
use App\Models\WhatsAppThread;
use App\Services\WhatsApp\WhatsAppCloud;
use App\Services\WhatsApp\WhatsAppReplies;
use App\Support\WhatsApp\WhatsAppAccess;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

/**
 * One customer's WhatsApp chat: every message, and the business stepping in. Writing to the
 * customer here sends at once and keeps the agent quiet for them; the agent can be kept quiet
 * for a while without writing, and let back in.
 */
class ViewWhatsAppThread extends ViewRecord
{
    protected static string $resource = WhatsAppThreadResource::class;

    /** How long the agent can be kept quiet from here, in hours. */
    private const PAUSES = [1, 3, 12, 24, 72, 168];

    public function getTitle(): string|Htmlable
    {
        return 'WhatsApp chat with '.$this->thread()->label();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('write')
                ->label('Write to the customer')
                ->icon('heroicon-o-pencil-square')
                ->modalHeading('Write to the customer')
                ->modalDescription(fn (): string => 'Sent at once from the business\'s WhatsApp number, as the business. The agent then stays quiet for this customer for '
                    .self::hours(WhatsAppAccess::pauseHours()).' (or until it is let back in), and sees what was written.')
                ->schema([
                    Textarea::make('text')
                        ->label('Message')
                        ->required()
                        ->maxLength(WhatsAppCloud::MAX_TEXT)
                        ->rows(5)
                        ->extraInputAttributes(['dir' => 'auto']),
                ])
                ->modalSubmitActionLabel('Send')
                ->disabled(fn (): bool => ! $this->thread()->windowOpen())
                ->tooltip(fn (): ?string => $this->thread()->windowOpen()
                    ? null
                    : 'More than 24 hours since the customer last wrote: WhatsApp allows no message until they write again.')
                ->action(function (array $data): void {
                    $result = app(WhatsAppReplies::class)->ownerReply($this->thread(), (string) ($data['text'] ?? ''));
                    $this->thread()->refresh();
                    if ($result['ok']) {
                        Notification::make()->title('Sent.')->success()->send();

                        return;
                    }
                    $error = (string) ($result['error'] ?? '');
                    Notification::make()
                        ->title('Not sent')
                        ->body(match ($error) {
                            'empty' => 'Write the message first.',
                            'long' => 'WhatsApp takes 4,096 characters at most.',
                            default => WhatsAppThreadResource::reasonLabel($error) ?? 'It could not be sent.',
                        })
                        ->danger()
                        ->persistent()
                        ->send();
                }),
            Action::make('pause')
                ->label('Keep the agent quiet')
                ->icon('heroicon-o-pause-circle')
                ->color('gray')
                ->modalHeading('Keep the agent quiet for this customer')
                ->modalDescription('The agent does not answer this customer for this long; what they write is kept here. It answers again after that, or once it is let back in, from their next message: what they wrote meanwhile is not answered by it.')
                ->schema([
                    Select::make('hours')
                        ->label('For')
                        ->options(fn (): array => self::pauseOptions())
                        ->default(fn (): int => WhatsAppAccess::pauseHours())
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $hours = (int) ($data['hours'] ?? 0);
                    if (! array_key_exists($hours, self::pauseOptions())) {
                        return;
                    }
                    app(WhatsAppReplies::class)->pause($this->thread(), WhatsAppReplies::QUIET, $hours, true);
                    Notification::make()
                        ->title('The agent stays quiet for this customer until '.$this->thread()->paused_until?->format('j M, H:i').'.')
                        ->success()
                        ->send();
                }),
            Action::make('resume')
                ->label('Let the agent answer again')
                ->icon('heroicon-o-play-circle')
                ->color('success')
                ->visible(fn (): bool => $this->thread()->isPaused())
                ->requiresConfirmation()
                ->modalDescription('The agent answers this customer again from their next message. What they wrote while it was quiet is not answered by it.')
                ->action(function (): void {
                    app(WhatsAppReplies::class)->resume($this->thread());
                    Notification::make()->title('The agent answers this customer again.')->success()->send();
                }),
            Action::make('conversation')
                ->label('The agent\'s conversation')
                ->icon('heroicon-o-chat-bubble-left-right')
                ->color('gray')
                // By the conversation itself: its page's address is its public id (cnv_…), not its number.
                ->url(fn (): ?string => ($conversation = $this->conversation()) !== null ? AgentConversationResource::getUrl('view', ['record' => $conversation]) : null)
                ->visible(fn (): bool => $this->conversation() !== null),
        ];
    }

    /** The agent's latest conversation with this customer, when it is still kept. */
    private function conversation(): ?AgentConversation
    {
        $id = (int) $this->thread()->agent_conversation_id;

        return $id > 0 ? AgentConversation::query()->find($id) : null;
    }

    /** @return array<int, string> */
    private static function pauseOptions(): array
    {
        $hours = array_unique([...self::PAUSES, WhatsAppAccess::pauseHours()]);
        sort($hours);

        return array_combine($hours, array_map(fn (int $h): string => self::hours($h), $hours));
    }

    private static function hours(int $hours): string
    {
        return match (true) {
            $hours === 1 => '1 hour',
            $hours % 24 === 0 => ($hours / 24).($hours === 24 ? ' day' : ' days'),
            default => $hours.' hours',
        };
    }

    private function thread(): WhatsAppThread
    {
        /** @var WhatsAppThread */
        return $this->getRecord();
    }
}
