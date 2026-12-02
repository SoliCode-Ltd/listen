<?php
// One-off, read-only: newsletter #10 as it is now (its fields and whether anything was sent).
use App\Models\Newsletter;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DB::statement('SET SESSION TRANSACTION READ ONLY');
$n = Newsletter::query()->find(10);
if (! $n) { echo "NO #10\n"; exit; }
echo "== #10 ==\nstatus={$n->status} sent={$n->sent_count} failed={$n->failed_count} updated_at={$n->updated_at} created_at={$n->created_at}\n";
echo 'real deliveries: '.$n->deliveries()->where('is_test', false)->count().', test deliveries: '.$n->deliveries()->where('is_test', true)->count()."\n";
foreach ($n->getAttributes() as $k => $v) {
    if (in_array($k, ['custom_emails', 'excluded_emails', 'last_test_email'], true)) { echo "{$k}: ".(trim((string) $v) === '' ? '(empty)' : '(set, hidden)')."\n"; continue; }
    echo "{$k}: ".str_replace("\n", "\\n", (string) $v)."\n";
}
echo "== columns ==\n";
foreach (['cta_label_en', 'cta_url_en', 'cta_label_ar', 'cta_url_ar'] as $c) {
    $col = collect(DB::select("SHOW COLUMNS FROM newsletters LIKE '{$c}'"))->first();
    echo "{$c}: type={$col->Type} null={$col->Null}\n";
}
