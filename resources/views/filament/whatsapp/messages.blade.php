{{-- One WhatsApp chat's messages, the newest 200, oldest first: the business (its agent, or someone writing from here or from its own phone) on one side, the customer on the other, with where each message stands. Every word is the customer's or the business's own: shown as text, never as HTML. --}}
@php
    use App\Filament\Resources\WhatsAppThreadResource as Chats;
    use App\Models\WhatsAppMessage;

    $thread = $getRecord();
    $messages = $thread->messages()->orderByDesc('id')->limit(200)->get()->reverse()->values();
    $standing = [
        WhatsAppMessage::IN => [
            WhatsAppMessage::PENDING => 'Waiting for the agent',
            WhatsAppMessage::ANSWERING => 'Being answered',
            WhatsAppMessage::ANSWERED => 'Answered by the agent',
            WhatsAppMessage::SKIPPED => 'Not answered',
            WhatsAppMessage::FAILED => 'Not answered',
        ],
        WhatsAppMessage::OUT => [
            WhatsAppMessage::QUEUED => 'Waiting to be sent',
            WhatsAppMessage::SENT => 'Sent',
            WhatsAppMessage::DELIVERED => 'Delivered',
            WhatsAppMessage::READ => 'Read',
            WhatsAppMessage::FAILED => 'Not sent',
        ],
    ];
@endphp

@include('filament.agents.partials.styles')

@if ($messages->isEmpty())
    <p class="lsa-muted">No messages yet.</p>
@else
    <ol class="lsa-chat">
        @foreach ($messages as $message)
            @php
                $out = $message->direction === WhatsAppMessage::OUT;
                $type = (string) $message->type;
                $what = in_array($type, ['text', 'button', 'interactive'], true) ? null : (Chats::TYPES[$type] ?? \Illuminate\Support\Str::headline($type));
                $words = trim((string) $message->body);
                $quiet = ! $out && in_array((string) $message->reason, Chats::NOTHING_TO_ANSWER, true);
                $state = $quiet ? null : ($standing[$message->direction][$message->status] ?? null);
                $reason = Chats::reasonLabel($message->reason);
                $bad = in_array($message->status, [WhatsAppMessage::FAILED, WhatsAppMessage::SKIPPED], true) && ! $quiet;
                $at = $message->sent_at ?? $message->created_at;
            @endphp
            <li class="lsa-turn {{ $out ? 'is-agent' : 'is-caller' }}">
                <div class="lsa-who">
                    <span class="lsa-who-name">{{ Chats::who($message) }}</span>
                    @if ($what !== null)
                        <span class="lsa-tag">{{ $what }}</span>
                    @endif
                    @if ($at)
                        <span class="lsa-time">{{ $at->format('j M, H:i') }}</span>
                    @endif
                </div>
                <div class="lsa-bubble">
                    <div class="lsa-bubble-text" dir="auto">{{ $words !== '' ? $words : '—' }}</div>
                </div>
                @if ($state !== null || $reason !== null)
                    <div class="lsa-used">
                        @if ($state !== null)
                            <span>{{ $state }}</span>
                        @endif
                        @if ($reason !== null)
                            <span @class(['lsa-error' => $bad])>{{ $reason }}</span>
                        @endif
                    </div>
                @endif
            </li>
        @endforeach
    </ol>
@endif
