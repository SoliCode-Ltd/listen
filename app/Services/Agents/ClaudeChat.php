<?php

namespace App\Services\Agents;

use App\Models\Agent;
use App\Support\Agents\AgentAccess;
use App\Support\ProviderSpendLedger;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The agents' written chat (AgentChats: the website's chat, the link page's and WhatsApp)
 * answered by Claude, on Anthropic's Messages API, in front of today's text model
 * (GeminiClient::converse), which answers whenever Claude does not.
 *
 * - Who it answers for is set in Agents → Settings (mode(): off, Listen's own agents, every
 *   agent; off unless the admin chooses), on a server that has its key (services.anthropic).
 *   A chat in the Listen apps is always answered by today's model: the iPhone app's consent
 *   page names the one company its members' words go to.
 * - converse() is one round: the instructions (the part before "# Today" kept in Claude's cache),
 *   the conversation and the agent's tools in; its words or tool calls, the tokens it counted
 *   and what they cost out, or why it gave nothing. Nothing is retried here: the reply goes to
 *   today's model at once. Every round it answered is added to the site's record of what the
 *   providers cost (ProviderSpendLedger), the ones that gave nothing too.
 * - A model with no prices in listen.agents.claude_chat.prices is never asked: what it costs
 *   could not be counted.
 * - A refused key, billing or model, or a spending limit reached, pauses Claude for
 *   pause_minutes; three busy, slow or refused answers in two minutes (a request it would not
 *   take among them: one visitor's words never pause it alone), for busy_minutes. Meanwhile
 *   today's model answers every chat with no time lost; then Claude is tried again by itself.
 *   Agents → Settings shows the pause, the last answer and the last failure, and can end the
 *   pause at once (resume()).
 *
 * It calls the API with Laravel's HTTP client, as the site's other model clients do, so the
 * tests' fakes cover it and the servers (whose packages are installed by hand) need nothing new.
 */
class ClaudeChat
{
    public const OFF = 'off';

    public const HOUSE = 'house';

    public const EVERYONE = 'everyone';

    /** Agents → Settings: who Claude answers for. */
    public const SETTING = 'agents_chat_model';

    private const PAUSE = 'agents:claude-chat:pause';

    private const FAILS = 'agents:claude-chat:fails';

    private const LAST_OK = 'agents:claude-chat:ok';

    private const LAST_FAILED = 'agents:claude-chat:failed';

    /** Where the conversation's own time begins in the chat instructions (AgentInstructions::build). */
    private const TODAY = "\n\n# Today\n";

    public static function mode(): string
    {
        $mode = (string) AgentAccess::setting(self::SETTING, self::OFF);

        return in_array($mode, [self::HOUSE, self::EVERYONE], true) ? $mode : self::OFF;
    }

    public static function hasKey(): bool
    {
        return trim((string) config('services.anthropic.api_key')) !== '';
    }

    public static function model(): string
    {
        return (string) config('listen.agents.claude_chat.model', 'claude-haiku-5-5') ?: 'claude-haiku-5-5';
    }

    /** Whether Claude answers this agent's chat now (never one in the apps, never while paused). */
    public static function answers(Agent $agent, bool $inApp): bool
    {
        $mode = self::mode();
        if ($mode === self::OFF || $inApp || ! self::hasKey()) {
            return false;
        }
        if ($mode === self::HOUSE && ! $agent->setting('house')) {
            return false;
        }

        return self::priced(self::model()) && self::paused() === null;
    }

    /** Whether the model's prices are known (listen.agents.claude_chat.prices). */
    public static function priced(string $model): bool
    {
        $price = ((array) config('listen.agents.claude_chat.prices', []))[$model] ?? null;

        return is_array($price) && (float) ($price['in'] ?? 0) > 0 && (float) ($price['out'] ?? 0) > 0;
    }

    /** The most seconds Claude may take on one reply, its rounds together. */
    public static function seconds(): int
    {
        return max(4, min(20, (int) config('listen.agents.claude_chat.seconds', 12)));
    }

    /**
     * Why and until when Claude is paused, or null.
     *
     * @return array{why: string, since: string, until: string}|null
     */
    public static function paused(): ?array
    {
        $pause = rescue(fn () => Cache::get(self::PAUSE), null, false);
        if (! is_array($pause) || ! isset($pause['until']) || now()->gte((string) $pause['until'])) {
            return null;
        }

        return $pause;
    }

    /** Ends a pause at once ("Try Claude again now" in Agents → Settings). */
    public static function resume(): void
    {
        rescue(function (): void {
            Cache::forget(self::PAUSE);
            Cache::forget(self::FAILS);
        }, null, false);
    }

    /**
     * When Claude last answered, and when it last failed and why.
     *
     * @return array{ok: ?string, failed: ?array{at: string, why: string}}
     */
    public static function last(): array
    {
        $ok = rescue(fn () => Cache::get(self::LAST_OK), null, false);
        $failed = rescue(fn () => Cache::get(self::LAST_FAILED), null, false);

        return ['ok' => is_string($ok) ? $ok : null, 'failed' => is_array($failed) ? $failed : null];
    }

    /**
     * One round of a chat reply. $messages are Claude's own (messagesFrom(), then its answers and
     * the tools' results as they came); on the last round ($wordsOnly) the tools stay declared
     * but none may be called.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @param  array<int, array<string, mixed>>  $tools  the agent's tools, as today's model takes them
     * @return array{ok: bool, why?: string, text?: string, calls?: array<int, array{id: string, name: string, args: array<string, mixed>}>, content?: mixed, usage: array{in: int, out: int, cached: int, written: int}, cost: float, model: string}
     */
    public function converse(string $system, array $messages, array $tools, int $timeout, bool $wordsOnly = false): array
    {
        $model = self::model();
        $none = ['in' => 0, 'out' => 0, 'cached' => 0, 'written' => 0];
        $failed = fn (string $why): array => ['ok' => false, 'why' => $why, 'usage' => $none, 'cost' => 0.0, 'model' => $model];
        try {
            $response = Http::withHeaders([
                'x-api-key' => trim((string) config('services.anthropic.api_key')),
                'anthropic-version' => (string) config('services.anthropic.version', '2026-10-21'),
            ])->acceptJson()->asJson()->connectTimeout(3)->timeout(max(2, $timeout))
                ->post((string) config('services.anthropic.url', 'https://api.anthropic.com/v1/messages'), self::body($model, $system, $messages, $tools, $wordsOnly));
        } catch (ConnectionException) {
            self::busy('timeout');

            return $failed('timeout');
        } catch (\Throwable $e) {
            // Whatever it was, it counts as a busy answer: one that comes back every time pauses it.
            Log::warning('Claude chat request failed: '.$e->getMessage());
            self::busy('error');

            return $failed('error');
        }
        if (! $response->successful()) {
            return $failed(self::refused($response));
        }

        // Claude's own content, kept as it came (its tool calls' inputs stay objects) to be sent
        // back with the tools' results.
        $raw = json_decode($response->body());
        $json = (array) $response->json();
        $usage = self::usageOf((array) ($json['usage'] ?? []));
        $model = (string) ($json['model'] ?? $model) ?: $model;
        $cost = self::cost($usage, $model);
        // Paid for whatever it gave, words or not.
        ProviderSpendLedger::add(ProviderSpendLedger::ANTHROPIC, $model, $cost,
            ['input' => $usage['in'], 'cached' => $usage['cached'], 'output' => $usage['out'], 'fallback' => ! self::priced($model)]);
        $text = '';
        $calls = [];
        foreach ((array) ($json['content'] ?? []) as $block) {
            if (! is_array($block)) {
                continue;
            }
            if (($block['type'] ?? '') === 'text' && is_string($block['text'] ?? null)) {
                $text .= $block['text'];
            }
            if (($block['type'] ?? '') === 'tool_use' && isset($block['id'], $block['name'])) {
                $calls[] = ['id' => (string) $block['id'], 'name' => (string) $block['name'], 'args' => is_array($block['input'] ?? null) ? $block['input'] : []];
            }
        }
        $stop = (string) ($json['stop_reason'] ?? '');
        // Words cut short, a refusal, or nothing at all: today's model answers instead (the tokens
        // Claude counted are still paid for).
        $why = match (true) {
            $stop === 'refusal' => 'refusal',
            $stop === 'max_tokens' => 'max_tokens',
            $stop === 'tool_use' && $calls === [] => 'empty',
            $stop !== 'tool_use' && trim($text) === '' => 'empty',
            ! in_array($stop, ['end_turn', 'tool_use', 'stop_sequence'], true) => 'stop_'.preg_replace('/[^a-z_]/', '', $stop),
            default => null,
        };
        if ($why !== null) {
            self::failure($why);

            return ['ok' => false, 'why' => $why, 'usage' => $usage, 'cost' => $cost, 'model' => $model];
        }
        self::answeredRound();

        return [
            'ok' => true,
            'text' => trim($text),
            'calls' => $stop === 'tool_use' ? $calls : [],
            'content' => is_object($raw) && isset($raw->content) ? $raw->content : [],
            'usage' => $usage,
            'cost' => $cost,
            'model' => $model,
        ];
    }

    /**
     * The request for one round, as sent: the instructions in two parts (the long one ending in
     * a cache mark, the time of day after it), the conversation, the tools in Claude's form, and
     * little thinking (none on a model that allows none) for a quick, short reply.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @param  array<int, array<string, mixed>>  $tools
     * @return array<string, mixed>
     */
    public static function body(string $model, string $system, array $messages, array $tools, bool $wordsOnly = false): array
    {
        $body = [
            'model' => $model,
            'max_tokens' => max(256, min(8000, (int) config('listen.agents.claude_chat.max_tokens', 2000))),
            'system' => self::systemFrom($system),
            'messages' => $messages,
        ];
        if ($tools !== []) {
            $body['tools'] = self::toolsFrom($tools);
            $body['tool_choice'] = ['type' => $wordsOnly ? 'none' : 'auto'];
        }
        $effort = (string) config('listen.agents.claude_chat.effort', 'low');
        $body['output_config'] = ['effort' => in_array($effort, ['low', 'medium', 'high'], true) ? $effort : 'low'];
        // Each model's own way to think least: Haiku none at all, Sonnet 5.5 only between tool
        // calls; the others (which refuse both) as little as the effort says.
        $thinking = match (true) {
            str_starts_with($model, 'claude-haiku-5') => ['type' => 'disabled'],
            $model === 'claude-sonnet-5-5' => ['type' => 'between_tools'],
            default => null,
        };
        if ($thinking !== null) {
            $body['thinking'] = $thinking;
        }

        return $body;
    }

    /**
     * The chat instructions as Claude's system blocks: everything before "# Today" (the agent,
     * its facts and rules, the same for every reply) kept in Claude's cache, the time of day and
     * anything after it (an update during the conversation) read fresh.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function systemFrom(string $system): array
    {
        $at = strrpos($system, self::TODAY);
        if ($at === false || $at === 0) {
            return [['type' => 'text', 'text' => $system, 'cache_control' => ['type' => 'ephemeral']]];
        }

        return [
            ['type' => 'text', 'text' => substr($system, 0, $at), 'cache_control' => ['type' => 'ephemeral']],
            ['type' => 'text', 'text' => trim(substr($system, $at))],
        ];
    }

    /**
     * The conversation as today's model has it (AgentChats::history: words only, the customer's
     * turn first and last, the two sides one after the other) in Claude's form.
     *
     * @param  array<int, array{role: string, parts: array<int, array<string, mixed>>}>  $contents
     * @return array<int, array{role: string, content: string}>
     */
    public static function messagesFrom(array $contents): array
    {
        $messages = [];
        foreach ($contents as $turn) {
            $role = ($turn['role'] ?? '') === 'model' ? 'assistant' : 'user';
            $words = self::trimmed(implode("\n", array_filter(array_map(fn ($p): string => is_array($p) && is_string($p['text'] ?? null) ? $p['text'] : '', (array) ($turn['parts'] ?? [])), 'strlen')));
            if ($words === '') {
                continue;
            }
            if ($messages !== [] && $messages[array_key_last($messages)]['role'] === $role) {
                $messages[array_key_last($messages)]['content'] .= "\n".$words;
            } else {
                $messages[] = ['role' => $role, 'content' => $words];
            }
        }
        while ($messages !== [] && $messages[0]['role'] !== 'user') {
            array_shift($messages);
        }

        // The customer's turn comes last, or there is nothing for Claude to answer (it takes no
        // answer of its own begun for it): today's model answers.
        return $messages !== [] && $messages[array_key_last($messages)]['role'] === 'user' ? $messages : [];
    }

    /** Words without the spaces around them, every kind (a no-break space, an ideographic one). */
    public static function trimmed(string $text): string
    {
        return preg_replace('/^[\s\p{Z}\x{200B}-\x{200F}\x{2060}\x{FEFF}]+|[\s\p{Z}\x{200B}-\x{200F}\x{2060}\x{FEFF}]+$/u', '', $text) ?? trim($text);
    }

    /**
     * The agent's tools (LiveSession::tools, written for today's model) in Claude's form: the
     * same names and descriptions, their parameters as JSON Schema.
     *
     * @param  array<int, array<string, mixed>>  $tools
     * @return array<int, array<string, mixed>>
     */
    public static function toolsFrom(array $tools): array
    {
        return array_values(array_map(fn (array $tool): array => [
            'name' => (string) $tool['name'],
            'description' => (string) ($tool['description'] ?? ''),
            'input_schema' => self::schema((array) ($tool['parameters'] ?? ['type' => 'OBJECT', 'properties' => []])),
        ], $tools));
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>|\stdClass
     */
    private static function schema(array $node, bool $isProperties = false): array|\stdClass
    {
        $out = [];
        foreach ($node as $key => $value) {
            if (! $isProperties && $key === 'type' && is_string($value)) {
                $out[$key] = strtolower($value);
            } elseif (! $isProperties && in_array($key, ['enum', 'required'], true)) {
                $out[$key] = $value;
            } else {
                $out[$key] = is_array($value) ? self::schema($value, ! $isProperties && $key === 'properties') : $value;
            }
        }
        // An object with no properties is still an object to the API, never a list.
        if ($isProperties && $out === []) {
            return new \stdClass;
        }

        return $out;
    }

    /**
     * Dollars a round cost: what was read (from the cache at its price, written to it at its
     * price) and what was written, at the model's prices (a model's own cache price where it
     * has one: Sonnet 5.5 and Opus 5.5 read from it at half the usual).
     *
     * @param  array{in: int, out: int, cached: int, written: int}  $usage
     */
    public static function cost(array $usage, ?string $model = null): float
    {
        $prices = (array) config('listen.agents.claude_chat.prices', []);
        $price = (array) ($prices[$model ?? self::model()] ?? $prices[self::model()] ?? ['in' => 0.10, 'out' => 0.50]);
        $in = (float) ($price['in'] ?? 0);
        $out = (float) ($price['out'] ?? 0);
        if (isset($price['long_above']) && $usage['in'] > (int) $price['long_above']) {
            $in = (float) ($price['long_in'] ?? $in);
            $out = (float) ($price['long_out'] ?? $out);
        }
        $read = (float) ($price['cache_read'] ?? config('listen.agents.claude_chat.cache_read', 0.1));
        $write = (float) config('listen.agents.claude_chat.cache_write', 1.25);
        $plain = max(0, $usage['in'] - $usage['cached'] - $usage['written']);

        return round(($plain * $in + $usage['cached'] * $in * $read + $usage['written'] * $in * $write + $usage['out'] * $out) / 1e6, 6);
    }

    /**
     * @param  array<string, mixed>  $usage
     * @return array{in: int, out: int, cached: int, written: int}
     */
    private static function usageOf(array $usage): array
    {
        $read = max(0, (int) ($usage['cache_read_input_tokens'] ?? 0));
        $written = max(0, (int) ($usage['cache_creation_input_tokens'] ?? 0));

        return [
            // Everything it read: the new part, the part read from its cache and the part written to it.
            'in' => max(0, (int) ($usage['input_tokens'] ?? 0)) + $read + $written,
            'out' => max(0, (int) ($usage['output_tokens'] ?? 0)),
            'cached' => $read,
            'written' => $written,
        ];
    }

    /** Why Claude refused, and the pause that follows (by status, error type and code, never its words). */
    private static function refused(Response $response): string
    {
        $status = $response->status();
        $type = (string) data_get($response->json(), 'error.type', '');
        $code = (string) data_get($response->json(), 'error.details.error_code', '');
        $why = 'http_'.$status.($type !== '' ? ' '.preg_replace('/[^a-z_]/', '', $type) : '').($code !== '' ? ' '.preg_replace('/[^a-z_]/', '', $code) : '');
        // The key, the billing, the model or a spending limit: every reply would be refused the
        // same way until someone acts. A request it would not take (400) may be one visitor's
        // words: it counts as a busy answer, so only three in two minutes pause it.
        if (in_array($status, [401, 402, 403, 404], true) || ($status === 429 && $code === 'enforced_spend_limit_reached')) {
            self::pause($why, max(5, (int) config('listen.agents.claude_chat.pause_minutes', 60)));
            Log::error('Claude chat paused: the text model answers alone for now.', ['why' => $why]);
        } elseif ($status === 429) {
            // Too many requests a minute: the time it asks for, within reason.
            $wait = max(30, min(600, (int) $response->header('retry-after')));
            self::pause($why, (int) ceil($wait / 60));
        } else {
            self::busy($why);
        }

        return $why;
    }

    /** A busy or slow answer: the third in two minutes pauses Claude for busy_minutes. */
    private static function busy(string $why): void
    {
        self::failure($why);
        $fails = (int) rescue(function (): int {
            Cache::add(self::FAILS, 0, now()->addMinutes(2));

            return (int) Cache::increment(self::FAILS);
        }, 0, false);
        if ($fails >= 3) {
            self::pause($why, max(1, (int) config('listen.agents.claude_chat.busy_minutes', 5)));
        }
    }

    private static function pause(string $why, int $minutes): void
    {
        self::failure($why);
        rescue(fn () => Cache::put(self::PAUSE, ['why' => $why, 'since' => now()->toIso8601String(), 'until' => now()->addMinutes($minutes)->toIso8601String()], now()->addMinutes($minutes)), null, false);
        rescue(fn () => Cache::forget(self::FAILS), null, false);
    }

    private static function failure(string $why, ?string $log = null): void
    {
        rescue(fn () => Cache::put(self::LAST_FAILED, ['at' => now()->toIso8601String(), 'why' => $why], now()->addDays(30)), null, false);
        if ($log !== null) {
            Log::warning($log);
        }
    }

    /** A round it answered: the busy count starts again. */
    private static function answeredRound(): void
    {
        rescue(function (): void {
            if (Cache::has(self::FAILS)) {
                Cache::forget(self::FAILS);
            }
        }, null, false);
    }

    /** A reply Claude wrote, words and all (Agents → Settings: "Last reply written by Claude"). */
    public static function wrote(): void
    {
        rescue(function (): void {
            $last = Cache::get(self::LAST_OK);
            // At most once a minute: a busy chat does not write to the cache on every reply.
            if (! is_string($last) || now()->subMinute()->gte($last)) {
                Cache::put(self::LAST_OK, now()->toIso8601String(), now()->addDays(30));
            }
        }, null, false);
    }
}
