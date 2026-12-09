<?php

namespace App\Support;

use App\Mcp\McpAccess;
use App\Models\Plan;
use App\Services\Api\ApiSpeechService;
use App\Support\Api\ApiFeatureGate;
use App\Support\Transcription\TranscriptionAccess;
use Illuminate\Support\Collection;

/**
 * What each plan gives a member inside a connected AI app, read from the plans as they are
 * now: the plans on sale whose members may connect (App\Mcp\McpAccess), cheapest first, and
 * for each one the limits and options the AI apps' tools apply (app/Mcp/Tools).
 *
 * Every value comes from the code that enforces it, never from the pricing card's own text,
 * so the page cannot promise what a request would be refused: the longest text and the file
 * types are the developer API's (ApiSpeechService), the options are ApiFeatureGate's. The
 * labels are the pricing page's, so a line is called the same on both pages. No prices: they
 * depend on the visitor's country, and the pages that show this are kept for every visitor.
 */
final class AiAppPlans
{
    public const MINUTES = 'voice_minutes';

    public const CREDITS = 'credits';

    public const MAX_TEXT = 'max_chars_per_request';

    public const MONTHLY = 'monthly_requests';

    public const DAILY = 'daily_requests';

    public const FORMATS = 'download_formats';

    public const DIALOGUE = 'dialogue';

    public const DIRECTION = 'custom_prompt';

    public const ENVIRONMENTS = 'sound_environments';

    public const CLONED = 'voice_cloning';

    public const HISTORY = 'audio_kept';

    public const SPEECH_TO_TEXT = 'speech_to_text';

    /** The rows, in the order the table lists them. */
    public const ROWS = [
        self::MINUTES, self::CREDITS, self::MAX_TEXT, self::MONTHLY, self::DAILY, self::FORMATS, self::DIALOGUE,
        self::DIRECTION, self::ENVIRONMENTS, self::CLONED, self::HISTORY, self::SPEECH_TO_TEXT,
    ];

    /**
     * The monthly plans on sale whose members may connect an AI app, cheapest first.
     *
     * @return Collection<int, Plan>
     */
    public static function plans(): Collection
    {
        // Read fresh each time (a handful of rows), so a plan edited in the admin shows at once.
        try {
            return Plan::query()->where('is_active', true)->where('price_cents', '>', 0)
                ->where(fn ($query) => $query->whereNull('kind')->orWhere('kind', 'subscription'))
                ->orderBy('price_cents')->get()
                ->filter(fn (Plan $plan): bool => ! $plan->isPack() && McpAccess::enabled($plan))
                ->values();
        } catch (\Throwable) {
            return collect();
        }
    }

    /**
     * The table: the plans' names, and a row for every limit or option at least one of them
     * has. `differs`: the plans do not all give the same on that row.
     *
     * @return array{plans: array<int, string>, rows: array<int, array{key: string, label: string, values: array<int, ?string>, differs: bool}>}
     */
    public static function table(string $locale): array
    {
        $plans = self::plans();
        $rows = [];
        foreach (self::ROWS as $key) {
            $values = $plans->map(fn (Plan $plan): ?string => self::value($plan, $key, $locale))->all();
            if (array_filter($values, fn (?string $value): bool => $value !== null) === []) {
                continue;
            }
            // Where only some plans cap the day, the others say so instead of a dash that would read as "none".
            if ($key === self::DAILY) {
                $values = array_map(fn (?string $value): string => $value ?? self::word('unlimited', $locale), $values);
            }
            $rows[] = ['key' => $key, 'label' => self::label($key, $locale), 'values' => $values, 'differs' => count(array_unique($values)) > 1];
        }

        return ['plans' => $plans->map(fn (Plan $plan): string => self::name($plan, $locale))->all(), 'rows' => $rows];
    }

    /**
     * What this plan gives on a row, as the page says it; null when the plan does not include it.
     */
    public static function value(Plan $plan, string $key, string $locale): ?string
    {
        return match ($key) {
            // The month's audio: the plan's credits at Credits::PER_SECOND a second.
            self::MINUTES => self::measure($plan, $key) > 0
                ? self::word('voice_minutes_value', $locale, ['count' => number_format(self::measure($plan, $key))])
                : null,
            self::CREDITS => number_format(self::measure($plan, $key)),
            self::MAX_TEXT => self::word('chars', $locale, ['count' => number_format(self::measure($plan, $key))]),
            self::MONTHLY => PlanUsageGuard::hasUnlimitedRequests($plan)
                ? self::word('unlimited', $locale)
                : number_format(PlanUsageGuard::planRequests($plan)),
            self::DAILY => PlanUsageGuard::dailyRequests($plan) > 0 ? number_format(PlanUsageGuard::dailyRequests($plan)) : null,
            self::FORMATS => implode(', ', self::formats($plan)),
            self::DIALOGUE, self::DIRECTION, self::ENVIRONMENTS => self::includes($plan, $key) ? self::word('included', $locale) : null,
            self::CLONED => self::includes($plan, $key)
                ? (PlanPricingLines::value($plan, 'voice_cloning', $locale) ?? self::word('included', $locale))
                : null,
            // The pricing card's own line: the same column (recent_voices_days) the links' lifetime reads.
            self::HISTORY => PlanPricingLines::value($plan, 'audio_kept', $locale),
            // Null until speech to text is open to everyone and on this plan.
            self::SPEECH_TO_TEXT => PlanPricingLines::value($plan, 'speech_to_text', $locale),
            default => null,
        };
    }

    /**
     * The row as a number, to tell whether a dearer plan gives at least as much: minutes,
     * characters, how many file types, days, 1 for an option the plan includes. No limit
     * counts as the most.
     */
    public static function measure(Plan $plan, string $key): int
    {
        return match ($key) {
            self::MINUTES => Credits::minutesFor(PlanUsageGuard::planChars($plan)),
            self::CREDITS => PlanUsageGuard::planChars($plan),
            // The background limit: the tools hand a long text to the background by themselves.
            self::MAX_TEXT => ApiSpeechService::maxCharsFor($plan, true),
            self::MONTHLY => PlanUsageGuard::hasUnlimitedRequests($plan) ? PHP_INT_MAX : PlanUsageGuard::planRequests($plan),
            self::DAILY => PlanUsageGuard::dailyRequests($plan) > 0 ? PlanUsageGuard::dailyRequests($plan) : PHP_INT_MAX,
            self::FORMATS => count(self::formats($plan)),
            self::DIALOGUE, self::DIRECTION, self::ENVIRONMENTS => (int) self::includes($plan, $key),
            self::CLONED => self::includes($plan, $key) ? max(1, (int) $plan->voice_cloning_max_voices) : 0,
            self::HISTORY => VideoDubbing::keepDays($plan) > 0 ? VideoDubbing::keepDays($plan) : PHP_INT_MAX,
            self::SPEECH_TO_TEXT => PlanPricingLines::value($plan, 'speech_to_text', 'en') !== null ? max(1, TranscriptionAccess::monthlyMinutes($plan)) : 0,
            default => 0,
        };
    }

    /** Whether the plan includes an option, as the tools decide it. */
    public static function includes(Plan $plan, string $key): bool
    {
        return match ($key) {
            self::DIALOGUE => ApiFeatureGate::planOffers($plan, ApiFeatureGate::DIALOGUE),
            self::DIRECTION => ApiFeatureGate::planOffers($plan, ApiFeatureGate::CUSTOM_DIRECTION),
            // The plan includes them and this server can make them (ffmpeg), as in the studio.
            self::ENVIRONMENTS => ApiFeatureGate::planOffers($plan, ApiFeatureGate::SOUND_ENVIRONMENTS) && AudioEffects::available(),
            self::CLONED => ApiFeatureGate::planOffers($plan, ApiFeatureGate::CLONED_VOICES),
            default => false,
        };
    }

    /**
     * The file types a plan's members can ask for, MP3 first, in capitals.
     *
     * @return array<int, string>
     */
    public static function formats(Plan $plan): array
    {
        return array_map('strtoupper', ApiSpeechService::formatsFor($plan));
    }

    /**
     * The plans that give something on a row, by name; with a file type (such as "WAV"),
     * the plans whose members can ask for it.
     *
     * @return array<int, string>
     */
    public static function plansWith(string $key, string $locale, ?string $format = null): array
    {
        return self::plans()
            ->filter(fn (Plan $plan): bool => $format !== null
                ? in_array(strtoupper($format), self::formats($plan), true)
                : self::value($plan, $key, $locale) !== null)
            ->map(fn (Plan $plan): string => self::name($plan, $locale))
            ->values()->all();
    }

    /**
     * The longest text a dialogue between voices may carry in one request, on the plans with
     * dialogue: the least and the most (the same number when they agree); null with no such plan.
     * It is shorter than the longest text of one voice, so the page says it apart.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function dialogueMaxText(): ?array
    {
        $limits = self::plans()
            ->filter(fn (Plan $plan): bool => self::includes($plan, self::DIALOGUE))
            ->map(fn (Plan $plan): int => ApiSpeechService::maxCharsFor($plan, true, true));

        return $limits->isEmpty() ? null : [(int) $limits->min(), (int) $limits->max()];
    }

    /** A file type besides MP3 that some plan gives: WAV when there is one, else the first. */
    public static function otherFormat(): ?string
    {
        $formats = self::plans()->flatMap(fn (Plan $plan): array => self::formats($plan))->unique()->reject(fn (string $format): bool => $format === 'MP3')->values();

        return $formats->contains('WAV') ? 'WAV' : $formats->first();
    }

    /**
     * The rows on which a dearer plan never gives less and some plan gives more: only of
     * these may a page say that a higher plan adds them. `every`: every plan has the row, so
     * a dearer plan gives more of it; otherwise the cheaper plans do not have it at all.
     *
     * @return array<string, array{every: bool}>
     */
    public static function growing(): array
    {
        $plans = self::plans();
        $growing = [];
        foreach (self::ROWS as $key) {
            $measures = $plans->map(fn (Plan $plan): int => self::measure($plan, $key))->all();
            $sorted = $measures;
            sort($sorted);
            if ($measures === $sorted && count(array_unique($measures)) > 1) {
                $growing[$key] = ['every' => min($measures) > 0];
            }
        }

        return $growing;
    }

    /**
     * Where an option only some plans include starts, when it is every plan from one up:
     * that plan's name. Null when the plans with it are not the dearest ones in a row (or
     * are all of them, or none).
     */
    public static function from(string $key, string $locale, ?string $format = null): ?string
    {
        $all = self::plans()->map(fn (Plan $plan): string => self::name($plan, $locale))->all();
        $with = self::plansWith($key, $locale, $format);
        $count = count($with);

        return $count > 0 && $count < count($all) && array_slice($all, -$count) === $with ? $with[0] : null;
    }

    public static function label(string $key, string $locale): string
    {
        // Voices are cloned in the studio; here the member only speaks with the ones they have.
        if ($key === self::CLONED) {
            return $locale === 'ar' ? 'أصواتك المستنسخة' : 'Your cloned voices';
        }
        if ($key === self::CREDITS) {
            return (string) __('ui.pricing.compare_credits', [], $locale === 'ar' ? 'ar' : 'en');
        }

        return self::word('label_'.$key, $locale);
    }

    private static function name(Plan $plan, string $locale): string
    {
        return $plan->getLocalizedName($locale) ?: (string) $plan->name;
    }

    /**
     * The pricing page's own word (lang → ui.pricing.lines).
     *
     * @param  array<string, string>  $replace
     */
    private static function word(string $key, string $locale, array $replace = []): string
    {
        return (string) __('ui.pricing.lines.'.$key, $replace, $locale === 'ar' ? 'ar' : 'en');
    }
}
