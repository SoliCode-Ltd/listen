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
 * Counts, ids and the reasons the page offers only: a member's note, and the text of their voice,
 * are never printed (no member text in the Actions logs). Read them in Content → Voice ratings.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/support/voice_ratings_check.php
 *   ssh user@host 'cd ~/public_html && DAYS=14 php' < scripts/support/voice_ratings_check.php
 */

use App\Models\VoiceRating;
use App\Support\VoiceRatingLabels;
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
    fwrite(STDERR, 'The check stopped on an error: '.$e::class.': '.$e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().")\nFAILED\n");
    exit(1);
});

if (! class_exists(VoiceRating::class) || ! VoiceRatingLabels::ready()) {
    echo "Voice ratings are not on this server yet (code or tables missing).\n";
    exit(1);
}

try {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
} catch (Throwable) {
    // Not a server that takes it: the script only reads all the same.
}

$days = max(1, min(90, (int) (getenv('DAYS') ?: 7)));
$since = now()->subDays($days);
$line = fn (string $label, $value) => print '  '.str_pad($label, 44).$value."\n";
$share = fn (int $part, int $all): string => $all > 0 ? $part.' ('.round(100 * $part / $all).'%)' : (string) $part;

$ratings = VoiceRating::query()->whereNotNull('rating')->where('rated_at', '>=', $since)->orderBy('rated_at')->get();
$down = $ratings->where('rating', VoiceRating::DOWN);

echo "== The last {$days} day(s) ==\n";
$line('Voices rated', $ratings->count());
$line('Sounds right', $share($ratings->where('rating', VoiceRating::UP)->count(), $ratings->count()));
$line("Doesn't sound right", $share($down->count(), $ratings->count()));
$line('Members who rated', $ratings->pluck('user_id')->unique()->count());
$line('  of them paying when they rated', $ratings->where('paid', true)->pluck('user_id')->unique()->count());
$line('  free, from the demo', $ratings->where('paid', false)->where('clip_kind', VoiceRating::KIND_DEMO)->pluck('user_id')->unique()->count());
$line('With a note left', $down->whereNotNull('note')->count());
$line('Ratings changed after first given', $ratings->filter(fn (VoiceRating $r): bool => $r->events()->count() > 1 && $r->events()->whereIn('action', ['up', 'down', 'cleared'])->count() > 1)->count());

echo "\n== What was off ==\n";
foreach (VoiceRating::REASONS as $reason) {
    $line(VoiceRating::reasonLabel($reason), $share($down->where('reason', $reason)->count(), $down->count()));
}
$line('No reason given', $share($down->whereNull('reason')->count(), $down->count()));

echo "\n== By dialect and voice, worst first (rows under 10 ratings marked *) ==\n";
$rows = $ratings->groupBy(fn (VoiceRating $r): string => VoiceRatingLabels::group($r).' / '.VoiceRatingLabels::voice($r))
    ->map(fn ($set): array => [
        'n' => $set->count(),
        'right' => (int) round(100 * $set->where('rating', VoiceRating::UP)->count() / max(1, $set->count())),
        'reasons' => $set->where('rating', VoiceRating::DOWN)->countBy(fn (VoiceRating $r): string => $r->reason ?: 'none')->all(),
    ])
    ->sortBy(fn (array $r): array => [$r['n'] < 10 ? 1 : 0, $r['right']]);
foreach ($rows as $label => $row) {
    $why = collect($row['reasons'])->map(fn ($n, $k) => ($k === 'none' ? 'no reason' : VoiceRating::reasonLabel($k)).' '.$n)->implode(', ');
    $line(($row['n'] < 10 ? '* ' : '').mb_strimwidth($label, 0, 40, '…'), $row['n'].' rated, '.$row['right'].'% right'.($why !== '' ? ' | '.$why : ''));
}

echo "\n== Where the voices were made ==\n";
foreach ($ratings->groupBy(fn (VoiceRating $r): string => VoiceRatingLabels::madeIn($r)) as $place => $set) {
    $line($place, $set->count().' rated, '.$share($set->where('rating', VoiceRating::DOWN)->count(), $set->count()).' down');
}

echo "\n== Every voice rated down (ids only, never a note or a text) ==\n";
foreach ($down as $r) {
    echo '  '.$r->clip_kind.' #'.$r->clip_id
        .' | '.VoiceRatingLabels::group($r).' / '.VoiceRatingLabels::voice($r)
        .' | '.($r->reason ? VoiceRating::reasonLabel($r->reason) : 'no reason')
        .' | '.VoiceRatingLabels::madeIn($r)
        .($r->translated ? ' | translated' : '')
        .' | member '.$r->user_id.($r->paid ? ' (paid '.$r->plan_slug.')' : ' (free)')
        .($r->note ? ' | note left' : '')
        .' | '.$r->rated_at?->format('Y-m-d H:i')."\n";
}
if ($down->isEmpty()) {
    echo "  none\n";
}
