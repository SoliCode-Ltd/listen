<?php

/*
 * For the "Server deploy" workflow's share-check mode, on STAGING only: makes (or reuses) a
 * "Share this voice" link for the newest finished voice of a staging test member (an
 * @example.com account, never a real member's voice: staging holds a copy of live members),
 * and prints its addresses, so the workflow can open the page, its card picture and its
 * audio from outside the server, the way chat apps do. No speech is made; nothing is paid.
 * The member is lent the dearest plan while the link is made (its voices are past the free
 * plan's history days), then given back its own. With SHARE_STOP=1 it stops that member's links instead.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/support/staging_share_check.php
 */

use App\Http\Controllers\MediaController;
use App\Models\AudioGeneration;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\VoiceShare;
use App\Services\PlanAccessService;
use App\Services\Sharing\VoiceShares;
use App\Support\HiddenAudio;
use App\Support\ShareCard;
use App\Support\VoiceShareStats;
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

// An error anywhere stops the check as FAILED (left to Laravel, it would be shown and the run would still pass).
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'The check stopped on an error: '.$e::class.' ('.basename($e->getFile()).':'.$e->getLine().', code '.$e->getCode().")\nFAILED\n");
    exit(1);
});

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

// The test member is on the free plan between checks, whose short history days end the voices'
// sharing; for the moment the link is made it is lent the dearest plan on sale (no events, so no
// email; no Stripe customer), then given back the plan it had. The link keeps the end it was made with.
$access = app(PlanAccessService::class);
$before = $access->resolveActivePlanForUserId((int) $member->id);
$paidPlan = Plan::query()->subscriptionPlans()->where('is_active', true)->where('price_cents', '>', 0)->orderByDesc('price_cents')->first();
$lent = false;
if ($paidPlan !== null && (int) ($before?->id ?? 0) !== (int) $paidPlan->id && trim((string) $member->stripe_id) === '') {
    Subscription::withoutEvents(fn () => $access->assignPlan($member, $paidPlan));
    $lent = true;
}
$giveBack = function () use ($access, $member, $before, $lent): void {
    if ($lent && $before !== null) {
        Subscription::withoutEvents(fn () => $access->assignPlan($member, $before));
        echo 'Plan given back: '.$before->slug."\n";
    }
};
register_shutdown_function($giveBack);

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
    if (VoiceShares::statsReady()) {
        // One open and one play of the test link, as another staging test member on a phone (the
        // site's bot check stops outside fetches that look like phones): the counts' writes run here.
        $listener = User::query()->where('email', 'like', '%@example.com')->where('id', '!=', $member->id)->orderBy('id')->first();
        if ($listener !== null) {
            $visit = Request::create('/ar/s/'.$share->token, 'GET', [], [], [], [
                'HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1 ShareCheck',
            ]);
            $visit->setUserResolver(fn () => $listener);
            $shares->opened($share, $visit);
            $shares->played($share, $visit);
            echo 'Counted one open and one play as test member '.$listener->id."\n";
        }
        // Runs the admin page's own queries on this database (Content → Shared voices).
        $share->refresh()->loadCount(['listeners', 'signupRows']);
        echo 'Opened: '.(int) $share->opens.', people who played: '.(int) $share->listeners_count.', accounts made: '.(int) $share->signup_rows_count."\n";
        echo 'Totals: '.json_encode(VoiceShareStats::totals())."\n";
        echo 'Sales: '.json_encode(VoiceShareStats::sales([(int) $share->id]))."\n";
    } else {
        echo "Stats tables missing: run mode migrate.\n";
    }
    echo 'Until: '.($panel['until'] ?? 'no end')."\n";
    echo 'LINK_AR='.url('/ar/s/'.$share->token)."\n";
    echo 'LINK_EN='.url('/en/s/'.$share->token)."\n";
    echo 'TOKEN='.$share->token."\n";
    echo 'CARD_VERSION='.ShareCard::VERSION."\n";
    exit(0);
}

fwrite(STDERR, "None of the member's newest voices could be shared on this server.\n");
exit(1);
