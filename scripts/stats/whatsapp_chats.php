<?php

/*
 * Read-only: what happened in the last days' WhatsApp chats, to see why the agent did not answer one.
 *
 * For each customer who wrote in the period: when they last wrote, whether the agent is paused for
 * them (and by whom: the business's own phone, the admin), and each message's direction, kind,
 * who sent it, what became of it and why. A customer is shown only as the first three and last
 * three digits of their number. Never a message's words, a name or a full number.
 * On MySQL the session is switched to READ ONLY before any query runs.
 *
 *   ssh user@host 'cd ~/public_html && STATS_DAYS=2 php' < scripts/stats/whatsapp_chats.php
 */

use App\Support\Agents\AgentAccess;
use App\Support\WhatsApp\WhatsAppAccess;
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

$daysBack = max(1, min(30, (int) (getenv('STATS_DAYS') ?: 2)));
$since = Carbon::now()->subDays($daysBack);
$out = ['generated_at' => Carbon::now()->toIso8601String(), 'since' => $since->toIso8601String()];
if (! Schema::hasTable('whatsapp_threads')) {
    echo json_encode($out + ['error' => 'no whatsapp tables']), "\n";
    exit(0);
}

$out['switches'] = [
    'whatsapp_stopped' => rescue(fn () => WhatsAppAccess::stopped(), null, false),
    'all_calls_stopped' => rescue(fn () => AgentAccess::callsStopped(), null, false),
    'pause_hours_after_a_reply_by_hand' => rescue(fn () => WhatsAppAccess::pauseHours(), null, false),
    'customer_hourly_replies' => rescue(fn () => WhatsAppAccess::customerHourlyReplies(), null, false),
    'customer_daily_replies' => rescue(fn () => WhatsAppAccess::customerDailyReplies(), null, false),
    'daily_replies' => rescue(fn () => WhatsAppAccess::dailyReplies(), null, false),
];
$out['numbers'] = DB::table('whatsapp_numbers')->get()->map(fn ($n): array => [
    'id' => (int) $n->id, 'status' => $n->status ?? null, 'agent_id' => $n->agent_id ?? null, 'connected_via' => $n->connected_via ?? null, 'last_message' => substr((string) ($n->last_message_at ?? ''), 0, 16),
    'created' => substr((string) $n->created_at, 0, 16),
])->all();

$mask = function (?string $digits): string {
    $digits = preg_replace('/\D+/', '', (string) $digits);

    return $digits === '' ? 'no number' : substr($digits, 0, 3).'…'.substr($digits, -3);
};

$threads = DB::table('whatsapp_threads')->where('last_in_at', '>=', $since)->orderByDesc('last_in_at')->limit(60)->get();
$out['chats'] = [];
foreach ($threads as $t) {
    $messages = DB::table('whatsapp_messages')->where('whatsapp_thread_id', $t->id)->orderBy('sent_at')->orderBy('id')
        ->get(['direction', 'type', 'sent_by', 'status', 'reason', 'attempts', 'sent_at', 'created_at']);
    $out['chats'][] = [
        'customer' => $mask($t->wa_id),
        'number_id' => (int) $t->whatsapp_number_id,
        'first_seen' => substr((string) $t->created_at, 0, 16),
        'last_wrote' => substr((string) $t->last_in_at, 0, 16),
        'paused_until' => $t->paused_until ? substr((string) $t->paused_until, 0, 16) : null,
        'paused_by' => $t->paused_by,
        'messages' => $messages->map(fn ($m): string => trim(substr((string) ($m->sent_at ?? $m->created_at), 5, 11).' '
            .($m->direction === 'in' ? 'customer' : 'out by '.($m->sent_by ?? '?')).' '.$m->type.' → '.$m->status
            .($m->reason ? ' ('.$m->reason.')' : '').((int) $m->attempts > 1 ? ' tries '.$m->attempts : '')))->all(),
    ];
}

// What became of every customer message in the period, in all.
$out['customer_messages_by_outcome'] = DB::table('whatsapp_messages')->where('direction', 'in')->where('created_at', '>=', $since)
    ->selectRaw("concat(status, coalesce(concat(' / ', reason), '')) as k, count(*) as n")->groupBy('k')->orderByDesc('n')->pluck('n', 'k')->all();

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
