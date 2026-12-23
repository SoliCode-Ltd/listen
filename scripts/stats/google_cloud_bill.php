<?php

/*
 * Read-only: what Google Cloud's billing table holds now, by invoice month and kind of
 * row, as App\Support\Billing\GoogleCloudBilling reads it with the key kept in
 * Billing → Spending → "Google Cloud bill". Amounts are millionths of the table's
 * currency. Nothing is written here or at Google, and the key is never printed.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/stats/google_cloud_bill.php
 */

use App\Support\Billing\GoogleCloudBilling;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

ini_set('display_errors', 'stderr');

$root = getcwd();
if (! is_file($root.'/artisan')) {
    fwrite(STDERR, "Run this from the Laravel app root (no artisan file in {$root}).\n");
    exit(1);
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// An error anywhere stops the check as FAILED (left to Laravel, it would be shown and the run would still pass).
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'The check stopped on an error: '.$e::class.' ('.basename($e->getFile()).':'.$e->getLine().', code '.$e->getCode().")\nFAILED\n");
    exit(1);
});

$driver = DB::connection()->getDriverName();
if (in_array($driver, ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}

$out = ['generated_at' => now()->toIso8601String(), 'key_kept' => GoogleCloudBilling::key() !== null, 'table_kept' => GoogleCloudBilling::table() !== null];
if (GoogleCloudBilling::connected()) {
    try {
        // Not remembered: this session may not write.
        $out['found'] = app(GoogleCloudBilling::class)->look(false);
    } catch (Throwable $failed) {
        $out['error'] = $failed->getMessage();
    }
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
