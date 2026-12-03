<?php

/*
 * For the "Server deploy" workflow's share-check mode, on STAGING only: makes (or reuses) a
 * "Share this voice" link for the newest finished voice of a staging test member (an
 * @example.com account, never a real member's voice: staging holds a copy of live members),
 * and prints its addresses, so the workflow can open the page, its card picture and its
 * audio from outside the server, the way chat apps do. No speech is made; nothing is paid.
 * With SHARE_STOP=1 it stops that member's links instead.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/support/staging_share_check.php
 */

use App\Http\Controllers\MediaController;
use App\Models\AudioGeneration;
use App\Models\User;
use App\Models\VoiceShare;
use App\Services\Sharing\VoiceShares;
use App\Support\HiddenAudio;
use App\Support\ShareCard;
use Illuminate\Http\Request;

ini_set('display_errors', 'stderr');

$root = getcwd();
if (! is_file($root.'/artisan')) {
    fwrite(STDERR, "Run this from the Laravel app root.\n");
    exit(1);
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->instance('request', Request::create('/ar'));
$kernel->bootstrap();

if (str_contains(strtolower((string) config('app.url')), 'listenai.studio')) {
    fwrite(STDERR, "This is the live site: the share check runs on staging only.\n");
    exit(1);
}
if (! VoiceShares::ready()) {
    fwrite(STDERR, "The voice_shares table is missing: run mode migrate first.\n");
    exit(1);
}

$shares = app(VoiceShares::class);
$isTest = fn (?User $u): bool => $u !== null && str_ends_with(strtolower((string) $u->email), '@example.com');

// The staging checks' own member first, else any @example.com member with a finished voice.
$member = User::query()->find(4597);
if (! $isTest($member)) {
    $member = User::query()
        ->where('email', 'like', '%@example.com')
        ->whereIn('id', AudioGeneration::query()->where('status', 'done')->whereNotNull('audio_path')->select('user_id'))
        ->orderByDesc('id')
        ->first();
}
if (! $isTest($member)) {
    fwrite(STDERR, "No staging test member (@example.com) with a finished voice.\n");
    exit(1);
}
echo 'Test member: '.$member->id.' ('.$member->email.")\n";

if (getenv('SHARE_STOP') === '1') {
    $n = VoiceShare::query()->where('user_id', $member->id)->whereNull('stopped_at')->update(['stopped_at' => now(), 'updated_at' => now()]);
    echo "Stopped links: {$n}\n";
    exit(0);
}

$voices = HiddenAudio::visible(AudioGeneration::query())
    ->where('user_id', $member->id)->where('status', 'done')->whereNotNull('audio_path')
    ->orderByDesc('id')->limit(15)->get();

foreach ($voices as $voice) {
    try {
        $made = $shares->share($member, VoiceShare::KIND_AUDIO, (int) $voice->id, 'ar');
    } catch (DomainException $e) {
        echo "  voice {$voice->id}: {$e->getMessage()}\n";

        continue;
    }
    $share = $made['share'];
    $open = $shares->open($share->token);
    // The site's own lookup of the file (the same one the link's audio uses).
    $found = false;
    if ($open !== null) {
        try {
            $found = app(MediaController::class)->stream(Request::create('/'), $open['audio_path'])->getStatusCode() === 200;
        } catch (Throwable) {
            $found = false;
        }
    }
    if (! $found) {
        echo "  voice {$voice->id}: no audio file on this server\n";

        continue;
    }
    $panel = $shares->panel($share, 'ar');
    echo 'Voice: '.$voice->id.', '.($share->avatar ?: 'orb').', '.(int) $share->duration_seconds.' s, '.($made['existed'] ? 'link already there' : 'new link')."\n";
    echo 'Plays so far: '.(int) $share->plays."\n";
    echo 'Until: '.($panel['until'] ?? 'no end')."\n";
    echo 'LINK_AR='.url('/ar/s/'.$share->token)."\n";
    echo 'LINK_EN='.url('/en/s/'.$share->token)."\n";
    echo 'TOKEN='.$share->token."\n";
    echo 'CARD_VERSION='.ShareCard::VERSION."\n";
    exit(0);
}

fwrite(STDERR, "None of the member's newest voices could be shared on this server.\n");
exit(1);
