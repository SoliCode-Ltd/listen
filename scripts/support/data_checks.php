<?php

/*
 * One-off, read-only: of the people the yearly invitation (newsletter 7) would reach today,
 * the ones who have paid at least twice by card (card, Apple Pay, Google Pay, Link; not
 * refunded in full), the rule the invitation first used. Prints their emails for the owner
 * to paste into "Leave these people out". Writes nothing. The run's log is deleted after.
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Newsletter;
use App\Models\Payment;
use App\Services\Newsletter\NewsletterAudience;
use Illuminate\Support\Facades\DB;

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}
$card = [Payment::METHOD_CARD, Payment::METHOD_APPLE_PAY, Payment::METHOD_GOOGLE_PAY, Payment::METHOD_LINK];
$n = Newsletter::query()->findOrFail(7);
echo 'Now (UTC): ', now()->utc()->toDateTimeString(), "\nNewsletter 7: {$n->name}, status {$n->status}\n";
$all = [];
app(NewsletterAudience::class)->each($n, function (array $r) use (&$all) {
    $all[] = $r;
});
$by = [];
$twice = [];
foreach ($all as $r) {
    $paid = $r['user_id'] ? Payment::query()->where('user_id', $r['user_id'])->whereIn('method', $card)
        ->whereColumn('refunded_minor', '<', 'amount_minor')->count() : 0;
    $by[$paid] = ($by[$paid] ?? 0) + 1;
    if ($paid >= 2) {
        $twice[] = [$r['email'], $paid];
    }
}
ksort($by);
echo 'Recipients today: ', count($all), "\nBy number of card payments: ";
foreach ($by as $k => $c) {
    echo "{$k}x: {$c}  ";
}
echo "\n\n== Paid at least twice by card: ", count($twice), " ==\n";
foreach ($twice as [$e, $p]) {
    echo "  {$e}  ({$p} payments)\n";
}
echo "\n== One line, to paste ==\n", implode(', ', array_column($twice, 0)), "\n";
