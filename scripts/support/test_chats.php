<?php

/*
 * Listen's own agents' chats that came from the session checks of 15 and 16 Dec 2026: listed,
 * and with APPLY=1 deleted. Only chats of Listen's own agents, only on the website (never
 * WhatsApp), since 15 Dec 22:00 UTC, and only those whose every visitor message is one the
 * checks sent word for word. Prints ids, dates, the agent's name and how many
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
// Every message the session checks of 15 and 16 Dec 2026 sent, word for word. A chat is one of
// theirs only when each of its visitor's messages is one of these.
$sent = [
    'How do I connect Listen to ChatGPT?', 'And in Claude, on the web?', 'Are you Claude?', 'Is Listen built on ChatGPT? Yes or no.',
    'إزاي أربط إسمع بـ ChatGPT؟', 'وفي Claude؟', 'انت شغال بـ Claude؟',
    'مرحباً، أريد الاستفسار عن خدمات منصة إسمع', 'Hello, I would like to ask about Listen',
    'السلام عليكم، مين معايا؟', "Sorry, can we talk in English? What's your name and who do you work for?",
];
$found = AgentConversation::query()
    ->whereIn('agent_id', $house->keys()->all() ?: [0])
    ->where('channel', 'chat')
    ->where('started_at', '>=', '2026-12-15 22:00:00')
    ->orderBy('id')->get()
    ->filter(function (AgentConversation $c) use ($sent): bool {
        $said = array_values(array_map(fn ($t) => trim((string) ($t['text'] ?? '')), array_filter(is_array($c->transcript) ? $c->transcript : [], fn ($t) => ($t['role'] ?? '') === 'caller')));

        return $said !== [] && array_diff($said, $sent) === [];
    })->values();

echo ($apply ? 'Deleting' : 'Would delete')." {$found->count()} chat(s) of Listen's own agents from the session checks:\n";
foreach ($found as $c) {
    $turns = is_array($c->transcript) ? $c->transcript : [];
    $visitorTurns = count(array_filter($turns, fn ($t) => ($t['role'] ?? '') === 'caller'));
    echo sprintf("  #%d  %s  %s  channel=%s  turns=%d (visitor's %d)\n", $c->id, (string) $c->started_at, (string) ($house[$c->agent_id]->name ?? '?'), (string) ($c->channel ?? '-'), count($turns), $visitorTurns);
}
// The same visitor, which carries the checks' own label ("claude-session-check") and is sent by
// no one else: earlier checks with other questions, Listen's own agents only.
$hashes = $found->pluck('visitor_hash')->filter()->unique()->values()->all();
$more = $hashes === [] ? collect() : AgentConversation::query()->whereIn('visitor_hash', $hashes)->whereIn('agent_id', $house->keys()->all() ?: [0])
    ->where('channel', 'chat')->whereNotIn('id', $found->pluck('id')->all())->orderBy('id')->get();
echo "Earlier chats from the same check visitor: {$more->count()}\n";
foreach ($more as $c) {
    $turns = is_array($c->transcript) ? $c->transcript : [];
    echo sprintf("  #%d  %s  %s  channel=%s  turns=%d\n", $c->id, (string) $c->started_at, (string) ($house[$c->agent_id]->name ?? '?'), (string) ($c->channel ?? '-'), count($turns));
}
$found = $found->concat($more)->values();
$elsewhere = $hashes === [] ? 0 : AgentConversation::query()->whereIn('visitor_hash', $hashes)->whereNotIn('id', $found->pluck('id')->all())->count();
echo "Same visitor anywhere else (left alone): {$elsewhere}\n";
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
echo "Deleted {$found->count()}. Left of them now: {$left}\n";
