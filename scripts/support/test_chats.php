<?php

/*
 * Listen's own agents' chats that came from the session checks (visitor "claude-session-check"):
 * listed, and with APPLY=1 deleted. Only chats of Listen's own agents, only on the website
 * (never WhatsApp), only from that one visitor. Prints ids, dates, the agent's name and how many
 * turns: never a customer's words (there are none: every turn is the check's own).
 *
 *   ssh user@host 'cd ~/public_html && APPLY=0 php' < scripts/support/test_chats.php
 */

use App\Models\Agent;
use App\Models\AgentConversation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$root = getcwd();
if (! is_file($root.'/artisan')) {
    fwrite(STDERR, "Run this from the Laravel app root.\n");
    exit(1);
}
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$apply = getenv('APPLY') === '1';
$house = Agent::withTrashed()->get(['id', 'name', 'settings'])->filter(fn (Agent $a): bool => (bool) $a->setting('house'))->keyBy('id');
$found = AgentConversation::query()
    ->where('visitor_hash', hash('sha256', 'claude-session-check'))
    ->whereIn('agent_id', $house->keys()->all() ?: [0])
    ->where(fn ($q) => $q->whereNull('channel')->orWhere('channel', 'chat'))
    ->orderBy('id')->get();

echo ($apply ? 'Deleting' : 'Would delete')." {$found->count()} chat(s) of Listen's own agents from the session checks:\n";
foreach ($found as $c) {
    $turns = is_array($c->transcript) ? $c->transcript : [];
    $visitorTurns = count(array_filter($turns, fn ($t) => ($t['role'] ?? '') === 'caller'));
    echo sprintf("  #%d  %s  %s  channel=%s  turns=%d (visitor's %d)\n", $c->id, (string) $c->started_at, (string) ($house[$c->agent_id]->name ?? '?'), (string) ($c->channel ?? '-'), count($turns), $visitorTurns);
}
$other = AgentConversation::query()->where('visitor_hash', hash('sha256', 'claude-session-check'))->whereNotIn('agent_id', $house->keys()->all() ?: [0])->count();
echo "Same visitor on other agents (left alone): {$other}\n";
$whatsApp = Schema::hasTable('whatsapp_messages') ? DB::table('whatsapp_messages')->whereIn('agent_conversation_id', $found->pluck('id')->all() ?: [0])->count() : 0;
echo "WhatsApp messages tied to them (left alone, must be 0): {$whatsApp}\n";

if (! $apply || $found->isEmpty()) {
    exit(0);
}
if ($whatsApp > 0) {
    fwrite(STDERR, "Stopped: some of these are tied to WhatsApp messages.\n");
    exit(1);
}
DB::transaction(function () use ($found) {
    foreach ($found as $c) {
        $c->delete();
    }
});
$left = AgentConversation::query()->whereIn('id', $found->pluck('id')->all())->count();
echo "Deleted. Left of them now: {$left}\n";
