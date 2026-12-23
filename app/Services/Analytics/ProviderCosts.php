<?php

namespace App\Services\Analytics;

use App\Models\VideoDub;
use App\Services\Agents\AgentChats;
use App\Support\ProviderSpendLedger;
use App\Support\VideoDubbing;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the site counts its AI providers cost, for every part of the site, by the
 * day (UTC), the month and in total.
 *
 * Two ways of counting, never both for the same day:
 *
 *  - From the first whole day the record of every provider reply was kept
 *    (App\Support\ProviderSpendLedger, table provider_spend): that record, which
 *    holds every answered request whichever part of the site made it, plus the
 *    real-time voice of agent calls, which the caller's browser reports (the site
 *    never sees those requests).
 *  - Before that day: what each feature kept for itself. Voices
 *    (ApiUsageStats), agent calls and chats (agent_conversations.cost_usd),
 *    speech to text (transcriptions.cost_usd) and dubbing (worked out from each
 *    dub's report). Voice design, voice cloning, the agents' own reading,
 *    commands and failed demo voices were not counted then, and cannot be now:
 *    for those months only the provider's own bill is complete.
 *
 * This is the site's count at list prices. What the provider billed is kept
 * apart (App\Models\Expense, category ai_provider) and set beside it
 * (App\Support\Billing\MonthlyProfit).
 */
class ProviderCosts
{
    public const MEMBER_VOICES = 'Member voices';

    public const DEMO = 'Free demo';

    public const DESIGN = 'Voice design and cloning';

    public const AGENTS = 'Voice agents';

    public const SPEECH_TO_TEXT = 'Speech to text';

    public const DUBBING = 'Video dubbing';

    public const TEAM = 'The team (admin, commands and tests)';

    public const OTHER = 'Other';

    /** The order the parts are shown in. */
    public const FEATURES = [self::MEMBER_VOICES, self::DEMO, self::DESIGN, self::AGENTS, self::SPEECH_TO_TEXT, self::DUBBING, self::TEAM, self::OTHER];

    private const CHAT_CHANNELS = AgentChats::CHANNELS;

    public function __construct(
        private readonly ApiUsageStats $voices,
        private readonly Carbon $now,
    ) {}

    /**
     * The first day (UTC) counted from the record of every reply: the day after its
     * first row, so that day is whole. Null while there is no such day yet.
     */
    public static function ledgerFrom(?Carbon $now = null): ?string
    {
        if (! ProviderSpendLedger::ready()) {
            return null;
        }
        $first = DB::table(ProviderSpendLedger::TABLE)->min('hour');
        if ($first === null) {
            return null;
        }
        $from = Carbon::parse((string) $first, 'UTC')->startOfDay()->addDay();

        return $from->lessThanOrEqualTo(($now ?? Carbon::now())->copy()->setTimezone('UTC')) ? $from->format('Y-m-d') : null;
    }

    /**
     * @return array{
     *     ledger_from: ?string,
     *     features: list<string>,
     *     daily: array<string, array<string, float>>,
     *     monthly: list<array{month: string, by_feature: array<string, float>, total: float, basis: string}>,
     *     last_30d: array{by_feature: array<string, float>, total: float},
     *     all_time: array{by_feature: array<string, float>, total: float},
     *     ledger: array<string, mixed>
     * }
     */
    public function build(): array
    {
        $from = self::ledgerFrom($this->now);
        $days = [];
        $add = function (string $day, string $feature, float $cost) use (&$days): void {
            if ($cost != 0.0) {
                $days[$day][$feature] = ($days[$day][$feature] ?? 0.0) + $cost;
            }
        };
        $before = fn (string $day): bool => $from === null || $day < $from;

        // Before the record: what each feature kept for itself.
        foreach ($this->voices->dailyCost() as $day => $bySource) {
            if (! $before((string) $day)) {
                continue;
            }
            foreach ($bySource as $source => $cost) {
                $add((string) $day, match ($source) {
                    'demo' => self::DEMO,
                    'admin' => self::TEAM,
                    default => self::MEMBER_VOICES,
                }, (float) $cost);
            }
        }
        foreach ($this->agentDays(chats: true) as $day => $cost) {
            if ($before($day)) {
                $add($day, self::AGENTS, $cost);
            }
        }
        foreach ($this->transcriptionDays() as $day => $cost) {
            if ($before($day)) {
                $add($day, self::SPEECH_TO_TEXT, $cost);
            }
        }
        foreach ($this->dubDays() as $day => $cost) {
            if ($before($day)) {
                $add($day, self::DUBBING, $cost);
            }
        }

        // The real-time voice of agent calls is the caller's browser's count, before and after.
        foreach ($this->agentDays(chats: false) as $day => $cost) {
            $add($day, self::AGENTS, $cost);
        }

        // From the record's first whole day: every answered request, once.
        $ledger = ['calls_30d' => 0, 'fallback_priced_calls_30d' => 0, 'sources_30d' => []];
        if ($from !== null) {
            $since30 = $this->now->copy()->setTimezone('UTC')->subDays(30)->startOfDay()->format('Y-m-d');
            $sources = [];
            $rows = DB::table(ProviderSpendLedger::TABLE)
                ->where('hour', '>=', $from.' 00:00:00')
                ->selectRaw('substr(hour, 1, 10) as day, source, provider, model, sum(calls) as calls, sum(fallback_priced_calls) as fallback_priced_calls, sum(cost_usd) as cost_usd')
                ->groupByRaw('substr(hour, 1, 10), source, provider, model')
                ->orderByRaw('substr(hour, 1, 10)')
                ->get();
            foreach ($rows as $row) {
                $day = (string) $row->day;
                $feature = ProviderSpendLedger::feature((string) $row->source);
                $add($day, in_array($feature, self::FEATURES, true) ? $feature : self::OTHER, (float) $row->cost_usd);
                if ($day >= $since30) {
                    $ledger['calls_30d'] += (int) $row->calls;
                    $ledger['fallback_priced_calls_30d'] += (int) $row->fallback_priced_calls;
                    $key = $row->source.'|'.$row->model;
                    $sources[$key] ??= ['source' => (string) $row->source, 'feature' => $feature, 'provider' => (string) $row->provider, 'model' => (string) $row->model, 'calls' => 0, 'cost_usd' => 0.0];
                    $sources[$key]['calls'] += (int) $row->calls;
                    $sources[$key]['cost_usd'] += (float) $row->cost_usd;
                }
            }
            usort($sources, fn (array $a, array $b): int => $b['cost_usd'] <=> $a['cost_usd']);
            $ledger['sources_30d'] = array_map(fn (array $s): array => ['cost_usd' => round($s['cost_usd'], 6)] + $s, $sources);
        }

        ksort($days);
        $since30 = $this->now->copy()->setTimezone('UTC')->subDays(30)->startOfDay()->format('Y-m-d');

        return [
            'ledger_from' => $from,
            'features' => self::FEATURES,
            'daily' => array_map(fn (array $d): array => array_map(fn (float $c): float => round($c, 6), $d), $days),
            'monthly' => $this->monthly($days, $from),
            'last_30d' => self::sum(array_filter($days, fn (string $day): bool => $day >= $since30, ARRAY_FILTER_USE_KEY)),
            'all_time' => self::sum($days),
            'ledger' => $ledger,
        ];
    }

    /**
     * Every month from the first cost to this one, empty ones included.
     *
     * @param  array<string, array<string, float>>  $days
     * @return list<array{month: string, by_feature: array<string, float>, total: float, basis: string}>
     */
    private function monthly(array $days, ?string $from): array
    {
        if ($days === []) {
            return [];
        }
        $months = [];
        $cursor = Carbon::createFromFormat('Y-m-d', substr((string) array_key_first($days), 0, 7).'-01', 'UTC')->startOfMonth();
        $last = $this->now->copy()->setTimezone('UTC')->startOfMonth();
        while ($cursor->lessThanOrEqualTo($last)) {
            $months[$cursor->format('Y-m')] = [];
            $cursor->addMonthNoOverflow();
        }
        foreach ($days as $day => $byFeature) {
            $months[substr($day, 0, 7)][$day] = $byFeature;
        }
        ksort($months);

        $rows = [];
        foreach ($months as $month => $its) {
            $monthEnd = Carbon::createFromFormat('Y-m-d', $month.'-01', 'UTC')->endOfMonth()->format('Y-m-d');
            $rows[] = ['month' => (string) $month] + self::sum($its) + [
                // Which way the month was counted: each feature's own figure, the record of every reply, or part each.
                'basis' => match (true) {
                    $from === null || $monthEnd < $from => 'features',
                    $month.'-01' >= $from => 'record',
                    default => 'both',
                },
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, array<string, float>>  $days
     * @return array{by_feature: array<string, float>, total: float}
     */
    private static function sum(array $days): array
    {
        $by = array_fill_keys(self::FEATURES, 0.0);
        foreach ($days as $byFeature) {
            foreach ($byFeature as $feature => $cost) {
                $by[$feature] = ($by[$feature] ?? 0.0) + $cost;
            }
        }
        $by = array_map(fn (float $c): float => round($c, 6), $by);

        return ['by_feature' => $by, 'total' => round(array_sum($by), 6)];
    }

    /**
     * Agent conversations' own cost by the day they started: the written chats
     * ($chats) or the calls.
     *
     * @return array<string, float>
     */
    private function agentDays(bool $chats): array
    {
        if (! Schema::hasTable('agent_conversations') || ! Schema::hasColumn('agent_conversations', 'cost_usd')) {
            return [];
        }
        $query = DB::table('agent_conversations')->whereNotNull('started_at')->whereNotNull('cost_usd');
        $chats ? $query->whereIn('channel', self::CHAT_CHANNELS) : $query->where(fn ($q) => $q->whereNotIn('channel', self::CHAT_CHANNELS)->orWhereNull('channel'));

        return $this->byDay($query, 'started_at', 'cost_usd');
    }

    /** @return array<string, float> */
    private function transcriptionDays(): array
    {
        if (! Schema::hasTable('transcriptions') || ! Schema::hasColumn('transcriptions', 'cost_usd')) {
            return [];
        }

        return $this->byDay(DB::table('transcriptions')->whereNotNull('cost_usd'), 'created_at', 'cost_usd');
    }

    /**
     * Dubs keep no cost: it is worked out from each one's report, as the dubbing
     * page does (a dub removed afterwards was still made).
     *
     * @return array<string, float>
     */
    private function dubDays(): array
    {
        if (! Schema::hasTable('video_dubs')) {
            return [];
        }
        $days = [];
        foreach (DB::table('video_dubs')->whereIn('status', [VideoDub::READY, VideoDub::REMOVED])->whereNotNull('report')->select(['created_at', 'report'])->cursor() as $dub) {
            $report = is_string($dub->report) ? json_decode($dub->report, true) : null;
            $cost = (float) (VideoDubbing::cost(is_array($report) ? $report : null)['total'] ?? 0.0);
            if ($cost > 0) {
                $day = substr((string) $dub->created_at, 0, 10);
                $days[$day] = ($days[$day] ?? 0.0) + $cost;
            }
        }

        return $days;
    }

    /** @return array<string, float> */
    private function byDay($query, string $dateColumn, string $sumColumn): array
    {
        return $query
            ->selectRaw("substr({$dateColumn}, 1, 10) as day, sum({$sumColumn}) as cost")
            ->groupByRaw("substr({$dateColumn}, 1, 10)")
            ->pluck('cost', 'day')
            ->map(fn ($cost): float => (float) $cost)
            ->all();
    }
}
