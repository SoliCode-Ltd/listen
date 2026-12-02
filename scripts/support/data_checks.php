<?php
// One-off, read-only: is newsletter #10 still as it was saved (not edited, not sent)?
use App\Models\Newsletter;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DB::statement('SET SESSION TRANSACTION READ ONLY');
$n = Newsletter::query()->find(10);
echo "== #10 now ==\nstatus={$n->status} sent={$n->sent_count} created={$n->created_at} updated={$n->updated_at}\n";
echo 'real deliveries: '.$n->deliveries()->where('is_test', false)->count().', test deliveries: '.$n->deliveries()->where('is_test', true)->count()."\n";
echo 'fingerprint: '.md5(json_encode([$n->subject_en, $n->subject_ar, $n->headline_en, $n->headline_ar, $n->intro_en, $n->intro_ar, $n->body_en, $n->body_ar, $n->audience, $n->cta_label_en, $n->cta_url_en, $n->footer_en, $n->footer_ar, $n->excluded_emails]))."\n";
