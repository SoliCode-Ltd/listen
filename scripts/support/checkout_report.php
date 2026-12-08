<?php

/*
 * For the "Server deploy" workflow's checkout-report mode, on either site: what
 * happens between signing up and paying, added up. Read-only (the database
 * session is READ ONLY where the server allows it).
 *
 * The site notes a member without a paid plan opening the checkout for a plan,
 * and a first payment a bank declines (App\Services\Billing\PurchaseFollowUps,
 * Admin → Purchase follow-ups). That page lists them one by one; this adds
 * them up, for the last DAYS days (since the first note when not given):
 *
 *   - of the new accounts, how many verified their email, made a voice, opened
 *     the checkout, and paid;
 *   - of the members who opened the checkout, each counted once by the furthest
 *     they got: paid, started a free trial, sent a transfer, were declined by
 *     their bank, pressed pay without finishing, or left without trying;
 *   - the banks' reasons, who the ones who left are, how the ones who paid
 *     paid, opened and paid side by side for each country and plan, and one
 *     line per day;
 *   - how many first-time payers have no checkout note at all: when that is
 *     not near zero, the notes miss a way of paying and the shares above are
 *     too low.
 *
 * Not in it: members already on a paid plan (a move to another plan), admins,
 * the team's test accounts. A payment's time is the payment's own (payments),
 * never the note's.
 *
 * Counts only: no name, email or member id is printed.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/support/checkout_report.php
 *   ssh user@host 'cd ~/public_html && DAYS=7 php' < scripts/support/checkout_report.php
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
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
    /** A member who opened the checkout in the last hours may still be paying. */
    $tooRecentHours = 48;
    /** A retry can be charged a moment before the note of the decline is written. */
    $slackSeconds = 300;

    $line = static function (string $label, int|string $value, string $note = ''): void {
        echo '  '.str_pad($label, 58).str_pad((string) $value, 7, ' ', STR_PAD_LEFT).($note !== '' ? '  '.$note : '')."\n";
    };
    $head = static function (string $title): void {
        echo "\n".$title."\n";
    };
    $share = static fn (int $part, int $whole): string => $whole > 0 ? '('.round($part * 100 / $whole).'%)' : '';
    $ts = static fn (mixed $time): ?int => $time === null || $time === '' ? null : Carbon::parse((string) $time, 'UTC')->getTimestamp();
    $bump = static function (array &$bucket, string $key): void {
        $bucket[$key] = ($bucket[$key] ?? 0) + 1;
    };
    /** Rows of a table for these members, read a thousand members at a time. */
    $rowsFor = static function (string $table, array $ids, array $columns, ?Closure $where = null): array {
        $rows = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $query = DB::table($table)->whereIn('user_id', $chunk);
            if ($where) {
                $where($query);
            }
            foreach ($query->get($columns) as $row) {
                $rows[] = $row;
            }
        }

        return $rows;
    };
    /** Which of these members have at least one row in a table. */
    $membersIn = static function (string $table, array $ids): array {
        $found = [];
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'user_id')) {
            return $found;
        }
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (DB::table($table)->whereIn('user_id', $chunk)->distinct()->pluck('user_id') as $id) {
                $found[(int) $id] = true;
            }
        }

        return $found;
    };
    /** The team's own accounts: admins, test members, the live test member. */
    $isOurs = static function (object $user): bool {
        $email = strtolower((string) ($user->email ?? ''));

        return (bool) ($user->is_admin ?? false) || str_ends_with($email, '@example.com') || str_contains($email, '+claude-test@');
    };
    $printCounts = static function (array $counts, int $whole, int $limit = 12) use ($line, $share): void {
        arsort($counts);
        $shown = 0;
        foreach ($counts as $key => $count) {
            if (++$shown > $limit) {
                $line('(others)', array_sum(array_slice($counts, $limit, null, true)));
                break;
            }
            $line((string) $key, $count, $share($count, $whole));
        }
    };

    echo 'Checkout report: '.(string) config('app.url').', '.now()->toDateTimeString()." UTC\n";

    if (! Schema::hasTable('purchase_follow_ups')) {
        echo "This server does not note checkout visits yet (no purchase_follow_ups table).\nDONE\n";

        return;
    }

    $kinds = ['checkout_left', 'payment_failed'];
    $firstNote = DB::table('purchase_follow_ups')->whereIn('kind', $kinds)->min('created_at');
    if ($firstNote === null) {
        echo "No checkout visit has been noted yet.\nDONE\n";

        return;
    }

    $now = now()->getTimestamp();
    $days = (int) (getenv('DAYS') ?: 0);
    $began = (int) $ts($firstNote);
    $from = $days > 0 ? max($began, $now - $days * 86400) : $began;
    $fromText = Carbon::createFromTimestamp($from, 'UTC')->toDateTimeString();

    $head('The time looked at');
    $line('Checkout visits are noted since (UTC)', substr((string) $firstNote, 0, 16));
    $line('This report starts at (UTC)', substr($fromText, 0, 16));
    $line('Days', (string) round(($now - $from) / 86400, 1));

    // Every note in the window, then the members behind them.
    $notes = DB::table('purchase_follow_ups')
        ->whereIn('kind', $kinds)
        ->where('created_at', '>=', $fromText)
        ->orderBy('id')
        ->get(['id', 'user_id', 'kind', 'plan_slug', 'billing_cycle', 'locale', 'reason', 'opens', 'email_status', 'email_sent_at', 'paid_at', 'created_at']);

    $noMember = $notes->whereNull('user_id')->count();
    $ids = $notes->pluck('user_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();

    $users = [];
    foreach (array_chunk($ids, 1000) as $chunk) {
        foreach (DB::table('users')->whereIn('id', $chunk)->get(['id', 'email', 'is_admin', 'country_code', 'created_at']) as $user) {
            $users[(int) $user->id] = $user;
        }
    }
    $ours = 0;
    foreach ($users as $id => $user) {
        if ($isOurs($user)) {
            unset($users[$id]);
            $ours++;
        }
    }
    $ids = array_keys($users);

    /** @var array<int, array<string, mixed>> $members one entry per member who opened the checkout */
    $members = [];
    foreach ($notes as $note) {
        $id = (int) $note->user_id;
        if (! isset($users[$id])) {
            continue;
        }
        $at = (int) $ts($note->created_at);
        $m = $members[$id] ?? [
            'first' => $at, 'last' => $at, 'opens' => 0, 'declined' => [], 'emailed' => null,
            'plan' => '-', 'cycle' => '-', 'locale' => '-', 'marked_paid' => false,
        ];
        $m['first'] = min($m['first'], $at);
        $m['last'] = max($m['last'], $at);
        $m['marked_paid'] = $m['marked_paid'] || $note->paid_at !== null;
        if ($note->kind === 'payment_failed') {
            $m['declined'][] = (string) ($note->reason ?: 'unknown');
        } else {
            $m['opens'] += max(1, (int) $note->opens);
        }
        // The plan, cycle and language of the latest note: an earlier choice is overwritten there.
        $m['plan'] = (string) ($note->plan_slug ?: $m['plan']);
        $m['cycle'] = (string) ($note->billing_cycle ?: $m['cycle']);
        $m['locale'] = (string) ($note->locale ?: $m['locale']);
        if ($note->email_status === 'sent' && $note->email_sent_at !== null) {
            $sent = (int) $ts($note->email_sent_at);
            $m['emailed'] = $m['emailed'] === null ? $sent : min($m['emailed'], $sent);
        }
        $members[$id] = $m;
    }
    $total = count($members);

    // What each of them did after: payments, free trials, transfers, a payment not finished.
    $payments = [];
    $paidBefore = [];
    if (Schema::hasTable('payments')) {
        foreach ($rowsFor('payments', $ids, ['user_id', 'method', 'card_country', 'paid_at']) as $row) {
            $id = (int) $row->user_id;
            $at = (int) $ts($row->paid_at);
            if ($at < $members[$id]['first'] - $slackSeconds) {
                $paidBefore[$id] = true;

                continue;
            }
            if (! isset($payments[$id]) || $at < $payments[$id]['at']) {
                $payments[$id] = ['at' => $at, 'method' => (string) $row->method, 'card_country' => strtoupper((string) ($row->card_country ?: '?'))];
            }
        }
    }
    $trials = [];
    if (Schema::hasTable('billing_trials')) {
        foreach ($rowsFor('billing_trials', $ids, ['user_id', 'status', 'created_at'], fn ($q) => $q->where('is_admin_test', false)) as $row) {
            $id = (int) $row->user_id;
            if ((int) $ts($row->created_at) >= $members[$id]['first'] - $slackSeconds) {
                $trials[$id] = (string) $row->status;
            }
        }
    }
    $transfers = [];
    if (Schema::hasTable('manual_payment_requests')) {
        foreach ($rowsFor('manual_payment_requests', $ids, ['user_id', 'status', 'created_at'], fn ($q) => $q->where('billing_cycle', '!=', 'extra_credits')) as $row) {
            $id = (int) $row->user_id;
            if ((int) $ts($row->created_at) >= $members[$id]['first'] - $slackSeconds) {
                $transfers[$id] = ($transfers[$id] ?? '') === 'pending' ? 'pending' : (string) $row->status;
            }
        }
    }
    $unfinished = [];
    if (Schema::hasTable('billing_subscriptions')) {
        foreach ($rowsFor('billing_subscriptions', $ids, ['user_id', 'stripe_status', 'created_at'], fn ($q) => $q->whereIn('stripe_status', ['incomplete', 'incomplete_expired'])) as $row) {
            $id = (int) $row->user_id;
            if ((int) $ts($row->created_at) >= $members[$id]['first'] - $slackSeconds) {
                $unfinished[$id] = true;
            }
        }
    }
    // A voice made before the first checkout visit, or only after it (a payer makes voices after paying).
    $firstVoice = [];
    foreach (['audio_generations', 'demo_voice_generations'] as $table) {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'user_id')) {
            continue;
        }
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (DB::table($table)->whereIn('user_id', $chunk)->selectRaw('user_id, MIN(created_at) as first_voice')->groupBy('user_id')->get() as $row) {
                $at = (int) $ts($row->first_voice);
                $firstVoice[(int) $row->user_id] = min($firstVoice[(int) $row->user_id] ?? $at, $at);
            }
        }
    }
    $voice = static fn (int $id): string => match (true) {
        ! isset($firstVoice[$id]) => 'never made a voice',
        $firstVoice[$id] <= $members[$id]['first'] => 'had made a voice before opening the checkout',
        default => 'made their first voice only after opening it',
    };

    // Each member once, by the furthest they got.
    $names = [
        'paid' => 'Paid',
        'trial' => 'On a free trial now, not charged yet',
        'trial_over' => 'Started a free trial that ended without a payment',
        'plan' => 'Has a paid plan with no payment kept (given by the team?)',
        'transfer' => 'Sent a bank or wallet transfer, waiting for the team',
        'transfer_refused' => 'Sent a transfer the team did not accept',
        'declined' => 'Tried to pay, the bank declined, never paid',
        'unfinished' => 'Pressed pay and did not finish (bank confirmation?)',
        'recent' => 'Left without trying, in the last '.$tooRecentHours.' hours (too soon)',
        'left' => 'Left without trying to pay',
    ];
    $buckets = array_fill_keys(array_keys($names), []);
    foreach ($members as $id => $m) {
        $bucket = match (true) {
            isset($payments[$id]) => 'paid',
            ($trials[$id] ?? '') === 'trialing' => 'trial',
            isset($trials[$id]) => 'trial_over',
            $m['marked_paid'] => 'plan',
            ($transfers[$id] ?? '') === 'pending' => 'transfer',
            $m['declined'] !== [] => 'declined',
            isset($transfers[$id]) && $transfers[$id] !== 'approved' => 'transfer_refused',
            isset($unfinished[$id]) => 'unfinished',
            $m['last'] > $now - $tooRecentHours * 3600 => 'recent',
            default => 'left',
        };
        $buckets[$bucket][] = $id;
    }

    $head('1. Members who opened the checkout, each counted once by the furthest they got');
    $line('Members who opened the checkout', $total);
    foreach ($names as $key => $name) {
        $line($name, count($buckets[$key]), $share(count($buckets[$key]), $total));
    }
    $line('Sum of the lines above', array_sum(array_map('count', $buckets)), array_sum(array_map('count', $buckets)) === $total ? 'matches' : 'DOES NOT MATCH');
    $settled = array_filter($members, fn (array $m): bool => $m['first'] <= $now - $tooRecentHours * 3600);
    $settledPaid = count(array_intersect_key($settled, $payments));
    $line('Paid, of those who first opened it over '.$tooRecentHours.' hours ago', $settledPaid, 'of '.count($settled).' '.$share($settledPaid, count($settled)));
    $line('Notes left out: the team\'s own accounts', $ours, 'members');
    $line('Notes left out: the member\'s account was deleted', $noMember, 'notes');

    $head('2. The ones who paid: how long after first opening the checkout');
    $paid = count($buckets['paid']);
    $timing = ['within 10 minutes' => 0, 'within an hour' => 0, 'the same day' => 0, 'within 3 days' => 0, 'later' => 0];
    $afterEmail = 0;
    $afterDecline = 0;
    $methods = [];
    $cardCountries = [];
    foreach ($buckets['paid'] as $id) {
        $wait = $payments[$id]['at'] - $members[$id]['first'];
        $timing[match (true) {
            $wait <= 600 => 'within 10 minutes',
            $wait <= 3600 => 'within an hour',
            $wait <= 86400 => 'the same day',
            $wait <= 3 * 86400 => 'within 3 days',
            default => 'later',
        }]++;
        $afterEmail += $members[$id]['emailed'] !== null && $members[$id]['emailed'] < $payments[$id]['at'] ? 1 : 0;
        $afterDecline += $members[$id]['declined'] !== [] ? 1 : 0;
        $bump($methods, $payments[$id]['method']);
        if ($payments[$id]['card_country'] !== '?') {
            $bump($cardCountries, $payments[$id]['card_country']);
        }
    }
    foreach ($timing as $label => $count) {
        $line($label, $count, $share($count, $paid));
    }
    $line('Paid after the reminder email had gone out', $afterEmail, $share($afterEmail, $paid));
    $line('Paid after a bank had declined them first', $afterDecline, $share($afterDecline, $paid));
    $line('Had paid before (came back to a plan)', count(array_intersect($buckets['paid'], array_keys($paidBefore))), $share(count(array_intersect($buckets['paid'], array_keys($paidBefore))), $paid));
    echo "  How they paid:\n";
    $printCounts($methods, $paid);
    echo "  Their card's country:\n";
    $printCounts($cardCountries, $paid, 8);

    $head('3. First payments a bank declined');
    $declinedMembers = array_filter($members, fn (array $m): bool => $m['declined'] !== []);
    $reasons = [];
    $reasonsPaid = [];
    foreach ($declinedMembers as $id => $m) {
        foreach (array_unique($m['declined']) as $reason) {
            $bump($reasons, $reason);
            if (isset($payments[$id])) {
                $bump($reasonsPaid, $reason);
            }
        }
    }
    $line('Members declined at least once', count($declinedMembers), $share(count($declinedMembers), $total).' of those who opened the checkout');
    $line('of whom paid in the end', count(array_filter(array_keys($declinedMembers), fn (int $id): bool => isset($payments[$id]))));
    // They certainly pressed pay: if none of them has a payment left unfinished, the site keeps no such row.
    $declinedUnfinished = count(array_intersect_key($declinedMembers, $unfinished));
    $line('of whom have a payment left unfinished on the site', $declinedUnfinished, $declinedUnfinished === 0 && $declinedMembers !== [] ? 'none kept: "pressed pay and did not finish" above cannot be told' : '');
    echo "  The bank's reason (members, then how many of them paid in the end):\n";
    arsort($reasons);
    foreach ($reasons as $reason => $count) {
        $line($reason, $count, 'paid in the end: '.($reasonsPaid[$reason] ?? 0));
    }

    $head('4. The ones who left without trying to pay (the too-recent ones included)');
    $leftIds = array_merge($buckets['left'], $buckets['recent']);
    $left = count($leftIds);
    $by = ['plan' => [], 'cycle' => [], 'locale' => [], 'country' => [], 'opens' => [], 'joined' => [], 'voice' => [], 'before' => []];
    foreach ($leftIds as $id) {
        $m = $members[$id];
        $joined = $ts($users[$id]->created_at);
        $minutes = $joined === null ? null : ($m['first'] - $joined) / 60;
        $bump($by['plan'], $m['plan']);
        $bump($by['cycle'], $m['cycle']);
        $bump($by['locale'], $m['locale']);
        $bump($by['country'], strtoupper((string) ($users[$id]->country_code ?: '?')));
        $bump($by['opens'], match (true) {
            $m['opens'] <= 1 => 'once',
            $m['opens'] === 2 => 'twice',
            default => 'three times or more',
        });
        $bump($by['joined'], match (true) {
            $minutes === null => 'unknown',
            $minutes <= 10 => 'within 10 minutes of signing up',
            $minutes <= 60 => 'within an hour',
            $minutes <= 1440 => 'within a day',
            $minutes <= 7 * 1440 => 'within a week',
            default => 'later than a week',
        });
        $bump($by['voice'], $voice($id));
        $bump($by['before'], isset($paidBefore[$id]) ? 'had paid before' : 'never paid before');
    }
    $line('Members', $left);
    foreach ([
        'plan' => 'The plan they last opened', 'cycle' => 'Monthly or yearly (last opened)', 'locale' => 'Language', 'country' => 'Country (top 12)',
        'opens' => 'Opened the checkout', 'joined' => 'First opened the checkout', 'voice' => 'Tried the product (studio or free demo)', 'before' => 'Paid before',
    ] as $key => $title) {
        echo '  '.$title.":\n";
        $printCounts($by[$key], $left);
    }

    $head('5. Opened and paid, side by side (every member who opened the checkout)');
    $side = ['country' => [], 'plan' => [], 'joined' => [], 'voice' => []];
    foreach ($members as $id => $m) {
        $joined = $ts($users[$id]->created_at);
        $keys = [
            'country' => strtoupper((string) ($users[$id]->country_code ?: '?')),
            'plan' => $m['plan'],
            'joined' => $joined !== null && $m['first'] - $joined <= 600 ? 'opened it within 10 minutes of signing up' : 'opened it later',
            'voice' => $voice($id),
        ];
        foreach ($keys as $group => $key) {
            $side[$group][$key] ??= ['opened' => 0, 'paid' => 0];
            $side[$group][$key]['opened']++;
            $side[$group][$key]['paid'] += isset($payments[$id]) ? 1 : 0;
        }
    }
    foreach (['country' => 'By the member\'s country (top 20)', 'plan' => 'By the plan last opened', 'joined' => 'By when they opened it', 'voice' => 'By whether they had tried the product (studio or free demo)'] as $group => $title) {
        echo '  '.$title.":\n";
        uasort($side[$group], fn (array $a, array $b): int => $b['opened'] <=> $a['opened']);
        foreach (array_slice($side[$group], 0, 20, true) as $key => $counts) {
            echo '    '.str_pad((string) $key, 48).'opened '.str_pad((string) $counts['opened'], 5, ' ', STR_PAD_LEFT).'   paid '.str_pad((string) $counts['paid'], 4, ' ', STR_PAD_LEFT).'  '.$share($counts['paid'], $counts['opened'])."\n";
        }
    }

    $head('6. The reminder email');
    $emailed = array_filter($members, fn (array $m): bool => $m['emailed'] !== null);
    $line('Members it was sent to', count($emailed));
    $line('of whom paid after it', count(array_filter(array_keys($emailed), fn (int $id): bool => isset($payments[$id]) && $payments[$id]['at'] > $emailed[$id]['emailed'])));

    $head('7. Day by day (UTC): members who first opened the checkout, and how many of them paid since');
    $perDay = [];
    foreach ($members as $id => $m) {
        $day = gmdate('Y-m-d D', $m['first']);
        $perDay[$day] ??= ['opened' => 0, 'paid' => 0, 'declined' => 0];
        $perDay[$day]['opened']++;
        $perDay[$day]['paid'] += isset($payments[$id]) ? 1 : 0;
        $perDay[$day]['declined'] += $m['declined'] !== [] ? 1 : 0;
    }
    ksort($perDay);
    foreach ($perDay as $day => $counts) {
        echo '  '.$day.'   opened '.str_pad((string) $counts['opened'], 4, ' ', STR_PAD_LEFT).'   paid '.str_pad((string) $counts['paid'], 4, ' ', STR_PAD_LEFT).'   declined '.str_pad((string) $counts['declined'], 4, ' ', STR_PAD_LEFT)."\n";
    }

    // From signing up to paying, for the accounts made in the same time.
    $head('8. New accounts in this time: how far they got');
    $new = [];
    DB::table('users')->where('created_at', '>=', $fromText)->orderBy('id')
        ->select(['id', 'email', 'is_admin', 'email_verified_at'])
        ->chunk(2000, function ($rows) use (&$new, $isOurs): void {
            foreach ($rows as $row) {
                if (! $isOurs($row)) {
                    $new[(int) $row->id] = $row->email_verified_at !== null;
                }
            }
        });
    $newIds = array_keys($new);
    $newVoice = $membersIn('audio_generations', $newIds) + $membersIn('demo_voice_generations', $newIds);
    $newOpened = array_intersect_key($members, $new);
    $newPaid = Schema::hasTable('payments') ? $membersIn('payments', $newIds) : [];
    $line('New accounts', count($new));
    $line('Verified their email', count(array_filter($new)), $share(count(array_filter($new)), count($new)));
    $line('Made a voice (studio or free demo)', count($newVoice), $share(count($newVoice), count($new)));
    $line('Opened the checkout', count($newOpened), $share(count($newOpened), count($new)));
    $line('Made a payment', count($newPaid), $share(count($newPaid), count($new)));
    $line('Opened the checkout: joined before this time', $total - count($newOpened), 'older accounts');

    // Does the checkout note see every way of paying?
    $head('9. A check on the notes: first-time payers in this time');
    if (Schema::hasTable('payments')) {
        $firstPaid = [];
        foreach (DB::table('payments')->whereNotNull('user_id')->selectRaw('user_id, MIN(paid_at) as first_paid')->groupBy('user_id')->get() as $row) {
            if ((int) $ts($row->first_paid) >= $from) {
                $firstPaid[(int) $row->user_id] = (int) $ts($row->first_paid);
            }
        }
        $payerRows = [];
        foreach (array_chunk(array_keys($firstPaid), 1000) as $chunk) {
            foreach (DB::table('users')->whereIn('id', $chunk)->get(['id', 'email', 'is_admin']) as $row) {
                $payerRows[(int) $row->id] = $row;
            }
        }
        $firstPaid = array_filter($firstPaid, fn (int $id): bool => isset($payerRows[$id]) && ! $isOurs($payerRows[$id]), ARRAY_FILTER_USE_KEY);
        $unseen = array_diff_key($firstPaid, $members);
        $unseenMethods = [];
        foreach (array_chunk(array_keys($unseen), 1000) as $chunk) {
            foreach (DB::table('payments')->whereIn('user_id', $chunk)->orderBy('paid_at')->get(['user_id', 'method']) as $row) {
                $unseenMethods[(int) $row->user_id] ??= (string) $row->method;
            }
        }
        $line('Members whose first payment ever is in this time', count($firstPaid));
        $line('of whom have no checkout note', count($unseen), $share(count($unseen), count($firstPaid)));
        if ($unseen !== []) {
            echo "  How those paid:\n";
            $printCounts(array_count_values($unseenMethods), count($unseen));
        }
    } else {
        echo "  This server keeps no payments list.\n";
    }

    echo "\nNotes\n";
    echo "  - A checkout visit is noted for a member without a paid plan who opens the checkout for a plan.\n";
    echo "    Members moving from one paid plan to another are not in this report.\n";
    echo "  - A card the page itself refuses (a wrong number, an expired card) is not noted as a decline.\n";
    echo "  - With numbers this small, a share moves a lot from one member: read the counts first.\n";
    echo "DONE\n";
})();
