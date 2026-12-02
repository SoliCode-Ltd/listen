<?php
// One-off, read-only: every newsletter so far (what it was about and how far it went), and how many
// people an email to all members would reach. Prints no member data.
use App\Models\Newsletter;
use App\Services\Newsletter\NewsletterAudience;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DB::statement('SET SESSION TRANSACTION READ ONLY');

echo "== Newsletters ==\n";
foreach (Newsletter::query()->orderBy('id')->get() as $n) {
    $plans = is_array($n->plan_ids) ? implode(',', $n->plan_ids) : (string) $n->plan_id;
    printf("#%d | %s | %s | audience=%s%s | sent=%d failed=%d | at=%s\n  subject_en: %s\n  subject_ar: %s\n",
        $n->id, $n->name, $n->status, $n->audience, $plans !== '' ? " plans={$plans}" : '', (int) $n->sent_count, (int) $n->failed_count,
        (string) $n->sent_at, (string) $n->subject_en, (string) $n->subject_ar);
    $text = mb_strtolower($n->subject_en.' '.$n->headline_en.' '.$n->intro_en.' '.$n->body_en.' '.$n->body_ar);
    $hits = array_filter(['android', 'google play', 'iphone', 'app store', 'أندرويد', 'اندرويد', 'تطبيق'], fn ($w) => str_contains($text, $w));
    if ($hits) echo '  mentions: '.implode(', ', $hits)."\n";
}

$audience = app(NewsletterAudience::class);
$base = ['status' => 'draft', 'exclude_blocked' => true, 'exclude_unsubscribed' => true, 'exclude_already_sent' => true, 'skip_phone_accounts' => true, 'exclude_admins' => true, 'language' => 'both'];
echo "\n== Who an email would reach (after the usual skips) ==\n";
foreach (['all', 'paid', 'free'] as $a) {
    echo "  {$a}: ".$audience->count(new Newsletter($base + ['audience' => $a]))."\n";
}
echo "\n  android app ever used by members (devices table, if any): ";
try {
    $cols = DB::getSchemaBuilder()->getColumnListing('app_devices');
    echo json_encode($cols).' rows by platform: '.json_encode(DB::table('app_devices')->selectRaw('platform, count(*) c')->groupBy('platform')->pluck('c', 'platform'));
} catch (Throwable $e) {
    echo 'n/a ('.substr($e->getMessage(), 0, 80).')';
}
echo "\n";
