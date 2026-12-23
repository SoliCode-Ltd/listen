<?php

/*
 * Read-only: who signed up in the last days, by how they signed up, where they came from and
 * whether they confirmed their email. For spotting sign-ups made by a script, or with other
 * people's addresses: each of those sends a "confirm your email" message to a stranger.
 *
 * For each of the last STATS_DAYS days (Saudi time): sign-ups by method (Google, Apple, phone,
 * email and password); the email-and-password ones by source (ads, not recorded, other) and how
 * many confirmed; and, for those with no recorded source, how many came from Arab countries,
 * from how many network addresses and devices, how many use one of the big free mail services,
 * and the busiest hour. Then the password-reset requests by what happened to them.
 *
 * Counts only: no names, no addresses, no mail domains and no network addresses are printed.
 * Nothing is written: on MySQL the session is READ ONLY before any query.
 *
 *   ssh user@host 'cd ~/public_html && STATS_DAYS=7 php' < scripts/stats/signup_check.php
 */

use App\Services\Newsletter\PaidWelcomeEmail;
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

$zone = 'Asia/Riyadh';
$days = max(1, min(30, (int) (getenv('STATS_DAYS') ?: 7)));
$since = Carbon::now($zone)->subDays($days - 1)->startOfDay()->utc();
$local = fn ($at): Carbon => Carbon::parse($at, 'UTC')->setTimezone($zone);

$arab = array_flip(['SA', 'AE', 'KW', 'QA', 'BH', 'OM', 'EG', 'IQ', 'JO', 'LB', 'SY', 'PS', 'YE', 'LY', 'TN', 'DZ', 'MA', 'SD', 'MR', 'SO', 'DJ', 'KM']);
$bigMail = array_flip(['gmail.com', 'googlemail.com', 'hotmail.com', 'outlook.com', 'live.com', 'msn.com', 'yahoo.com', 'ymail.com', 'icloud.com', 'me.com', 'aol.com', 'proton.me', 'protonmail.com', 'outlook.sa', 'hotmail.fr', 'yahoo.fr', 'live.fr']);
$has = fn (string $column): bool => Schema::hasColumn('users', $column);

$columns = ['u.id', 'u.email', 'u.created_at', 'u.email_verified_at', 'u.google_id'];
foreach (['apple_id', 'firebase_uid', 'country_code', 'registration_ip', 'registration_device_id', 'is_blocked'] as $column) {
    if ($has($column)) {
        $columns[] = 'u.'.$column;
    }
}

$query = DB::table('users as u')
    ->where('u.created_at', '>=', $since)
    ->where(fn ($q) => $q->where('u.is_admin', false)->orWhereNull('u.is_admin'));
$sources = Schema::hasTable('member_sources');
if ($sources) {
    $query->leftJoin('member_sources as m', 'm.user_id', '=', 'u.id');
    $columns[] = 'm.channel';
}

$out = ['zone' => $zone, 'since' => $since->copy()->setTimezone($zone)->toDateTimeString(), 'days' => []];
$bump = function (string $date, string $key, int $by = 1) use (&$out): void {
    $out['days'][$date][$key] = ($out['days'][$date][$key] ?? 0) + $by;
};
// What is only counted, never printed: network addresses, devices, mail domains, hours.
$seen = [];

foreach ($query->orderBy('u.id')->get($columns) as $row) {
    $at = $local($row->created_at);
    $date = $at->toDateString();
    $email = strtolower(trim((string) $row->email));

    $method = match (true) {
        filled($row->google_id) => 'google',
        filled($row->apple_id ?? null) => 'apple',
        PaidWelcomeEmail::isPhoneSignupAddress($email) || filled($row->firebase_uid ?? null) => 'phone',
        default => 'email',
    };
    $bump($date, 'signups');
    $bump($date, 'by_'.$method);
    if ($method !== 'email') {
        continue;
    }

    $channel = $sources ? ($row->channel ?? null) : null;
    $source = match (true) {
        $channel === 'google_ads' => 'ads',
        $channel === null || $channel === 'unknown' => 'no_source',
        default => 'other_source',
    };
    $confirmed = $row->email_verified_at !== null;
    $bump($date, 'email_'.$source);
    $bump($date, 'email_'.$source.($confirmed ? '_confirmed' : '_not_confirmed'));
    if (! empty($row->is_blocked)) {
        $bump($date, 'email_blocked');
    }
    if ($source !== 'no_source') {
        continue;
    }

    // The sign-ups nobody can place: are they people?
    $country = strtoupper(trim((string) ($row->country_code ?? '')));
    $bump($date, 'no_source_'.($country === '' ? 'country_unknown' : (isset($arab[$country]) ? 'arab_country' : 'other_country')));
    $domain = (string) substr(strrchr($email, '@') ?: '', 1);
    $bump($date, 'no_source_'.(isset($bigMail[$domain]) ? 'big_free_mail' : 'other_mail'));
    if (! isset($bigMail[$domain])) {
        $seen[$date]['domains'][$domain] = true;
        $bump($date, 'no_source_other_mail'.($confirmed ? '_confirmed' : '_not_confirmed'));
    }
    if (filled($row->registration_ip ?? null)) {
        $seen[$date]['addresses'][$row->registration_ip] = ($seen[$date]['addresses'][$row->registration_ip] ?? 0) + 1;
    }
    if (filled($row->registration_device_id ?? null)) {
        $seen[$date]['devices'][$row->registration_device_id] = ($seen[$date]['devices'][$row->registration_device_id] ?? 0) + 1;
    }
    $seen[$date]['hours'][$at->format('H')] = ($seen[$date]['hours'][$at->format('H')] ?? 0) + 1;
}

foreach ($seen as $date => $kept) {
    $out['days'][$date]['no_source_other_mail_domains'] = count($kept['domains'] ?? []);
    $out['days'][$date]['no_source_network_addresses'] = count($kept['addresses'] ?? []);
    $out['days'][$date]['no_source_most_from_one_address'] = max([0, ...array_values($kept['addresses'] ?? [])]);
    $out['days'][$date]['no_source_devices'] = count($kept['devices'] ?? []);
    $out['days'][$date]['no_source_most_from_one_device'] = max([0, ...array_values($kept['devices'] ?? [])]);
    $out['days'][$date]['no_source_busiest_hour'] = max([0, ...array_values($kept['hours'] ?? [])]);
}

// Password-reset requests: did the links go out?
if (Schema::hasTable('password_reset_requests')) {
    foreach (DB::table('password_reset_requests')->where('created_at', '>=', $since)->get(['created_at', 'status', 'sent_at']) as $row) {
        $date = $local($row->created_at)->toDateString();
        $bump($date, 'reset_'.$row->status);
        if ($row->status === 'sent' && $row->sent_at === null) {
            $bump($date, 'reset_sent_but_no_send_time');
        }
    }
}

ksort($out['days']);
foreach ($out['days'] as &$figures) {
    ksort($figures);
}
unset($figures);

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
