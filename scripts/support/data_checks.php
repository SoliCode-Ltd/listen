<?php

/*
 * One-off, read-only: everyone the yearly invitation (newsletter 7) would reach today, with
 * what is needed to choose who gains most from it: plan, card payments so far, whether they
 * asked to cancel (and why), when the period ends, how much of the period's credits are used
 * and how recently they made audio. One JSON line per member, for the owner. Writes nothing.
 * The run's log is deleted after it is read.
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\BillingSubscription;
use App\Models\Newsletter;
use App\Models\Payment;
use App\Models\SubscriptionCancellation;
use App\Services\Billing\UnusedCredits;
use App\Services\Newsletter\NewsletterAudience;
use App\Support\YearlyInvite;
use Illuminate\Support\Facades\DB;

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}
$card = [Payment::METHOD_CARD, Payment::METHOD_APPLE_PAY, Payment::METHOD_GOOGLE_PAY, Payment::METHOD_LINK];
$n = Newsletter::query()->findOrFail(7);
echo 'Now (UTC): ', now()->utc()->toDateTimeString(), "\nNewsletter 7: status {$n->status}; left out by hand now: ",
    count(app(NewsletterAudience::class)->excludedEmails($n)), "\n";
$n->excluded_emails = null; // in memory only: the whole audience
$all = [];
app(NewsletterAudience::class)->each($n, function (array $r) use (&$all) {
    $all[] = $r;
});
echo 'Audience without the hand list: ', count($all), "\n== members ==\n";
$credits = app(UnusedCredits::class);
foreach ($all as $r) {
    $id = (int) $r['user_id'];
    $user = App\Models\User::query()->find($id);
    $offer = $user ? YearlyInvite::offer($user) : null;
    $sub = BillingSubscription::query()->where('user_id', $id)->where('type', 'default')->latest('id')->first();
    $pay = Payment::query()->where('user_id', $id)->whereIn('method', $card)->whereColumn('refunded_minor', '<', 'amount_minor');
    $cancel = SubscriptionCancellation::query()->where('user_id', $id)->whereNull('resumed_at')->latest('id')->first();
    $local = DB::table('subscriptions')->where('user_id', $id)->where('status', 'active')->orderByDesc('id')->first();
    $standing = rescue(fn () => $credits->standing($id), null, false);
    $gen = DB::table('audio_generations')->where('user_id', $id);
    echo json_encode([
        'email' => $r['email'],
        'id' => $id,
        'plan' => $offer ? (string) $offer['plan']->slug : '?',
        'monthly_usd' => $offer ? round($offer['plan']->price_cents / 100, 2) : null,
        'joined' => optional($user?->created_at)->toDateString(),
        'sub_since' => optional($sub?->created_at)->toDateString(),
        'payments' => (clone $pay)->count(),
        'first_paid' => substr((string) (clone $pay)->min('created_at'), 0, 10),
        'last_paid' => substr((string) (clone $pay)->max('created_at'), 0, 10),
        'cancel_asked' => $sub && $sub->ends_at !== null,
        'ends' => $sub && $sub->ends_at ? $sub->ends_at->toDateString() : null,
        'cancel_reason' => $sub && $sub->ends_at !== null ? ($cancel->reason ?? 'not asked') : null,
        'cancel_source' => $sub && $sub->ends_at !== null ? ($cancel->source ?? null) : null,
        'period_end' => $local && $local->current_period_end ? substr((string) $local->current_period_end, 0, 10) : null,
        'used_pct' => $standing ? (int) round(100 * $standing['used'] / max(1, $standing['allowance'])) : null,
        'audio_7d' => (clone $gen)->where('created_at', '>=', now()->subDays(7))->count(),
        'audio_30d' => (clone $gen)->where('created_at', '>=', now()->subDays(30))->count(),
        'last_audio' => substr((string) (clone $gen)->max('created_at'), 0, 10),
        'lang' => (string) ($user->locale ?? $user->language ?? ''),
    ], JSON_UNESCAPED_SLASHES), "\n";
}
echo "== end ==\n";
