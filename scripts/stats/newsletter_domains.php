<?php

/*
 * Read-only: the web domains a company newsletter was sent to (newsletters whose name contains
 * "compan"), so a new list of companies does not write to the same ones twice. Domains only, never
 * a full address, and none from a free mail service. Nothing is written: READ ONLY on MySQL.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/stats/newsletter_domains.php
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

ini_set('display_errors', 'stderr');

$root = getcwd();
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// An error anywhere stops the check as FAILED (left to Laravel, it would be shown and the run would still pass).
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'The check stopped on an error: '.$e::class.' ('.basename($e->getFile()).':'.$e->getLine().', code '.$e->getCode().")\nFAILED\n");
    exit(1);
});

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}

$free = ['gmail.com', 'hotmail.com', 'outlook.com', 'yahoo.com', 'icloud.com', 'live.com', 'msn.com', 'aol.com', 'protonmail.com', 'outlook.sa', 'hotmail.sa'];
$domains = function (string $text) use ($free): array {
    preg_match_all('/@([a-z0-9.-]+\.[a-z]{2,})/i', $text, $m);

    return array_values(array_diff(array_unique(array_map('strtolower', $m[1])), $free));
};

$out = [];
foreach (DB::table('newsletters')->where('name', 'like', '%ompan%')->orderBy('id')->get() as $n) {
    $found = $domains((string) ($n->custom_emails ?? ''));
    if (Schema::hasTable('newsletter_deliveries')) {
        foreach (DB::table('newsletter_deliveries')->where('newsletter_id', $n->id)->pluck('email') as $email) {
            $found = array_merge($found, $domains((string) $email));
        }
    }
    $found = array_values(array_unique($found));
    sort($found);
    $out[] = ['name' => $n->name, 'status' => $n->status, 'sent_count' => $n->sent_count, 'domains' => $found];
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
