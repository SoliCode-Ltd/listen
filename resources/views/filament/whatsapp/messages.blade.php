{{-- One WhatsApp chat's messages, the newest 200, oldest first: the business (its agent, or someone writing from here or from its own phone) on one side, the customer on the other, with where each message stands. Every word is the customer's or the business's own: shown as text, never as HTML. --}}
@php
    use App\Filament\Resources\WhatsAppThreadResource as Chats;
    use App\Models\WhatsAppMessage;
    use App\Services\WhatsApp\WhatsAppReplies;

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
    // The agent's replies that surely never reached the customer, by the messages they answered
    // (reply_key): those messages say so, as the list does, rather than only "Answered by the
    // agent". (One that may have arrived, Meta not answering in time, is not counted.) One left so
    // that the agent's next reply answers its messages too (superseded) says that, once a later
    // reply went out or waits to; with none, its messages were not answered either.
    $agentReplies = $messages->filter(fn (WhatsAppMessage $m): bool => $m->direction === WhatsAppMessage::OUT && $m->sent_by === WhatsAppReplies::AGENT)->values();
    $lost = fn (WhatsAppMessage $m): bool => $m->status === WhatsAppMessage::FAILED && ! in_array((string) $m->reason, WhatsAppReplies::MAY_HAVE_ARRIVED, true);
    $notSent = [];
    foreach ($agentReplies as $i => $reply) {
        if (filled($reply->reply_key) && $lost($reply)) {
            $notSent[$reply->reply_key] = $reply->reason === 'superseded'
                && $agentReplies->slice($i + 1)->contains(fn (WhatsAppMessage $next): bool => ! $lost($next)) ? 'next' : 'lost';
        }
    }
    // What Listen keeps of a photo, video, voice message or file: only its words, if any.
    $media = ['image', 'video', 'audio', 'voice', 'document'];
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
                $its = ! $out && $message->status === WhatsAppMessage::ANSWERED && filled($message->reply_key) ? ($notSent[$message->reply_key] ?? null) : null;
                $replyLost = $its === 'lost';
                if ($its === 'next') {
                    $state = 'Answered in the agent\'s next reply';
                } elseif ($replyLost) {
                    $state = 'Answered by the agent: the reply was not sent';
                }
                $reason = Chats::reasonLabel($message->reason);
                // Red only for what went wrong, not for what is expected (the business took over).
                $bad = Chats::isFailure($message);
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
                @if (in_array($type, $media, true))
                    <div class="lsa-used"><span>The {{ \Illuminate\Support\Str::lower((string) $what) }} itself is not kept here, so it cannot be opened.</span></div>
                @endif
                @if ($state !== null || $reason !== null)
                    <div class="lsa-used">
                        @if ($state !== null)
                            <span @class(['lsa-error' => $replyLost])>{{ $state }}</span>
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
