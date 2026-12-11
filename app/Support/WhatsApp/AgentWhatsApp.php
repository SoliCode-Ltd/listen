<?php

namespace App\Support\WhatsApp;

use App\Models\Agent;
use App\Models\AgentConversation;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppNumber;
use App\Models\WhatsAppThread;
use App\Services\Agents\AgentChats;
use App\Services\WhatsApp\WhatsAppReplies;
use App\Support\Agents\AgentAccess;
use App\Support\Agents\AgentInstructions;
use App\Support\Agents\AgentVoices;
use App\Support\Agents\Gendered;
use App\Support\InApp\InApp;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * WhatsApp on its owner's agent page (agents/show): on Go live, the numbers the agent answers on
 * and where each stands; in Conversations, one card for each customer who wrote, with every
 * message both ways (those the agent did not answer too, and why), whether the agent is quiet
 * with them, and whether the owner may still write to them.
 *
 * Shown only to those WhatsAppAccess::shownTo() lets in: admins, and members once "Who can use
 * it" says all members.
 */
final class AgentWhatsApp
{
    /** Customers shown in Conversations, the latest first, and messages shown for each. */
    public const CHATS = 30;

    public const MESSAGES = 60;

    /**
     * WhatsApp on the agent's page, or null for whom it is not shown: its numbers for Go live
     * (the section shows once a number is connected, or the sign-up is set up; an admin sees it
     * before, with what is missing), and its customers for Conversations.
     *
     * @param  Collection<int, AgentConversation>  $conversations
     * @return array{section: bool, numbers: Collection, chats: Collection, shown: list<int>, signup: bool, missing: list<string>, admin: bool, in_app: bool, female: bool}|null
     */
    public static function forPage(Agent $agent, Collection $conversations, ?User $viewer): ?array
    {
        if (! WhatsAppAccess::shownTo($viewer)) {
            return null;
        }
        $numbers = self::numbers($agent);
        $chats = self::chats($agent, $conversations, $viewer);
        $signup = WhatsAppAccess::signupReady();
        $admin = $viewer?->is_admin === true;

        return [
            'section' => $numbers->isNotEmpty() || $signup || $admin,
            'numbers' => $numbers,
            'chats' => $chats,
            'shown' => self::shownConversations($chats, $conversations),
            'signup' => $signup,
            'missing' => $admin ? WhatsAppAccess::missingSignup() : [],
            'admin' => $admin,
            'in_app' => InApp::fromApp(),
            'female' => self::female($agent),
        ];
    }

    /**
     * The numbers this agent answers on: its owner's own, not disconnected.
     *
     * @return Collection<int, WhatsAppNumber>
     */
    public static function numbers(Agent $agent): Collection
    {
        if (! WhatsAppAccess::ready()) {
            return collect();
        }

        return WhatsAppNumber::query()
            ->where('agent_id', $agent->id)->where('user_id', $agent->user_id)
            ->orderBy('id')->get()
            ->reject(fn (WhatsAppNumber $number): bool => $number->isDisconnected())
            ->values();
    }

    /**
     * Where a number stands for its owner: answering; pin (Meta asks for the number's own PIN to
     * finish connecting it); off (its switch); stopped (by Listen, for every number); reconnect
     * (no token to send with); paused or not_live (the agent itself is not live); suspended (by
     * Listen's team); plan (the plan has no agents); credits (none left for a reply).
     */
    public static function state(WhatsAppNumber $number, Agent $agent): string
    {
        if (! empty(((array) $number->settings)['needs_pin'])) {
            return 'pin';
        }
        if (! $number->isOn()) {
            return 'off';
        }
        if (WhatsAppAccess::stopped() || AgentAccess::callsStopped()) {
            return 'stopped';
        }
        if ($number->accessToken() === '') {
            return 'reconnect';
        }
        if (! $agent->isLive()) {
            return $agent->status === Agent::PAUSED ? 'paused' : 'not_live';
        }
        if (! WhatsAppReplies::agentSpeaks($agent)) {
            return 'suspended';
        }
        if (! $agent->setting('house')) {
            if (! AgentAccess::limitsFor((int) $agent->user_id)['included']) {
                return 'plan';
            }
            // As a new chat needs (AgentChats::start): credits for two replies.
            if (app(AgentChats::class)->affordableReplies($agent) < 2) {
                return 'credits';
            }
        }

        return 'answering';
    }

    /**
     * The customers who wrote to this agent's owner on WhatsApp, the latest first: each customer
     * of the owner's numbers that answer for this agent, and each whose chat is one of $conversations.
     *
     * @param  Collection<int, AgentConversation>  $conversations  the agent's conversations on the page
     * @return Collection<int, array<string, mixed>>
     */
    public static function chats(Agent $agent, Collection $conversations, ?User $viewer): Collection
    {
        if (! WhatsAppAccess::ready()) {
            return collect();
        }
        $listed = $conversations->filter(fn (AgentConversation $c): bool => $c->channel === AgentChats::WHATSAPP)
            ->map(fn (AgentConversation $c): int => (int) (((array) $c->reservation)['whatsapp_thread'] ?? 0))
            ->filter()->unique()->values()->all();
        $threads = WhatsAppThread::query()
            ->with('number')
            ->whereIn('whatsapp_number_id', WhatsAppNumber::query()->where('user_id', $agent->user_id)->select('id'))
            ->where(fn ($q) => $q
                // The owner's numbers that answer for this agent, or did until they were disconnected.
                ->whereIn('whatsapp_number_id', WhatsAppNumber::query()->where(fn ($n) => $n
                    ->where('agent_id', $agent->id)
                    ->orWhere(fn ($left) => $left->whereNull('agent_id')->where('settings->left_agent_id', $agent->id)))->select('id'))
                ->orWhereIn('id', $listed))
            ->has('messages')
            ->withMax('messages', 'id')
            ->orderByDesc('messages_max_id')
            ->limit(self::CHATS)
            ->get();
        if ($threads->isEmpty()) {
            return collect();
        }

        // What the agent's replies used, its summaries and the details it kept, from its conversations.
        $chats = AgentConversation::query()->where('agent_id', $agent->id)->where('channel', AgentChats::WHATSAPP)
            ->whereIn('reservation->whatsapp_thread', $threads->pluck('id')->all())
            ->orderByDesc('started_at')
            ->get(['id', 'reservation', 'transcript', 'credits', 'summary', 'lead', 'started_at'])
            ->groupBy(fn (AgentConversation $c): int => (int) (((array) $c->reservation)['whatsapp_thread'] ?? 0));
        $mayWrite = WhatsAppAccess::allows($viewer);

        return $threads->map(function (WhatsAppThread $thread) use ($agent, $chats, $viewer, $mayWrite): array {
            $messages = $thread->messages()->orderByDesc('id')->limit(self::MESSAGES)->get()->reverse()->values();
            $mine = $chats->get($thread->id, collect());
            $number = $thread->number;
            $connected = $number !== null && ! $number->isDisconnected() && $number->accessToken() !== '';
            $name = self::nameOf($thread);
            $last = $messages->last();

            return [
                'thread' => $thread,
                'at' => $last?->created_at ?? $thread->updated_at,
                'name' => $name,
                'phone' => preg_match('/^\d{7,15}$/', (string) $thread->wa_id) === 1 ? '+'.$thread->wa_id : null,
                'number' => $number?->label(),
                // The business keeps the WhatsApp Business app on its phone: photos and voice
                // messages the agent can't open are there.
                'on_phone' => ! empty(((array) ($number?->settings ?? []))['app_kept']),
                'messages' => $messages->map(fn (WhatsAppMessage $m): array => self::line($m, $agent, $name))->filter()->values(),
                'more' => $messages->count() >= self::MESSAGES,
                'replies' => (int) $mine->sum(fn (AgentConversation $c): int => AgentChats::repliesGiven($c)),
                'credits' => (int) $mine->sum('credits'),
                'summary' => $mine->first(fn (AgentConversation $c): bool => trim((string) $c->summary) !== '')?->summary,
                'lead' => $mine->first(fn (AgentConversation $c): bool => ! empty($c->lead))?->lead,
                'quiet_until' => $thread->isPaused() ? $thread->paused_until : null,
                'can_write' => $mayWrite && $connected && $viewer !== null && (int) $number->user_id === (int) $viewer->id,
                'window' => $thread->windowOpen(),
                'window_ends' => $thread->last_in_at?->copy()->addHours(WhatsAppThread::WINDOW_HOURS),
            ];
        })->values();
    }

    /** The ids of the conversations the chats above already show (each customer's card has them). */
    public static function shownConversations(Collection $chats, Collection $conversations): array
    {
        $threads = $chats->map(fn (array $chat): int => (int) $chat['thread']->id)->flip();

        return $conversations->filter(fn (AgentConversation $c): bool => $c->channel === AgentChats::WHATSAPP
            && $threads->has((int) (((array) $c->reservation)['whatsapp_thread'] ?? 0)))->pluck('id')->all();
    }

    /** The customer as the owner reads them: the name they show on WhatsApp, or their username. */
    public static function nameOf(WhatsAppThread $thread): ?string
    {
        $name = trim(strip_tags((string) $thread->name));
        if ($name !== '') {
            return mb_substr($name, 0, 80);
        }
        $user = trim((string) $thread->username);

        return $user !== '' ? '@'.mb_substr($user, 0, 60) : null;
    }

    /**
     * One message as the owner's page shows it: whose it is, what it is when not words alone
     * (in the page's language), its words, and a short note when the agent did not answer it or
     * it did not reach the customer. WhatsApp's own notices show nothing.
     *
     * @return array{side: string, label: string, kind: ?string, type: string, media: bool, text: string, note: ?string, at: ?Carbon}|null
     */
    public static function line(WhatsAppMessage $message, Agent $agent, ?string $name): ?array
    {
        if (in_array($message->type, ['system', 'ephemeral'], true)) {
            return null;
        }
        $in = $message->direction === WhatsAppMessage::IN;
        $kind = $message->kind() !== null ? (string) __('agents.whatsapp.kinds.'.(array_key_exists((string) $message->type, WhatsAppMessage::KINDS) ? $message->type : 'unknown')) : null;
        $by = (string) $message->sent_by;
        $side = $in ? 'customer' : ($by === WhatsAppReplies::AGENT ? 'agent' : 'team');
        $label = match ($side) {
            'customer' => $name ?? (string) __('agents.whatsapp.customer'),
            'agent' => $agent->name,
            default => (string) __('agents.whatsapp.by.'.match ($by) {
                WhatsAppReplies::PHONE => 'phone',
                WhatsAppReplies::LISTEN => 'listen',
                default => 'owner',
            }),
        };
        $note = null;
        if ($in && in_array($message->status, [WhatsAppMessage::SKIPPED, WhatsAppMessage::FAILED], true) && ! in_array($message->type, WhatsAppMessage::NOT_ANSWERED, true)) {
            $note = self::why($message->status === WhatsAppMessage::FAILED ? 'failed' : (string) $message->reason, $agent);
        } elseif (! $in && $message->status === WhatsAppMessage::FAILED) {
            $note = (string) __('agents.whatsapp.not_delivered');
        } elseif (! $in && $message->status === WhatsAppMessage::QUEUED) {
            $note = (string) __('agents.whatsapp.sending');
        }

        return [
            'side' => $side,
            'label' => $label,
            'kind' => $kind,
            'type' => (string) $message->type,
            // A photo, video, voice message, file or sticker: something to look at or listen to.
            'media' => in_array($message->type, ['image', 'video', 'audio', 'voice', 'document', 'sticker'], true),
            // Its words; a voice message's, once they were written down for the agent.
            'text' => trim(trim((string) $message->body)."\n".$message->said()),
            'note' => $note,
            'at' => $message->sent_at ?? $message->created_at,
        ];
    }

    /** Why the agent did not answer a message, in a few words for its owner. */
    public static function why(string $reason, Agent $agent): string
    {
        $key = match ($reason) {
            'paused' => 'you',
            'off' => 'off',
            'agent_off', 'suspended' => 'agent_off',
            'stopped' => 'stopped',
            'credits', 'limit' => 'credits',
            'plan' => 'plan',
            'late' => 'late',
            'customer_hourly', 'customer_daily' => 'customer_limit',
            'many' => 'many',
            'daily', 'busy' => 'busy',
            'no_token' => 'reconnect',
            'access' => 'access',
            default => 'other',
        };

        return self::say('why.'.$key, $agent);
    }

    /** Where the agent stands on WhatsApp as a whole: the best of its numbers', or none. */
    public static function overall(Collection $numbers, Agent $agent): string
    {
        $states = $numbers->map(fn (WhatsAppNumber $number): string => self::state($number, $agent));

        return $states->isEmpty() ? 'none' : ($states->contains('answering') ? 'answering' : (string) $states->first());
    }

    /** The pill's look for a state: green while answering, grey when off or not connected, amber otherwise. */
    public static function pill(string $state): string
    {
        return match ($state) {
            'answering' => 'is-live',
            'off', 'none' => 'is-paused',
            default => 'is-warn',
        };
    }

    /**
     * A number's row on Go live, as the page and its switch show it: where it stands, the line
     * under the switch (what a reply costs, or that it is off), and why the agent does not
     * answer there now (null while it does, or while it is only switched off).
     *
     * @return array{state: string, on: bool, label: string, pill: string, switch_line: string, why: ?string}
     */
    public static function row(WhatsAppNumber $number, Agent $agent): array
    {
        $state = self::state($number, $agent);

        return [
            'state' => $state,
            'on' => $number->isOn(),
            'label' => self::say('state.'.$state, $agent),
            'pill' => self::pill($state),
            // The cost while it answers; that it is off; or that it is on but held back (the band
            // under it says why).
            'switch_line' => self::stateLine(match ($state) {
                'off', 'answering' => $state,
                default => 'on_held',
            }, $agent),
            'why' => in_array($state, ['answering', 'off', 'pin'], true) ? null : self::stateLine($state, $agent),
        ];
    }

    /** The line under a number's switch, for where it stands (state()). */
    public static function stateLine(string $state, Agent $agent): string
    {
        return self::say('state_line.'.$state, $agent, [
            'credits' => number_format(AgentChats::creditsPerReply($agent)),
            // The button's name stays on one line.
            'button' => str_replace(' ', "\u{00A0}", (string) __($state === 'paused' ? 'agents.live_resume' : 'agents.live_go')),
        ]);
    }

    /**
     * What to say once a number is connected: that the agent answers on it now, or, when it
     * cannot yet (not live, no credits…), that it is connected and the row says why.
     */
    public static function connectedLine(WhatsAppNumber $number, Agent $agent): string
    {
        return self::say(self::state($number, $agent) === 'answering' ? 'connected' : 'connected_held', $agent, ['number' => $number->labelInText()]);
    }

    /** How long the agent stays quiet after the business writes ("12 hours", «12 ساعة», «ساعتين»). */
    public static function hours(): string
    {
        $hours = WhatsAppAccess::pauseHours();

        return trans_choice('agents.whatsapp.hours', $hours, ['count' => $hours]);
    }

    /**
     * A time in the business's own time zone (AgentInstructions::timezone), in the page's
     * language: "8:40 pm" today, "Tue 8:40 pm" (Arabic «الثلاثاء») within the week, else with
     * its date ("3 Dec, 8:40 pm").
     */
    public static function when(?\DateTimeInterface $at, Agent $agent): string
    {
        if ($at === null) {
            return '';
        }
        $zone = AgentInstructions::timezone($agent);
        $at = Carbon::instance($at)->setTimezone($zone)->locale(app()->getLocale());
        $now = Carbon::now($zone);
        $arabic = app()->getLocale() === 'ar';
        if ($at->isSameDay($now)) {
            return $at->translatedFormat('g:i a');
        }
        if (abs($now->copy()->startOfDay()->diffInDays($at->copy()->startOfDay())) < 6) {
            return $at->translatedFormat(($arabic ? 'l' : 'D').' g:i a');
        }

        return $at->translatedFormat($arabic ? 'j F، g:i a' : 'j M, g:i a');
    }

    /** One of the agents.whatsapp lines, about the agent: in its voice's form (an Arabic line for a woman's voice says "she"). */
    public static function say(string $key, Agent $agent, array $replace = []): string
    {
        return Gendered::line('agents.whatsapp.'.$key, self::female($agent), ['name' => $agent->name] + $replace);
    }

    /**
     * The page's small pictures for WhatsApp: its mark (a filled glyph), and the line icons beside
     * "How it works", a photo the agent cannot see, and the customer.
     */
    public static function icon(string $name): string
    {
        return match ($name) {
            'whatsapp' => '<svg class="ag-wa-glyph" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51l-.57-.01c-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 005.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 00-3.48-8.413z"/></svg>',
            'book' => '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M4 5.5A2.5 2.5 0 0 1 6.5 3H20v15H6.5A2.5 2.5 0 0 0 4 20.5z"/><path d="M4 20.5A2.5 2.5 0 0 1 6.5 18H20v3H6.5"/></svg>',
            'reply' => '<svg class="ag-wa-flip" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M9.5 14.5l-5-5 5-5"/><path d="M4.5 9.5h10a5 5 0 0 1 0 10H12"/></svg>',
            'person' => '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="8" r="3.6"/><path d="M4.8 20a7.2 7.2 0 0 1 14.4 0"/></svg>',
            'image' => '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><rect x="3.5" y="4.5" width="17" height="15" rx="2.5"/><circle cx="9" cy="10" r="1.6"/><path d="M20.5 15.5l-4.5-4.5-8.5 8.5"/></svg>',
            'voice' => '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 3a3 3 0 0 0-3 3v6a3 3 0 0 0 6 0V6a3 3 0 0 0-3-3z"/><path d="M19 11a7 7 0 0 1-14 0M12 18v3"/></svg>',
            'file' => '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/></svg>',
            'pin' => '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 21s-6.5-5.6-6.5-11A6.5 6.5 0 0 1 18.5 10c0 5.4-6.5 11-6.5 11z"/><circle cx="12" cy="10" r="2.3"/></svg>',
            'chat' => '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M20 12a7.5 7.5 0 0 1-11 6.6L4 20l1.4-4.4A7.5 7.5 0 1 1 20 12z"/></svg>',
            'lock' => '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><rect x="4.5" y="10.5" width="15" height="10" rx="2.5"/><path d="M8 10.5V8a4 4 0 0 1 8 0v2.5"/></svg>',
            'go' => '<svg class="is-go" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M9 6l6 6-6 6"/></svg>',
            default => '',
        };
    }

    /** The picture for a message that is not words alone, by its kind. */
    public static function kindIcon(string $type): string
    {
        return self::icon(match ($type) {
            'image', 'video', 'sticker' => 'image',
            'audio', 'voice' => 'voice',
            'location' => 'pin',
            'document' => 'file',
            'contacts' => 'person',
            default => 'chat',
        });
    }

    /** Whether the agent speaks with a woman's voice (looked up once for each agent the request holds). */
    public static function female(Agent $agent): bool
    {
        if (! $agent->speaker_id) {
            return false;
        }
        static $seen = null;
        $seen ??= new \WeakMap;
        $known = $seen[$agent] ?? null;
        if ($known === null || $known[0] !== $agent->speaker_id.'|'.$agent->language) {
            $known = [$agent->speaker_id.'|'.$agent->language,
                (AgentVoices::find((string) $agent->speaker_id, (string) $agent->language, false)['gender'] ?? null) === 'female'];
            $seen[$agent] = $known;
        }

        return $known[1];
    }
}
