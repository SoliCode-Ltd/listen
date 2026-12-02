<?php
// One-off, read-only, counts only: what former paid members look like in the data.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DB::statement('SET SESSION TRANSACTION READ ONLY');
$now = now()->toDateTimeString();

echo "== subscriptions on paid plans, by status and whether the period has ended ==\n";
foreach (DB::select("select s.status, (s.current_period_end is not null and s.current_period_end < ?) ended, count(*) c, count(distinct s.user_id) u from subscriptions s join plans p on p.id=s.plan_id where p.price_cents>0 group by s.status, ended order by s.status", [$now]) as $r) {
    echo "  status={$r->status} ended={$r->ended} rows={$r->c} members={$r->u}\n";
}
echo "== subscriptions on free plans, by status ==\n";
foreach (DB::select("select s.status, count(*) c from subscriptions s join plans p on p.id=s.plan_id where p.price_cents=0 group by s.status") as $r) echo "  {$r->status}: {$r->c}\n";
echo "== rows per member (paid plans) ==\n";
foreach (DB::select("select n, count(*) members from (select user_id, count(*) n from subscriptions s join plans p on p.id=s.plan_id where p.price_cents>0 group by user_id) t group by n order by n") as $r) echo "  {$r->n} rows: {$r->members}\n";

// Currently paid, as the newsletter counts it (latest active/trialing row, period not over or in grace) - approximated without grace.
$paidNow = "select s.user_id from subscriptions s join plans p on p.id=s.plan_id where p.price_cents>0 and s.id in (select max(id) from subscriptions where status in ('active','trialing') and (current_period_end is null or current_period_end >= '{$now}') group by user_id)";
echo "\n== members now on a paid plan (no grace): ".DB::selectOne("select count(distinct user_id) c from ({$paidNow}) t")->c."\n";
$everPaidPlan = "select distinct s.user_id from subscriptions s join plans p on p.id=s.plan_id where p.price_cents>0";
$everPaidPlanNotTrial = "select distinct s.user_id from subscriptions s join plans p on p.id=s.plan_id where p.price_cents>0 and s.status <> 'trialing'";
$withPayment = "select distinct user_id from payments where user_id is not null and amount_minor > refunded_minor";
$c = fn (string $q) => DB::selectOne("select count(*) c from ({$q}) t where t.user_id not in ({$paidNow})")->c;
echo "== members not on a paid plan now who... ==\n";
echo "  had any paid-plan row: ".$c($everPaidPlan)."\n";
echo "  had a paid-plan row that was not a trial: ".$c($everPaidPlanNotTrial)."\n";
echo "  have a payment in the ledger (not fully refunded): ".$c($withPayment)."\n";
echo "  both (paid-plan row and a payment): ".DB::selectOne("select count(*) c from ({$everPaidPlan}) a where a.user_id in ({$withPayment}) and a.user_id not in ({$paidNow})")->c."\n";
echo "  payment but no paid-plan row: ".DB::selectOne("select count(*) c from ({$withPayment}) a where a.user_id not in ({$everPaidPlan}) and a.user_id not in ({$paidNow})")->c."\n";
echo "  paid-plan row but no payment: ".DB::selectOne("select count(*) c from ({$everPaidPlan}) a where a.user_id not in ({$withPayment}) and a.user_id not in ({$paidNow})")->c."\n";
echo "\n== payment descriptions (most common, product text only) ==\n";
foreach (DB::select("select coalesce(description,'(none)') d, method, count(*) c from payments group by d, method order by c desc limit 25") as $r) echo "  {$r->c} x [{$r->method}] ".mb_substr($r->d, 0, 90)."\n";
echo "\n== other tables ==\n";
foreach (['manual_payment_requests', 'cancellations', 'cancellation_reasons', 'one_time_purchases', 'char_pack_purchases', 'extra_credit_purchases'] as $t) echo "  {$t}: ".(Schema::hasTable($t) ? DB::table($t)->count() : 'none')."\n";
