<?php

/*
 * One-off, read-only (17 Dec 2026): why the direct rating link (/dashboard/rate) opened nothing
 * for one account the owner named (found by a hash of its address, never printed). What the
 * link's guards see for it: account age, finished voices, demo voices, its rating row. Writes nothing.
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\User;
use App\Support\Ratings\ListenRatings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

DB::statement('SET SESSION TRANSACTION READ ONLY');
echo 'Now (UTC): ', now()->utc()->toDateTimeString(), "\n";
$u = User::query()->whereRaw('sha2(lower(email), 256) = ?', ['f739aa30a99e2aa63417c3e8302d3e00424db46490945b649e551f622c3e5945'])->first();
if ($u === null) { echo "account: not found\n"; exit(0); }
$id = (int) $u->id;
$row = DB::table('listen_ratings')->where('user_id', $id)->first();
$plan = rescue(fn () => app(App\Services\PlanAccessService::class)->resolveActivePlanForUserId($id), null, false);
echo "member {$id}: admin ", var_export((bool) $u->is_admin, true),
    ' age_hours ', $u->created_at ? (int) $u->created_at->diffInHours(now()) : 'null',
    ' plan ', $plan ? $plan->slug : 'none', "\n";
echo '  studio voices by status: ', json_encode(DB::table('audio_generations')->where('user_id', $id)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')), "\n";
if (Schema::hasTable('demo_voice_generations')) {
    echo '  free demo voices: ', DB::table('demo_voice_generations')->where('user_id', $id)->count(), "\n";
}
echo '  rating row: ', $row ? 'stars='.var_export($row->stars, true).' asked='.$row->asked_times.' asked_at='.($row->asked_at ?? 'null').' rated_at='.($row->rated_at ?? 'null') : 'none', "\n";
echo '  link opens: ', var_export(ListenRatings::linkOpens($u), true), '   studio would ask: ', var_export(ListenRatings::shouldAsk($u), true), "\n";
