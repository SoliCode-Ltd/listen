<?php

/*
 * One-off, read-only (17 Dec 2026): why the owner's direct rating link (/dashboard/rate) opens
 * nothing. The rating switches, and for each staff or test member (ids only) what the link's
 * guards see: account age, finished voices, and their rating row. Writes nothing.
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\User;
use App\Support\Ratings\ListenRatings;
use App\Support\VoiceRatingStats;
use Illuminate\Support\Facades\DB;

DB::statement('SET SESSION TRANSACTION READ ONLY');
echo 'Now (UTC): ', now()->utc()->toDateTimeString(), "\n";
echo 'table ready: ', var_export(ListenRatings::ready(), true), '  enabled: ', var_export(ListenRatings::enabled(), true), '  asks: ', var_export(ListenRatings::asks(), true), "\n";
echo 'route: ', route('listen-rating.open'), '  session driver: ', config('session.driver'), "\n";
echo 'ratings kept: ', DB::table('listen_ratings')->count(), ' with stars: ', DB::table('listen_ratings')->whereNotNull('stars')->count(), "\n";
foreach (VoiceRatingStats::staffIds() as $id) {
    $u = User::query()->find($id);
    if ($u === null) { echo "  member {$id}: not found\n"; continue; }
    $row = DB::table('listen_ratings')->where('user_id', $id)->first();
    echo "  member {$id}: admin ", var_export((bool) $u->is_admin, true),
        ' age_hours ', $u->created_at ? (int) $u->created_at->diffInHours(now()) : 'null',
        ' done_voices ', DB::table('audio_generations')->where('user_id', $id)->where('status', 'done')->count(),
        ' rating_row ', $row ? 'stars='.var_export($row->stars, true).' asked='.$row->asked_times.' rated_at='.($row->rated_at ?? 'null') : 'none',
        ' link_opens ', var_export(ListenRatings::linkOpens($u), true), "\n";
}
