<?php

/*
 * Read-only: the links in the company newsletters (name contains "compan"): where each one goes,
 * and, for links to a shared voice (/s/{token}), whether that link still works and the voice it
 * plays. Also the voices an admin has shared (VoiceShare made_by), the links the newsletters
 * could use instead. The newsletters' own wording only; no addresses, no members' texts.
 * Nothing is written: READ ONLY on MySQL.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/stats/newsletter_links.php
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

$fields = ['intro_ar', 'body_ar', 'highlights_ar', 'cta_url_ar', 'footer_ar', 'intro_en', 'body_en', 'highlights_en', 'cta_url_en', 'footer_en'];
$out = ['newsletters' => [], 'admin_shares' => []];

foreach (DB::table('newsletters')->where('name', 'like', '%ompan%')->orderBy('id')->get() as $n) {
    $links = [];
    foreach ($fields as $field) {
        $text = (string) ($n->{$field} ?? '');
        preg_match_all('/\[([^\]]*)\]\((https?:\/\/[^)\s]+)\)|(https?:\/\/[^\s)\]"<]+)/u', $text, $m, PREG_SET_ORDER);
        foreach ($m as $hit) {
            $links[] = ['field' => $field, 'label' => $hit[1] ?? '', 'url' => ($hit[2] ?? '') !== '' ? $hit[2] : ($hit[3] ?? '')];
        }
    }
    $out['newsletters'][] = [
        'id' => $n->id, 'name' => $n->name, 'status' => $n->status, 'sent_count' => $n->sent_count,
        'subject_ar' => $n->subject_ar, 'headline_ar' => $n->headline_ar, 'cta_label_ar' => $n->cta_label_ar,
        'body_ar' => $n->body_ar, 'links' => $links,
    ];
}

if (Schema::hasTable('voice_shares')) {
    foreach (DB::table('voice_shares')->whereNotNull('made_by')->orderBy('id')->get() as $s) {
        $row = (array) $s;
        $out['admin_shares'][] = array_intersect_key($row, array_flip(['id', 'clip_kind', 'clip_id', 'token', 'locale', 'expires_at', 'stopped_at', 'created_at', 'voice_name', 'voice_label', 'dialect', 'duration_seconds', 'opens', 'plays', 'signups']));
    }
    $out['voice_share_columns'] = Schema::getColumnListing('voice_shares');
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
