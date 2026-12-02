<?php
// One-off, read-only, count only: how many people "Former paid members" would reach, with the
// same rule as the new audience (a payment not fully refunded, and not on a paid plan now,
// renewal grace counted as paid), after the usual skips. Prints no member data.
use App\Models\Newsletter;
use App\Services\Newsletter\NewsletterAudience;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DB::statement('SET SESSION TRANSACTION READ ONLY');

// The paid audience as the site counts it now (with renewal grace), then the former payers outside it.
$audience = app(NewsletterAudience::class);
$base = ['status' => 'draft', 'exclude_blocked' => true, 'exclude_unsubscribed' => true, 'exclude_already_sent' => true, 'skip_phone_accounts' => true, 'exclude_admins' => true, 'language' => 'both'];
$paidIds = [];
$audience->each(new Newsletter($base + ['audience' => 'paid']), function (array $r) use (&$paidIds): void { $paidIds[(int) $r['user_id']] = true; });
$payers = DB::table('payments')->whereNotNull('user_id')->whereColumn('amount_minor', '>', 'refunded_minor')->distinct()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
$all = [];
$audience->each(new Newsletter($base + ['audience' => 'all']), function (array $r) use (&$all): void { $all[(int) $r['user_id']] = true; });
$former = array_filter($payers, fn (int $id) => isset($all[$id]) && ! isset($paidIds[$id]));
echo "== Former paid members ==\n  payers ever: ".count($payers)."\n  paying now (after skips): ".count($paidIds)."\n  former paid members, after the usual skips: ".count($former)."\n";
