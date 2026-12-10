<?php

namespace App\Filament\Resources\AgentConversationResource\Pages;

use App\Filament\Resources\AgentConversationResource;
use App\Filament\Resources\AgentResource;
use App\Filament\Resources\WhatsAppThreadResource;
use App\Models\AgentConversation;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

/** One call, read only: who it was with, the whole conversation, and what it took. */
class ViewAgentConversation extends ViewRecord
{
    protected static string $resource = AgentConversationResource::class;

    public function getTitle(): string|Htmlable
    {
        $call = $this->call();

        return (AgentConversationResource::isChat($call) ? 'Chat with ' : 'Call with ').($call->agent?->name ?? 'a removed agent');
    }

    /** "Cairo Smiles · WhatsApp with Mona · 9 Dec 2026, 21:20 · 1 reply, not sent". */
    public function getSubheading(): string|Htmlable|null
    {
        $call = $this->call();
        $visit = AgentConversationResource::visit($call);
        $channel = e(AgentConversationResource::CHANNELS[$call->channel] ?? (string) $call->channel);
        // On WhatsApp, who it was with: their name kept apart, so an Arabic one never turns the
        // rest of the line around.
        $customer = AgentConversationResource::whatsAppThread($call)?->label();

        return new HtmlString(implode(' · ', array_filter([
            $visit->count() > 1 ? 'One visit of '.$visit->count().' conversations' : null,
            filled($call->agent?->business_name) ? '<bdi>'.e((string) $call->agent->business_name).'</bdi>' : null,
            $customer !== null ? $channel.' with <bdi>'.e($customer).'</bdi>' : $channel,
            e((string) $call->started_at?->format('j M Y, H:i')) ?: null,
            e(AgentConversationResource::isChat($call)
                ? AgentConversationResource::repliesLine(AgentConversationResource::replies($call), AgentConversationResource::unsentReplies($call))
                : AgentResource::clock((int) $call->duration_seconds)),
        ])));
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
                ->url(fn (): ?string => ($thread = AgentConversationResource::whatsAppThread($this->call())) !== null
                    ? WhatsAppThreadResource::getUrl('view', ['record' => $thread->id])
                    : null)
                ->visible(fn (): bool => AgentConversationResource::whatsAppThread($this->call()) !== null),
        ];
    }

    private function call(): AgentConversation
    {
        /** @var AgentConversation */
        return $this->getRecord();
    }
}
