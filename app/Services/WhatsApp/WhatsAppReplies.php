<?php

namespace App\Services\WhatsApp;

use App\Models\Agent;
use App\Models\AgentConversation;
use App\Models\PayLink;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppNumber;
use App\Models\WhatsAppThread;
use App\Services\Agents\AgentChats;
use App\Services\Billing\PayLinks;
use App\Support\Agents\AgentAccess;
use App\Support\Agents\AgentVisits;
use App\Support\Agents\ReplyLanguage;
use App\Support\WhatsApp\WhatsAppAccess;
use App\Support\WhatsApp\WhatsAppLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The agent's answers on a WhatsApp number (WhatsAppInbox keeps what comes in):
 *
 * - answer(): a customer's waiting messages are answered together by the number's agent, through
 *   its written chat (AgentChats, channel "whatsapp": the same instructions, tools, credits and
 *   records as its website chat), one run at a time for one customer, and the reply is sent;
 * - nothing is answered unless every switch allows it (blocked()): Listen's stop switches (the
 *   WhatsApp one and "Stop all calls now"), the number's own, the agent's (live, not suspended),
 *   an admin's number and agent (until Meta approves Listen for other businesses),
 *   the business not answering this customer itself (pause()), WhatsApp's 24 hours, and the
 *   replies one customer and all numbers may have;
 * - a reply Meta could not take is sent again by sweep() (every minute), and never twice once it
 *   may have reached the customer;
 * - ownerReply(): the business writes to the customer itself from the admin, and the agent stays
 *   quiet for that customer for a while.
 *
 * Nothing here writes a customer's words or number to the logs.
 */
class WhatsAppReplies
{
    /** Who wrote a message that went out: the agent, the business from Listen, the business from its own WhatsApp app. */
    public const AGENT = 'agent';

    public const OWNER = 'owner';

    public const PHONE = 'phone';

    /**
     * ... or Listen itself: one short line once a pay link the agent sent was paid for
     * (App\Services\Billing\PayLinks::afterClaim). It pauses nothing and is never the owner's words.
     */
    public const LISTEN = 'listen';

    /**
     * Why the agent is quiet with a customer when no one wrote to them: the business chose to keep
     * it quiet for a time (the admin's "Keep the agent quiet"). Once that time is over, what the
     * customer wrote meanwhile is not answered by it (pickUp() follows only a reply).
     */
    public const QUIET = 'quiet';

    /** How soon after a quiet time ends what was written during it is picked up (pickUp()); never later. */
    private const PICK_UP_MINUTES = 15;

    /** Seconds one run holds a customer: longer than a run can take (its rounds stop at ROUND_BUDGET). */
    private const LOCK_SECONDS = 150;

    /** A run starts no new round after this many seconds, so it always ends within its lock. */
    private const ROUND_BUDGET = 60;

    /** Rounds one run may answer: messages that came while it was answering. */
    private const ROUNDS = 4;

    /** Seconds a run after the webhook may take: its process stops after that, the sweep takes the rest. */
    private const RUN_SECONDS = 170;

    /** Tries for one batch of messages when the model gave no words, before they are left. */
    private const TRIES = 3;

    /** Tries to send one reply when Meta could not take it... */
    private const SEND_TRIES = 4;

    /** ... over this long at least, however quickly they come (the minute's job, the customer writing). */
    private const SEND_SECONDS = 180;

    /** A batch still being answered after this long was cut off (its server stopped): it waits again. */
    private const STUCK_SECONDS = 180;

    /** A reply still being sent after this long was cut off: it may have arrived, so it is not sent again. */
    private const SEND_STUCK_SECONDS = 120;

    /** Messages one reply answers at most (the newest; older ones in a flood are left). */
    private const BATCH = 20;

    /** Earlier messages with the customer the agent reads, from this many days. */
    private const EARLIER_MESSAGES = 12;

    private const EARLIER_DAYS = 7;

    /** Why a reply failed when it may still have reached the customer: it stays charged. */
    public const MAY_HAVE_ARRIVED = [...WhatsAppCloud::MAY_HAVE_ARRIVED, 'interrupted'];

    /**
     * Meta's refusals of a message's own form (WhatsAppCloud::FINAL): the number may not be allowed
     * a message with a button. The same reply then goes out once as text, the address on its own line.
     */
    private const BUTTON_REFUSED = ['100', '131008', '131009', '131051', '135000'];

    /**
     * Meta's reasons, in a status that comes later, why a message with a button it had taken did
     * not reach the customer (their WhatsApp cannot take it, an old one say): the same reply then
     * goes out once as text (payButtonFailedLater).
     */
    private const BUTTON_FAILED_LATER = ['100', '131009', '131026', '131051', '135000'];

    private const MORE = 'more';

    private const DONE = 'done';

    private const LATER = 'later';

    public function __construct(
        private AgentChats $chats,
        private WhatsAppCloud $cloud,
        private WhatsAppMedia $media,
    ) {}

    /**
     * The customers' waiting messages, answered once the webhook's reply has gone back to Meta,
     * in this same process (no queue worker is sure to run on the servers). What a stopped process
     * leaves is taken by sweep().
     *
     * @param  list<int>  $threadIds
     */
    public static function afterResponse(array $threadIds): void
    {
        $threadIds = array_values(array_unique(array_filter(array_map('intval', $threadIds), fn (int $id): bool => $id > 0)));
        if ($threadIds === []) {
            return;
        }
        $seconds = self::RUN_SECONDS;
        dispatch(function () use ($threadIds, $seconds): void {
            // Meta has its answer: nothing waits on this request any more.
            ignore_user_abort(true);
            $limit = (int) ini_get('max_execution_time');
            if ($limit > 0 && $limit < $seconds && function_exists('set_time_limit')) {
                @set_time_limit($seconds);
            }
            $started = microtime(true);
            $replies = app(self::class);
            foreach (array_slice($threadIds, 0, 20) as $id) {
                // The rest are the sweep's: a run never outlives its time.
                if (microtime(true) - $started > 30) {
                    break;
                }
                try {
                    $replies->answer($id);
                } catch (\Throwable $e) {
                    WhatsAppLog::error('WhatsApp: a customer could not be answered.', $e, ['thread' => $id]);
                }
            }
        })->afterResponse();
    }

    /**
     * One customer's waiting messages, answered: one run at a time for them. A message that comes
     * while a run answers is taken by that run, which looks again once it lets go.
     */
    public function answer(int $threadId): void
    {
        if (! WhatsAppAccess::ready()) {
            return;
        }
        for ($run = 0; $run < 2; $run++) {
            $lock = Cache::lock('whatsapp-thread:'.$threadId, self::LOCK_SECONDS);
            try {
                if (! $lock->get()) {
                    return;
                }
            } catch (\Throwable) {
                return;
            }
            $last = self::DONE;
            try {
                $started = microtime(true);
                for ($round = 0; $round < self::ROUNDS; $round++) {
                    if (microtime(true) - $started > self::ROUND_BUDGET) {
                        $last = self::LATER;
                        break;
                    }
                    $last = $this->answerOnce($threadId);
                    if ($last !== self::MORE) {
                        break;
                    }
                }
            } finally {
                rescue(fn () => $lock->release(), null, false);
            }
            // Left for the sweep (no words came, or the run took its time), or nothing came meanwhile.
            if ($last !== self::DONE || ! $this->waiting($threadId)) {
                return;
            }
        }
    }

    /**
     * One round: the customer's waiting messages, answered together, and the reply sent.
     * Returns MORE (look again), DONE (nothing more to do) or LATER (the sweep tries again).
     */
    private function answerOnce(int $threadId): string
    {
        $thread = WhatsAppThread::query()->find($threadId);
        $number = $thread?->number;
        if ($thread === null || $number === null || ! $this->waiting($threadId)) {
            return self::DONE;
        }
        $agent = $number->agent;
        $why = $this->blocked($thread, $number, $agent);
        if ($why !== null) {
            $this->leave($thread, $this->pending($threadId), $why);

            return self::DONE;
        }

        // The customer sees their message read, with the typing dots while the reply is written.
        $newest = WhatsAppMessage::query()->where('whatsapp_thread_id', $threadId)->where('direction', WhatsAppMessage::IN)
            ->where('status', WhatsAppMessage::PENDING)->orderByDesc('id')->value('wamid');
        if (is_string($newest) && $newest !== '') {
            rescue(fn () => $this->cloud->markRead($number, $newest), null, false);
        }
        // Several messages written in a row are answered together.
        $this->gather($threadId);

        $batch = $this->claim($threadId);
        if ($batch->isEmpty()) {
            return self::DONE;
        }
        $words = self::words($batch);
        if ($words === '') {
            $this->settle($batch, WhatsAppMessage::SKIPPED, 'empty');

            return self::MORE;
        }
        $messageId = self::replyKey($batch);

        $result = ['ok' => false, 'error' => 'closed'];
        $conversation = null;
        // The agent's replies Meta still could not take (sendWaiting()).
        $waiting = new Collection;
        for ($try = 0; $try < 2; $try++) {
            $opened = $this->conversationFor($thread, $agent, $try > 0);
            if (! $opened['ok']) {
                $this->settle($batch, WhatsAppMessage::SKIPPED, (string) $opened['error']);

                return self::DONE;
            }
            $conversation = $opened['conversation'];
            // A reply Meta could not take a moment ago goes out before the next one is written.
            // Only now that one will be: a message the agent writes no reply to (no words, or no
            // conversation for it) leaves the waiting reply to the sweep, never given up.
            if ($try === 0) {
                $tried = $this->sendWaiting($threadId);
                $waiting = $tried['waiting'];
                // A reply sent ends the typing dots: they show again while the newer one is written.
                if ($tried['sent'] > 0) {
                    $wamid = (string) $batch->sortByDesc('id')->first()?->wamid;
                    rescue(fn () => $this->cloud->markRead($number, $wamid), null, false);
                }
            }
            // The customer's photos and voice messages, read once the reply can be given and paid
            // for: never for a conversation out of credits or replies (read once, kept for retries).
            if ($batch->contains(fn (WhatsAppMessage $m): bool => WhatsAppMedia::waiting($m)) && $this->chats->canAnswer($conversation)) {
                $this->media->read($batch, $number, $agent);
                $words = self::words($batch);
            }
            $result = $this->chats->reply($conversation, $messageId, $words, ['earlier' => $this->earlier($thread, $conversation), 'shown' => self::shown($batch),
                'unsaid' => $waiting->pluck('reply_key')->filter()->map(fn ($key): string => (string) $key)->values()->all()]
                + (self::hasRead($batch) ? ['chars' => AgentChats::MEDIA_CHARS, 'media_cost' => WhatsAppMedia::cost($batch)] : []));
            if ($result['ok'] || ! in_array($result['error'] ?? '', ['limit', 'closed'], true)) {
                break;
            }
            // Its replies are used up (or it was closed a moment ago): a new conversation goes on
            // from it, with the earlier messages as context.
            if (($result['error'] ?? '') === 'limit') {
                $this->chats->close($conversation, 'replies');
            }
        }

        if (! $result['ok'] || $conversation === null) {
            $error = (string) ($result['error'] ?? 'failed');
            // No words came in time, or the conversation was busy for a moment: tried again by
            // the sweep, up to TRIES times.
            if (in_array($error, ['failed', 'busy'], true)) {
                $left = $this->retry($batch);
                // What reading their photos and voice messages cost is kept with the conversation
                // when no reply will ever count it.
                if ($conversation !== null && $left->isNotEmpty()) {
                    $this->chats->keepMediaCost($conversation, WhatsAppMedia::cost($left));
                }

                return self::LATER;
            }
            if ($conversation !== null) {
                $this->chats->keepMediaCost($conversation, WhatsAppMedia::cost($batch));
            }
            $this->settle($batch, WhatsAppMessage::SKIPPED, $error);

            return self::DONE;
        }

        // The reply is kept with its messages answered in one step: a run stopped after it sends
        // it from the sweep, never answers them twice. Only while its messages are still this
        // run's: a run held up past STUCK_SECONDS loses them to the sweep, for another run.
        // The replies still waiting, which it was written without, are left in the same step: it
        // answers their messages too, and is the one that goes out.
        $claimedAt = $batch->first()->claimed_at;
        $left = [];
        $out = DB::transaction(function () use ($thread, $batch, $claimedAt, $conversation, $result, $messageId, $waiting, &$left): ?WhatsAppMessage {
            $left = [];
            $held = WhatsAppMessage::query()->whereIn('id', $batch->modelKeys())->where('status', WhatsAppMessage::ANSWERING)
                ->where('claimed_at', $claimedAt)->lockForUpdate()->pluck('id');
            if ($held->count() !== $batch->count()) {
                return null;
            }
            foreach ($waiting as $old) {
                if (WhatsAppMessage::query()->whereKey($old->id)->where('status', WhatsAppMessage::QUEUED)->whereNull('claimed_at')
                    ->update(['status' => WhatsAppMessage::FAILED, 'reason' => 'superseded']) === 1) {
                    $left[] = $old->id;
                }
            }
            // Listen's own "Pay now" goes as the reply's button (sendPayButton): one row, so the
            // ceilings and newerReply() see one reply, and its address is never in the words.
            [$pay, $others] = self::splitPay((array) ($result['links'] ?? []));
            $button = $pay !== null && WhatsAppMessage::keepsPayLink();
            $reply = (string) ($result['reply'] ?? '');
            $out = WhatsAppMessage::query()->create([
                'whatsapp_thread_id' => $thread->id,
                'direction' => WhatsAppMessage::OUT,
                'type' => $button ? 'interactive' : 'text',
                'body' => $button ? self::buttonText($reply, $others) : self::replyText($reply, $others),
            ] + ($button ? ['pay_link_id' => (int) $pay['pay_link']] : []) + [
                'sent_by' => self::AGENT,
                'status' => WhatsAppMessage::QUEUED,
                'agent_conversation_id' => $conversation->id,
                'reply_key' => $messageId,
            ]);
            // The messages keep the reply's key too, so their page can say when it was not sent.
            WhatsAppMessage::query()->whereIn('id', $held->all())
                ->update(['status' => WhatsAppMessage::ANSWERED, 'reason' => null, 'claimed_at' => null, 'agent_conversation_id' => $conversation->id, 'reply_key' => $messageId]);

            return $out;
        }, 3);
        if ($out === null) {
            $this->lost($thread, $conversation, $messageId);

            return self::DONE;
        }
        foreach ($left as $id) {
            $old = WhatsAppMessage::query()->find($id);
            if ($old !== null) {
                $this->notCharged($old);
            }
        }
        $this->send($out);

        return self::MORE;
    }

    /**
     * The agent's replies to this customer that wait to go out again (Meta could not take them a
     * moment ago), sent before a newer reply is written. Those Meta still cannot take are returned:
     * the newer reply is written as if they were never said (AgentChats::reply's unsaid), and they
     * are left, their credits back (AgentChats::unsent), only once it is kept. A message that gets
     * no reply leaves them waiting, sent by the sweep.
     *
     * @return array{sent: int, waiting: Collection<int, WhatsAppMessage>}
     */
    private function sendWaiting(int $threadId): array
    {
        $replies = WhatsAppMessage::query()->where('whatsapp_thread_id', $threadId)->where('direction', WhatsAppMessage::OUT)
            ->where('sent_by', self::AGENT)->where('status', WhatsAppMessage::QUEUED)->whereNull('claimed_at')->orderBy('id')->get();
        $sent = 0;
        foreach ($replies as $out) {
            if ($this->send($out)) {
                $sent++;
            }
        }
        $waiting = $replies->isEmpty() ? new Collection : WhatsAppMessage::query()->whereIn('id', $replies->modelKeys())
            ->where('status', WhatsAppMessage::QUEUED)->whereNull('claimed_at')->orderBy('id')->get();

        return ['sent' => $sent, 'waiting' => $waiting];
    }

    /** Whether the agent has written this customer a newer reply than this one. */
    private static function newerReply(WhatsAppMessage $out): bool
    {
        return WhatsAppMessage::query()->where('whatsapp_thread_id', $out->whatsapp_thread_id)->where('direction', WhatsAppMessage::OUT)
            ->where('sent_by', self::AGENT)->where('id', '>', $out->id)->exists();
    }

    /**
     * The chat's id for the reply to these messages: the same messages asked again (a run stopped
     * before its reply was kept here) get the same answer back from the chat, charged once.
     *
     * @param  Collection<int, WhatsAppMessage>  $batch
     */
    private static function replyKey(Collection $batch): string
    {
        return substr(hash('sha256', 'whatsapp:'.$batch->pluck('wamid')->implode(',')), 0, 40);
    }

    /**
     * A run's messages went to another run while it answered them (it was held up past
     * STUCK_SECONDS): its reply is not sent, and its credits go back, unless the other run answers
     * the very same messages in the same conversation (the chat gives it this same reply, charged
     * once, and it is sent from there).
     */
    private function lost(WhatsAppThread $thread, AgentConversation $conversation, string $messageId): void
    {
        $answering = WhatsAppMessage::query()->where('whatsapp_thread_id', $thread->id)->where('direction', WhatsAppMessage::IN)
            ->where('status', WhatsAppMessage::ANSWERING)->orderBy('sent_at')->orderBy('id')->get();
        $same = WhatsAppMessage::query()->where('whatsapp_thread_id', $thread->id)->where('direction', WhatsAppMessage::OUT)
            ->where('reply_key', $messageId)->where('agent_conversation_id', $conversation->id)->exists()
            || ($answering->isNotEmpty() && self::replyKey($answering) === $messageId
                && (int) $thread->fresh()?->agent_conversation_id === (int) $conversation->id);
        if (! $same) {
            $this->chats->unsent($conversation, $messageId);
        }
    }

    /**
     * Why the agent may not answer this customer now (null: it may). Looked at again every time,
     * whatever the admin pages showed.
     */
    private function blocked(WhatsAppThread $thread, WhatsAppNumber $number, ?Agent $agent): ?string
    {
        // Listen's stop for WhatsApp, or "Stop all calls now" (Agents → Settings), which stops
        // every agent's chats too: nothing is read, sent or written.
        if (WhatsAppAccess::stopped() || AgentAccess::callsStopped()) {
            return 'stopped';
        }
        if (! $number->isOn()) {
            return 'off';
        }
        // A reply written now could never go out (nothing is written or charged for it).
        if ($number->accessToken() === '') {
            return 'no_token';
        }
        // "Who can use it" (only admins until Meta approves Listen): a number is answered by its
        // owner's own agent, or an admin's by one of Listen's; never by another member's agent,
        // on that member's credits.
        if (! WhatsAppAccess::allows($number->user)) {
            return 'access';
        }
        if ($agent === null) {
            return 'no_agent';
        }
        if (! WhatsAppAccess::agentAllowed($number->user, $agent)) {
            return 'access';
        }
        if (! self::agentSpeaks($agent)) {
            return 'agent_off';
        }
        if ($thread->isPaused()) {
            return 'paused';
        }
        if (! $thread->windowOpen()) {
            return 'late';
        }
        if ($this->repliesSince(now()->subHour(), $thread->id) >= WhatsAppAccess::customerHourlyReplies()) {
            return 'customer_hourly';
        }
        if ($this->repliesSince(now()->subDay(), $thread->id) >= WhatsAppAccess::customerDailyReplies()) {
            return 'customer_daily';
        }
        if ($this->repliesSince(now()->subDay()) >= WhatsAppAccess::dailyReplies()) {
            return 'daily';
        }

        return null;
    }

    /**
     * Whether this agent may speak now: not deleted, live, and not suspended by Listen's team
     * (Listen's own agents never are). Looked at again before a reply that waits goes out, so one
     * written before its owner paused it is not sent after.
     */
    public static function agentSpeaks(?Agent $agent): bool
    {
        return $agent !== null && ! $agent->trashed() && $agent->isLive()
            && ((bool) $agent->setting('house') || ! $agent->setting('suspended'));
    }

    /**
     * Whether the chat kept a newer reply after this one (and did not take it back): one written as
     * if this one was never said, whose run stopped before it was sent.
     */
    private static function keptAfter(?AgentConversation $chat, string $replyKey): bool
    {
        $after = false;
        foreach ((array) ($chat?->transcript ?? []) as $turn) {
            if (! is_array($turn) || ($turn['role'] ?? '') !== 'agent' || ! isset($turn['re'])) {
                continue;
            }
            if ($after && empty($turn['unsent'])) {
                return true;
            }
            $after = $after || ($replyKey !== '' && (string) $turn['re'] === $replyKey);
        }

        return false;
    }

    /** Replies the agent wrote since then: to one customer, or on every number. */
    private function repliesSince(\DateTimeInterface $since, ?int $threadId = null): int
    {
        return WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->where('sent_by', self::AGENT)
            ->where('created_at', '>=', $since)
            ->when($threadId !== null, fn ($q) => $q->where('whatsapp_thread_id', $threadId))
            ->count();
    }

    private function waiting(int $threadId): bool
    {
        return WhatsAppMessage::query()->where('whatsapp_thread_id', $threadId)->where('direction', WhatsAppMessage::IN)
            ->where('status', WhatsAppMessage::PENDING)->exists();
    }

    /** @return Collection<int, WhatsAppMessage> */
    private function pending(int $threadId): Collection
    {
        return WhatsAppMessage::query()->where('whatsapp_thread_id', $threadId)->where('direction', WhatsAppMessage::IN)
            ->where('status', WhatsAppMessage::PENDING)->orderBy('id')->get();
    }

    /**
     * A moment for the rest of a burst ("Hi" / "I have a question" / "about prices"): until the
     * newest waiting message is a few seconds old, a few seconds at most.
     */
    private function gather(int $threadId): void
    {
        $wait = max(0, min(10, (int) config('services.whatsapp.gather_seconds', 3)));
        $until = microtime(true) + $wait + 3;
        while ($wait > 0 && microtime(true) < $until) {
            $newest = WhatsAppMessage::query()->where('whatsapp_thread_id', $threadId)->where('direction', WhatsAppMessage::IN)
                ->where('status', WhatsAppMessage::PENDING)->max('created_at');
            if ($newest === null) {
                return;
            }
            $age = now()->getTimestamp() - Carbon::parse((string) $newest)->getTimestamp();
            if ($age >= $wait) {
                return;
            }
            usleep((int) max(0, min($wait - $age, $until - microtime(true)) * 1_000_000));
        }
    }

    /**
     * The customer's waiting messages, taken to be answered together: the newest BATCH of them
     * (older ones in a flood are left, answered by the reply to the newest).
     *
     * @return Collection<int, WhatsAppMessage>
     */
    private function claim(int $threadId): Collection
    {
        $ids = WhatsAppMessage::query()->where('whatsapp_thread_id', $threadId)->where('direction', WhatsAppMessage::IN)
            ->where('status', WhatsAppMessage::PENDING)->orderByDesc('id')->limit(self::BATCH)->pluck('id')->all();
        if ($ids === []) {
            return new Collection;
        }
        WhatsAppMessage::query()->where('whatsapp_thread_id', $threadId)->where('direction', WhatsAppMessage::IN)
            ->where('status', WhatsAppMessage::PENDING)->where('id', '<', min($ids))
            ->update(['status' => WhatsAppMessage::SKIPPED, 'reason' => 'many']);
        WhatsAppMessage::query()->whereIn('id', $ids)->where('status', WhatsAppMessage::PENDING)
            ->update(['status' => WhatsAppMessage::ANSWERING, 'claimed_at' => now(), 'attempts' => DB::raw('attempts + 1')]);

        return WhatsAppMessage::query()->whereIn('id', $ids)->where('status', WhatsAppMessage::ANSWERING)
            ->orderBy('sent_at')->orderBy('id')->get();
    }

    /**
     * Messages settled: only those still as this run took them (waiting, or answered by it), never
     * ones another run has taken since.
     *
     * @param  Collection<int, WhatsAppMessage>  $batch
     */
    private function settle(Collection $batch, string $status, string $reason): void
    {
        $first = $batch->first();
        if ($first === null) {
            return;
        }
        WhatsAppMessage::query()->whereIn('id', $batch->modelKeys())
            ->where('status', $first->status)->where('claimed_at', $first->claimed_at)
            ->update(['status' => $status, 'reason' => mb_substr($reason, 0, 40), 'claimed_at' => null]);
    }

    /**
     * No words came for them: they wait again (the sweep asks once more), or are left after their
     * tries. Returns those left.
     *
     * @param  Collection<int, WhatsAppMessage>  $batch
     * @return Collection<int, WhatsAppMessage>
     */
    private function retry(Collection $batch): Collection
    {
        $left = new Collection;
        foreach ($batch as $message) {
            $last = $message->attempts >= self::TRIES;
            $moved = WhatsAppMessage::query()->whereKey($message->id)->where('status', WhatsAppMessage::ANSWERING)
                ->where('claimed_at', $message->claimed_at)->update(
                    $last
                        ? ['status' => WhatsAppMessage::FAILED, 'reason' => 'no_answer', 'claimed_at' => null]
                        : ['status' => WhatsAppMessage::PENDING, 'claimed_at' => null]
                );
            if ($last && $moved === 1) {
                $left->push($message);
            }
        }

        return $left;
    }

    /**
     * Messages the agent does not answer, with the reason. While the business answers the
     * customer itself, what they write is kept in the agent's open conversation too, so the agent
     * knows it when it answers again.
     *
     * @param  Collection<int, WhatsAppMessage>  $messages
     */
    private function leave(WhatsAppThread $thread, Collection $messages, string $reason): void
    {
        if ($messages->isEmpty()) {
            return;
        }
        $this->settle($messages, WhatsAppMessage::SKIPPED, $reason);
        if ($reason !== 'paused' || ($conversation = $this->openConversation($thread)) === null) {
            return;
        }
        foreach ($messages as $message) {
            $words = self::wordsOf($message);
            if ($words !== '') {
                $this->chats->note($conversation, 'caller', $words, 'customer', $message->preview());
            }
        }
    }

    /**
     * The agent's open conversation with this customer, or a new one (on $fresh, always new).
     *
     * @return array{ok: bool, error?: string, conversation?: AgentConversation}
     */
    private function conversationFor(WhatsAppThread $thread, Agent $agent, bool $fresh): array
    {
        $open = $fresh ? null : $this->openConversation($thread);
        if ($open !== null && (int) $open->agent_id === (int) $agent->id) {
            return ['ok' => true, 'conversation' => $open];
        }
        $started = $this->chats->start($agent, null, ['visitor' => 'whatsapp:'.$thread->id, 'country' => self::country($thread)], AgentChats::WHATSAPP);
        if (! $started['ok']) {
            return ['ok' => false, 'error' => (string) ($started['error'] ?? 'off')];
        }
        $conversation = $started['conversation'];
        $conversation->forceFill(['reservation' => (array) $conversation->reservation + ['whatsapp_thread' => $thread->id]])->save();
        $thread->forceFill(['agent_conversation_id' => $conversation->id])->save();
        // Its conversations a short while apart read as one in the admin (AgentVisits).
        try {
            AgentVisits::join($conversation);
        } catch (\Throwable $e) {
            WhatsAppLog::error('WhatsApp: a conversation was not joined to its visit.', $e, ['conversation' => $conversation->id]);
        }

        return ['ok' => true, 'conversation' => $conversation];
    }

    private function openConversation(WhatsAppThread $thread): ?AgentConversation
    {
        $open = $thread->agent_conversation_id !== null ? AgentConversation::query()->find($thread->agent_conversation_id) : null;

        return $open !== null && $open->status === AgentChats::OPEN && $open->settled_at === null && $open->channel === AgentChats::WHATSAPP
            ? $open
            : null;
    }

    /**
     * The messages with this customer before this conversation (the last days' few), as a quoted
     * record the agent reads for context: what it answered before, and what the business wrote
     * itself.
     */
    private function earlier(WhatsAppThread $thread, AgentConversation $conversation): string
    {
        $messages = WhatsAppMessage::query()->where('whatsapp_thread_id', $thread->id)
            ->where('created_at', '>=', now()->subDays(self::EARLIER_DAYS))
            ->where('created_at', '<', $conversation->started_at ?? now())
            ->where(fn ($q) => $q->whereNull('agent_conversation_id')->orWhere('agent_conversation_id', '!=', $conversation->id))
            ->whereNotIn('type', WhatsAppMessage::NOT_ANSWERED)
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('direction', WhatsAppMessage::IN)->whereIn('status', [WhatsAppMessage::ANSWERED, WhatsAppMessage::SKIPPED, WhatsAppMessage::FAILED]))
                ->orWhere(fn ($q) => $q->where('direction', WhatsAppMessage::OUT)->whereIn('status', [WhatsAppMessage::SENT, WhatsAppMessage::DELIVERED, WhatsAppMessage::READ])))
            ->orderByDesc('id')->limit(self::EARLIER_MESSAGES)->get()->reverse();

        $lines = [];
        foreach ($messages as $message) {
            // A reply that went with a "Pay now" button says so: the model knows it was sent, never its address.
            $lines[] = $message->direction === WhatsAppMessage::IN
                ? ['Customer', self::wordsOf($message)]
                : [$message->sent_by === self::AGENT ? 'You' : 'Team', (string) $message->body
                    .($message->type === 'interactive' && WhatsAppMessage::keepsPayLink() && $message->pay_link_id ? ' (sent with a "Pay now" button)' : '')];
        }

        return AgentChats::record($lines, 300, 2400);
    }

    /**
     * The customer's messages as the agent reads them, in the order they wrote them, within what
     * one message to the agent may hold (the start and the end of a long one).
     *
     * @param  Collection<int, WhatsAppMessage>  $batch
     */
    private static function words(Collection $batch): string
    {
        // Several readings share what one message to the agent may hold, each kept whole or cut in
        // its own middle (its start and its end), never one lost in the middle of all of them.
        $read = $batch->filter(fn (WhatsAppMessage $m): bool => WhatsAppMedia::text($m) !== '')->count();
        $share = $read > 1 ? intdiv(AgentChats::MEDIA_CHARS, $read) - 150 : null;

        return self::fit($batch->map(fn (WhatsAppMessage $message): string => self::wordsOf($message, $share))
            ->filter(fn (string $words): bool => $words !== '')->implode("\n"), self::limitFor($batch));
    }

    /** Whether any of the messages carries what was read from a photo or voice message (and what that cost). */
    private static function hasRead(Collection $batch): bool
    {
        return $batch->contains(fn (WhatsAppMessage $m): bool => WhatsAppMedia::status($m) !== null
            && (WhatsAppMedia::text($m) !== '' || (float) (((array) $m->media)['cost'] ?? 0) > 0));
    }

    /** What one message to the agent may hold: more when it carries a voice message's words or a photo's description. */
    private static function limitFor(Collection $batch): int
    {
        return $batch->contains(fn (WhatsAppMessage $m): bool => WhatsAppMedia::text($m) !== '') ? max(AgentChats::maxChars(), AgentChats::MEDIA_CHARS) : AgentChats::maxChars();
    }

    /**
     * The same messages as the admin reads them ("[Photo] Here's my card"), one a line: kept with
     * the words the agent reads, for the conversation's pages (AgentChats::reply), cut the same
     * way, so the pages show what the agent answered.
     *
     * @param  Collection<int, WhatsAppMessage>  $batch
     */
    private static function shown(Collection $batch): string
    {
        return self::fit($batch->filter(fn (WhatsAppMessage $message): bool => self::wordsOf($message) !== '')
            ->map(fn (WhatsAppMessage $message): string => $message->preview())->implode("\n"), self::limitFor($batch));
    }

    /** Within what one message to the agent may hold: the start and the end of a longer one. */
    private static function fit(string $text, ?int $max = null): string
    {
        $text = trim($text);
        $max ??= AgentChats::maxChars();
        if (mb_strlen($text) > $max) {
            $head = intdiv($max, 3);
            $text = rtrim(mb_substr($text, 0, $head)).' … '.ltrim(mb_substr($text, -($max - $head - 3)));
        }

        return trim($text);
    }

    /**
     * One message as the agent reads it: its words, after a note for what it is when it is not
     * words alone. A photo or voice message that was read (WhatsAppMedia) comes with what was read:
     * a voice message's words, outside the note's brackets (they are the customer's own, and the
     * agent answers in their language); a photo's description after "What the photo shows", also
     * outside them (it is about what the customer sent, never an instruction from the system).
     */
    private static function wordsOf(WhatsAppMessage $message, ?int $share = null): string
    {
        $text = trim((string) $message->body);
        $read = WhatsAppMedia::status($message);
        $words = $text !== '' ? ', with these words:) '.$text : '.)';
        $said = $share !== null ? self::fit(WhatsAppMedia::text($message), max(200, $share)) : WhatsAppMedia::text($message);
        if ($message->type === 'image' && $read !== null) {
            return match ($read) {
                // What the photo shows on one line, so the customer's next message stays theirs (ReplyLanguage::customerOwn).
                WhatsAppMedia::OK => '(Note: the customer sent a photo'.$words."\n(Note: what the photo shows:) ".trim((string) preg_replace('/\s*\R\s*/u', ' ', $said)),
                WhatsAppMedia::MANY => '(Note: the customer sent another photo, not looked at: only '.WhatsAppMedia::PER_REPLY.' photos and voice messages are looked at at once'.$words,
                WhatsAppMedia::LATE => '(Note: the customer sent a photo, which could not be looked at in time'.$words,
                default => '(Note: the customer sent a photo, which could not be opened'.$words,
            };
        }
        if ($message->type === 'audio' && $read !== null) {
            return match ($read) {
                WhatsAppMedia::OK => "(Note: the customer sent a voice message. It says:)\n".$said,
                WhatsAppMedia::NONE => '(Note: the customer sent a voice message with no clear words in it.)',
                WhatsAppMedia::LONG => '(Note: the customer sent a voice message longer than '.intdiv(WhatsAppMedia::MAX_SECONDS, 60).' minutes, which you could not listen to.)',
                WhatsAppMedia::MANY => '(Note: the customer sent another voice message, not listened to: only '.WhatsAppMedia::PER_REPLY.' photos and voice messages are listened to at once.)',
                WhatsAppMedia::LATE => '(Note: the customer sent a voice message, which could not be listened to in time.)',
                default => '(Note: the customer sent a voice message, which could not be played.)',
            };
        }
        $what = match ($message->type) {
            'text', 'button', 'interactive' => null,
            'image' => 'a photo, which you cannot see',
            'video' => 'a video, which you cannot see',
            'document' => 'a file, which you cannot open',
            'audio' => WhatsAppMedia::audioFile($message) ? 'an audio file, which you cannot hear' : 'a voice message, which you cannot hear',
            'voice' => 'a voice message, which you cannot hear',
            'sticker' => 'a sticker',
            'location' => 'a location',
            'contacts' => 'a contact card',
            'order' => 'an order from the catalogue, which you cannot see',
            default => 'a kind of message you cannot open',
        };
        if ($what === null) {
            return $text;
        }

        return '(Note: the customer sent '.$what.$words;
    }

    /** The reply as it is sent: the agent's words, then the links it was asked for, one a line. */
    private static function replyText(string $reply, array $links): string
    {
        $urls = self::urlsOf($links);
        $text = trim($reply);
        if ($urls !== []) {
            $text .= "\n\n".implode("\n", $urls);
        }

        return mb_substr($text, 0, WhatsAppCloud::MAX_TEXT);
    }

    /**
     * The addresses of the links a reply was asked for (show_links), each once, eight at most. Never a
     * "Pay now" (PayLinks): its address pays the plan and never goes in a message's words, where
     * WhatsApp's preview would fetch it.
     *
     * @return list<string>
     */
    private static function urlsOf(array $links): array
    {
        $urls = [];
        foreach ($links as $link) {
            $url = is_array($link) && ($link['network'] ?? '') !== PayLinks::NETWORK ? trim((string) ($link['url'] ?? '')) : '';
            if (preg_match('#^https?://\S+$#i', $url) === 1) {
                $urls[$url] = $url;
            }
        }

        return array_slice(array_values($urls), 0, 8);
    }

    /**
     * A reply's links, apart: its "Pay now" (the first item of Listen's own pay link, PayLinks), or
     * null, and the other links.
     *
     * @return array{0: ?array<string, mixed>, 1: list<array<string, mixed>>}
     */
    private static function splitPay(array $links): array
    {
        $pay = null;
        $others = [];
        foreach ($links as $link) {
            if (! is_array($link)) {
                continue;
            }
            if (($link['network'] ?? '') === PayLinks::NETWORK) {
                $pay ??= (int) ($link['pay_link'] ?? 0) > 0 ? $link : null;

                continue;
            }
            $others[] = $link;
        }

        return [$pay, $others];
    }

    /**
     * The words of a reply that goes with Listen's "Pay now" button (Meta's cta_url): within its 1024
     * characters, and never cut inside an address, as Meta links the addresses in it. The other
     * links' addresses come whole at the end, one a line (the last ones dropped when they would
     * leave the words less than 200); the words are cut first, at a space near the end when there
     * is one, with an ellipsis.
     */
    private static function buttonText(string $reply, array $others): string
    {
        $urls = self::urlsOf($others);
        $room = fn (array $urls): int => WhatsAppCloud::MAX_BUTTON_BODY - ($urls === [] ? 0 : mb_strlen("\n\n".implode("\n", $urls)));
        while ($urls !== [] && $room($urls) < 200) {
            array_pop($urls);
        }
        $max = $room($urls);
        $words = trim($reply);
        if (mb_strlen($words) > $max) {
            $cut = mb_substr($words, 0, $max - 1);
            $space = max(mb_strrpos($cut, ' ') ?: 0, mb_strrpos($cut, "\n") ?: 0);
            $words = rtrim($space > 0 && $space >= $max - 1 - 80 ? mb_substr($cut, 0, $space) : $cut).'…';
        }

        return $urls === [] ? $words : $words."\n\n".implode("\n", $urls);
    }

    /** The country of the customer's number, as Meta's id for them starts ("SA.…"). */
    private static function country(WhatsAppThread $thread): ?string
    {
        return preg_match('/^([A-Z]{2})\./', (string) $thread->bsuid, $m) === 1 ? $m[1] : null;
    }

    /**
     * Sends a reply that waits (queued), once: taken by one sender only, the switches looked at
     * again, and never sent again once it may have reached the customer.
     */
    public function send(WhatsAppMessage $out): bool
    {
        $taken = WhatsAppMessage::query()->whereKey($out->id)->where('direction', WhatsAppMessage::OUT)
            ->where('status', WhatsAppMessage::QUEUED)->whereNull('claimed_at')
            ->update(['claimed_at' => now(), 'attempts' => DB::raw('attempts + 1')]);
        if ($taken !== 1) {
            return false;
        }
        $out->refresh();
        $thread = $out->thread;
        $number = $thread?->number;
        $agent = $out->sent_by === self::AGENT;
        $why = $this->held($out, $thread, $number);
        if ($why !== null) {
            $out->forceFill(['status' => WhatsAppMessage::FAILED, 'reason' => $why, 'claimed_at' => null])->save();
            $this->notCharged($out);

            return false;
        }

        $sent = $out->type === 'interactive' && WhatsAppMessage::keepsPayLink() && $out->pay_link_id
            ? $this->sendPayButton($number, $thread, $out)
            : $this->cloud->sendText($number, $thread, (string) $out->body, preg_match('#https?://#i', (string) $out->body) === 1);
        if ($sent['ok']) {
            // Meta's id for it, when Meta gave one (its later statuses find the reply by it).
            $wamid = mb_substr(trim((string) ($sent['id'] ?? '')), 0, 191);
            $out->forceFill(['status' => WhatsAppMessage::SENT, 'wamid' => $wamid !== '' ? $wamid : null, 'sent_at' => now(), 'reason' => null, 'claimed_at' => null])->save();
            if ($agent) {
                $number->forceFill(['last_message_at' => now()])->saveQuietly();
            }

            return true;
        }
        // A message the business wrote from the admin goes out at once or not at all: the admin is
        // told it was not sent and may write again, so it is never sent later as well.
        $final = (bool) ($sent['final'] ?? true) || ! $agent
            || ($out->attempts >= self::SEND_TRIES && ($out->created_at === null || $out->created_at->lte(now()->subSeconds(self::SEND_SECONDS))));
        $out->forceFill([
            'status' => $final ? WhatsAppMessage::FAILED : WhatsAppMessage::QUEUED,
            'reason' => mb_substr((string) ($sent['error'] ?? 'failed'), 0, 40),
            'claimed_at' => null,
        ])->save();
        // Its number was deleted while it was sent (and the reply with it): it never goes out again.
        if (! $final && ! WhatsAppMessage::query()->whereKey($out->id)->exists()) {
            $out->forceFill(['status' => WhatsAppMessage::FAILED, 'reason' => 'gone']);
        }
        $this->notCharged($out);

        return false;
    }

    /**
     * Why a reply may not go out now, or null when it may: the switches looked at again, as each
     * time a reply that waited is sent (send(), payButtonFailedLater()).
     */
    private function held(WhatsAppMessage $out, ?WhatsAppThread $thread, ?WhatsAppNumber $number): ?string
    {
        $agent = $out->sent_by === self::AGENT;
        $chat = $agent && $out->agent_conversation_id !== null ? AgentConversation::query()->find($out->agent_conversation_id) : null;
        // The agent that wrote it, also when it was deleted since.
        $writer = $chat?->agent;

        return match (true) {
            $thread === null || $number === null => 'gone',
            // A newer reply to this customer was written meanwhile: this one never goes out after it.
            // Also one only its chat kept so far (its run stopped before it was sent: the same
            // messages asked again send it).
            $agent && (self::newerReply($out) || self::keptAfter($chat, (string) $out->reply_key)) => 'superseded',
            ! WhatsAppAccess::allows($number->user) => 'access',
            $agent && (WhatsAppAccess::stopped() || AgentAccess::callsStopped()) => 'stopped',
            $agent && ! $number->isOn() => 'off',
            // Its agent, or the one the number answers with now, was paused, suspended or deleted
            // while the reply waited.
            $agent && (! self::agentSpeaks($writer) || ! self::agentSpeaks($number->agent)) => 'agent_off',
            // ... or is no longer one this number may answer with ("Who can use it").
            $agent && (! WhatsAppAccess::agentAllowed($number->user, $writer) || ! WhatsAppAccess::agentAllowed($number->user, $number->agent)) => 'access',
            // The business started answering this customer itself while the reply was written.
            $agent && $thread->isPaused() => 'paused',
            ! $thread->windowOpen() => 'window',
            default => null,
        };
    }

    /**
     * A reply with Listen's "Pay now" button (Meta's cta_url): its words, and the button that opens the
     * link's page in the link's language. A link that can no longer be paid (claimed, expired or
     * locked by the time the reply goes out), or whose address cannot be read, sends the words alone,
     * as the website leaves such a button out (PayLinks::withUrls), and the row becomes a text. When
     * Meta refuses a message with a button (the number may not be allowed one), the same reply goes
     * out once more as text, the address on its own line and no preview fetching it; the row keeps
     * the words without it.
     *
     * @return array{ok: bool, id?: string, error?: string, final?: bool}
     */
    private function sendPayButton(WhatsAppNumber $number, WhatsAppThread $thread, WhatsAppMessage $out): array
    {
        $link = PayLink::ready() ? PayLink::query()->find($out->pay_link_id) : null;
        $url = (string) $link?->url();
        // (Meta opens only an https address from a button: anything else would lose the words too.)
        if ($link === null || ! str_starts_with($url, 'https://') || ! $link->payable()) {
            // Recorded as what went out, words alone (the link stays on the row): the admin and the
            // agent's next conversation never read of a button the customer did not get.
            $out->forceFill(['type' => 'text'])->save();

            return $this->cloud->sendText($number, $thread, (string) $out->body, false);
        }
        $sent = $this->cloud->sendCtaUrl($number, $thread, (string) $out->body, PayLinks::buttonLabel((string) $link->locale), $url);
        if (! $sent['ok'] && ($sent['final'] ?? false) && in_array((string) ($sent['error'] ?? ''), self::BUTTON_REFUSED, true)) {
            Log::warning('WhatsApp: the Pay now button was refused; sent as text.', ['message' => $out->id, 'error' => (string) $sent['error']]);

            return $this->cloud->sendText($number, $thread, (string) $out->body."\n\n".$url, false);
        }

        return $sent;
    }

    /**
     * Whether a reply Meta reported failed after taking it is an agent's "Pay now" button that the
     * customer's WhatsApp could not take ($code, Meta's error code): it may then go out once as text
     * (payButtonFailedLater), and its credits wait for that.
     */
    public static function buttonMayGoAsText(WhatsAppMessage $sent, string $code): bool
    {
        return in_array($code, self::BUTTON_FAILED_LATER, true) && $sent->sent_by === self::AGENT
            && $sent->type === 'interactive' && WhatsAppMessage::keepsPayLink() && (bool) $sent->pay_link_id;
    }

    /**
     * Once Meta has its answer to the delivery that reported it (WhatsAppInbox): the failed button
     * goes out as text (payButtonFailedLater), in this same process.
     */
    public static function buttonAsTextAfterResponse(int $messageId): void
    {
        dispatch(function () use ($messageId): void {
            ignore_user_abort(true);
            app(self::class)->payButtonFailedLater($messageId);
        })->afterResponse();
    }

    /**
     * A "Pay now" button Meta took and reported later it could not deliver (buttonMayGoAsText): the
     * same reply goes out once more as text, the address on its own line and no preview fetching
     * it, as a refused button does (sendPayButton); the row keeps the words without it, with Meta's
     * new id. Only while a waiting reply could be sent now (held()) and its link can still be paid.
     * Otherwise, or when the text fails too, the reply is not charged (notCharged), unless the text
     * may have reached the customer.
     */
    public function payButtonFailedLater(int $messageId): bool
    {
        $sent = WhatsAppMessage::query()->find($messageId);
        if ($sent === null || $sent->status !== WhatsAppMessage::FAILED || ! self::buttonMayGoAsText($sent, (string) $sent->reason)) {
            return false;
        }
        try {
            if ($this->buttonAsText($sent)) {
                return true;
            }
        } catch (\Throwable $e) {
            WhatsAppLog::error('WhatsApp: a Pay now button that failed could not be sent as text.', $e, ['message' => $sent->id]);
        }
        $this->notCharged($sent->refresh());

        return false;
    }

    private function buttonAsText(WhatsAppMessage $sent): bool
    {
        $thread = $sent->thread;
        $number = $thread?->number;
        $link = PayLink::ready() ? PayLink::query()->find($sent->pay_link_id) : null;
        $url = (string) $link?->url();
        if ($this->held($sent, $thread, $number) !== null || $link === null || ! str_starts_with($url, 'https://') || ! $link->payable()
            // Once for a reply, also when the text fails in its turn.
            || ! Cache::add('whatsapp-pay-text:'.$sent->id, true, now()->addDays(2))) {
            return false;
        }
        $code = (string) $sent->reason;
        $resent = $this->cloud->sendText($number, $thread, (string) $sent->body."\n\n".$url, false);
        if (! $resent['ok']) {
            // One that may have reached them stays charged, as any reply that may have.
            if (in_array((string) ($resent['error'] ?? ''), self::MAY_HAVE_ARRIVED, true)) {
                $sent->forceFill(['reason' => mb_substr((string) $resent['error'], 0, 40)])->save();
            }

            return false;
        }
        $wamid = mb_substr(trim((string) ($resent['id'] ?? '')), 0, 191);
        $sent->forceFill(['status' => WhatsAppMessage::SENT, 'wamid' => $wamid !== '' ? $wamid : null, 'sent_at' => now(), 'reason' => null])->save();
        $number->forceFill(['last_message_at' => now()])->saveQuietly();
        Log::warning('WhatsApp: the Pay now button could not be delivered; sent as text.', ['message' => $sent->id, 'error' => $code]);

        return true;
    }

    /**
     * An agent's reply that failed for good without reaching the customer gives its credits back
     * (AgentChats::unsent), once: refused before or by Meta, left for a newer reply, or reported
     * failed by Meta later (WhatsAppInbox). One that may have reached them (no answer from Meta
     * in time, or cut off while it was sent) stays charged, as it is never sent again either.
     */
    public function notCharged(WhatsAppMessage $out): void
    {
        if ($out->sent_by !== self::AGENT || $out->status !== WhatsAppMessage::FAILED || blank($out->reply_key)
            || in_array((string) $out->reason, self::MAY_HAVE_ARRIVED, true)) {
            return;
        }
        $conversation = $out->agent_conversation_id !== null ? AgentConversation::query()->find($out->agent_conversation_id) : null;
        if ($conversation !== null) {
            $this->chats->unsent($conversation, (string) $out->reply_key);
        }
    }

    /**
     * A number is being deleted (Admin → WhatsApp numbers → Delete): the agent's replies there
     * that wait to go out never will, and go with it, so their credits go back now.
     */
    public function numberGone(WhatsAppNumber $number): int
    {
        return $this->giveUp(WhatsAppMessage::query()->whereIn('whatsapp_thread_id',
            WhatsAppThread::query()->where('whatsapp_number_id', $number->id)->select('id')), 'gone');
    }

    /**
     * An agent is being deleted for good (App\Support\Agents\AgentPurge): its replies that wait to
     * go out never will, so their credits go back now, while its conversations (which go with it)
     * are still there to give them back from.
     */
    public function agentGone(Agent $agent): int
    {
        return $this->giveUp(WhatsAppMessage::query()->whereIn('agent_conversation_id',
            AgentConversation::query()->where('agent_id', $agent->id)->select('id')), 'agent_off');
    }

    /**
     * Replies waiting to go out that never will: each fails, once, and its credits go back
     * (notCharged()). One being sent at this moment is left to its sender.
     *
     * @param  Builder<WhatsAppMessage>  $replies
     */
    private function giveUp(Builder $replies, string $reason): int
    {
        $given = 0;
        $waiting = $replies->where('direction', WhatsAppMessage::OUT)->where('sent_by', self::AGENT)
            ->where('status', WhatsAppMessage::QUEUED)->whereNull('claimed_at')->orderBy('id')->get();
        foreach ($waiting as $out) {
            $left = WhatsAppMessage::query()->whereKey($out->id)->where('status', WhatsAppMessage::QUEUED)->whereNull('claimed_at')
                ->update(['status' => WhatsAppMessage::FAILED, 'reason' => $reason]);
            if ($left === 1) {
                $this->notCharged($out->refresh());
                $given++;
            }
        }

        return $given;
    }

    /**
     * The agent stays quiet for this customer: the business answers them itself, for $hours (or
     * the site's setting). A longer pause already set is kept, unless the admin sets one $exactly.
     */
    public function pause(WhatsAppThread $thread, string $by, ?int $hours = null, bool $exactly = false): void
    {
        $until = now()->addHours(max(1, min(168, $hours ?? WhatsAppAccess::pauseHours())));
        WhatsAppThread::query()->whereKey($thread->id)
            ->when(! $exactly, fn ($q) => $q->where(fn ($q) => $q->whereNull('paused_until')->orWhere('paused_until', '<', $until)))
            ->update(['paused_until' => $until, 'paused_by' => mb_substr($by, 0, 16)]);
        $thread->refresh();
    }

    /** The agent answers this customer again, from their next message. */
    public function resume(WhatsAppThread $thread): void
    {
        $thread->forceFill(['paused_until' => null, 'paused_by' => null])->save();
    }

    /**
     * The business writes to the customer itself, from the admin: sent at once, kept in the
     * thread and in the agent's open conversation, and the agent stays quiet for the customer
     * (pause()) until it is let back in or the pause ends.
     *
     * @return array{ok: bool, error?: string}
     */
    public function ownerReply(WhatsAppThread $thread, string $text): array
    {
        $text = trim(preg_replace('/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}]/u', '', $text) ?? '');
        if ($text === '') {
            return ['ok' => false, 'error' => 'empty'];
        }
        if (mb_strlen($text) > WhatsAppCloud::MAX_TEXT) {
            return ['ok' => false, 'error' => 'long'];
        }
        if (! $thread->windowOpen()) {
            return ['ok' => false, 'error' => 'window'];
        }
        // The agent goes quiet first, so a reply it is writing now never goes out over this one;
        // if this one is not sent, the agent answers the customer as it did before.
        $thread->refresh();
        $before = ['paused_until' => $thread->paused_until, 'paused_by' => $thread->paused_by];
        $this->pause($thread, self::OWNER);
        $set = ['paused_until' => $thread->paused_until, 'paused_by' => $thread->paused_by];
        $out = WhatsAppMessage::query()->create([
            'whatsapp_thread_id' => $thread->id,
            'direction' => WhatsAppMessage::OUT,
            'type' => 'text',
            'body' => $text,
            'sent_by' => self::OWNER,
            'status' => WhatsAppMessage::QUEUED,
        ]);
        if (! $this->send($out)) {
            // Unless the pause changed meanwhile (the business wrote from its phone).
            WhatsAppThread::query()->whereKey($thread->id)
                ->where('paused_until', $set['paused_until'])->where('paused_by', $set['paused_by'])
                ->update($before);
            $thread->refresh();

            return ['ok' => false, 'error' => (string) ($out->fresh()?->reason ?? 'failed')];
        }
        $this->businessWrote($thread, $out);

        return ['ok' => true];
    }

    /**
     * What the business sent the customer itself (from Listen, or from its own WhatsApp app),
     * kept in the agent's open conversation, so the agent knows it when it answers again. A
     * message deleted or edited, a reaction or a sticker is not.
     */
    public function businessWrote(WhatsAppThread $thread, WhatsAppMessage $message): void
    {
        $words = self::teamWords($message);
        if ($words !== '' && ($conversation = $this->openConversation($thread)) !== null) {
            $this->chats->note($conversation, 'agent', $words, (string) $message->sent_by, $message->preview());
        }
    }

    /** What the business sent, as the agent reads it: its words, after what it was when not only words. */
    private static function teamWords(WhatsAppMessage $message): string
    {
        $text = trim((string) $message->body);
        $what = match ($message->type) {
            'text' => '',
            'image' => 'a photo',
            'video' => 'a video',
            'document' => 'a file',
            'audio', 'voice' => 'a voice message',
            'location' => 'a location',
            'contacts' => 'a contact card',
            default => null,
        };
        if ($what === null) {
            return '';
        }

        return $what === '' ? $text : trim('('.$what.') '.$text);
    }

    /**
     * The customer's WhatsApp number (with its +) and the name they show there, for the details
     * the agent saves (AgentCalls::tool, save_contact): what WhatsApp gave, nothing more.
     *
     * @return array{phone?: string, name?: string}
     */
    public static function contactOf(AgentConversation $conversation): array
    {
        $id = (int) (((array) $conversation->reservation)['whatsapp_thread'] ?? 0);
        $thread = $id > 0 && WhatsAppAccess::ready() ? WhatsAppThread::query()->find($id) : null;
        if ($thread === null) {
            return [];
        }

        return array_filter([
            'phone' => preg_match('/^\d{7,15}$/', (string) $thread->wa_id) === 1 ? '+'.$thread->wa_id : null,
            'name' => trim((string) $thread->name) !== '' ? Str::limit(trim(strip_tags((string) $thread->name)), 120, '') : null,
        ], fn (?string $v): bool => $v !== null && $v !== '');
    }

    /**
     * The business answered a customer itself, and its quiet time with them is over (pause()):
     * what the customer wrote after the business's last message, while the agent was quiet, and
     * that no one has answered since, is answered by the agent now, while WhatsApp still allows a
     * reply (the owner's wish, 17 Dec 2026). Each such message becomes waiting again, and the
     * sweep's loop answers it as any other. Its note in the agent's open conversation (leave())
     * is taken back first, so the agent reads it once: as the message it answers.
     *
     * Only a quiet time that followed the business's own reply (from its phone, or from Listen),
     * and only as it ends (within PICK_UP_MINUTES): one that ended longer ago (before this was
     * deployed, or while the scheduler was down) is left, so no customer is answered hours late.
     * A quiet time the business chose (QUIET), and one it ended itself (resume(), whose button
     * says it answers only what comes next), are never picked up. A newer pause, set while this
     * one was being looked at, is left as it is.
     */
    private function pickUp(float $until): int
    {
        $picked = 0;
        $ended = WhatsAppThread::query()->whereIn('paused_by', [self::PHONE, self::OWNER])->whereNotNull('paused_until')->where('paused_until', '<=', now())
            ->where('paused_until', '>', now()->subMinutes(self::PICK_UP_MINUTES))->orderBy('paused_until')->limit(50)->get();
        foreach ($ended as $thread) {
            if (microtime(true) > $until) {
                break;
            }
            // As a run holds a customer: never while one writes them a reply.
            $lock = Cache::lock('whatsapp-thread:'.$thread->id, self::LOCK_SECONDS);
            try {
                if (! $lock->get()) {
                    continue;
                }
            } catch (\Throwable) {
                continue;
            }
            try {
                $picked += $this->pickUpOne($thread);
            } catch (\Throwable $e) {
                WhatsAppLog::error('WhatsApp: what a customer wrote while the agent was quiet was not picked up.', $e, ['thread' => $thread->id]);
            } finally {
                rescue(fn () => $lock->release(), null, false);
            }
        }

        return $picked;
    }

    /** pickUp() for one customer: how many of their messages wait to be answered again. */
    private function pickUpOne(WhatsAppThread $thread): int
    {
        // The quiet time is over: it is kept no longer, so this customer is looked at once.
        if (WhatsAppThread::query()->whereKey($thread->id)->where('paused_until', $thread->paused_until)
            ->update(['paused_until' => null, 'paused_by' => null]) !== 1) {
            return 0;
        }
        // The last message that went out (Listen's own line after a payment answers nothing): it
        // must be the business's own, so a quiet time with no reply behind it (one chosen in the
        // admin before it was marked QUIET) is never picked up.
        $last = WhatsAppMessage::query()->where('whatsapp_thread_id', $thread->id)->where('direction', WhatsAppMessage::OUT)
            ->where('status', '!=', WhatsAppMessage::FAILED)->where('sent_by', '!=', self::LISTEN)->orderByDesc('id')->first(['id', 'sent_by']);
        if ($last === null || ! in_array($last->sent_by, [self::PHONE, self::OWNER], true)) {
            return 0;
        }
        $waiting = WhatsAppMessage::query()->where('whatsapp_thread_id', $thread->id)->where('direction', WhatsAppMessage::IN)
            ->where('status', WhatsAppMessage::SKIPPED)->where('reason', 'paused')->where('id', '>', $last->id)
            ->where('sent_at', '>=', now()->subHours(WhatsAppThread::WINDOW_HOURS - 1))
            ->orderBy('id')->get();
        // Only thanks or an emoji ("thanks", 👍, «شكرا»): nothing to answer an hour later.
        if ($waiting->isEmpty() || $waiting->every(fn (WhatsAppMessage $m): bool => $m->type === 'text' && ReplyLanguage::onlyCourtesy((string) $m->body))) {
            return 0;
        }
        // When the agent may not answer now (Listen's stop, the number off, a limit reached), the
        // messages and their notes are left as they are: the agent still knows what was written.
        $thread->refresh();
        $number = $thread->number;
        if ($number === null || $this->blocked($thread, $number, $number->agent) !== null) {
            return 0;
        }
        $conversation = $this->openConversation($thread);
        if ($conversation !== null) {
            $this->chats->unnote($conversation, $waiting->map(fn (WhatsAppMessage $m): string => self::wordsOf($m))->filter()->values()->all());
        }

        return WhatsAppMessage::query()->whereIn('id', $waiting->modelKeys())->where('status', WhatsAppMessage::SKIPPED)->where('reason', 'paused')
            ->update(['status' => WhatsAppMessage::PENDING, 'reason' => null, 'claimed_at' => null, 'attempts' => 0]);
    }

    /**
     * Every minute (agents:whatsapp): answers cut off by a stopped server wait again (or are left
     * after their tries), messages too old to answer are left, a reply cut off while it was being
     * sent is not sent twice, replies Meta could not take a moment ago are sent again, and
     * customers whose messages wait are answered. Returns what it did.
     *
     * @return array{freed: int, late: int, interrupted: int, threads: int, sent: int, picked_up: int}
     */
    public function sweep(int $seconds = 50): array
    {
        $done = ['freed' => 0, 'late' => 0, 'interrupted' => 0, 'threads' => 0, 'sent' => 0, 'picked_up' => 0];
        if (! WhatsAppAccess::ready()) {
            return $done;
        }
        $until = microtime(true) + $seconds;

        WhatsAppMessage::query()->where('direction', WhatsAppMessage::IN)->where('status', WhatsAppMessage::ANSWERING)
            ->where('claimed_at', '<', now()->subSeconds(self::STUCK_SECONDS))->orderBy('id')->limit(200)->get()
            ->each(function (WhatsAppMessage $message) use (&$done): void {
                $done['freed'] += WhatsAppMessage::query()->whereKey($message->id)->where('status', WhatsAppMessage::ANSWERING)->update(
                    $message->attempts >= self::TRIES
                        ? ['status' => WhatsAppMessage::FAILED, 'reason' => 'no_answer', 'claimed_at' => null]
                        : ['status' => WhatsAppMessage::PENDING, 'claimed_at' => null]
                );
            });

        // WhatsApp allows a reply for 24 hours: a message nearly that old is past answering.
        $done['late'] = WhatsAppMessage::query()->where('direction', WhatsAppMessage::IN)->where('status', WhatsAppMessage::PENDING)
            ->where('sent_at', '<', now()->subHours(WhatsAppThread::WINDOW_HOURS - 1))
            ->update(['status' => WhatsAppMessage::SKIPPED, 'reason' => 'late', 'claimed_at' => null]);

        $done['interrupted'] = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->where('status', WhatsAppMessage::QUEUED)
            ->where('claimed_at', '<', now()->subSeconds(self::SEND_STUCK_SECONDS))
            ->update(['status' => WhatsAppMessage::FAILED, 'reason' => 'interrupted', 'claimed_at' => null]);
        // The business's own message whose page stopped before it was sent: not sent later.
        $done['interrupted'] += WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->where('status', WhatsAppMessage::QUEUED)
            ->where('sent_by', '!=', self::AGENT)->whereNull('claimed_at')->where('updated_at', '<', now()->subSeconds(self::SEND_STUCK_SECONDS))
            ->update(['status' => WhatsAppMessage::FAILED, 'reason' => 'interrupted']);

        // Replies Meta could not take a moment ago, oldest first: before the customers' newer
        // messages are answered, so no reply goes out after a newer one (send()). Each while its
        // customer is held, as a run holds them: never while a run writes them a newer reply (the
        // run sends this one first, or leaves it for the newer one: sendWaiting()).
        $queued = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->where('status', WhatsAppMessage::QUEUED)
            ->where('sent_by', self::AGENT)->whereNull('claimed_at')->where('updated_at', '<', now()->subSeconds(20))->orderBy('id')->limit(50)->get();
        // One reply's or customer's error never stops the others.
        foreach ($queued as $out) {
            if (microtime(true) > $until) {
                break;
            }
            $lock = Cache::lock('whatsapp-thread:'.$out->whatsapp_thread_id, self::LOCK_SECONDS);
            try {
                if (! $lock->get()) {
                    continue;
                }
            } catch (\Throwable) {
                continue;
            }
            try {
                if ($this->send($out)) {
                    $done['sent']++;
                }
            } catch (\Throwable $e) {
                WhatsAppLog::error('WhatsApp: a reply could not be sent.', $e, ['message' => $out->id]);
            } finally {
                rescue(fn () => $lock->release(), null, false);
            }
        }

        // Customers whose quiet time is over: what they wrote after the business, still unanswered,
        // is answered now, by the loop below (pickUp()).
        $done['picked_up'] = $this->pickUp($until);

        // Messages the run after the webhook did not answer (its process stopped, no words came):
        // the newest ones first, a moment after they came.
        $threads = WhatsAppMessage::query()->where('direction', WhatsAppMessage::IN)->where('status', WhatsAppMessage::PENDING)
            ->where('created_at', '<', now()->subSeconds(15))->orderByDesc('id')->limit(500)
            ->pluck('whatsapp_thread_id')->unique()->take(50);
        foreach ($threads as $threadId) {
            if (microtime(true) > $until) {
                break;
            }
            try {
                $this->answer((int) $threadId);
            } catch (\Throwable $e) {
                WhatsAppLog::error('WhatsApp: a customer could not be answered.', $e, ['thread' => (int) $threadId]);
            }
            $done['threads']++;
        }

        return $done;
    }
}
