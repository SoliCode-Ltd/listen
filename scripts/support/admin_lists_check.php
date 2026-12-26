<?php

/*
 * For the "Server deploy" workflow's admin-lists-check mode, on either site:
 * Billing → Monthly usage and Billing → Payments, which show one row per
 * member and a page for each member. It checks, against this site's own data:
 *
 *   1. that the rows add up: every payment is on one member's row (or under
 *      "Deleted accounts"), every generation's period is on its member's row,
 *      and a sample of members' pages say what their rows say;
 *   2. that each page opens (no browser): both lists as they open, with every
 *      sortable column both ways, a search and each filter; the pages of the
 *      members with the most to show; a period's and a payment's own page;
 *      with how long each took and how many database queries it ran.
 *      Also Content → Pronunciations (the words members saved): the list as
 *      it opens, its staff tab, a search and a sort, and its summary's figures
 *      added up on this site's database, with the time that took.
 *      And Billing → Sign-up and sales figures, opened for today and for an
 *      earlier day: whether it opens and how long it took, never its figures.
 *      And Billing → Spending with its "Your ads" boxes, worked out for each
 *      period: whether they open and how long each took, never their figures.
 *      And Facebook's ad cost that arrives by itself: whether a key is kept,
 *      when Facebook last answered and for how many campaign days, and that no
 *      cost typed in by hand sits beside its own. Facebook is not asked.
 *
 * On a site that does not have the new lists yet (before the deploy), it prints
 * what the site's payments and usage look like (counts, methods, currencies)
 * and runs the new lists' own queries on that data: each sort, search and
 * filter, with the time each took. Run it again after the deploy for 1 and 2.
 *
 * In a READ ONLY database session, as the first admin account, with no email,
 * no queued work, no Stripe key and a session kept in memory: it writes
 * nothing. Prints member ids, counts and times only, never a name, an email
 * or an amount. Exits 1 when anything fails.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/support/admin_lists_check.php
 */

use App\Filament\Resources\PaymentResource;
use App\Filament\Resources\PaymentResource\Pages\MemberPayments;
use App\Filament\Resources\UsageCounterResource;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\UsageCounter;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

ini_set('display_errors', 'stderr');
ini_set('memory_limit', '1024M');

$root = getcwd();
if (! is_file($root.'/artisan')) {
    fwrite(STDERR, "Run this from the Laravel app root.\n");
    exit(1);
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$app->instance('request', Request::create('/admin'));
$kernel->bootstrap();

// Nothing is written: no session file or row, no email, no queued work, nothing sent to Stripe.
config([
    'session.driver' => 'array', 'mail.default' => 'array',
    'queue.connections.lists-check-held' => ['driver' => 'null'], 'queue.default' => 'lists-check-held',
    'services.stripe.secret' => '', 'services.stripe.key' => '', 'cashier.secret' => '', 'cashier.key' => '',
]);
$driver = DB::connection()->getDriverName();
if (in_array($driver, ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}
echo 'Now (UTC): ', now()->utc()->toDateTimeString(), '. Database: ', $driver, ".\n";

$failed = 0;
$check = function (bool $ok, string $what) use (&$failed): void {
    printf("  %-4s  %s\n", $ok ? 'ok' : 'FAIL', $what);
    $failed += $ok ? 0 : 1;
};
$timed = function (callable $run): array {
    $started = microtime(true);
    $value = $run();

    return [$value, (int) round((microtime(true) - $started) * 1000)];
};

// ── 0. Before the new lists are on this site ───────────────────────────────────────
// The site still has the old lists (one row per period and per payment): nothing of the new
// code can be called. What this site's data looks like, and the new lists' own queries run
// against it, written out here so that they can run before the deploy.
if (! method_exists(PaymentResource::class, 'members')) {
    echo "\nThe new lists are not on this site yet: this is the check before the deploy.\n";

    echo "\n== Payments: this site's data ==\n";
    $payments = DB::table('payments')->count();
    $orphans = DB::table('payments')->whereNull('user_id')->count();
    $payers = DB::table('payments')->whereNotNull('user_id')->distinct()->count('user_id');
    printf("  %s payments: %s of members, %s of deleted accounts. Members who paid: %s.\n",
        number_format($payments), number_format($payments - $orphans), number_format($orphans), number_format($payers));
    printf("  Most payments by one member: %s. Paid from %s to %s.\n",
        number_format((int) (DB::table('payments')->whereNotNull('user_id')->selectRaw('count(*) as n')->groupBy('user_id')->orderByDesc('n')->value('n') ?? 0)),
        (string) DB::table('payments')->min('paid_at'), (string) DB::table('payments')->max('paid_at'));
    foreach (DB::table('payments')->selectRaw('method, count(*) as n')->groupBy('method')->orderByDesc('n')->get() as $line) {
        printf("  method %-16s %6s payments%s\n", var_export($line->method, true), number_format((int) $line->n),
            isset(Payment::METHODS[$line->method]) ? '' : '   (not one of the named methods: shown by its own name)');
    }
    foreach (DB::table('payments')->selectRaw('currency, count(*) as n')->groupBy('currency')->orderByDesc('n')->get() as $line) {
        printf("  currency %-6s %6s payments\n", var_export($line->currency, true), number_format((int) $line->n));
    }
    printf("  Members who paid in more than one currency: %s. Payments with a refund: %s (refunded more than was paid: %s). Members who paid and are admins: %s.\n",
        number_format(DB::query()->fromSub(DB::table('payments')->whereNotNull('user_id')->selectRaw('user_id')->groupBy('user_id')->havingRaw('count(distinct upper(currency)) > 1'), 'x')->count()),
        number_format(DB::table('payments')->where('refunded_minor', '>', 0)->count()),
        number_format(DB::table('payments')->whereColumn('refunded_minor', '>', 'amount_minor')->count()),
        number_format(User::query()->where('is_admin', true)->whereIn('id', DB::table('payments')->select('user_id'))->count()));
    $check(DB::table('payments')->where(fn ($q) => $q->whereNull('paid_at')->orWhereNull('currency')->orWhere('currency', '')->orWhereNull('method')->orWhere('method', ''))->count() === 0,
        'every payment has a time, a currency and a method');

    echo "\n== Payments: the new list's queries on this data ==\n";
    $of = fn (string $select = '1') => Payment::query()->selectRaw($select)->whereColumn('payments.user_id', 'users.id');
    $list = fn (): Builder => User::query()->select('users.*')
        ->selectSub($of('count(*)'), 'payments_count')
        ->selectSub($of('min(payments.paid_at)'), 'first_paid_at')
        ->selectSub($of('max(payments.paid_at)'), 'last_paid_at')
        ->whereExists($of());
    $run = function (string $what, callable $query) use ($timed, $check): void {
        try {
            [$rows, $ms] = $timed($query);
            $check(true, sprintf('%-58s %s rows, %d ms', $what, number_format(is_countable($rows) ? count($rows) : (int) $rows), $ms));
        } catch (Throwable $e) {
            $check(false, $what.': '.get_class($e).': '.mb_substr($e->getMessage(), 0, 300));
        }
    };
    $run('every member who paid (the count the pages are made from)', fn () => $list()->count());
    $check($list()->count() === $payers, 'one row for each member who paid');
    $check((int) DB::query()->fromSub($list()->toBase(), 'm')->sum('payments_count') === $payments - $orphans, 'the rows\' "Times paid" add up to every member\'s payment');
    foreach (['payments_count', 'first_paid_at', 'last_paid_at'] as $column) {
        foreach (['asc', 'desc'] as $direction) {
            $run("first page, sorted by {$column} {$direction}", fn () => $list()->orderBy($column, $direction)->orderBy('users.id')->limit(10)->get());
        }
    }
    $run('search "a" in names and emails', fn () => $list()->where(fn ($q) => $q->where('name', 'like', '%a%')->orWhere('email', 'like', '%a%'))->orderByDesc('last_paid_at')->limit(10)->get());
    foreach (DB::table('payments')->distinct()->pluck('method') as $method) {
        $run('paid with '.var_export($method, true), fn () => $list()->whereExists($of()->where('payments.method', $method))->count());
    }
    $run('paid once', fn () => $list()->whereRaw('(select count(*) from payments where payments.user_id = users.id) = 1')->count());
    $run('paid more than once', fn () => $list()->whereRaw('(select count(*) from payments where payments.user_id = users.id) > 1')->count());
    $run('had a refund', fn () => $list()->whereExists($of()->where('payments.refunded_minor', '>', 0))->count());
    $run('never refunded', fn () => $list()->whereNotExists($of()->where('payments.refunded_minor', '>', 0))->count());
    $run('paid in the last 30 days', fn () => $list()->whereExists($of()->whereDate('payments.paid_at', '>=', now()->subDays(30)->toDateString()))->count());
    // The first page as the list shows it: each member's payments loaded, and their totals worked out.
    $run('first page with each member\'s payments and totals', function () use ($list) {
        $page = $list()->orderByDesc('last_paid_at')->limit(50)->get();
        $all = Payment::query()->whereIn('user_id', $page->pluck('id'))->orderByDesc('paid_at')
            ->get(['id', 'user_id', 'method', 'amount_minor', 'refunded_minor', 'currency', 'paid_at'])->groupBy('user_id');
        foreach ($page as $member) {
            $own = $all[$member->id] ?? collect();
            if ($own->count() !== (int) $member->payments_count || $own->pluck('currency')->map(fn ($c) => strtoupper((string) $c))->unique()->count() < 1) {
                throw new RuntimeException('member '.$member->id.' has '.$own->count().' payments loaded for a row that says '.$member->payments_count);
            }
            Carbon\Carbon::parse($member->first_paid_at);
            Carbon\Carbon::parse($member->last_paid_at);
            foreach ($own as $payment) {
                Payment::methodLabel($payment->method);
                Payment::methodColor($payment->method);
            }
        }

        return $page;
    });
    $top = DB::table('payments')->whereNotNull('user_id')->selectRaw('user_id, count(*) as n')->groupBy('user_id')->orderByDesc('n')->value('user_id');
    if ($top !== null) {
        $run('the page of the member who paid most often (member '.$top.')', function () use ($top) {
            $own = Payment::query()->where('user_id', $top)->orderByDesc('paid_at')->get();
            $own->each(fn (Payment $payment) => [$payment->cardLabel(), $payment->paid_at->format('j M Y, H:i'), Payment::methodLabel($payment->method)]);

            return $own;
        });
    }

    echo "\n== Monthly usage: this site's data, and the new list's queries on it ==\n";
    $usedRows = UsageCounter::query()->where('total_requests', '>', 0)->count();
    $usedMembers = UsageCounter::query()->where('total_requests', '>', 0)->distinct()->count('user_id');
    $paying = User::query()->whereIn('id', UsageCounterResource::payingMemberIds())->count();
    printf("  %s usage rows, %s with a generation, of %s members. On a paid plan now: %s. Most periods of one member: %s.\n",
        number_format(UsageCounter::query()->count()), number_format($usedRows), number_format($usedMembers), number_format($paying),
        number_format((int) (DB::table('usage_counters')->selectRaw('count(*) as n')->groupBy('user_id')->orderByDesc('n')->value('n') ?? 0)));
    $usage = function (?string $ym = null): Builder {
        $periods = fn () => UsageCounter::query()->whereColumn('usage_counters.user_id', 'users.id')
            ->when($ym !== null, fn ($q) => $q->where('usage_counters.period_ym', 'like', $ym.'%'));
        $used = fn () => $periods()->where('usage_counters.total_requests', '>', 0);

        return User::query()->select('users.*')
            ->selectSub($periods()->selectRaw('coalesce(sum(usage_counters.total_chars), 0)'), 'usage_chars')
            ->selectSub($periods()->selectRaw('coalesce(sum(usage_counters.total_requests), 0)'), 'usage_requests')
            ->selectSub($periods()->selectRaw('coalesce(sum(usage_counters.total_seconds), 0)'), 'usage_seconds')
            ->selectSub($periods()->selectRaw('coalesce(sum(usage_counters.bonus_chars), 0)'), 'usage_gifted')
            ->selectSub($used()->selectRaw('count(*)'), 'usage_periods')
            ->selectSub($used()->selectRaw('max(usage_counters.updated_at)'), 'usage_last')
            ->where(function ($query) use ($used, $ym): void {
                $query->whereExists($used()->selectRaw('1'));
                if ($ym === null) {
                    $query->orWhereIn('users.id', UsageCounterResource::payingMemberIds());
                }
            });
    };
    $run('every member the list can show', fn () => $usage()->count());
    $run('as the list opens: on a paid plan now, no admin accounts', fn () => UsageCounterResource::onPlan($usage(), 'paid', 'users.id')->where('users.is_admin', false)->count());
    foreach (['email', 'usage_chars', 'usage_requests', 'usage_seconds', 'usage_periods', 'usage_gifted', 'usage_last'] as $column) {
        foreach (['asc', 'desc'] as $direction) {
            $run("every plan, first page, sorted by {$column} {$direction}", fn () => $usage()->orderBy($column, $direction)->orderBy('users.id')->limit(10)->get());
        }
    }
    $run('paid plans, sorted by credits used', fn () => UsageCounterResource::onPlan($usage(), 'paid', 'users.id')->where('users.is_admin', false)->orderByDesc('usage_chars')->limit(10)->get());
    $run('free plan, sorted by credits used', fn () => UsageCounterResource::onPlan($usage(), 'free', 'users.id')->orderByDesc('usage_chars')->limit(10)->get());
    $run('this month picked, every plan', fn () => $usage(now()->format('Y-m'))->orderByDesc('usage_chars')->limit(10)->get());
    $run('last month picked, every plan', fn () => $usage(now()->subMonthNoOverflow()->format('Y-m'))->orderByDesc('usage_chars')->limit(10)->get());
    $run('search "a", every plan', fn () => $usage()->where(fn ($q) => $q->where('email', 'like', '%a%')->orWhere('name', 'like', '%a%'))->orderByDesc('usage_chars')->limit(10)->get());
    $check((int) DB::query()->fromSub($usage()->toBase(), 'm')->sum('usage_periods') === $usedRows, 'the rows\' "Periods" add up to every period with a generation');
    $check((int) DB::query()->fromSub($usage()->toBase(), 'm')->sum('usage_requests') === (int) UsageCounter::query()->sum('total_requests'), 'the rows\' "Generations" add up to every generation counted');

    echo $failed === 0 ? "\nALL OK before the deploy: nothing failed. Run this again after the deploy to open the pages themselves.\n" : "\nFAILED: {$failed} check(s).\n";
    exit($failed > 0 ? 1 : 0);
}

// ── 1. The rows add up ─────────────────────────────────────────────────────────────
echo "\n== Payments: one row per member ==\n";
$payments = Payment::query()->count();
$orphans = Payment::query()->whereNull('user_id')->count();
$payers = Payment::query()->whereNotNull('user_id')->distinct()->count('user_id');
[$rows, $ms] = $timed(fn () => DB::query()->fromSub(PaymentResource::members()->toBase(), 'm')
    ->selectRaw('count(*) as members, coalesce(sum(payments_count), 0) as payments')->first());
printf("  %s payments: %s of members, %s of deleted accounts. Members who paid: %s. (%d ms)\n",
    number_format($payments), number_format($payments - $orphans), number_format($orphans), number_format($payers), $ms);
$check((int) $rows->members === $payers, 'the list has one row for each member who paid: '.number_format((int) $rows->members).' rows');
$check((int) $rows->payments === $payments - $orphans, 'the rows\' "Times paid" add up to every member\'s payment: '.number_format((int) $rows->payments));
$check((int) $rows->payments + $orphans === $payments, 'with the deleted accounts\' payments, no payment is left out');

// A sample of members: their row against their own payments, each currency apart.
$sample = PaymentResource::members()->orderByDesc('payments_count')->orderBy('users.id')->limit(40)->get()
    ->merge(PaymentResource::members()->inRandomOrder()->limit(40)->get())->unique('id');
$wrong = [];
foreach ($sample as $row) {
    $own = Payment::query()->where('user_id', $row->id)->get();
    $sql = DB::table('payments')->where('user_id', $row->id)
        ->selectRaw('upper(currency) as currency, count(*) as n, sum(amount_minor) as paid, sum(case when refunded_minor > amount_minor then amount_minor else refunded_minor end) as refunded')
        ->groupBy(DB::raw('upper(currency)'))->get()->keyBy('currency');
    $totals = Payment::totalsByCurrency($row->payments);
    $same = (int) $row->payments_count === $own->count() && count($totals) === $sql->count()
        && (string) $row->first_paid_at === (string) DB::table('payments')->where('user_id', $row->id)->min('paid_at')
        && (string) $row->last_paid_at === (string) DB::table('payments')->where('user_id', $row->id)->max('paid_at');
    foreach ($totals as $currency => $total) {
        $line = $sql[$currency] ?? null;
        $same = $same && $line !== null && (int) $line->n === $total['count'] && (int) $line->paid === $total['paid'] && (int) $line->refunded === $total['refunded'];
    }
    if (! $same) {
        $wrong[] = $row->id;
    }
}
$check($wrong === [], number_format($sample->count()).' members\' rows (the most payments, and at random) match their own payments: times paid, each currency\'s total and refunds, first and last'
    .($wrong === [] ? '' : '. Not matching: members '.implode(', ', array_slice($wrong, 0, 20))));
printf("  Most payments by one member: %s. Members who paid in more than one currency: %s.\n",
    number_format((int) ($sample->max('payments_count') ?? 0)),
    number_format(DB::query()->fromSub(DB::table('payments')->whereNotNull('user_id')->selectRaw('user_id')->groupBy('user_id')->havingRaw('count(distinct upper(currency)) > 1'), 'x')->count()));

echo "\n== Monthly usage: one row per member ==\n";
$usageRows = UsageCounter::query()->count();
$usedRows = UsageCounter::query()->where('total_requests', '>', 0)->count();
$usedMembers = UsageCounter::query()->where('total_requests', '>', 0)->distinct()->count('user_id');
$paying = User::query()->whereIn('id', UsageCounterResource::payingMemberIds())->count();
$payingIdle = User::query()->whereIn('id', UsageCounterResource::payingMemberIds())
    ->whereNotIn('id', UsageCounter::query()->where('total_requests', '>', 0)->select('user_id'))->count();
[$rows, $ms] = $timed(fn () => DB::query()->fromSub(UsageCounterResource::members()->toBase(), 'm')
    ->selectRaw('count(*) as members, coalesce(sum(usage_requests), 0) as requests, coalesce(sum(usage_periods), 0) as periods, coalesce(sum(usage_chars), 0) as chars, coalesce(sum(usage_seconds), 0) as seconds')->first());
printf("  %s usage rows, %s with a generation, of %s members. On a paid plan now: %s (%s of them never generated). (%d ms)\n",
    number_format($usageRows), number_format($usedRows), number_format($usedMembers), number_format($paying), number_format($payingIdle), $ms);
$check((int) $rows->members === $usedMembers + $payingIdle, 'the list has one row for each member who generated, and each paying member who has not: '.number_format((int) $rows->members).' rows');
$check((int) $rows->periods === $usedRows, 'the rows\' "Periods" add up to every period with a generation: '.number_format((int) $rows->periods));
$check((int) $rows->requests === (int) UsageCounter::query()->sum('total_requests'), 'the rows\' "Generations" add up to every generation counted: '.number_format((int) $rows->requests));
$listed = UsageCounter::query()->whereIn('user_id', UsageCounterResource::members()->select('users.id'));
$check((int) $rows->chars === (int) (clone $listed)->sum('total_chars') && (int) $rows->seconds === (int) (clone $listed)->sum('total_seconds'),
    'the rows\' credits and audio add up to those members\' own periods: '.number_format((int) $rows->chars).' credits');
[$paidRows, $ms] = $timed(fn () => UsageCounterResource::onPlan(UsageCounterResource::members(), 'paid', 'users.id')->where('users.is_admin', false)->count());
printf("  As the list opens (on a paid plan now, admin accounts left out): %s rows. (%d ms)\n", number_format($paidRows), $ms);
$month = now()->format('Y-m');
[$monthRows, $ms] = $timed(fn () => UsageCounterResource::members($month)->count());
$check($monthRows === UsageCounter::query()->where('period_ym', 'like', $month.'%')->where('total_requests', '>', 0)->distinct()->count('user_id'),
    'with this month picked: one row for each member who generated in a period that started in it: '.number_format($monthRows)." rows ({$ms} ms)");
printf("  Members with more than one period started this month (two rows each in the old list): %s.\n",
    number_format(DB::query()->fromSub(DB::table('usage_counters')->where('period_ym', 'like', $month.'%')->selectRaw('user_id')->groupBy('user_id')->havingRaw('count(*) > 1'), 'x')->count()));

$sample = UsageCounterResource::members()->orderByDesc('usage_periods')->orderBy('users.id')->limit(40)->get()
    ->merge(UsageCounterResource::members()->inRandomOrder()->limit(40)->get())->unique('id');
$wrong = [];
foreach ($sample as $row) {
    $own = DB::table('usage_counters')->where('user_id', $row->id)
        ->selectRaw('coalesce(sum(total_chars), 0) as chars, coalesce(sum(total_requests), 0) as requests, coalesce(sum(total_seconds), 0) as seconds, coalesce(sum(bonus_chars), 0) as gifted, sum(case when total_requests > 0 then 1 else 0 end) as periods')
        ->first();
    if ([(int) $row->usage_chars, (int) $row->usage_requests, (int) $row->usage_seconds, (int) $row->usage_gifted, (int) $row->usage_periods]
        !== [(int) $own->chars, (int) $own->requests, (int) $own->seconds, (int) $own->gifted, (int) $own->periods]) {
        $wrong[] = $row->id;
    }
}
$check($wrong === [], number_format($sample->count()).' members\' rows (the most periods, and at random) match their own periods: credits, generations, audio, gifts, periods'
    .($wrong === [] ? '' : '. Not matching: members '.implode(', ', array_slice($wrong, 0, 20))));
printf("  Most periods of one member: %s.\n", number_format((int) ($sample->max('usage_periods') ?? 0)));

// ── 2. The pages open ──────────────────────────────────────────────────────────────
$admin = User::query()->where('is_admin', true)->orderBy('id')->first();
if ($admin === null) {
    echo "\nNo admin account: the pages are not opened.\n";
    exit($failed > 0 ? 1 : 0);
}

// The admin's authenticator code is asked of browsers: this check runs on the server's command line.
if (method_exists(App\Support\Admin\AdminAuthenticator::class, 'openForServerChecks')) {
    App\Support\Admin\AdminAuthenticator::openForServerChecks();
}

$slowest = ['ms' => 0, 'uri' => ''];
/** One admin page, opened as the admin: its status, size, time and database work; FAIL with the reason. */
$open = function (string $uri, array $expected = [200], ?string $mustHold = null) use ($app, $kernel, $admin, &$failed, &$slowest): string {
    $app['auth']->guard('web')->setUser($admin);
    $app['session']->driver()->flush();
    $queries = 0;
    $sqlMs = 0.0;
    DB::flushQueryLog();
    DB::enableQueryLog();
    $request = Request::create($uri, 'GET', [], [], [], ['HTTP_ACCEPT' => 'text/html']);
    $started = microtime(true);
    try {
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
    } catch (Throwable $e) {
        $failed++;
        printf("  FAIL  %-62s %s: %s\n", $uri, get_class($e), mb_substr($e->getMessage(), 0, 300));

        return '';
    } finally {
        foreach (DB::getQueryLog() as $query) {
            $queries++;
            $sqlMs += (float) ($query['time'] ?? 0);
        }
        DB::disableQueryLog();
    }
    $ms = (int) round((microtime(true) - $started) * 1000);
    $status = $response->getStatusCode();
    $body = (string) $response->getContent();
    $problem = ! in_array($status, $expected, true) ? 'answered '.$status
        : ($status === 200 && $mustHold !== null && ! str_contains($body, $mustHold) ? 'does not show "'.$mustHold.'"' : null);
    $error = $response->exception ?? null;
    if ($problem !== null && $error) {
        $problem .= ' ('.get_class($error).': '.mb_substr($error->getMessage(), 0, 300).')';
    }
    printf("  %-4s  %-62s %d %s, %d ms (%d queries, %d ms in the database)%s\n", $problem ? 'FAIL' : 'ok', $uri, $status,
        $status === 200 ? number_format(strlen($body)).' bytes' : '', $ms, $queries, (int) round($sqlMs), $problem ? ': '.$problem : '');
    $failed += $problem ? 1 : 0;
    if ($ms > $slowest['ms']) {
        $slowest = ['ms' => $ms, 'uri' => $uri];
    }

    return $body;
};
$rowsShown = fn (string $body, string $slug): int => count(array_unique(preg_match_all('#/admin/'.$slug.'/member/(\d+)#', $body, $m) ? $m[1] : []));

echo "\n== Monthly usage pages ==\n";
$body = $open('/admin/usage-counters', [200], 'Monthly usage');
printf("        rows on the first page: %d\n", $rowsShown($body, 'usage-counters'));
foreach (['email', 'usage_chars', 'usage_requests', 'usage_seconds', 'usage_periods', 'usage_gifted', 'usage_last'] as $column) {
    foreach (['asc', 'desc'] as $direction) {
        $open('/admin/usage-counters?sort='.$column.':'.$direction);
    }
}
$open('/admin/usage-counters?search=a');
$open('/admin/usage-counters?search='.rawurlencode('no-such-member-xyz'));
$planId = (int) (Plan::query()->subscriptionPlans()->where('price_cents', '>', 0)->orderBy('price_cents')->value('id') ?? 0);
foreach (array_filter(['free', 'paid', $planId ?: null]) as $plan) {
    $open('/admin/usage-counters?filters[plan][value]='.$plan);
}
$open('/admin/usage-counters?filters[plan][value]=&filters[members_only][isActive]=0');
$open('/admin/usage-counters?filters[plan][value]=&filters[period_ym][value]='.$month.'&sort=usage_chars:desc');
$open('/admin/usage-counters?filters[plan][value]=&filters[period_ym][value]='.now()->subMonthNoOverflow()->format('Y-m'));
$open('/admin/usage-counters?filters[plan][value]=&filters[gifted][isActive]=1');
$open('/admin/usage-counters?filters[plan][value]=&page=2');

$members = UsageCounterResource::members()->orderByDesc('usage_periods')->orderBy('users.id')->limit(4)->pluck('users.id')
    ->merge(UsageCounterResource::members()->orderByDesc('usage_requests')->orderBy('users.id')->limit(4)->pluck('users.id'))
    ->merge(UsageCounterResource::onPlan(UsageCounterResource::members(), 'paid', 'users.id')->orderBy('usage_requests')->orderBy('users.id')->limit(3)->pluck('users.id'))
    ->merge(User::query()->whereNotIn('id', UsageCounter::query()->select('user_id'))->orderByDesc('id')->limit(1)->pluck('id'))
    ->unique()->values();
foreach ($members as $id) {
    $open('/admin/usage-counters/member/'.$id, [200], 'Month by month');
}
$period = UsageCounter::query()->whereIn('user_id', $members)->orderByDesc('total_requests')->first();
if ($period !== null) {
    $open('/admin/usage-counters/'.$period->id, [200], 'All their months');
}
$open('/admin/usage-counters/member/0', [404]);
// "Their generations" on a member's page: the generations list, on that member only.
if ($members->isNotEmpty()) {
    $body = $open('/admin/audio-generations?filters[user_id][value]='.$members->first(), [200], 'Member: ');
    $shown = collect(preg_match_all('#/admin/audio-generations/(\d+)#', $body, $m) ? $m[1] : [])->unique()->values();
    $foreign = $shown->isEmpty() ? 0 : DB::table('audio_generations')->whereIn('id', $shown)->where(fn ($q) => $q->where('user_id', '!=', $members->first())->orWhereNull('user_id'))->count();
    $own = DB::table('audio_generations')->where('user_id', $members->first())->count();
    $check($foreign === 0 && ($shown->isNotEmpty() || $own === 0), 'that list shows this member\'s generations and no one else\'s: '.$shown->count().' rows on the first page of '.number_format($own));
}

echo "\n== Payments pages ==\n";
$body = $open('/admin/payments', [200], 'Payments');
printf("        rows on the first page: %d\n", $rowsShown($body, 'payments'));
foreach (['payments_count', 'first_paid_at', 'last_paid_at'] as $column) {
    foreach (['asc', 'desc'] as $direction) {
        $open('/admin/payments?sort='.$column.':'.$direction);
    }
}
$open('/admin/payments?search=a');
$open('/admin/payments?search='.rawurlencode('no-such-member-xyz'));
foreach (array_keys(Payment::METHODS) as $method) {
    $open('/admin/payments?filters[method][value]='.$method);
}
$open('/admin/payments?filters[times][value]=once');
$open('/admin/payments?filters[times][value]=repeat&sort=payments_count:desc');
$open('/admin/payments?filters[refunded][value]=1');
$open('/admin/payments?filters[refunded][value]=0');
$open('/admin/payments?filters[paid_at][from]='.now()->subDays(30)->toDateString());
$open('/admin/payments?filters[paid_at][from]='.now()->subDays(60)->toDateString().'&filters[paid_at][until]='.now()->subDays(30)->toDateString());
$open('/admin/payments?page=2');

$members = PaymentResource::members()->orderByDesc('payments_count')->orderBy('users.id')->limit(5)->pluck('users.id')
    ->merge(PaymentResource::members()->orderByDesc('last_paid_at')->limit(3)->pluck('users.id'))
    ->merge(Payment::query()->where('refunded_minor', '>', 0)->whereNotNull('user_id')->orderByDesc('id')->limit(2)->pluck('user_id'))
    ->unique()->values();
foreach ($members as $id) {
    $open('/admin/payments/member/'.$id, [200], 'Every payment');
}
$payment = Payment::query()->whereIn('user_id', $members)->orderByDesc('id')->first();
if ($payment !== null) {
    $open('/admin/payments/'.$payment->id, [200], 'All their payments');
}
if ($orphans > 0) {
    $open('/admin/payments/member/'.MemberPayments::DELETED, [200], 'Deleted accounts');
    $open('/admin/payments/'.Payment::query()->whereNull('user_id')->orderByDesc('id')->value('id'), [200], 'All payments of deleted accounts');
} else {
    echo "  --    no payment of a deleted account: that page is not opened\n";
}
$open('/admin/payments/member/0', [404]);

// A member's page from one list leads to their page in the other.
$both = PaymentResource::members()->whereIn('users.id', UsageCounterResource::members()->select('users.id'))->orderByDesc('payments_count')->value('users.id');
if ($both !== null) {
    $open('/admin/usage-counters/member/'.$both, [200], '/admin/payments/member/'.$both);
    $open('/admin/payments/member/'.$both, [200], '/admin/usage-counters/member/'.$both);
}

echo "\n== Pronunciations page ==\n";
if (class_exists(App\Support\PronunciationStats::class)) {
    $open('/admin/pronunciations', [200], 'Pronunciations');
    $open('/admin/pronunciations?tab=staff');
    $open('/admin/pronunciations?search=a');
    $open('/admin/pronunciations?sort=created_at:asc');
    // The figures above the list are loaded after the page opens: added up here, on this site's database.
    $started = microtime(true);
    try {
        $t = App\Support\PronunciationStats::totals();
        $ms = (int) round((microtime(true) - $started) * 1000);
        printf("  ok    the summary's figures: %d members saved %d words (%d in 7 days); voices with a saved word: today %d, 7 days %d, 30 days %d, by %d members; staff: %d words, %d voices; %d ms\n",
            $t['members'], $t['words'], $t['words_week'], $t['voices']['today'], $t['voices']['week'], $t['voices']['month'], $t['voice_members'], $t['staff']['words'], $t['staff']['voices'], $ms);
        $check($t['voices']['today'] <= $t['voices']['week'] && $t['voices']['week'] <= $t['voices']['month'], 'the days add up: today is within 7 days, 7 days within 30');
        // Who those voices are: the members with the most, with the words each has saved now (a member
        // who removed their words since keeps the voices made with them). Ids, counts and dates only.
        $staff = App\Support\PronunciationStats::staffIds();
        $most = App\Support\PronunciationStats::voices(now()->subDays(30))
            ->selectRaw('user_id, count(*) as voices, min(created_at) as first_at, max(created_at) as last_at')
            ->groupBy('user_id')->orderByDesc('voices')->limit(5)->toBase()->get();
        foreach ($most as $row) {
            printf("        member %d (%s): %d voices, %s to %s; words saved now: %d; the button is on for them now: %s\n", $row->user_id,
                in_array((int) $row->user_id, $staff, true) ? 'staff' : 'member', $row->voices, substr((string) $row->first_at, 0, 16), substr((string) $row->last_at, 0, 16),
                DB::table('pronunciations')->where('user_id', $row->user_id)->count(), App\Support\Pronunciations::allowsMember((int) $row->user_id) ? 'yes' : 'no');
        }
        printf("        the button is on for: %s; its test accounts: %d\n", App\Support\PronunciationStats::reach(), count(App\Support\Pronunciations::testMembers()));
    } catch (Throwable $e) {
        $failed++;
        printf("  FAIL  the summary's figures: %s: %s\n", get_class($e), mb_substr($e->getMessage(), 0, 300));
    }
} else {
    echo "  --    this site does not have the Pronunciations page yet\n";
}

echo "\n== Sign-up and sales figures page ==\n";
if (class_exists(App\Filament\Pages\SalesFigures::class)) {
    // The page adds its figures up as it opens: status, size and time only are printed here, never a figure.
    $open('/admin/sales-figures', [200], '== 7. Day by day');
    $open('/admin/sales-figures?to='.now()->subDays(20)->toDateString(), [200], '== Checks ==');
} else {
    echo "  --    this site does not have the Sign-up and sales figures page yet\n";
}

echo "\n== Spending page, \"Your ads\" ==\n";
if (class_exists(App\Support\Billing\AdsAtAGlance::class)) {
    // The page and its boxes add their figures up as they open: status, size and time only are printed here, never a figure.
    $open('/admin/spending', [200], 'Add spending');
    // Each period's boxes, worked out on this site's own data: the time each took and how many rows and notes it has.
    foreach (array_keys(App\Support\Billing\AdsAtAGlance::PERIODS) as $period) {
        try {
            [$figures, $ms] = $timed(fn () => app(App\Support\Billing\AdsAtAGlance::class)->figures($period));
            $whole = isset($figures['all']['spent'], $figures['all']['sign_ups'], $figures['all']['sales']) && count($figures['networks']) >= 2;
            printf("  %-4s  %-62s %d ms, %d network(s), %d note(s)\n", $whole ? 'ok' : 'FAIL', 'the boxes for "'.$period.'"', $ms, count($figures['networks']), count($figures['notes']));
            $failed += $whole ? 0 : 1;
        } catch (Throwable $e) {
            $failed++;
            printf("  FAIL  the boxes for \"%s\": %s: %s\n", $period, get_class($e), mb_substr($e->getMessage(), 0, 300));
        }
    }
} else {
    echo "  --    this site does not have the \"Your ads\" boxes yet\n";
}

echo "\n== Facebook's ad cost arriving by itself ==\n";
if (class_exists(App\Support\Billing\MetaAdSpend::class)) {
    // What the site keeps between its askings: Facebook itself is not asked here. Times and counts only, never an amount or the key.
    $facebook = App\Support\Billing\MetaAdSpend::class;
    $answered = $facebook::lastReceived();
    $wrong = $facebook::failure();
    printf("  --    a key is kept: %s; an ad account number: %s\n", $facebook::key() !== null ? 'yes' : 'no', $facebook::account() !== null ? 'yes' : 'no');
    printf("  --    last answered: %s\n", $answered === null ? 'never' : $answered['at'].', for '.$answered['from'].' to '.$answered['to'].', '.(int) $answered['rows'].' campaign day(s) with a cost');
    printf("  --    since then: %s\n", $wrong === null ? 'nothing went wrong' : 'not read at '.$wrong['at'].' ('.$wrong['kind'].')');
    $its = App\Models\Expense::query()->where('source', App\Models\Expense::SOURCE_META_ADS);
    printf("  --    spending lines from it: %s%s\n", number_format((clone $its)->count()),
        (clone $its)->exists() ? ', days '.substr((string) (clone $its)->min('spent_on'), 0, 10).' to '.substr((string) (clone $its)->max('spent_on'), 0, 10) : '');
    if ($facebook::key() !== null) {
        printf("  --    its cost counts as arriving now: %s\n", $facebook::arriving() ? 'yes' : 'NO (the Spending page says why)');
    }
    // Never counted twice: no cost typed in by hand for a day Facebook's own figures stand for.
    $twice = App\Models\Expense::query()->where('category', App\Models\Expense::ADS)->where('source', App\Models\Expense::SOURCE_MANUAL)->get()
        ->filter(fn (App\Models\Expense $line): bool => ($line->meta[App\Support\Billing\AdsAtAGlance::NETWORK] ?? null) === App\Support\Acquisition\Channels::META_ADS
            && $facebook::covers($line->spent_on->format('Y-m-d'), App\Support\Billing\AdsAtAGlance::lastDayOf($line)))->count();
    $check($twice === 0, 'no Facebook cost typed in by hand for days its own figures stand for ('.$twice.' found)');
} else {
    echo "  --    this site does not ask Facebook for its ad cost yet\n";
}

echo "\n== Never email page ==\n";
if (class_exists(App\Filament\Pages\NeverEmailList::class)) {
    // The page lists addresses: status, size and time only are printed here, never an address or how many.
    $open('/admin/never-email', [200], 'Addresses the site never writes to');
} else {
    echo "  --    this site does not have the Never email page yet\n";
}

echo "\n== Mailbox and sending service page ==\n";
// Status, size and time only: the page holds the mailbox's address and the sending username.
$open('/admin/newsletter-mailbox', [200], class_exists(App\Support\Mail\SendingService::class) ? 'What goes through Amazon' : 'Mailbox');

echo "\n== Newsletter recipients ==\n";
if (class_exists(App\Support\Mail\NeverEmail::class)) {
    // Who a newsletter would go to is worked out on this database, for each kind of audience. Nothing is
    // sent or saved, and no number is printed: only that the query runs, and how long it takes.
    foreach (['all', 'free', 'paid', 'former_paid', 'monthly_card'] as $audience) {
        $started = microtime(true);
        try {
            $draft = new App\Models\Newsletter(array_merge(App\Models\Newsletter::defaultAttributes(), ['audience' => $audience]));
            app(App\Services\Newsletter\NewsletterAudience::class)->count($draft);
            printf("  ok    %-14s the recipients are worked out, %d ms\n", $audience, (int) round((microtime(true) - $started) * 1000));
        } catch (Throwable $e) {
            $failed++;
            // Never the message: a failed query's text carries its values, and those can be addresses.
            printf("  FAIL  %-14s %s %s\n", $audience, get_class($e), $e instanceof Illuminate\Database\QueryException ? implode(' ', array_slice($e->errorInfo ?? [], 0, 2)) : '');
        }
    }
    // The never-email list's two conditions with made-up values, so they are tried here even while the list is empty.
    try {
        Illuminate\Support\Facades\DB::table('users')
            ->whereNotIn(Illuminate\Support\Facades\DB::raw('lower(email)'), ['nobody@example.test'])
            ->whereRaw("lower(email) not like ? escape '!'", ['%@made!_up.example.test'])
            ->limit(1)->get(['id']);
        echo "  ok    the never-email list's two conditions run on this database\n";
    } catch (Throwable $e) {
        $failed++;
        printf("  FAIL  the never-email list's two conditions: %s %s\n", get_class($e), $e instanceof Illuminate\Database\QueryException ? implode(' ', array_slice($e->errorInfo ?? [], 0, 2)) : '');
    }
    // The addresses the site holds by itself (Amazon's notices) are left out by a sub-question that
    // compares two tables' text columns, and newsletters through Amazon are counted by service: both
    // are tried here, so a fault of this database (a mix of collations, a missing column) shows now
    // and not when a newsletter goes out. No number and no address is printed.
    if (class_exists(App\Support\Mail\AutomaticNeverEmail::class)) {
        if (! App\Support\Mail\AutomaticNeverEmail::ready()) {
            echo "  --    the returned-email tables are not made yet (migration not run): nothing is read from Amazon, newsletters go by the mailbox\n";
        } else {
            try {
                $members = App\Models\User::query();
                App\Support\Mail\AutomaticNeverEmail::leaveOut($members);
                $members->limit(1)->get(['id']);
                // Asked directly: the site's own way of asking never fails, by design, so it would hide a fault here.
                App\Models\NeverEmailEntry::query()->whereNull('allowed_at')->where('email', 'nobody@example.test')->exists();
                app(App\Services\Newsletter\NewsletterAudience::class)->provedAddress('nobody@example.test');
                $share = app(App\Services\Newsletter\AmazonShare::class);
                $share->sentLastDay();
                $share->queued();
                app(App\Services\Newsletter\NewsletterPace::class)->sentToday();
                Illuminate\Support\Facades\DB::table('newsletter_deliveries')->where('via', 'amazon')->whereNotNull('returned')->limit(1)->get(['id']);
                App\Models\EmailNotice::query()->where('received_at', '>=', now()->subDays(7))->selectRaw('kind, count(*) as notices')->groupBy('kind')->get();
                echo "  ok    the held addresses are left out and each service's newsletter emails are counted on this database\n";
            } catch (Throwable $e) {
                $failed++;
                printf("  FAIL  the returned-email tables: %s %s\n", get_class($e), $e instanceof Illuminate\Database\QueryException ? implode(' ', array_slice($e->errorInfo ?? [], 0, 2)) : '');
            }
        }
    }
} else {
    echo "  --    this site does not have the never-email list yet\n";
}
$app['auth']->guard('web')->forgetUser();

printf("\nSlowest page: %d ms (%s).\n", $slowest['ms'], $slowest['uri']);
echo $failed === 0 ? "ALL OK: nothing failed.\n" : "FAILED: {$failed} check(s) or page(s).\n";
exit($failed > 0 ? 1 : 0);
