<?php

/*
 * For the "Server deploy" workflow's free-voice-test mode, on STAGING only: one free voice made
 * in the studio, over the site's own pages, by a member this script makes and deletes again.
 *
 * It proves that the studio and the demo page spend one and the same allowance:
 *   1. both pages open with the same number, and the server says the same;
 *   2. a text one character over the limit is refused and costs nothing;
 *   3. one real voice (THIS MAKES AUDIO, a few seconds) takes exactly its length off both;
 *   4. one character more than what is left is refused, from the studio and from the demo page;
 *   5. a second account in the same browser finds what is left, not a new allowance.
 *
 * The voice is left in storage/app/listen-deploy/free-voice-test/ for the workflow to keep. The
 * text is the script's own. It uses the speech quota staging shares with live, so it runs only
 * when the owner has said yes. It refuses to run on the live site.
 *
 * With LISTEN_DRY=1 (the workflow's free-voice-dry mode) no audio is made: a record of that length
 * is written in the voice's place, and everything else is the same. Every text sent past the limit
 * is sent only once the server itself says it is past it, and the script stops at the first wrong
 * number, so it can never make a voice more than the one it is for.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/support/free_voice_test.php
 */

use App\Models\DemoVoiceGeneration;
use App\Models\User;
use App\Support\DemoAllowance;
use App\Support\LiveServer;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Cookie\SetCookie;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_time_limit(0);

if (LiveServer::allowsCustomerActions() || str_contains(strtolower((string) config('app.url')), (string) config('listen.live_host', 'listenai.studio'))) {
    echo "This is the live site: free-voice-test runs on staging only.\n";
    exit(1);
}

$text = 'أهلاً بكم في متجرنا، لدينا اليوم عروض جديدة على كل المنتجات.';
$length = mb_strlen($text);
$dry = getenv('LISTEN_DRY') === '1';
$failed = 0;
$check = function (bool $ok, string $what) use (&$failed): void {
    echo ($ok ? '  ok    ' : '  FAIL  ').$what."\n";
    $failed += $ok ? 0 : 1;
};

/** The next steps count on this one: past it, a text sent to be refused could be made. */
$must = function (bool $ok, string $what) use ($check): void {
    $check($ok, $what);
    if (! $ok) {
        throw new RuntimeException('stopped here');
    }
};
/** Refused because of the characters, not for any other reason (too many tries, a voice, the text). */
$limit = fn ($reply): bool => $reply->status() === 422 && in_array($reply->json('message'), [
    __('ui.backend.demo_trial_exhausted', [], 'ar'), __('ui.backend.demo_trial_limit_exceeded', ['max' => DemoAllowance::chars()], 'ar'),
], true);

$base = rtrim((string) config('app.url'), '/');
$device = ['X-Client-Device' => hash('sha256', Str::random(40)), 'X-Client-Device-Touch' => '0', 'X-Client-FP' => hash('sha256', Str::random(40))];
$run = Str::lower(Str::random(8));
$members = [];
$http = fn (CookieJar $jar): PendingRequest => Http::withOptions(['cookies' => $jar])->withUserAgent('Listen staging check')->timeout(180);

// Signed in as the app's own link does it (AppShellController::continueOnWeb): a code used once.
$signIn = function (CookieJar $jar, string $name) use (&$members, $run, $base, $http): User {
    $user = User::withoutEvents(fn () => User::query()->create([
        'name' => 'Free voice check', 'email' => 'free-voice-'.$name.'-'.$run.'@example.com', 'password' => bcrypt(Str::random(40)),
    ]));
    User::withoutEvents(fn () => $user->forceFill(['email_verified_at' => now(), 'subscription_status_checked_at' => now()])->save());
    $members[] = $user;
    $code = Str::random(64);
    Cache::put('app-web:'.hash('sha256', $code), $user->id, now()->addMinutes(2));
    $http($jar)->get($base.'/app/continue', ['code' => $code, 'to' => '/ar/dashboard']);

    return $user;
};
$token = fn (string $html): string => preg_match('/name="_token" value="([^"]+)"/', $html, $m) ? $m[1] : '';
/** The number each page opens with. */
$studioSays = fn (string $html): ?int => preg_match('/let freeCharsLeft = (\d+);/', $html, $m) ? (int) $m[1] : null;
$demoSays = fn (string $html): ?int => preg_match('/const demoQuota = (\{.*?\});/s', $html, $m) ? (int) (json_decode($m[1], true)['total_remaining_chars'] ?? -1) : null;
/** The studio's own form as it stands on the page (submitFreeVoice), with this text. */
$form = function (string $html, string $say): array {
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
    $xpath = new DOMXPath($dom);
    $pairs = [];
    foreach ($xpath->query('//form[@id="voiceForm"]//*[@name]') as $field) {
        $type = strtolower($field->getAttribute('type'));
        if ($field->hasAttribute('disabled') || (in_array($type, ['checkbox', 'radio'], true) && ! $field->hasAttribute('checked'))) {
            continue;
        }
        $value = match ($field->nodeName) {
            'textarea' => $field->textContent,
            'select' => (string) $xpath->evaluate('string((.//option[@selected]|.//option[not(../option[@selected])])[1]/@value)', $field),
            default => $field->hasAttribute('value') ? $field->getAttribute('value') : ($type === 'checkbox' ? 'on' : ''),
        };
        $pairs[] = urlencode($field->getAttribute('name')).'='.urlencode($value);
    }
    parse_str(implode('&', $pairs), $fields);
    unset($fields['content'], $fields['title'], $fields['_token']);

    return ['text' => $say, 'voice_tier' => 'hd'] + $fields;
};

try {
    $jar = new CookieJar;
    $user = $signIn($jar, 'one');
    $open = function (string $page) use ($http, $jar, $base): string {
        $reply = $http($jar)->get($base.'/ar/'.$page);
        if (! $reply->ok()) {
            throw new RuntimeException('/ar/'.$page.' answers '.$reply->status());
        }

        return $reply->body();
    };
    $post = fn (string $html, string $path, array $body = []) => $http($jar)->acceptJson()->withHeaders($device + ['X-CSRF-TOKEN' => $token($html), 'X-Requested-With' => 'XMLHttpRequest'])
        ->asForm()->post($base.$path, $body);
    $previewPath = '/ar'.preg_replace('#^/(ar|en)(?=/)#', '', (string) parse_url(route('demo.preview'), PHP_URL_PATH));
    $quotaPath = '/ar'.preg_replace('#^/(ar|en)(?=/)#', '', (string) parse_url(route('demo.quota'), PHP_URL_PATH));
    $left = fn (string $html): int => (int) ($post($html, $quotaPath)->json('quota.total_remaining_chars') ?? -1);

    $studio = $open('dashboard');
    $demo = $open('demo');
    $start = (int) $studioSays($studio);
    echo "Before: studio {$start}, demo page {$demoSays($demo)}, server {$left($studio)}\n";
    $must($start > $length && $demoSays($demo) === $start && $left($studio) === $start, 'both pages and the server say the same');

    $reply = $post($studio, $previewPath, $form($studio, str_repeat('ا', $start + 1)));
    $must($limit($reply) && $left($studio) === $start, 'one character over the limit: refused for the limit, nothing used ('.mb_substr((string) $reply->json('message'), 0, 160).')');

    if ($dry) {
        DemoVoiceGeneration::query()->create([
            'user_id' => $user->id, 'primary_identity_hash' => 'u:'.$user->id, 'input_text' => $text, 'target_language' => 'ar',
            'billable_chars' => $length, 'metadata' => ['total_chars' => $length, 'reward_chars_consumed' => 0],
        ]);
        echo "  dry   a record of {$length} characters in the voice's place, no audio made\n";
    } else {
        $began = microtime(true);
        $reply = $post($studio, $previewPath, $form($studio, $text));
        $must($reply->ok() && filled($reply->json('audio_url')), 'one real voice of '.$length.' characters: '.$reply->status().' in '.round(microtime(true) - $began, 1).' s'
            .($reply->ok() ? '' : ' '.mb_substr((string) $reply->json('message'), 0, 160)));
        $voice = DemoVoiceGeneration::query()->where('user_id', $user->id)->latest('id')->first();
        if ($voice && Storage::disk('public')->exists((string) $voice->audio_path)) {
            $folder = storage_path('app/listen-deploy/free-voice-test');
            is_dir($folder) || mkdir($folder, 0755, true);
            file_put_contents($folder.'/voice.audio', Storage::disk('public')->get((string) $voice->audio_path));
            echo '        '.$voice->voice_name.', '.$voice->voice_tier.', '.pathinfo((string) $voice->audio_path, PATHINFO_EXTENSION).', '.round(filesize($folder.'/voice.audio') / 1024)." KB\n";
        }
    }

    $studio = $open('dashboard');
    $demo = $open('demo');
    $after = $start - $length;
    echo "After: studio {$studioSays($studio)}, demo page {$demoSays($demo)}, server {$left($studio)}\n";
    $must($studioSays($studio) === $after && $demoSays($demo) === $after && $left($demo) === $after, "both pages went down by exactly {$length}, to {$after}");

    foreach (['studio' => $studio, 'demo page' => $demo] as $page => $html) {
        $reply = $post($html, $previewPath, $form($studio, str_repeat('ا', $after + 1)));
        $must($limit($reply) && $left($html) === $after, 'from the '.$page.', one character more than is left: refused for the limit, nothing used');
    }

    // The same browser, another account: its own session, but the browser's id and the device stay.
    $same = new CookieJar;
    foreach ($jar->toArray() as $cookie) {
        if ($cookie['Name'] === 'listen_demo_device') {
            $same->setCookie(new SetCookie($cookie));
        }
    }
    $check(count($same) === 1, 'the browser was given its id');
    $jar = $same;
    $post = fn (string $html, string $path, array $body = []) => $http($same)->acceptJson()->withHeaders($device + ['X-CSRF-TOKEN' => $token($html), 'X-Requested-With' => 'XMLHttpRequest'])
        ->asForm()->post($base.$path, $body);
    $signIn($same, 'two');
    $second = $http($same)->get($base.'/ar/dashboard')->body();
    $now = (int) ($post($second, $quotaPath)->json('quota.total_remaining_chars') ?? -1);
    $must($now === $after, "a second account in the same browser has {$now}, not a new {$start}");
    $reply = $post($second, $previewPath, $form($second, str_repeat('ا', $after + 1)));
    $must($limit($reply), 'and one character more than that is refused for the limit too');
} catch (Throwable $e) {
    $failed++;
    echo '  FAIL  '.$e::class.': '.mb_substr($e->getMessage(), 0, 200).' ('.basename($e->getFile()).':'.$e->getLine().")\n";
} finally {
    foreach ($members as $member) {
        foreach (DemoVoiceGeneration::query()->where('user_id', $member->id)->get() as $made) {
            Storage::disk('public')->delete((string) $made->audio_path);
            $made->forceDelete();
        }
        User::withoutEvents(fn () => $member->forceDelete());
    }
    echo 'Deleted: '.count($members)." test members and their voice\n";
}
echo $failed === 0 ? "DONE\n" : "FAILED: {$failed}\n";
exit($failed === 0 ? 0 : 1);
