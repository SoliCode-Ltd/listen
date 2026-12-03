<?php
// One-off, read-only: one member's cancellation (found by a hash of the address, so the address
// is not in this file), their plan, payments, offers and use. The run's log is deleted afterwards.
use App\Models\CancelOffer;
use App\Models\SubscriptionCancellation;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DB::statement('SET SESSION TRANSACTION READ ONLY');
$u = User::query()->whereRaw('md5(lower(email)) = ?', ['0e4b7a9f513b34e4a8cdb40d8875b446'])->first();
if (! $u) { echo "NOT FOUND\n"; exit; }
echo "== member ==\nid={$u->id} joined={$u->created_at} locale=".($u->locale ?? '?')." google=".($u->google_id ? 'y' : 'n')." apple=".($u->apple_id ? 'y' : 'n')." blocked=".(int) $u->is_blocked."\n";
$src = DB::table('member_sources')->where('user_id', $u->id)->first();
if ($src) echo "source: channel={$src->channel} campaign={$src->campaign} landing={$src->landing_path} in={$src->signed_up_in}\n";
$sub = DB::table('subscriptions')->where('user_id', $u->id)->orderByDesc('id')->first();
if ($sub) { $p = DB::table('plans')->find($sub->plan_id); echo "subscription: plan={$p->slug} ($".($p->price_cents/100).") status={$sub->status} period={$sub->current_period_start} -> {$sub->current_period_end}\n"; }
if (Schema::hasTable('billing_subscriptions')) foreach (DB::table('billing_subscriptions')->where('user_id', $u->id)->get() as $b) echo 'stripe sub: '.json_encode(array_intersect_key((array) $b, array_flip(['id','stripe_status','stripe_price','ends_at','trial_ends_at','created_at','interval','billing_interval'])))."\n";
echo "\n== cancellations ==\n";
foreach (SubscriptionCancellation::query()->where('user_id', $u->id)->orderBy('id')->get() as $c) {
    echo "#{$c->id} plan={$c->plan_name} source={$c->source} reason={$c->reason} locale={$c->locale} ended_now=".(int) $c->ended_now." ends_at={$c->ends_at} cancelled_at={$c->cancelled_at} resumed_at={$c->resumed_at} email_sent_at={$c->email_sent_at}\n";
    echo "  note: ".str_replace("\n", ' / ', (string) $c->note)."\n";
}
echo "\n== cancel offers ==\n";
foreach (CancelOffer::query()->where('user_id', $u->id)->orderBy('id')->get() as $o) echo json_encode($o->only(['percent','price_cents','off_cents','currency','shown_at','accepted_at','declined_at','applies_at']))."\n";
echo "\n== payments ==\n";
foreach (DB::table('payments')->where('user_id', $u->id)->orderBy('paid_at')->get() as $p) echo "  {$p->paid_at} {$p->method} ".($p->amount_minor/100)." {$p->currency} refunded=".($p->refunded_minor/100)." {$p->description}\n";
echo "\n== use ==\n";
foreach (['history_items' => 'user_id', 'tts_histories' => 'user_id', 'speech_histories' => 'user_id', 'usage_records' => 'user_id', 'usages' => 'user_id', 'cloned_voices' => 'user_id', 'voice_clones' => 'user_id', 'designed_voices' => 'user_id', 'transcriptions' => 'user_id', 'agents' => 'user_id', 'video_dubs' => 'user_id'] as $t => $col) {
    if (! Schema::hasTable($t) || ! Schema::hasColumn($t, $col)) continue;
    $q = DB::table($t)->where($col, $u->id);
    echo "  {$t}: ".$q->count().(Schema::hasColumn($t, 'created_at') ? ' (last '.$q->max('created_at').')' : '')."\n";
}
foreach (DB::select("select table_name t from information_schema.columns where table_schema = database() and column_name='user_id' and (table_name like '%histor%' or table_name like '%generat%' or table_name like '%usage%')") as $r) {
    $n = DB::table($r->t)->where('user_id', $u->id)->count();
    if ($n) echo "  {$r->t}: {$n}\n";
}
if (Schema::hasTable('usage_periods')) foreach (DB::table('usage_periods')->where('user_id', $u->id)->orderBy('period_ym')->get() as $r) echo '  usage '.json_encode((array) $r)."\n";
echo "\n== support messages / mailbox (if any) ==\n";
foreach (['contact_messages', 'support_tickets', 'mailbox_messages', 'inbound_emails'] as $t) if (Schema::hasTable($t)) { $cols = Schema::getColumnListing($t); $q = DB::table($t); if (in_array('user_id', $cols)) $q->where('user_id', $u->id); elseif (in_array('email', $cols)) $q->whereRaw('md5(lower(email)) = ?', ['0e4b7a9f513b34e4a8cdb40d8875b446']); else continue; foreach ($q->get() as $m) echo "  [{$t}] ".mb_substr(json_encode((array) $m, JSON_UNESCAPED_UNICODE), 0, 600)."\n"; }
