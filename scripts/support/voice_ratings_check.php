<?php

/*
 * For the "Server deploy" workflow's ratings-check mode, on either site: what members said with
 * "Did this sound right?" (App\Services\Ratings\VoiceRatings) over the last DAYS days (7 unless
 * given). Read-only (the database session is READ ONLY where the server allows it).
 *
 * Prints how many voices were rated and how many sounded right; each dialect and voice from the
 * worst rated, with what was off; where the voices were made; paid members against free members
 * using the demo; and every voice rated down, by voice id, with its dialect, voice, reason,
 * where it was made, whether it was translated, the member id and whether a note was left.
 *
 * The numbers are the admin's own (App\Support\VoiceRatingStats): members only, staff and
 * test accounts left out (their count is printed).
 *
 * Counts, ids and the reasons the page offers only: a member's note, and the text of their voice,
 * are never printed (no member text in the Actions logs). Read them in Content → Voice ratings.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/support/voice_ratings_check.php
 *   ssh user@host 'cd ~/public_html && DAYS=14 php' < scripts/support/voice_ratings_check.php
 */

use App\Support\VoiceRatingLabels;
use App\Support\VoiceRatingStats;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

ini_set('display_errors', 'stderr');

$root = getcwd();
if (! is_file($root.'/artisan')) {
    fwrite(STDERR, "Run this from the Laravel app root.\n");
    exit(1);
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'The check stopped on an error: '.$e::class.' ('.basename($e->getFile()).':'.$e->getLine().', code '.$e->getCode().")\nFAILED\n");
    exit(1);
});

if (! class_exists(VoiceRatingStats::class) || ! VoiceRatingLabels::ready()) {
    echo "Voice ratings are not on this server yet (code or tables missing).\n";
    exit(1);
}

try {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
} catch (Throwable) {
    // Not a server that takes it: the script only reads all the same.
}

echo VoiceRatingStats::report(max(1, min(90, (int) (getenv('DAYS') ?: 7))));
