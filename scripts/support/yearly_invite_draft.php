<?php

/*
 * For the "Server deploy" workflow's yearly-invite-draft modes: the one-time email inviting
 * members who pay monthly by card (and have paid at least twice) to pay yearly instead
 * (App\Services\Newsletter\YearlyInviteEmail), saved in Admin → Newsletter as a draft for the
 * owner to read and send. It never sends anything: no example, no batch, no delivery row.
 *
 * NL_APPLY=0 prints how many it would reach and the email as text, and changes nothing.
 * NL_APPLY=1 saves the draft: a new one, or the same draft again while nothing has been sent.
 * Prints no member data.
 */

use App\Models\Newsletter;
use App\Services\Newsletter\NewsletterAudience;
use App\Services\Newsletter\NewsletterRenderer;
use App\Services\Newsletter\YearlyInviteEmail;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Schema;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$apply = getenv('NL_APPLY') === '1';
if (! Schema::hasColumn('users', 'yearly_invite_dismissed_at')) {
    echo "STOPPED: the yearly invitation migration has not run here yet (run migrate first).\n";
    exit(1);
}

$email = app(YearlyInviteEmail::class);
$recipients = $email->recipients();
$base = rtrim((string) config('app.url'), '/');
$content = $email->content($recipients, $base);
$probe = new Newsletter($content);

echo 'Members who pay monthly by card and have paid at least twice: '.$recipients->count()."\n";
echo 'It reaches, after the skips (unsubscribed, blocked, admins, phone-only): '.app(NewsletterAudience::class)->count($probe)."\n";
$renderer = app(NewsletterRenderer::class);
foreach (['ar', 'en'] as $lang) {
    echo "\n--- {$lang} --- Subject: ".$renderer->subject($probe, $lang)."\n\n";
    echo $renderer->text($probe, $lang, ['preview' => true, 'name_en' => 'Sara', 'name_ar' => 'سارة'], true)."\n";
}

if (! $apply) {
    echo "\nNOTHING SAVED (preview). Run yearly-invite-draft-save to save the draft.\n";
    exit(0);
}
if ($recipients->isEmpty()) {
    echo "\nNOTHING SAVED: nobody to send it to yet.\n";
    exit(0);
}
$draft = Newsletter::query()->where('name', YearlyInviteEmail::NAME)->latest('id')->first();
if ($draft && ($draft->status !== Newsletter::STATUS_DRAFT || (int) $draft->sent_count > 0 || $draft->deliveries()->where('is_test', false)->exists())) {
    echo "\nLEFT AS IT IS: \"{$draft->name}\" (#{$draft->id}) has started sending.\n";
    exit(0);
}
$draft ? $draft->fill($content)->save() : ($draft = Newsletter::create($content));
echo "\nSAVED AS A DRAFT: newsletter #{$draft->id}. Nothing was sent.\nAdmin: {$base}/admin/newsletter/{$draft->id}/edit\n";
