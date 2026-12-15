<?php

/*
 * Read-only: which AI apps registered with "Sign in with Listen" and which members connected.
 *
 * For each app name and the site its access goes back to: how many registrations, how many
 * members hold a connected-app key, how many tokens were issued and when the last was. It shows
 * whether an app such as ChatGPT gets all the way through. Names of apps and hosts only: never a
 * member's id, name or email, and never a token.
 * On MySQL the session is switched to READ ONLY before any query runs.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/stats/connected_apps.php
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

ini_set('display_errors', 'stderr');

$root = getcwd();
if (! is_file($root.'/artisan')) {
    fwrite(STDERR, "Run this from the Laravel app root (no artisan file in {$root}).\n");
    exit(1);
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}

$out = ['generated_at' => Carbon::now()->toIso8601String()];
if (! Schema::hasTable('oauth_clients')) {
    echo json_encode($out + ['error' => 'no oauth tables']), "\n";
    exit(0);
}

$hostOf = function (string $uri): string {
    $scheme = strtolower((string) parse_url($uri, PHP_URL_SCHEME));
    $host = strtolower((string) parse_url($uri, PHP_URL_HOST));
    $path = (string) parse_url($uri, PHP_URL_PATH);
    // The path's first part only (a callback id after it is left out).
    $first = '/'.explode('/', ltrim($path, '/'))[0];

    return in_array($scheme, ['http', 'https'], true) ? $scheme.'://'.$host.($host === 'chatgpt.com' ? $first : '') : $scheme.'://';
};

$groups = [];
foreach (DB::table('oauth_clients')->get(['id', 'name', 'redirect_uris', 'revoked', 'created_at']) as $c) {
    $uris = json_decode((string) $c->redirect_uris, true);
    $uris = is_array($uris) ? $uris : array_filter(explode(',', (string) $c->redirect_uris));
    $hosts = array_values(array_unique(array_map($hostOf, array_map('strval', $uris))));
    sort($hosts);
    $key = mb_substr((string) $c->name, 0, 40).' | '.implode(', ', $hosts);
    $groups[$key] ??= ['registrations' => 0, 'first' => null, 'last' => null, 'ids' => []];
    $groups[$key]['registrations']++;
    $groups[$key]['first'] = min($groups[$key]['first'] ?? (string) $c->created_at, (string) $c->created_at);
    $groups[$key]['last'] = max($groups[$key]['last'] ?? (string) $c->created_at, (string) $c->created_at);
    $groups[$key]['ids'][] = $c->id;
}
$rows = [];
foreach ($groups as $key => $g) {
    $tokens = DB::table('oauth_access_tokens')->whereIn('client_id', $g['ids']);
    $rows[$key] = [
        'registrations' => $g['registrations'],
        'first_registered' => substr((string) $g['first'], 0, 16),
        'last_registered' => substr((string) $g['last'], 0, 16),
        'allowed_by_members' => Schema::hasTable('oauth_auth_codes') ? DB::table('oauth_auth_codes')->whereIn('client_id', $g['ids'])->distinct()->count('user_id') : null,
        'tokens_issued' => (clone $tokens)->count(),
        'members_with_a_token' => (clone $tokens)->distinct()->count('user_id'),
        'last_token' => substr((string) (clone $tokens)->max('created_at'), 0, 16) ?: null,
        'connected_app_keys' => Schema::hasColumn('api_keys', 'oauth_client_id') ? DB::table('api_keys')->whereIn('oauth_client_id', $g['ids'])->count() : null,
    ];
    // Whether the app stays signed in: a renewed access (refresh) revokes the access it replaces,
    // a fresh sign-in does not. Counts only.
    $tokenIds = (clone $tokens)->pluck('id');
    $rows[$key]['access_revoked'] = (clone $tokens)->where('revoked', 1)->count();
    $rows[$key]['access_days'] = (clone $tokens)->selectRaw('date(created_at) as d, count(*) as n')->groupBy('d')->orderBy('d')->pluck('n', 'd')->all();
    if (Schema::hasTable('oauth_refresh_tokens')) {
        $refresh = DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $tokenIds);
        $rows[$key]['refresh_tokens'] = (clone $refresh)->count();
        $rows[$key]['refresh_revoked'] = (clone $refresh)->where('revoked', 1)->count();
    }
    // What the app then did with the access: requests by tool and result (counts only).
    if (Schema::hasColumn('api_keys', 'oauth_client_id') && Schema::hasTable('api_request_logs')) {
        $keyIds = DB::table('api_keys')->whereIn('oauth_client_id', $g['ids'])->pluck('id');
        $calls = [];
        foreach (DB::table('api_request_logs')->whereIn('api_key_id', $keyIds)->selectRaw('endpoint, status, error_code, count(*) as n, max(created_at) as last')->groupBy('endpoint', 'status', 'error_code')->get() as $r) {
            $calls[] = ['endpoint' => (string) $r->endpoint, 'status' => (int) $r->status, 'error' => $r->error_code, 'n' => (int) $r->n, 'last' => substr((string) $r->last, 0, 16)];
        }
        $rows[$key]['requests'] = $calls;
    }
}
uasort($rows, fn ($a, $b) => [$b['tokens_issued'], $b['registrations']] <=> [$a['tokens_issued'], $a['registrations']]);
$out['apps'] = $rows;

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
