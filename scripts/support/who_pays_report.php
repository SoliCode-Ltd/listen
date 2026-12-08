<?php

/*
 * For the "Server deploy" workflow's who-pays mode, on either site: two
 * questions about where the sales come from, for the last DAYS days (30 unless
 * given). Read-only (the database session is READ ONLY where the server allows
 * it).
 *
 * 1. Where the new accounts come from, by country: for each place a member
 *    came from (App\Models\MemberSource: an ad, a search, a social network...)
 *    and for each country, how many accounts were made, how many opened the
 *    checkout and how many paid; then the same for the ads alone, by country
 *    and by campaign. It shows whether money spent on ads brings members from
 *    countries where nobody pays.
 *
 * 2. Who the paying members are, by how they use Listen: the members with a
 *    payment in that time, grouped by whether their voices were made through
 *    the developer API or in the studio, with their plans, their payments and
 *    the audio they made; and the members who made the most audio.
 *
 * Money is counted in each currency apart, and once more as each member's plan
 * at its dollar price for a month: a common measure, not what they were charged.
 *
 * Admins and the team's test accounts are left out. No name, email or member
 * id is printed: counts, and for the members who made the most audio one line
 * each with their plan and country only. Campaign names are the owner's own
 * links.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/support/who_pays_report.php
 *   ssh user@host 'cd ~/public_html && DAYS=60 php' < scripts/support/who_pays_report.php
 */

use App\Models\Plan;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// A test loads this file inside the app it already runs: nothing to start, and no exit.
$inApp = defined('LISTEN_SUPPORT_SCRIPT_IN_APP');

if (! $inApp) {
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
        fwrite(STDERR, 'The report stopped on an error: '.$e::class.': '.$e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().")\nFAILED\n");
        exit(1);
    });

    try {
        DB::statement('SET SESSION TRANSACTION READ ONLY');
    } catch (Throwable) {
        // Not a server that takes it: the script only reads all the same.
    }
}

(function (): void {
    $ads = ['google_ads', 'chatgpt_ads', 'meta_ads', 'tiktok_ads', 'other_ads'];

    $head = static function (string $title): void {
        echo "\n".$title."\n";
    };
    $share = static fn (int $part, int $whole): string => $whole > 0 ? '('.round($part * 100 / $whole, $part * 100 < $whole * 10 ? 1 : 0).'%)' : '';
    $has = static fn (string $table): bool => Schema::hasTable($table);
    /** The team's own accounts: admins, test members, the live test member. */
    $isOurs = static function (object $user): bool {
        $email = strtolower((string) ($user->email ?? ''));

        return (bool) ($user->is_admin ?? false) || str_ends_with($email, '@example.com') || str_contains($email, '+claude-test@');
    };
    /** Which of these members have at least one row in a table. */
    $membersIn = static function (string $table, array $ids, ?Closure $where = null) use ($has): array {
        $found = [];
        if (! $has($table)) {
            return $found;
        }
        foreach (array_chunk($ids, 1000) as $chunk) {
            $query = DB::table($table)->whereIn('user_id', $chunk);
            if ($where) {
                $where($query);
            }
            foreach ($query->distinct()->pluck('user_id') as $id) {
                $found[(int) $id] = true;
            }
        }

        return $found;
    };
    $row = static function (string $label, array $c) use ($share): void {
        echo '  '.str_pad(mb_strimwidth($label, 0, 40, '…'), 42)
            .'accounts '.str_pad((string) $c['accounts'], 6, ' ', STR_PAD_LEFT)
            .'   checkout '.str_pad((string) $c['checkout'], 5, ' ', STR_PAD_LEFT)
            .'   paid '.str_pad((string) $c['paid'], 4, ' ', STR_PAD_LEFT).'  '.$share($c['paid'], $c['accounts'])."\n";
    };
    $add = static function (array &$bucket, string $key, bool $checkout, bool $paid): void {
        $bucket[$key] ??= ['accounts' => 0, 'checkout' => 0, 'paid' => 0];
        $bucket[$key]['accounts']++;
        $bucket[$key]['checkout'] += $checkout ? 1 : 0;
        $bucket[$key]['paid'] += $paid ? 1 : 0;
    };
    $byAccounts = static function (array $buckets): array {
        uasort($buckets, fn (array $a, array $b): int => $b['accounts'] <=> $a['accounts']);

        return $buckets;
    };

    $days = max(1, (int) (getenv('DAYS') ?: 30));
    $from = now()->subDays($days);
    $fromText = $from->toDateTimeString();

    echo 'Who pays: '.(string) config('app.url').', '.now()->toDateTimeString()." UTC\n";
    echo 'The last '.$days.' days (since '.substr($fromText, 0, 16)." UTC)\n";

    // ---- 1. Where the new accounts come from, by country ----
    $head('1. New accounts in this time, by where they came from');
    $sources = $has('member_sources');
    if ($sources) {
        echo '  Where a member came from is kept since '.substr((string) DB::table('member_sources')->min('created_at'), 0, 10).".\n";
    } else {
        echo "  This server does not keep where a member came from: every account is under \"not recorded\".\n";
    }

    $new = [];
    $query = DB::table('users as u')->where('u.created_at', '>=', $fromText)->orderBy('u.id');
    $columns = ['u.id', 'u.email', 'u.is_admin', 'u.country_code', 'u.created_at'];
    if ($sources) {
        $query->leftJoin('member_sources as ms', 'ms.user_id', '=', 'u.id');
        $columns = array_merge($columns, ['ms.channel', 'ms.detail', 'ms.campaign', 'ms.signed_up_in']);
    }
    foreach ($query->get($columns) as $user) {
        if (! $isOurs($user)) {
            $new[(int) $user->id] = [
                'country' => strtoupper((string) ($user->country_code ?: '?')),
                'channel' => (string) (($user->channel ?? null) ?: 'not recorded'),
                'detail' => (string) (($user->detail ?? null) ?: '-'),
                'campaign' => (string) (($user->campaign ?? null) ?: '-'),
                'joined' => substr((string) $user->created_at, 0, 10),
            ];
        }
    }
    $newIds = array_keys($new);
    $opened = $membersIn('purchase_follow_ups', $newIds, fn ($q) => $q->whereIn('kind', ['checkout_left', 'payment_failed']));
    $paid = $membersIn('payments', $newIds);

    $all = ['accounts' => count($new), 'checkout' => count($opened), 'paid' => count($paid)];
    $channels = $countries = $perCountry = $adCountries = $campaigns = $campaignCountries = $campaignDays = [];
    foreach ($new as $id => $m) {
        $o = isset($opened[$id]);
        $p = isset($paid[$id]);
        $add($channels, $m['channel'], $o, $p);
        $add($countries, $m['country'], $o, $p);
        $perCountry[$m['country']] ??= [];
        $add($perCountry[$m['country']], $m['channel'], $o, $p);
        if (in_array($m['channel'], $ads, true)) {
            $add($adCountries, $m['country'], $o, $p);
            $name = $m['channel'].' / '.($m['campaign'] !== '-' ? $m['campaign'] : $m['detail']);
            $add($campaigns, $name, $o, $p);
            $campaignCountries[$name][$m['country']] = ($campaignCountries[$name][$m['country']] ?? 0) + 1;
            $campaignDays[$name] = [min($campaignDays[$name][0] ?? $m['joined'], $m['joined']), max($campaignDays[$name][1] ?? $m['joined'], $m['joined'])];
        }
    }
    $row('All new accounts', $all);
    foreach ($byAccounts($channels) as $channel => $counts) {
        $row($channel, $counts);
    }

    $head('2. The same, by country (top 20), with the places most of its accounts came from');
    foreach (array_slice($byAccounts($countries), 0, 20, true) as $country => $counts) {
        $row($country, $counts);
        $top = [];
        foreach (array_slice($byAccounts($perCountry[$country]), 0, 5, true) as $channel => $c) {
            $top[] = $channel.' '.$c['accounts'].' (paid '.$c['paid'].')';
        }
        echo '      from: '.implode(', ', $top)."\n";
    }

    $head('3. Accounts that came from an ad, by country (top 20)');
    $adTotal = ['accounts' => 0, 'checkout' => 0, 'paid' => 0];
    foreach ($adCountries as $counts) {
        foreach ($adTotal as $key => $_) {
            $adTotal[$key] += $counts[$key];
        }
    }
    $row('All accounts from an ad', $adTotal);
    foreach (array_slice($byAccounts($adCountries), 0, 20, true) as $country => $counts) {
        $row($country, $counts);
    }

    $head('4. The ad campaigns (top 15), with the countries most of their accounts are in');
    foreach (array_slice($byAccounts($campaigns), 0, 15, true) as $name => $counts) {
        // The whole name on its own line: a campaign is told from another by its end.
        echo '  '.$name."\n";
        $row('', $counts);
        arsort($campaignCountries[$name]);
        $top = [];
        foreach (array_slice($campaignCountries[$name], 0, 6, true) as $country => $count) {
            $top[] = $country.' '.$count;
        }
        echo '      in: '.implode(', ', $top)."\n";
        echo '      accounts made from '.$campaignDays[$name][0].' to '.$campaignDays[$name][1]." (UTC)\n";
    }
    if ($campaigns === []) {
        echo "  No account came from an ad in this time.\n";
    }

    // ---- 2. Who the paying members are, by how they use Listen ----
    $head('5. Members with a payment in this time, by how they make their voices');
    if (! $has('payments')) {
        echo "  This server keeps no payments list.\nDONE\n";

        return;
    }

    $payers = [];
    foreach (DB::table('payments')->whereNotNull('user_id')->where('paid_at', '>=', $fromText)->get(['user_id', 'amount_minor', 'refunded_minor', 'currency']) as $payment) {
        $id = (int) $payment->user_id;
        $payers[$id] ??= ['payments' => 0, 'money' => []];
        $payers[$id]['payments']++;
        $currency = strtoupper((string) $payment->currency);
        $payers[$id]['money'][$currency] = ($payers[$id]['money'][$currency] ?? 0) + (int) $payment->amount_minor - (int) $payment->refunded_minor;
    }
    foreach (array_chunk(array_keys($payers), 1000) as $chunk) {
        foreach (DB::table('users')->whereIn('id', $chunk)->get(['id', 'email', 'is_admin']) as $user) {
            if ($isOurs($user)) {
                unset($payers[(int) $user->id]);
            }
        }
    }
    $payerIds = array_keys($payers);

    // Each member's voices in this time: how many, how many through the developer API, and their length.
    $voicesOf = static function (array $ids) use ($fromText): array {
        $voices = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $rows = DB::table('audio_generations')->whereIn('user_id', $chunk)->where('status', 'done')->where('created_at', '>=', $fromText)
                ->selectRaw('user_id, count(*) as voices, count(api_key_id) as by_api, coalesce(sum(duration_seconds), 0) as seconds')
                ->groupBy('user_id')->get();
            foreach ($rows as $r) {
                $voices[(int) $r->user_id] = ['voices' => (int) $r->voices, 'api' => (int) $r->by_api, 'seconds' => (int) $r->seconds];
            }
        }

        return $voices;
    };
    $group = static fn (?array $v): string => match (true) {
        $v === null || $v['voices'] === 0 => 'no voice in this time',
        $v['voices'] < $v['api'] * 2 => 'mostly through the API (over half)',
        $v['api'] > 0 => 'some through the API',
        default => 'the studio and apps only',
    };

    // The plan each has now, at its dollar price for a month.
    $plans = Plan::query()->get()->keyBy('id');
    $planOf = [];
    if ($has('subscriptions')) {
        foreach (array_chunk($payerIds, 1000) as $chunk) {
            foreach (DB::table('subscriptions')->whereIn('user_id', $chunk)->orderBy('id')->get(['user_id', 'plan_id', 'status']) as $sub) {
                $planOf[(int) $sub->user_id] = (int) $sub->plan_id;
            }
        }
    }
    $agents = $membersIn('agents', $payerIds);
    $keys = $membersIn('api_keys', $payerIds);

    $voices = $voicesOf($payerIds);
    $groups = [];
    foreach ($payers as $id => $payer) {
        $name = $group($voices[$id] ?? null);
        $groups[$name] ??= ['members' => 0, 'payments' => 0, 'money' => [], 'voices' => 0, 'seconds' => 0, 'plans' => [], 'value' => 0, 'agents' => 0];
        $g = &$groups[$name];
        $g['members']++;
        $g['payments'] += $payer['payments'];
        foreach ($payer['money'] as $currency => $amount) {
            $g['money'][$currency] = ($g['money'][$currency] ?? 0) + $amount;
        }
        $g['voices'] += $voices[$id]['voices'] ?? 0;
        $g['seconds'] += $voices[$id]['seconds'] ?? 0;
        $plan = $plans->get($planOf[$id] ?? 0);
        $slug = $plan ? (string) $plan->slug : 'no plan now';
        $g['plans'][$slug] = ($g['plans'][$slug] ?? 0) + 1;
        $g['value'] += $plan ? (int) $plan->getStandingPriceCents() : 0;
        $g['agents'] += isset($agents[$id]) ? 1 : 0;
        unset($g);
    }
    $totals = ['members' => count($payers), 'value' => array_sum(array_column($groups, 'value')), 'seconds' => array_sum(array_column($groups, 'seconds')), 'usd' => 0];
    foreach ($groups as $g) {
        $totals['usd'] += $g['money']['USD'] ?? 0;
    }
    echo '  Paying members: '.$totals['members'].'. With an API key: '.count($keys).'. With a voice agent: '.count($agents).".\n";
    foreach (['mostly through the API (over half)', 'some through the API', 'the studio and apps only', 'no voice in this time'] as $name) {
        $g = $groups[$name] ?? null;
        if ($g === null) {
            echo '  '.$name.": none\n";

            continue;
        }
        echo '  '.$name.":\n";
        echo '      members '.$g['members'].' '.$share($g['members'], $totals['members']).', payments '.$g['payments'].', with a voice agent '.$g['agents']."\n";
        echo '      their plans at the dollar price for a month: $'.number_format($g['value'] / 100, 2).' '.$share($g['value'], $totals['value'])
            .', a member on average $'.number_format($g['value'] / 100 / max(1, $g['members']), 2)."\n";
        arsort($g['money']);
        echo '      paid in this time: '.implode(', ', array_map(fn (string $c, int $a): string => $c.' '.number_format($a / 100, 2), array_keys(array_slice($g['money'], 0, 6, true)), array_slice($g['money'], 0, 6, true)))."\n";
        echo '      audio made: '.number_format($g['seconds'] / 3600, 1).' hours '.$share($g['seconds'], $totals['seconds']).', voices '.$g['voices']
            .', a member on average '.number_format($g['seconds'] / 60 / max(1, $g['members']), 1)." minutes\n";
        arsort($g['plans']);
        echo '      plans: '.implode(', ', array_map(fn (string $slug, int $n): string => $slug.' '.$n, array_keys($g['plans']), $g['plans']))."\n";
    }

    $head('6. The 20 members who made the most audio in this time (paying or not)');
    $topRows = DB::table('audio_generations')->where('status', 'done')->where('created_at', '>=', $fromText)->whereNotNull('user_id')
        ->selectRaw('user_id, count(*) as voices, count(api_key_id) as by_api, coalesce(sum(duration_seconds), 0) as seconds')
        ->groupBy('user_id')->orderByDesc('seconds')->limit(40)->get();
    $topUsers = DB::table('users')->whereIn('id', $topRows->pluck('user_id')->all())->get(['id', 'email', 'is_admin', 'country_code'])->keyBy('id');
    $topPlans = [];
    if ($has('subscriptions')) {
        foreach (DB::table('subscriptions')->whereIn('user_id', $topRows->pluck('user_id')->all())->orderBy('id')->get(['user_id', 'plan_id']) as $sub) {
            $topPlans[(int) $sub->user_id] = (int) $sub->plan_id;
        }
    }
    $shown = 0;
    $topApi = 0;
    foreach ($topRows as $r) {
        $user = $topUsers->get($r->user_id);
        if ($user === null || $isOurs($user) || $shown >= 20) {
            continue;
        }
        $shown++;
        $how = $group(['voices' => (int) $r->voices, 'api' => (int) $r->by_api, 'seconds' => (int) $r->seconds]);
        $topApi += str_starts_with($how, 'mostly') ? 1 : 0;
        $plan = $plans->get($topPlans[(int) $r->user_id] ?? 0);
        echo '  '.str_pad((string) $shown, 3, ' ', STR_PAD_LEFT).'. '.str_pad(number_format((int) $r->seconds / 60, 0).' min', 11, ' ', STR_PAD_LEFT)
            .'   voices '.str_pad((string) $r->voices, 6, ' ', STR_PAD_LEFT).'   by API '.str_pad((string) $r->by_api, 6, ' ', STR_PAD_LEFT)
            .'   '.str_pad($plan ? (string) $plan->slug : 'no plan', 12).'   '.strtoupper((string) ($user->country_code ?: '?'))
            .(isset($payers[(int) $r->user_id]) ? '' : '   (no payment in this time)')."\n";
    }
    echo '  Of these '.$shown.', mostly through the API: '.$topApi.".\n";

    echo "\nNotes\n";
    echo "  - \"Paid\" in parts 1 to 4 means the account has made a payment since it was made.\n";
    echo "  - A plan's dollar price for a month is a common measure across currencies, not the amount charged:\n";
    echo "    a yearly member pays less a month, and a member in another currency pays that currency's price.\n";
    echo "  - A voice agent's calls are not voices: a member who only runs an agent is under \"no voice in this time\".\n";
    echo "DONE\n";
})();
