<?php

/*
 * One-off, read-only: approved InstaPay / Vodafone Cash payments by month (of approval), method,
 * billing cycle and currency, with totals, and the price snapshot's keys (to find a USD value).
 * Counts and sums only: no member data. Writes nothing.
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\ManualPaymentRequest;
use Illuminate\Support\Facades\DB;

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}
echo 'Now (UTC): ', now()->utc()->toDateTimeString(), "\n";
$rows = ManualPaymentRequest::query()->where('status', ManualPaymentRequest::STATUS_APPROVED)->orderBy('reviewed_at')->get();
echo 'approved: ', $rows->count(), "\n== by month (approved), method, cycle, currency ==\n";
$g = [];
$usd = [];
foreach ($rows as $r) {
    $m = optional($r->reviewed_at ?? $r->submitted_at ?? $r->created_at)->format('Y-m');
    $k = "{$m} | {$r->payment_method} | {$r->billing_cycle} | {$r->currency}";
    $g[$k]['n'] = ($g[$k]['n'] ?? 0) + 1;
    $g[$k]['minor'] = ($g[$k]['minor'] ?? 0) + (int) $r->expected_amount_minor;
    $snap = (array) $r->price_snapshot;
    $u = $snap['usd_cents'] ?? $snap['price_cents'] ?? $snap['usd_minor'] ?? $snap['base_price_cents'] ?? null;
    if ($u !== null) {
        $usd[$m] = ($usd[$m] ?? 0) + (int) $u;
    }
}
foreach ($g as $k => $v) {
    echo "  {$k}: {$v['n']} payments, ".number_format($v['minor'] / 100, 2)."\n";
}
echo "== USD value from the price snapshot, by month (where present) ==\n";
foreach ($usd as $m => $c) {
    echo "  {$m}: $".number_format($c / 100, 2)."\n";
}
echo "== price snapshot keys (first approved) ==\n  ", json_encode(array_keys((array) optional($rows->last())->price_snapshot)), "\n";
$s = (array) optional($rows->last())->price_snapshot;
echo '  sample values (no member data): ', json_encode(array_map(fn ($v) => is_scalar($v) ? $v : '[...]', $s), JSON_UNESCAPED_UNICODE), "\n";
