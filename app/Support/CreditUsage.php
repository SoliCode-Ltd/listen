<?php

namespace App\Support;

use App\Models\AgentConversation;
use App\Models\AudioGeneration;
use App\Models\User;
use App\Models\VideoDub;
use App\Services\Agents\AgentChats;
use App\Services\PlanAccessService;
use App\Support\Agents\AgentAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Where a member's credits went this credit period, for the Usage page: what is left, what
 * used the rest (studio audio, the developer API, video dubbing, agent calls by agent, agent chats), and
 * each item with its credits, newest first. Read from what was charged, never estimated.
 */
final class CreditUsage
{
    /** Items listed at most on the page. */
    public const ITEMS = 60;

    /** Whether anything used credits this period (else there is nothing to show, nor a link to it). */
    public static function hasUse(array $usage): bool
    {
        return ! empty($usage['items']) || (int) ($usage['used'] ?? 0) > 0;
    }

    /**
     * What the box in the studio's overview is drawn with (components/usage/breakdown), for the page
     * and for its refresh after each voice.
     *
     * @return array{usage: array<string, mixed>, agentsOpen: bool, perMinute: int}
     */
    public static function box(User $user, ?array $usage = null): array
    {
        return ['usage' => $usage ?? self::for($user), 'agentsOpen' => AgentAccess::openTo($user), 'perMinute' => AgentAccess::creditsPerMinute()];
    }

    /**
     * @return array{period: array{starts_at: Carbon, ends_at: Carbon}, mode: string, total: int, left: int, used: int,
     *     parts: array<string, array{credits: int, seconds: int, count: int, replies: int}>, agents: list<array{name: string, credits: int, seconds: int, count: int}>,
     *     items: list<array{kind: string, title: string, at: Carbon, seconds: int, credits: int}>}
     */
    public static function for(User $user): array
    {
        $id = (int) $user->id;
        $period = CreditPeriod::current($id);
        $from = $period['starts_at'];
        // By the plan in use, as the studio counts: a pack holder's credits are the pack's, not the free plan's.
        $plans = app(PlanAccessService::class);
        $counter = CreditPeriod::counter($id);
        $snapshot = UsageSnapshot::for($id, $plans->resolveQuotaPlanForUserId($id, $plans->resolveAccessPlanForUserId($id)), $counter);
        $pack = ($snapshot['mode'] ?? '') === 'pack';

        // Made in this period and charged to it: not to a plan that has ended since (CreditPeriod::ofGeneration).
        $voices = AudioGeneration::query()->where('user_id', $id)->where('status', 'done')->where('created_at', '>=', $from);
        foreach (['settings_snapshot->usage_period', 'settings_snapshot->reservation->period'] as $charged) {
            CreditPeriod::chargedAlike($voices, $charged, $period['key']);
        }
        $audio = (clone $voices)->with('textItem:id,title')
            ->latest('id')->limit(self::ITEMS)
            ->get(AudioGeneration::memberNewestColumns(['id', 'text_item_id', 'api_key_id', 'duration_seconds', 'created_at']));
        // No calls before the agents tables exist (a deploy just ahead of its migration).
        $talks = AgentAccess::tablesReady() ? CreditPeriod::chargedAlike(AgentConversation::query()
            ->where('user_id', $id)->where('free', false)->whereNotNull('settled_at')->where('started_at', '>=', $from), 'period_ym', $period['key']) : null;
        // A written chat is not a call: it has replies, not minutes.
        [$chats, $calls] = ($talks ? (clone $talks)->with('agent:id,name')
            ->latest('id')->limit(self::ITEMS)
            ->get(['id', 'agent_id', 'channel', 'credits', 'billed_seconds', 'started_at', 'usage']) : collect())
            ->partition(fn (AgentConversation $c): bool => AgentChats::isChat($c));
        $dubs = rescue(fn () => CreditPeriod::chargedAlike(VideoDub::query()
            ->where('user_id', $id)->where('status', 'done')->where('is_free', false)->where('created_at', '>=', $from), 'period_ym', $period['key'])
            ->latest('id')->limit(200)->get(['id', 'original_name', 'video_seconds', 'reservation', 'created_at']), collect(), false);

        $items = collect();
        foreach ($audio as $g) {
            $items->push([
                'kind' => $g->api_key_id ? 'api' : 'studio',
                'title' => trim((string) ($g->textItem->title ?? '')),
                'at' => $g->created_at,
                'seconds' => (int) $g->duration_seconds,
                // By the audio's length, as it was charged (GenerateAudioJob); billable_chars counts the text's letters.
                'credits' => Credits::forSeconds((int) $g->duration_seconds),
            ]);
        }
        foreach ($calls as $c) {
            $items->push([
                'kind' => 'agent',
                'title' => (string) ($c->agent->name ?? ''),
                'at' => $c->started_at,
                'seconds' => (int) $c->billed_seconds,
                'credits' => max(0, (int) $c->credits),
            ]);
        }
        foreach ($chats as $c) {
            $items->push([
                'kind' => 'chat',
                'title' => (string) ($c->agent->name ?? ''),
                'at' => $c->started_at,
                'seconds' => 0,
                // The replies charged: one that never reached the customer gave its credits back
                // (AgentChats::unsent).
                'replies' => max(0, (int) ($c->usage['replies'] ?? 0) - (int) ($c->usage['unsent'] ?? 0)),
                'credits' => max(0, (int) $c->credits),
            ]);
        }
        foreach ($dubs as $d) {
            $items->push([
                'kind' => 'dub',
                'title' => (string) ($d->original_name ?? ''),
                'at' => $d->created_at,
                'seconds' => (int) round((float) $d->video_seconds),
                'credits' => max(0, (int) ($d->reservation['credits'] ?? 0)),
            ]);
        }

        // The sums are of everything in the period, not only of the newest items the page lists.
        $parts = [];
        foreach (['studio' => (clone $voices)->whereNull('api_key_id'), 'api' => (clone $voices)->whereNotNull('api_key_id')] as $kind => $made) {
            $sum = $made->toBase()->selectRaw('count(*) as items, sum(duration_seconds) as seconds')->first();
            $parts[$kind] = ['credits' => Credits::forSeconds((int) $sum->seconds), 'seconds' => (int) $sum->seconds, 'count' => (int) $sum->items, 'replies' => 0];
        }
        $parts['dub'] = ['credits' => (int) $items->where('kind', 'dub')->sum('credits'), 'seconds' => (int) $items->where('kind', 'dub')->sum('seconds'), 'count' => $dubs->count(), 'replies' => 0];
        [$ofChats, $ofCalls] = ($talks ? self::byAgent($talks) : collect())
            ->partition(fn (AgentConversation $row): bool => AgentChats::isChat($row));
        foreach (['agent' => $ofCalls, 'chat' => $ofChats] as $kind => $rows) {
            $parts[$kind] = [
                'credits' => (int) $rows->sum('credits'),
                'seconds' => $kind === 'agent' ? (int) $rows->sum('seconds') : 0,
                'count' => (int) $rows->sum('items'),
                'replies' => $kind === 'chat' ? max(0, (int) $rows->sum('replies') - (int) $rows->sum('unsent')) : 0,
            ];
        }
        // Charged, with no item of its own: Voice Design, what was deleted since, what is still being made, and
        // what a change of plan carried over. So the parts always come to what was used. (A pack keeps no count by period.)
        $used = max(0, (int) $counter->total_chars);
        $other = $pack ? 0 : max(0, $used - array_sum(array_column($parts, 'credits')));
        $parts['other'] = ['credits' => $other, 'seconds' => 0, 'count' => $other > 0 ? 1 : 0, 'replies' => 0];
        $agents = $ofCalls->groupBy('agent_id')->map(fn (Collection $rows) => [
            'name' => (string) ($rows->first()->agent->name ?? ''),
            'credits' => (int) $rows->sum('credits'),
            'seconds' => (int) $rows->sum('seconds'),
            'count' => (int) $rows->sum('items'),
        ])->sortByDesc('credits')->values()->all();

        $total = max(0, (int) ($snapshot['plan_chars'] ?? 0));
        $left = max(0, (int) ($snapshot['remaining_chars'] ?? 0));

        return [
            'period' => ['starts_at' => $from, 'ends_at' => $period['ends_at']],
            'mode' => (string) ($snapshot['mode'] ?? 'monthly'),
            'total' => $total,
            'left' => $left,
            'used' => $used,
            'parts' => $parts,
            'agents' => $agents,
            'items' => $items->sortByDesc(fn ($i) => $i['at']?->getTimestamp() ?? 0)->take(self::ITEMS)->values()->all(),
        ];
    }

    /**
     * The period's paid calls and chats, summed by agent and channel.
     *
     * @param  Builder<AgentConversation>  $talks
     * @return Collection<int, AgentConversation>
     */
    private static function byAgent(Builder $talks): Collection
    {
        $wrap = fn (string $column): string => $talks->getQuery()->getGrammar()->wrap($column);

        return (clone $talks)->with('agent:id,name')->select('agent_id', 'channel')
            ->selectRaw('count(*) as items, sum('.$wrap('credits').') as credits, sum('.$wrap('billed_seconds').') as seconds')
            ->selectRaw('sum('.$wrap('usage->replies').') as replies, sum('.$wrap('usage->unsent').') as unsent')
            ->groupBy('agent_id', 'channel')->get();
    }
}
