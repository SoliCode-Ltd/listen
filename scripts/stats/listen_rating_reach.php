<?php

/*
 * Read-only: is "How is Listen so far?" reaching members?
 *
 * The studio asks a member to rate Listen once they have three finished voices, an account
 * older than a day, and have just listened to a voice to its end
 * (App\Support\Ratings\ListenRatings::shouldAsk). This counts, since the question's table
 * was made on this server, the members who made a voice and could have been asked, beside
 * the members who were asked and who answered, so that a question that reaches nobody shows.
 *
 * Prints one JSON document of counts and times. Never a member's id, name, email or words.
 * On MySQL the session is switched to READ ONLY before any query runs.
 *
 *   php scripts/stats/listen_rating_reach.php
 *   ssh user@host 'cd ~/public_html && php' < scripts/stats/listen_rating_reach.php
 */

use App\Support\Ratings\ListenRatings;
use App\Support\VoiceRatingStats;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

ini_set('display_errors', 'stderr');

$root = getcwd();
if (! is_file($root.'/artisan')) {
    fwrite(STDERR, "Run this from the Laravel app root (no artisan file in {$root}).\n");
    exit(1);
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$driver = DB::connection()->getDriverName();
if (in_array($driver, ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}

$now = Carbon::now();
$out = [
    'generated_at' => $now->toIso8601String(),
    'table_here' => Schema::hasTable('listen_ratings'),
    'switches' => ['enabled' => ListenRatings::enabled(), 'asks' => ListenRatings::asks(), 'home' => ListenRatings::homeSwitch()],
    'rules' => ['voices_first' => ListenRatings::VOICES_FIRST, 'account_hours' => ListenRatings::ACCOUNT_HOURS],
];
if (! $out['table_here']) {
    echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}

/* When the question could first be asked here: the day its table was made. */
$made = null;
if (in_array($driver, ['mysql', 'mariadb'], true)) {
    $made = DB::table('information_schema.tables')->whereRaw('table_schema = database()')
        ->where('table_name', 'listen_ratings')->value('create_time');
}
$since = $made ? Carbon::parse($made) : $now->copy()->subDays(max(1, min(60, (int) (getenv('STATS_DAYS') ?: 2))));
$out['since'] = $since->toIso8601String();
$out['hours_since'] = round($since->diffInMinutes($now) / 60, 1);

$staff = VoiceRatingStats::staffIds() ?: [0];

/* The question's own rows. */
$rows = DB::table('listen_ratings')->get(['user_id', 'stars', 'asked_times', 'asked_at', 'rated_at', 'made_in']);
$isStaff = fn ($r): bool => in_array((int) $r->user_id, $staff, true);
$out['asked'] = [
    'rows' => $rows->count(),
    'asked' => $rows->where('asked_times', '>', 0)->count(),
    'asked_staff_or_test' => $rows->where('asked_times', '>', 0)->filter($isStaff)->count(),
    'asked_members' => $rows->where('asked_times', '>', 0)->reject($isStaff)->count(),
    'answered' => $rows->whereNotNull('stars')->count(),
    'answered_members' => $rows->whereNotNull('stars')->reject($isStaff)->count(),
    'asked_twice' => $rows->where('asked_times', '>', 1)->count(),
    'when' => $rows->where('asked_times', '>', 0)->sortBy('asked_at')->values()->map(fn ($r): array => [
        'asked_at' => $r->asked_at,
        'answered' => $r->stars !== null,
        'staff_or_test' => $isStaff($r),
        'made_in' => $r->made_in,
    ])->all(),
];

/* Members who finished a voice since then, by whether the rules would let the studio ask them. */
$makers = DB::table('audio_generations')
    ->join('users', 'users.id', '=', 'audio_generations.user_id')
    ->where('audio_generations.status', 'done')
    ->where('audio_generations.created_at', '>=', $since)
    ->whereNotIn('audio_generations.user_id', $staff)
    ->groupBy('audio_generations.user_id', 'users.created_at')
    ->get(['audio_generations.user_id', 'users.created_at as joined', DB::raw('count(*) as recent'), DB::raw('max(audio_generations.created_at) as last_voice')]);

$totals = DB::table('audio_generations')->where('status', 'done')
    ->whereIn('user_id', $makers->pluck('user_id')->all() ?: [0])
    ->groupBy('user_id')->selectRaw('user_id, count(*) as n')->get()->pluck('n', 'user_id');

$askedIds = $rows->where('asked_times', '>', 0)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
$could = 0;
$tooNew = 0;
$tooFew = 0;
$couldAsked = 0;
$byDay = [];
foreach ($makers as $m) {
    $old = Carbon::parse($m->joined)->lte(Carbon::parse($m->last_voice)->subHours(ListenRatings::ACCOUNT_HOURS));
    $enough = (int) ($totals[$m->user_id] ?? 0) >= ListenRatings::VOICES_FIRST;
    if (! $old) {
        $tooNew++;

        continue;
    }
    if (! $enough) {
        $tooFew++;

        continue;
    }
    $could++;
    $day = substr((string) $m->last_voice, 0, 10);
    $byDay[$day] = ($byDay[$day] ?? 0) + 1;
    if (in_array((int) $m->user_id, $askedIds, true)) {
        $couldAsked++;
    }
}
ksort($byDay);

$out['members_who_made_a_voice_since'] = [
    'all' => $makers->count(),
    'account_under_a_day' => $tooNew,
    'under_three_voices' => $tooFew,
    'could_be_asked' => $could,
    'could_be_asked_by_day_of_last_voice' => $byDay,
    'of_them_asked' => $couldAsked,
    'voices_they_made_since' => (int) $makers->sum('recent'),
];
/*
 * Each member who could be asked, without saying who: how many voices they made since, how many
 * of those through a developer key (no studio page open), how long the voices were, whether they
 * gave any voice a thumb since (a thumb shows only once a voice has been heard in the studio),
 * and whether they were asked.
 */
$couldIds = [];
foreach ($makers as $m) {
    $old = Carbon::parse($m->joined)->lte(Carbon::parse($m->last_voice)->subHours(ListenRatings::ACCOUNT_HOURS));
    if ($old && (int) ($totals[$m->user_id] ?? 0) >= ListenRatings::VOICES_FIRST) {
        $couldIds[] = (int) $m->user_id;
    }
}
$hasKey = Schema::hasColumn('audio_generations', 'api_key_id');
$perMember = DB::table('audio_generations')->where('status', 'done')->where('created_at', '>=', $since)
    ->whereIn('user_id', $couldIds ?: [0])->groupBy('user_id')
    ->selectRaw('user_id, count(*) as n, '.($hasKey ? 'sum(case when api_key_id is null then 0 else 1 end)' : '0').' as by_key, round(avg(duration_seconds)) as avg_seconds, max(duration_seconds) as longest_seconds, min(created_at) as first_voice, max(created_at) as last_voice')
    ->get();
$thumbs = Schema::hasTable('voice_ratings')
    ? DB::table('voice_ratings')->whereIn('user_id', $couldIds ?: [0])->where('rated_at', '>=', $since)->whereNotNull('rating')
        ->groupBy('user_id')->selectRaw('user_id, count(*) as n')->get()->pluck('n', 'user_id')
    : collect();
$out['each_member_who_could_be_asked'] = $perMember->sortByDesc('n')->values()->map(fn ($r): array => [
    'voices_since' => (int) $r->n,
    'through_a_developer_key' => (int) $r->by_key,
    'all_voices_ever' => (int) ($totals[$r->user_id] ?? 0),
    'average_seconds' => (int) $r->avg_seconds,
    'longest_seconds' => (int) $r->longest_seconds,
    'first_voice' => $r->first_voice,
    'last_voice' => $r->last_voice,
    'thumbs_given_since' => (int) ($thumbs[$r->user_id] ?? 0),
    'asked' => in_array((int) $r->user_id, $askedIds, true),
])->all();
$out['thumbs_on_voices_since'] = Schema::hasTable('voice_ratings')
    ? ['by_members' => DB::table('voice_ratings')->where('rated_at', '>=', $since)->whereNotNull('rating')->whereNotIn('user_id', $staff)->count(),
        'members' => DB::table('voice_ratings')->where('rated_at', '>=', $since)->whereNotNull('rating')->whereNotIn('user_id', $staff)->distinct()->count('user_id')]
    : null;

$out['note'] = 'could_be_asked counts every finished voice, also those made through the API, the apps or an AI app, where the studio page is not open; a member is asked only after listening to a voice to its end in the studio.';

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
