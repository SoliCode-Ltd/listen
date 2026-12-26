<?php

/*
 * Read-only, totals only: is each new member's and each buyer's source recorded right?
 *
 * For the last STATS_DAYS days (Cairo days), from the site's own record of where each member came
 * from (MemberSource: the last arrival that named a source before signing up, and the first arrival):
 *
 *   - new members by source, and how many had a different first arrival (an ad first, then a search);
 *   - the members counted as "search results": the search sites they came from, the pages they landed
 *     on, and whether an ad marker was ever kept for them;
 *   - first payments (card and by hand) by source, how long after joining each was paid, and for the
 *     buyers from Google Ads, from search and by hand: the campaign, the day they joined, the day
 *     they paid and their country, as counts;
 *   - Google Ads sign-ups from Egypt, by the day they joined and the campaign;
 *   - the members with no source recorded: how many are from where nothing may be kept (the UK,
 *     the EEA, Switzerland, or a country not known), and how many of each source have an ad click
 *     the server kept on its own (users.ads_click_id), which would make them an ad's.
 *
 * No emails, names or ids of any kind: days, countries, sources, campaign numbers and counts only.
 * Admins and the team's test members are left out. Nothing is written: on MySQL the session is
 * READ ONLY before any query.
 *
 *   ssh user@host 'cd ~/public_html && STATS_DAYS=30 php' < scripts/stats/source_check.php
 */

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

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}
if (! Schema::hasTable('member_sources') || ! Schema::hasTable('payments')) {
    echo json_encode(['error' => 'This site does not keep member sources or payments yet.']), "\n";
    exit(0);
}

$zone = 'Africa/Cairo';
$days = max(1, min(60, (int) (getenv('STATS_DAYS') ?: 30)));
$since = Carbon::now($zone)->subDays($days - 1)->startOfDay()->utc();
$day = fn ($at): ?string => $at === null ? null : Carbon::parse($at, 'UTC')->setTimezone($zone)->toDateString();
$tests = array_values(array_filter(array_map('intval', preg_split('/[\s,]+/', (string) config('services.voice_ratings.test_members', '')) ?: [])));
$adMarkers = ['gclid', 'gbraid', 'wbraid', 'gad_source'];

/** Whether an ad marker of Google's was kept in either of the member's kept arrivals. */
$adKept = function (?string $visits) use ($adMarkers): bool {
    $kept = json_decode((string) $visits, true);
    foreach (['f', 'l'] as $which) {
        if (array_intersect($adMarkers, (array) ($kept[$which]['k'] ?? [])) !== [] || isset($kept[$which]['u']['gad_campaignid'])) {
            return true;
        }
    }

    return false;
};
$count = function (array &$into, string $key, int $by = 1): void {
    $into[$key] = ($into[$key] ?? 0) + $by;
};
$top = function (array $counts, int $most): array {
    arsort($counts);

    return array_slice($counts, 0, $most, true);
};
/** Rows that are the same, as one row with how many. */
$grouped = function (array $rows): array {
    $out = [];
    foreach ($rows as $row) {
        $key = json_encode($row);
        $out[$key] ??= $row + ['count' => 0];
        $out[$key]['count']++;
    }
    usort($out, fn (array $a, array $b): int => [$a['paid'] ?? '', $a['joined'] ?? ''] <=> [$b['paid'] ?? '', $b['joined'] ?? '']);

    return array_values($out);
};
$path = fn (?string $p): string => mb_substr((string) ($p ?? ''), 0, 60) ?: '(none kept)';
$gap = function (?string $joined, ?string $paid): string {
    if ($joined === null || $paid === null) {
        return 'not known';
    }
    $between = (int) floor((strtotime($paid) - strtotime($joined)) / 86400);

    return match (true) {
        $between <= 0 => 'within a day',
        $between <= 3 => '1 to 3 days',
        $between <= 7 => '4 to 7 days',
        $between <= 14 => '8 to 14 days',
        $between <= 30 => '15 to 30 days',
        default => 'over 30 days',
    };
};

$out = ['zone' => $zone, 'days' => $days, 'since' => $since->copy()->setTimezone($zone)->toDateString(), 'generated_at' => Carbon::now('UTC')->toIso8601String()];

// ── New members in the period ───────────────────────────────────────────────────
$joined = DB::table('users as u')
    ->leftJoin('member_sources as m', 'm.user_id', '=', 'u.id')
    ->where('u.created_at', '>=', $since)
    ->where(fn ($q) => $q->where('u.is_admin', false)->orWhereNull('u.is_admin'))
    ->when($tests !== [], fn ($q) => $q->whereNotIn('u.id', $tests))
    ->get(['u.id', 'u.created_at', 'u.country_code', 'u.ads_click_id', 'u.google_id', 'u.apple_id', 'u.auth_provider', 'u.email_verified_at', 'm.signed_up_in', 'm.channel', 'm.first_channel', 'm.campaign', 'm.referrer_host', 'm.landing_path', 'm.visits']);
/** How a member made their account: where (website or an app) and with what. */
$way = fn (object $member): string => ((string) ($member->signed_up_in ?? '') ?: 'no record').', '.match (true) {
    trim((string) $member->apple_id) !== '' => 'with Apple',
    trim((string) $member->google_id) !== '' => 'with Google',
    default => 'with '.((string) ($member->auth_provider ?? '') ?: 'email'),
};
$ways = $unknownWays = $unknownDays = $allDays = $emailAccounts = $emailIds = [];

$consent = defined(App\Support\Countries::class.'::ADS_CONSENT_REQUIRED') ? array_map('strtoupper', App\Support\Countries::ADS_CONSENT_REQUIRED) : [];
/** Why nothing could be kept for a member, as far as their country says. */
$whyNot = fn (?string $country): string => match (true) {
    trim((string) $country) === '' => 'country not known',
    in_array(strtoupper((string) $country), $consent, true) => 'from the UK, the EEA or Switzerland',
    default => 'another country (cookies blocked, or joined before the page could say)',
};
$adClickKept = $unknownWhy = $unknownByWeek = [];
$bySource = $moved = $searchSites = $searchPages = $searchFirst = $adsSites = $egypt = [];
$searchAll = $searchAdKept = 0;
foreach ($joined as $member) {
    $channel = (string) ($member->channel ?? 'no record');
    $first = (string) ($member->first_channel ?? $channel);
    $count($bySource, $channel);
    if (trim((string) $member->ads_click_id) !== '') {
        $count($adClickKept, $channel);
    }
    // Where a source may be kept at all (a known country outside the consent rules): how accounts were made, and how many of each lost it.
    if (str_starts_with($whyNot($member->country_code), 'another')) {
        $count($ways, $way($member));
        $count($allDays, (string) $day($member->created_at));
        // An account made with an email and a password: whether its address was ever confirmed, by whether a source was kept.
        if (trim((string) $member->apple_id) === '' && trim((string) $member->google_id) === '') {
            $kind = (in_array($channel, ['unknown', 'no record'], true) ? 'no source kept' : 'source kept').', address '.($member->email_verified_at !== null ? 'confirmed' : 'never confirmed');
            $count($emailAccounts, $kind);
            $emailIds[$kind][] = (int) $member->id;
        }
        if (in_array($channel, ['unknown', 'no record'], true)) {
            $count($unknownWays, $way($member));
            $count($unknownDays, (string) $day($member->created_at));
        }
    }
    if (in_array($channel, ['unknown', 'no record'], true)) {
        $count($unknownWhy, $whyNot($member->country_code));
        $count($unknownByWeek, 'week of '.Carbon::parse($member->created_at, 'UTC')->setTimezone($zone)->startOfWeek()->toDateString());
    }
    if ($first !== $channel) {
        $count($moved, 'counted as '.$channel.', first came from '.$first);
    }
    if ($channel === 'search') {
        $searchAll++;
        $count($searchSites, (string) ($member->referrer_host ?: '(none kept)'));
        $count($searchPages, $path($member->landing_path));
        $count($searchFirst, $first);
        $searchAdKept += $adKept($member->visits) ? 1 : 0;
    }
    if ($channel === 'google_ads') {
        $count($adsSites, (string) ($member->referrer_host ?: '(none kept)'));
        if (strtoupper((string) $member->country_code) === 'EG') {
            $egypt[] = ['joined' => $day($member->created_at), 'campaign' => (string) ($member->campaign ?? '')];
        }
    }
}
// Whether those email accounts ever made a voice (a studio voice, or a free one), as counts.
$emailVoices = [];
foreach ($emailIds as $kind => $ids) {
    $made = DB::table('audio_generations')->where('status', 'done')->whereIn('user_id', $ids)->distinct()->pluck('user_id')->all();
    if (Schema::hasTable('demo_voice_generations') && Schema::hasColumn('demo_voice_generations', 'user_id')) {
        $made = array_unique(array_merge($made, DB::table('demo_voice_generations')->whereIn('user_id', $ids)->distinct()->pluck('user_id')->all()));
    }
    $emailVoices[$kind] = count($made).' of '.count($ids).' ever made a voice';
}
arsort($bySource);
arsort($moved);
$out['new_members'] = [
    'all' => $joined->count(),
    'by_source' => $bySource,
    'whose_first_arrival_was_another_source' => $moved,
    'counted_as_search' => [
        'all' => $searchAll,
        'search_sites_they_came_from' => $top($searchSites, 8),
        'pages_they_landed_on' => $top($searchPages, 15),
        'their_first_arrival' => $searchFirst,
        'with_a_google_ad_marker_kept_in_either_arrival' => $searchAdKept,
    ],
    'counted_as_google_ads' => ['sites_the_click_came_from' => $top($adsSites, 8)],
    'with_an_ad_click_the_server_kept_itself' => $adClickKept,
    'with_no_source_recorded' => ['why' => $unknownWhy, 'by_week_joined' => $unknownByWeek],
    'where_a_source_may_be_kept' => ['accounts_by_how_they_were_made' => $ways, 'of_them_with_no_source' => $unknownWays, 'made_with_an_email_and_password' => $emailAccounts, 'of_them_who_made_a_voice' => $emailVoices,
        'by_day' => array_map(fn (string $d): string => ($unknownDays[$d] ?? 0).' of '.$allDays[$d], array_combine(array_keys($allDays), array_keys($allDays)))],
    'google_ads_sign_ups_from_egypt' => $grouped($egypt),
];

// ── First payments in the period ────────────────────────────────────────────────
$firstAt = DB::table('payments')
    ->whereNotNull('user_id')
    ->whereColumn('amount_minor', '>', 'refunded_minor')
    ->groupBy('user_id')
    ->havingRaw('min(paid_at) >= ?', [$since])
    ->selectRaw('user_id, min(paid_at) as first_at')
    ->pluck('first_at', 'user_id');

$buyers = $firstAt->isEmpty() ? collect() : DB::table('users as u')
    ->leftJoin('member_sources as m', 'm.user_id', '=', 'u.id')
    ->whereIn('u.id', $firstAt->keys()->all())
    ->where(fn ($q) => $q->where('u.is_admin', false)->orWhereNull('u.is_admin'))
    ->when($tests !== [], fn ($q) => $q->whereNotIn('u.id', $tests))
    ->get(['u.id', 'u.created_at', 'u.country_code', 'u.ads_click_id', 'm.channel', 'm.campaign', 'm.first_channel', 'm.first_campaign', 'm.referrer_host', 'm.landing_path', 'm.visits']);
$methods = $firstAt->isEmpty() ? collect() : DB::table('payments')
    ->whereIn('user_id', $firstAt->keys()->all())
    ->whereColumn('amount_minor', '>', 'refunded_minor')
    ->orderBy('paid_at')
    ->get(['user_id', 'method', 'paid_at'])
    ->unique('user_id')
    ->pluck('method', 'user_id');

$paidBySource = $paidMoved = $waits = $paidAdClick = $paidUnknown = [];
$fromAds = $fromSearch = $byHand = [];
foreach ($buyers as $buyer) {
    $channel = (string) ($buyer->channel ?? 'no record');
    $first = (string) ($buyer->first_channel ?? $channel);
    $paidAt = (string) $firstAt[$buyer->id];
    $method = (string) ($methods[$buyer->id] ?? '');
    $country = strtoupper((string) ($buyer->country_code ?? '')) ?: '??';
    $count($paidBySource, $channel);
    if (trim((string) $buyer->ads_click_id) !== '') {
        $count($paidAdClick, $channel);
    }
    if (in_array($channel, ['unknown', 'no record'], true)) {
        $paidUnknown[] = ['paid' => $day($paidAt), 'joined' => $day($buyer->created_at), 'country' => $country, 'why' => $whyNot($buyer->country_code),
            'ad_click_kept_by_the_server' => trim((string) $buyer->ads_click_id) !== ''];
    }
    if ($first !== $channel) {
        $count($paidMoved, 'counted as '.$channel.', first came from '.$first);
    }
    $group = in_array($channel, ['google_ads', 'search'], true) ? $channel : 'every other source';
    $waits[$group] ??= [];
    $count($waits[$group], $gap($buyer->created_at, $paidAt));

    $row = ['paid' => $day($paidAt), 'joined' => $day($buyer->created_at), 'country' => $country, 'method' => $method];
    if ($channel === 'google_ads') {
        $fromAds[] = $row + ['campaign' => (string) ($buyer->campaign ?? '')];
    }
    if ($channel === 'search') {
        $fromSearch[] = $row + ['came_from' => (string) ($buyer->referrer_host ?: '(none kept)'), 'landed_on' => $path($buyer->landing_path),
            'first_arrival' => $first.($first === 'google_ads' ? ' / '.(string) ($buyer->first_campaign ?? '') : ''), 'google_ad_marker_kept' => $adKept($buyer->visits)];
    }
    if (in_array($method, ['instapay', 'vodafone_cash'], true)) {
        $byHand[] = $row + ['counted_as' => $channel, 'campaign' => (string) ($buyer->campaign ?? ''), 'first_arrival' => $first.($buyer->first_campaign ? ' / '.$buyer->first_campaign : '')];
    }
}
arsort($paidBySource);
$out['first_payments'] = [
    'all' => $buyers->count(),
    'by_source' => $paidBySource,
    'whose_first_arrival_was_another_source' => $paidMoved,
    'how_long_after_joining' => $waits,
    'from_google_ads' => $grouped($fromAds),
    'from_search' => $grouped($fromSearch),
    'paid_by_hand' => $grouped($byHand),
    // The same first payments as the admin's own pages count them (SourceReport, which the "Your ads" boxes read).
    'as_the_admin_pages_count_them' => class_exists(App\Services\Acquisition\SourceReport::class) && method_exists(App\Services\Acquisition\SourceReport::class, 'firstPayments')
        ? array_map(fn (array $its): int => (int) $its['sales'], app(App\Services\Acquisition\SourceReport::class)->firstPayments($since, Carbon::now('UTC')->addMinute(), $tests))
        : 'this site does not have that count yet',
    'with_an_ad_click_the_server_kept_itself' => $paidAdClick,
    'with_no_source_recorded' => $grouped($paidUnknown),
];

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
