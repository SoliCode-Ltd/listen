<?php

/*
 * The pricing page's inputs as they are on this server, to rebuild the page elsewhere (a local
 * preview before a pricing change): every plan's row (no Stripe ids, no dates) and the site
 * settings that decide what the plan cards show (feature switches, audiences, the yearly
 * discount). A setting is printed only when its name says what it is for and its value is short
 * and plain: never a key, a secret, an address or a text. No member data.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/support/pricing_snapshot.php
 */

use App\Models\Plan;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}

$plans = Plan::query()->orderBy('price_cents')->get()->map(function (Plan $plan): array {
    $row = $plan->getAttributes();
    foreach (array_keys($row) as $column) {
        if (str_starts_with($column, 'stripe_') || in_array($column, ['created_at', 'updated_at', 'deleted_at'], true)) {
            unset($row[$column]);
        }
    }

    return $row;
})->values();

$settings = DB::table('site_settings')->get(['key', 'value'])
    ->filter(fn ($s) => preg_match('/(audience|_open|enabled|pricing_(lines|popular|featured)|popular|yearly|discount|voice_design|agents?_|transcription|dubbing|effects|cloning|extra_credits|free_plan|demo_)/', (string) $s->key) === 1
        && preg_match('/(key|secret|token|password|email|phone|webhook|url|ids?$|member|users?)/i', (string) $s->key) !== 1
        && preg_match('/^[\w\-., :%]{0,60}$/u', (string) $s->value) === 1)
    ->mapWithKeys(fn ($s) => [(string) $s->key => (string) $s->value]);

echo "PLANS_JSON_BEGIN\n", json_encode($plans, JSON_UNESCAPED_UNICODE), "\nPLANS_JSON_END\n";
echo "SETTINGS_JSON_BEGIN\n", json_encode($settings, JSON_UNESCAPED_UNICODE), "\nSETTINGS_JSON_END\n";
