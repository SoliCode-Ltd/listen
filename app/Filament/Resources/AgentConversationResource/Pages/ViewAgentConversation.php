<?php

namespace App\Filament\Resources\AgentConversationResource\Pages;

use App\Filament\Resources\AgentConversationResource;
use App\Filament\Resources\AgentResource;
use App\Filament\Resources\WhatsAppThreadResource;
use App\Models\AgentConversation;
use App\Models\WhatsAppThread;
use App\Services\Agents\AgentChats;
use App\Support\WhatsApp\WhatsAppAccess;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

/** One call, read only: who it was with, the whole conversation, and what it took. */
class ViewAgentConversation extends ViewRecord
{
    protected static string $resource = AgentConversationResource::class;

    public function getTitle(): string|Htmlable
    {
        $call = $this->call();

        return (AgentConversationResource::isChat($call) ? 'Chat with ' : 'Call with ').($call->agent?->name ?? 'a removed agent');
    }

    public function getSubheading(): string|Htmlable|null
    {
        $call = $this->call();

        $visit = AgentConversationResource::visit($call);

        return implode(' · ', array_filter([
            $visit->count() > 1 ? 'One visit of '.$visit->count().' conversations' : null,
            $call->agent?->business_name,
            AgentConversationResource::CHANNELS[$call->channel] ?? $call->channel,
            $call->started_at?->format('j M Y, H:i'),
            AgentConversationResource::isChat($call)
                ? AgentResource::plural(AgentConversationResource::replies($call), 'reply', 'replies')
                : AgentResource::clock((int) $call->duration_seconds),
        ]));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('agent')
                ->label('The agent')
                ->icon('heroicon-o-chat-bubble-left-right')
                ->color('gray')
                ->url(fn (): ?string => $this->call()->agent ? AgentResource::getUrl('view', ['record' => $this->call()->agent]) : null)
                ->visible(fn (): bool => $this->call()->agent !== null),
            Action::make('owner')
                ->label('Owner\'s account')
                ->icon('heroicon-o-user')
                ->color('gray')
                ->url(fn (): ?string => AgentResource::ownerUrl($this->call()->user_id))
                ->visible(fn (): bool => $this->call()->user !== null),
            Action::make('whatsapp')
                ->label('WhatsApp chat')
                ->icon('heroicon-o-chat-bubble-oval-left-ellipsis')
                ->color('gray')
                ->url(fn (): ?string => ($id = $this->whatsAppThreadId()) !== null ? WhatsAppThreadResource::getUrl('view', ['record' => $id]) : null)
                ->visible(fn (): bool => $this->whatsAppThreadId() !== null),
        ];
    }

    /** The WhatsApp chat a conversation on WhatsApp answered, while it is kept. */
    private function whatsAppThreadId(): ?int
    {
        $call = $this->call();
        $id = (int) (((array) $call->reservation)['whatsapp_thread'] ?? 0);

        return once(fn (): ?int => $call->channel === AgentChats::WHATSAPP && $id > 0 && WhatsAppAccess::ready()
            && WhatsAppThread::query()->whereKey($id)->exists() ? $id : null);
    }

    private function call(): AgentConversation
    {
        /** @var AgentConversation */
        return $this->getRecord();
    }
}
