<?php

/*
 * Read-only: one paying member's account at a glance, for the owner to decide how to reach them
 * (STATS_CUSTOMER, their Stripe customer id, so no email has to be typed into a log).
 *
 * The account (name, when and where they signed up, where they came from), their subscription and
 * payments, how much they use each part of Listen and with which languages, dialects and styles,
 * and the messages they sent through the contact form. Never the texts they turned into speech,
 * their phone number or addresses. Nothing is written: on MySQL the session is READ ONLY first.
 *
 *   ssh user@host 'cd ~/public_html && STATS_CUSTOMER=cus_... php' < scripts/stats/member_profile.php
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

// An error anywhere stops the check as FAILED (left to Laravel, it would be shown and the run would still pass).
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'The check stopped on an error: '.$e::class.' ('.basename($e->getFile()).':'.$e->getLine().', code '.$e->getCode().")\nFAILED\n");
    exit(1);
});

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}

$customer = (string) getenv('STATS_CUSTOMER');
if (preg_match('/^cus_[A-Za-z0-9]{6,40}$/', $customer) !== 1) {
    fwrite(STDERR, "STATS_CUSTOMER must be a Stripe customer id (cus_...).\n");
    exit(1);
}

$zone = 'Asia/Riyadh';
$time = fn ($at): ?string => $at === null ? null : Carbon::parse($at, 'UTC')->setTimezone($zone)->format('Y-m-d H:i');
$has = fn (string $table, ?string $column = null): bool => Schema::hasTable($table) && ($column === null || Schema::hasColumn($table, $column));
$count = fn ($rows, string $key): array => collect($rows)->groupBy(fn ($r) => (string) ($r->{$key} ?? '') ?: '-')->map->count()->sortDesc()->take(10)->all();

$user = DB::table('users')->where('stripe_id', $customer)->first();
if ($user === null) {
    echo json_encode(['customer' => $customer, 'found' => false], JSON_PRETTY_PRINT), "\n";
    exit(0);
}
$id = (int) $user->id;

$out = ['customer' => $customer, 'found' => true, 'account' => [
    'member_id' => $id,
    'name' => $user->name,
    'joined' => $time($user->created_at),
    'signs_in_with' => $user->auth_provider ?? null,
    'country' => $user->country_code ?? null,
    'is_admin' => (bool) ($user->is_admin ?? false),
]];

if ($has('member_sources')) {
    $source = DB::table('member_sources')->where('user_id', $id)->first();
    $out['account']['came_from'] = $source === null ? null : [
        'signed_up_in' => $source->signed_up_in,
        'last_visit' => trim($source->channel.' / '.($source->detail ?? '-').' / '.($source->campaign ?? '-').' / '.($source->landing_path ?? '-')),
        'first_visit' => trim(($source->first_channel ?? '-').' / '.($source->first_detail ?? '-').' / '.($source->first_landing_path ?? '-')),
    ];
}

if ($has('billing_subscriptions')) {
    $out['subscriptions'] = DB::table('billing_subscriptions')->where('user_id', $id)->orderBy('created_at')
        ->get(['stripe_status', 'stripe_price', 'created_at', 'ends_at'])
        ->map(fn ($s) => ['status' => $s->stripe_status, 'price' => $s->stripe_price, 'started' => $time($s->created_at), 'ends' => $time($s->ends_at)])->all();
}
if ($has('payments')) {
    $out['payments'] = DB::table('payments')->where('user_id', $id)->orderBy('paid_at')
        ->get(['paid_at', 'amount_minor', 'refunded_minor', 'currency', 'method', 'description'])
        ->map(fn ($p) => ['paid' => $time($p->paid_at), 'amount' => round(((int) $p->amount_minor - (int) $p->refunded_minor) / 100, 2).' '.strtoupper((string) $p->currency), 'method' => $p->method, 'what' => $p->description])->all();
}

// Voices made (never the texts).
if ($has('audio_generations')) {
    $columns = array_values(array_filter(
        ['created_at', 'status', 'duration_seconds', 'target_language', 'source_language', 'dialect', 'voice_name', 'performance_style', 'voice_tier', 'api_key_id', 'translate'],
        fn (string $c): bool => Schema::hasColumn('audio_generations', $c),
    ));
    $columns[] = DB::raw('CHAR_LENGTH(input_text) as chars');
    $rows = DB::table('audio_generations')->where('user_id', $id)->get($columns);
    $done = $rows->filter(fn ($r) => in_array($r->status ?? 'completed', ['completed', 'done', 'success'], true));
    $out['voices'] = [
        'made' => $rows->count(),
        'completed' => $done->count(),
        'minutes' => round($done->sum(fn ($r) => (float) ($r->duration_seconds ?? 0)) / 60, 1),
        'average_text_chars' => (int) round($rows->avg('chars') ?? 0),
        'longest_text_chars' => (int) ($rows->max('chars') ?? 0),
        'first' => $time($rows->min('created_at')),
        'last' => $time($rows->max('created_at')),
        'by_day' => $rows->groupBy(fn ($r) => Carbon::parse($r->created_at, 'UTC')->setTimezone($zone)->toDateString())->map->count()->all(),
        'languages' => $count($rows, 'target_language'),
        'dialects' => $count($rows, 'dialect'),
        'voices' => $count($rows, 'voice_name'),
        'styles' => $count($rows, 'performance_style'),
        'through_the_api' => $rows->whereNotNull('api_key_id')->count(),
        'translated' => $rows->where('translate', true)->count(),
    ];
}

$other = [];
if ($has('transcriptions')) {
    $t = DB::table('transcriptions')->where('user_id', $id)->get(['created_at', 'seconds', 'language', 'dialect', 'source']);
    $other['speech_to_text'] = ['files' => $t->count(), 'minutes' => round($t->sum('seconds') / 60, 1), 'last' => $time($t->max('created_at')), 'languages' => $count($t, 'language'), 'sources' => $count($t, 'source')];
}
if ($has('cloned_voices')) {
    $other['cloned_voices'] = DB::table('cloned_voices')->where('user_id', $id)->count();
}
if ($has('designed_voices', 'user_id')) {
    $other['designed_voices'] = DB::table('designed_voices')->where('user_id', $id)->count();
}
if ($has('video_dubs', 'user_id')) {
    $other['video_dubs'] = DB::table('video_dubs')->where('user_id', $id)->count();
}
if ($has('api_keys', 'user_id')) {
    $other['api_keys'] = DB::table('api_keys')->where('user_id', $id)->count();
}
if ($has('agents', 'user_id')) {
    $other['agents'] = DB::table('agents')->where('user_id', $id)->count();
}
if ($has('app_devices', 'user_id')) {
    $other['app_devices'] = $count(DB::table('app_devices')->where('user_id', $id)->get(), Schema::hasColumn('app_devices', 'platform') ? 'platform' : 'id');
}
$out['other_use'] = $other;

// Messages they sent to Listen through the contact form (matched by their address, never printed).
if ($has('contacts')) {
    $out['contact_messages'] = DB::table('contacts')->whereRaw('LOWER(email) = ?', [mb_strtolower((string) $user->email)])->orderBy('created_at')
        ->get(['created_at', 'name', 'subject', 'message'])
        ->map(fn ($c) => ['sent' => $time($c->created_at), 'name_given' => $c->name, 'subject' => $c->subject, 'message' => mb_substr((string) $c->message, 0, 600)])->all();
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
