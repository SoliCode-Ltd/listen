<?php

namespace App\Support\Ratings;

use App\Models\AudioGeneration;
use App\Models\ListenRating;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\PlanAccessService;
use App\Support\InApp\InApp;
use App\Support\PageCopies;
use App\Support\VoiceRatingStats;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Members rate Listen itself: one to five stars and an optional comment, asked once in the
 * studio after a few finished voices. The real average and count can be shown in the home
 * page's last section, with the comments the owner chose, and are then given to search engines.
 *
 * The owner's switches (Content → Listen ratings), each a site setting:
 *  - ENABLED: off turns the whole thing off. Nobody is asked, nothing is shown, search engines
 *    are told nothing. The ratings are kept.
 *  - ASK: whether members are asked.
 *  - HOME: whether the home page shows the section. Off by default (the owner's choice).
 *  - MINIMUM: how many counted ratings the section waits for.
 *
 * Search engines are told the rating only while the home page shows it: a rating in the
 * structured data that visitors cannot see on the page breaks the search engines' rules.
 *
 * A rating by staff or a test member is kept but never counted (VoiceRatingStats::staffIds),
 * and neither is one the owner left out. Nobody can change a member's stars or words.
 */
final class ListenRatings
{
    public const GROUP = 'ratings';

    public const ENABLED = 'listen_rating_enabled';

    public const ASK = 'listen_rating_ask';

    public const HOME = 'listen_rating_home';

    public const MINIMUM = 'listen_rating_minimum';

    public const DEFAULT_MINIMUM = 50;

    /** Finished voices before a member is asked. */
    public const VOICES_FIRST = 3;

    /** A member's account is at least this old: never in their first visit. */
    public const ACCOUNT_HOURS = 24;

    /** "Not now" waits this many days, and a member is asked this often at most. */
    public const AGAIN_DAYS = 14;

    public const ASK_TIMES = 2;

    /** Comments the home page needs before its section shows. */
    public const HOME_COMMENTS = 6;

    /** The most comments the section slides through. */
    public const HOME_COMMENTS_MOST = 16;

    private const STATS_CACHE = 'listen_ratings.stats';

    private static ?bool $ready = null;

    /** Whether the table is here (on the day this is deployed it is not yet). */
    public static function ready(): bool
    {
        return self::$ready ??= (bool) rescue(fn (): bool => Schema::hasTable('listen_ratings'), false, false);
    }

    public static function forgetReady(): void
    {
        self::$ready = null;
    }

    public static function enabled(): bool
    {
        return self::ready() && self::flag(self::ENABLED, true);
    }

    public static function asks(): bool
    {
        return self::enabled() && self::flag(self::ASK, true);
    }

    /** The owner's "show on the home page" switch, whatever the numbers are. */
    public static function homeSwitch(): bool
    {
        return self::flag(self::HOME, false);
    }

    public static function minimum(): int
    {
        return max(1, min(100000, (int) SiteSetting::get(self::MINIMUM, self::DEFAULT_MINIMUM)));
    }

    /** Saves one of the switches, and lets the public pages be built again. */
    public static function set(string $key, bool|int $value): void
    {
        if (! in_array($key, [self::ENABLED, self::ASK, self::HOME, self::MINIMUM], true)) {
            return;
        }
        SiteSetting::set($key, is_bool($value) ? ($value ? '1' : '0') : (string) max(1, $value), self::GROUP);
        self::changed();
    }

    /** Ratings that count: answered, not left out, not by staff or a test member. */
    public static function counted(): Builder
    {
        return ListenRating::query()->rated()->whereNull('left_out_at')
            ->whereNotIn('user_id', VoiceRatingStats::staffIds() ?: [0]);
    }

    /**
     * @return array{count: int, average: ?float, stars: array<int, int>}
     */
    public static function stats(): array
    {
        if (! self::ready()) {
            return ['count' => 0, 'average' => null, 'stars' => [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0]];
        }

        return Cache::remember(self::STATS_CACHE, 300, function (): array {
            $rows = self::counted()->selectRaw('stars, count(*) as n')->groupBy('stars')->pluck('n', 'stars');
            $stars = [];
            $count = 0;
            $sum = 0;
            foreach ([5, 4, 3, 2, 1] as $s) {
                $stars[$s] = (int) ($rows[$s] ?? 0);
                $count += $stars[$s];
                $sum += $s * $stars[$s];
            }

            return ['count' => $count, 'average' => $count > 0 ? round($sum / $count, 1) : null, 'stars' => $stars];
        });
    }

    /** Whether this member is asked now. */
    public static function shouldAsk(?User $user): bool
    {
        if ($user === null || ! self::asks()) {
            return false;
        }
        if ($user->created_at === null || $user->created_at->gt(now()->subHours(self::ACCOUNT_HOURS))) {
            return false;
        }
        $row = ListenRating::query()->where('user_id', $user->id)->first();
        if ($row !== null) {
            if ($row->stars !== null || $row->asked_times >= self::ASK_TIMES) {
                return false;
            }
            if ($row->asked_at !== null && $row->asked_at->gt(now()->subDays(self::AGAIN_DAYS))) {
                return false;
            }
        }

        return AudioGeneration::query()->where('user_id', $user->id)->where('status', 'done')->limit(self::VOICES_FIRST)->count() >= self::VOICES_FIRST;
    }

    /**
     * Whether the owner's direct link (/dashboard/rate, sent to a member who is not asked in the
     * studio, such as one who makes voices through the API) may open the question for this member:
     * the feature on, the account older than a day, three finished voices, and not yet rated. The
     * owner's asking switch and the limits on how often a member is asked do not apply: the owner
     * chose to send it. Opening it is not counted as an asking.
     */
    public static function linkOpens(?User $user): bool
    {
        if ($user === null || ! self::linkAllows($user)) {
            return false;
        }
        $row = ListenRating::query()->where('user_id', $user->id)->first(['stars']);

        return $row === null || $row->stars === null;
    }

    /** The guards that keep the average honest, for a member who came by the owner's link. */
    private static function linkAllows(User $user): bool
    {
        if (! self::enabled() || $user->created_at === null || $user->created_at->gt(now()->subHours(self::ACCOUNT_HOURS))) {
            return false;
        }

        return AudioGeneration::query()->where('user_id', $user->id)->where('status', 'done')->limit(self::VOICES_FIRST)->count() >= self::VOICES_FIRST;
    }

    /** The member is being shown the question: counted, so it is never shown a third time. */
    public static function asked(User $user): void
    {
        $row = ListenRating::query()->firstOrCreate(['user_id' => $user->id]);
        $row->forceFill(['asked_times' => min(255, (int) $row->asked_times + 1), 'asked_at' => now()])->save();
    }

    /**
     * The member's stars and comment, from a member who was asked, or who opened the owner's
     * direct link in this session ($byLink). Given once: a second answer only adds a comment to the
     * same stars or changes them while the sheet is still open (within ten minutes).
     */
    public static function rate(User $user, int $stars, ?string $comment, ?Request $request = null, bool $byLink = false): ?ListenRating
    {
        if (! self::enabled() || $stars < 1 || $stars > 5) {
            return null;
        }
        // Only a member the studio asked, or one who came by the owner's link and meets its guards:
        // a rating cannot be sent to the address by itself (a new account made to push the average
        // up or down).
        $row = ListenRating::query()->where('user_id', $user->id)->first();
        $asked = $row !== null && $row->asked_times >= 1;
        if (! $asked && ! ($byLink && self::linkAllows($user))) {
            return null;
        }
        $row ??= ListenRating::query()->firstOrCreate(['user_id' => $user->id]);
        if ($row->stars !== null && ($row->rated_at === null || $row->rated_at->lt(now()->subMinutes(10)))) {
            return $row;
        }

        $comment = self::clean($comment);
        $plan = rescue(fn () => app(PlanAccessService::class)->resolveActivePlanForUserId((int) $user->id), null, false);
        $row->forceFill([
            'stars' => $stars,
            'comment' => $comment ?? $row->comment,
            'rated_at' => $row->rated_at ?? now(),
            'locale' => app()->getLocale() === 'ar' ? 'ar' : 'en',
            'plan_slug' => $plan ? strtolower(trim((string) $plan->slug)) : null,
            'made_in' => InApp::platform($request) ?? 'web',
        ])->save();
        self::changed(false);

        return $row;
    }

    /** One line of plain text, or null: no markup, no line breaks, 500 characters at most. */
    public static function clean(?string $comment): ?string
    {
        $comment = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $comment)));

        return $comment === '' ? null : mb_substr($comment, 0, 500);
    }

    /** The owner leaves a rating out of the count (spam, abuse), or counts it again. */
    public static function leaveOut(ListenRating $rating, bool $out): void
    {
        $rating->forceFill(['left_out_at' => $out ? now() : null, 'featured_at' => $out ? null : $rating->featured_at])->save();
        self::changed();
    }

    /** The owner shows a rating's comment on the home page, or takes it off. */
    public static function feature(ListenRating $rating, bool $show): void
    {
        if ($show && (! self::canFeature($rating))) {
            return;
        }
        $rating->forceFill(['featured_at' => $show ? now() : null])->save();
        self::changed();
    }

    /** A counted rating with a comment and a name to show beside it. */
    public static function canFeature(ListenRating $rating): bool
    {
        return $rating->stars !== null && $rating->left_out_at === null && filled($rating->comment)
            && $rating->publicName() !== '' && ! VoiceRatingStats::isStaff((int) $rating->user_id);
    }

    /**
     * What the home page's last section shows, or null while it does not show: the switches on,
     * enough counted ratings, and enough chosen comments.
     *
     * @return array{average: float, count: int, comments: list<array{stars: int, text: string, name: string, plan: string, dir: string}>}|null
     */
    public static function home(?string $locale = null): ?array
    {
        if (! self::enabled() || ! self::homeSwitch()) {
            return null;
        }
        $stats = self::stats();
        if ($stats['average'] === null || $stats['count'] < self::minimum()) {
            return null;
        }
        $locale = ($locale ?? app()->getLocale()) === 'ar' ? 'ar' : 'en';
        $comments = Cache::remember('listen_ratings.home.'.$locale, 300, function () use ($locale): array {
            return self::counted()->whereNotNull('featured_at')->whereNotNull('comment')->with('user:id,name')
                ->orderByDesc('featured_at')->limit(self::HOME_COMMENTS_MOST)->get()
                ->map(function (ListenRating $r) use ($locale): ?array {
                    $name = $r->publicName();
                    if ($name === '' || blank($r->comment)) {
                        return null;
                    }
                    $plan = $r->plan_slug ? \App\Models\Plan::query()->where('slug', $r->plan_slug)->first() : null;

                    return [
                        'stars' => (int) $r->stars,
                        'text' => (string) $r->comment,
                        'name' => $name,
                        'plan' => $plan ? (string) $plan->getLocalizedName($locale) : '',
                        // A comment reads in its own direction, whatever the page's language.
                        'dir' => preg_match('/\p{Arabic}/u', (string) $r->comment) === 1 ? 'rtl' : 'ltr',
                    ];
                })->filter()->values()->all();
        });
        if (count($comments) < self::HOME_COMMENTS) {
            return null;
        }

        return ['average' => (float) $stats['average'], 'count' => (int) $stats['count'], 'comments' => $comments];
    }

    /**
     * The rating for search engines: only while the home page shows it.
     *
     * @return array{ratingValue: string, ratingCount: int}|null
     */
    public static function forSearchEngines(?string $locale = null): ?array
    {
        $home = rescue(fn () => self::home($locale), null, false);

        return $home === null ? null : ['ratingValue' => number_format($home['average'], 1, '.', ''), 'ratingCount' => $home['count']];
    }

    /**
     * Where the home page's section stands, for the admin: what it still waits for.
     *
     * @return array{showing: bool, switch: bool, count: int, minimum: int, comments: int, comments_needed: int}
     */
    public static function homeStatus(): array
    {
        $stats = self::stats();
        $comments = self::ready() ? self::counted()->whereNotNull('featured_at')->whereNotNull('comment')->count() : 0;

        return [
            'showing' => rescue(fn () => self::home('en'), null, false) !== null,
            'switch' => self::enabled() && self::homeSwitch(),
            'count' => (int) $stats['count'],
            'minimum' => self::minimum(),
            'comments' => $comments,
            'comments_needed' => self::HOME_COMMENTS,
        ];
    }

    /** Something the figures or the home page read changed. */
    public static function changed(bool $pages = true): void
    {
        Cache::forget(self::STATS_CACHE);
        Cache::forget('listen_ratings.home.en');
        Cache::forget('listen_ratings.home.ar');
        // The home page's kept copies are built again only when what it shows may have changed.
        if ($pages || self::homeSwitch()) {
            rescue(fn () => PageCopies::forget(), null, false);
        }
    }

    private static function flag(string $key, bool $default): bool
    {
        return filter_var(SiteSetting::get($key, $default ? '1' : '0'), FILTER_VALIDATE_BOOLEAN);
    }
}
