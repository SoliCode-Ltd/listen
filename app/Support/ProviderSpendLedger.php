<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The record of every answered request to a paid provider (table provider_spend),
 * added up by the hour, the model and where in the site it was asked from.
 *
 * It is written once per reply by the HTTP client's global middleware
 * (App\Support\GeminiSpend::middleware), and by App\Services\Agents\ClaudeChat for
 * each round Claude answers, whether or not the request belonged to a
 * voice, so nothing the site asks a provider for is left out: voice design, voice
 * cloning, the agents' own reading and summaries, transcript translation, the
 * content check before a voice starts, commands, and voices that failed.
 *
 * What it cannot see: the real-time voice of an agent call (the caller's browser
 * talks to the provider itself; the call keeps its own cost), a request that
 * timed out on our side, and what the other site (staging) asked for with the
 * same account. The provider's own bill is the only full figure; this is the
 * site's count, to be set beside it (App\Services\Analytics\ProviderCosts).
 */
final class ProviderSpendLedger
{
    public const TABLE = 'provider_spend';

    public const GEMINI = 'gemini';

    public const CLOUD_TTS = 'google_cloud_tts';

    /** The agents' written chat when Claude writes it (App\Services\Agents\ClaudeChat adds its own rounds). */
    public const ANTHROPIC = 'anthropic';

    /** @var array{0: bool, 1: float}|null whether the table is there, and when that was checked */
    private static ?array $table = null;

    /** @var list<string> sources named by the code itself (within()) */
    private static array $named = [];

    /** @var list<string> queue jobs being worked, innermost last */
    private static array $jobs = [];

    /**
     * One reply's counts, added to its hour.
     *
     * @param  array{input?: int, audio_input?: int, cached?: int, output?: int, characters?: int, fallback?: bool}  $counts
     */
    public static function add(string $provider, string $model, float $costUsd, array $counts = [], ?Carbon $at = null): void
    {
        if (! self::ready()) {
            return;
        }

        try {
            $t = self::TABLE;
            $now = Carbon::now('UTC');
            $n = static fn (string $key): int => max(0, (int) ($counts[$key] ?? 0));
            $cost = number_format(max(0.0, $costUsd), 8, '.', '');
            $fallback = ($counts['fallback'] ?? false) ? 1 : 0;

            DB::table($t)->upsert(
                [[
                    'hour' => ($at ?? $now)->copy()->setTimezone('UTC')->startOfHour()->format('Y-m-d H:i:s'),
                    'provider' => mb_substr($provider, 0, 30),
                    'model' => mb_substr($model !== '' ? $model : 'unknown', 0, 80),
                    'source' => mb_substr(self::source(), 0, 120),
                    'calls' => 1,
                    'input_tokens' => $n('input'),
                    'audio_input_tokens' => $n('audio_input'),
                    'cached_tokens' => $n('cached'),
                    'output_tokens' => $n('output'),
                    'characters' => $n('characters'),
                    'cost_usd' => $cost,
                    'fallback_priced_calls' => $fallback,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]],
                ['hour', 'provider', 'model', 'source'],
                [
                    'calls' => DB::raw("{$t}.calls + 1"),
                    'input_tokens' => DB::raw("{$t}.input_tokens + ".$n('input')),
                    'audio_input_tokens' => DB::raw("{$t}.audio_input_tokens + ".$n('audio_input')),
                    'cached_tokens' => DB::raw("{$t}.cached_tokens + ".$n('cached')),
                    'output_tokens' => DB::raw("{$t}.output_tokens + ".$n('output')),
                    'characters' => DB::raw("{$t}.characters + ".$n('characters')),
                    'cost_usd' => DB::raw("{$t}.cost_usd + {$cost}"),
                    'fallback_priced_calls' => DB::raw("{$t}.fallback_priced_calls + {$fallback}"),
                    'updated_at' => $now,
                ]
            );
        } catch (\Throwable $e) {
            // A voice is never held up by its bookkeeping; the table is looked for again.
            self::$table = null;
            Log::warning('Provider spend: a reply could not be recorded.', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Whether the table is there. Migrations are run by hand, so a queue worker
     * started before this one asks again every ten minutes.
     */
    public static function ready(): bool
    {
        [$has, $checkedAt] = self::$table ?? [false, 0.0];
        if (! $has && microtime(true) - $checkedAt > 600) {
            $has = (bool) rescue(fn (): bool => Schema::hasTable(self::TABLE), false, false);
            self::$table = [$has, microtime(true)];
        }

        return $has;
    }

    /** For tests and after a migration in the same process. */
    public static function forgetTable(): void
    {
        self::$table = null;
    }

    // ---------------------------------------------------------------------
    // Where a request was asked from

    /**
     * Run $work with its requests recorded under $source ("command:tts:showcase").
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function within(string $source, callable $work): mixed
    {
        self::$named[] = $source;
        try {
            return $work();
        } finally {
            array_pop(self::$named);
        }
    }

    public static function enterJob(string $name): void
    {
        self::$jobs[] = class_basename($name);
    }

    public static function leaveJob(): void
    {
        array_pop(self::$jobs);
    }

    /**
     * The part of the site asking now: named by the code, else the queue job being
     * worked, else the page's route, else the command or script.
     */
    public static function source(): string
    {
        if (self::$named !== []) {
            return (string) end(self::$named);
        }
        if (self::$jobs !== []) {
            return 'job:'.end(self::$jobs);
        }

        try {
            $route = app()->bound('request') ? request()->route() : null;
            if ($route !== null) {
                return 'route:'.($route->getName() ?: trim($route->uri(), '/'));
            }
            if (app()->runningInConsole()) {
                $argv = (array) ($_SERVER['argv'] ?? []);
                $script = basename((string) ($argv[0] ?? ''));

                return $script === 'artisan'
                    ? 'command:'.((string) ($argv[1] ?? '') ?: 'artisan')
                    : 'script:'.($script ?: 'console');
            }
        } catch (\Throwable) {
            // Falls through.
        }

        return 'unknown';
    }

    /**
     * The name the dashboard gives a source (config analytics.spend_features:
     * the first pattern that matches, in order).
     */
    public static function feature(string $source): string
    {
        foreach ((array) config('analytics.spend_features', []) as $pattern => $label) {
            if (fnmatch((string) $pattern, $source, FNM_CASEFOLD)) {
                return (string) $label;
            }
        }

        return 'Other';
    }

    // ---------------------------------------------------------------------
    // Google Cloud voices: billed by the character sent

    public static function isCloudTts(RequestInterface $request): bool
    {
        return strtolower($request->getUri()->getHost()) === 'texttospeech.googleapis.com'
            && str_contains($request->getUri()->getPath(), ':synthesize');
    }

    /**
     * An answered Google Cloud voice request: the characters it sent, at the
     * voice's price per character (config analytics.google_cloud_tts).
     */
    public static function cloudTts(RequestInterface $request, ResponseInterface $response): void
    {
        if ($response->getStatusCode() !== 200 || ! self::ready()) {
            return;
        }

        try {
            $body = $request->getBody();
            if (! $body->isSeekable()) {
                return;
            }
            $at = $body->tell();
            try {
                $body->rewind();
                $sent = json_decode($body->getContents(), true);
            } finally {
                $body->seek($at);
            }
            if (! is_array($sent)) {
                return;
            }

            $input = (array) ($sent['input'] ?? []);
            $text = (string) ($input['text'] ?? $input['ssml'] ?? $input['markup'] ?? '');
            $characters = mb_strlen($text);
            $voice = (string) ($sent['voice']['name'] ?? '');
            [$tier, $rate] = self::cloudTtsRate($voice);

            self::add(self::CLOUD_TTS, $tier, $characters / 1_000_000 * $rate, ['characters' => $characters]);
        } catch (\Throwable $e) {
            Log::warning('Provider spend: a Google Cloud voice reply could not be counted.', ['error' => $e->getMessage()]);
        }
    }

    /**
     * @return array{0: string, 1: float} the voice's kind and its USD per million characters
     */
    public static function cloudTtsRate(string $voice): array
    {
        $voice = strtolower($voice);
        foreach ((array) config('analytics.google_cloud_tts.per_million_chars', []) as $pattern => $rate) {
            if ($pattern !== '' && str_contains($voice, (string) $pattern)) {
                return [(string) $pattern, (float) $rate];
            }
        }

        return ['standard', (float) config('analytics.google_cloud_tts.default_per_million_chars', 4)];
    }
}
