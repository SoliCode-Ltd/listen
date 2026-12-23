<?php

/*
 * For the "Server deploy" workflow's yearly-invite-draft modes: the one-time email inviting
 * members who pay monthly by card (and have paid at least twice) to pay yearly instead
 * (App\Services\Newsletter\YearlyInviteEmail), saved in Admin → Newsletter as a draft for the
 * owner to send when they want. Its audience and {yearly_discount} are worked out when it is
 * sent. This never sends anything: no example, no batch, no delivery row.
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

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// An error anywhere stops the check as FAILED (left to Laravel, it would be shown and the run would still pass).
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'The check stopped on an error: '.$e::class.' ('.basename($e->getFile()).':'.$e->getLine().', code '.$e->getCode().")\nFAILED\n");
    exit(1);
});

$apply = getenv('NL_APPLY') === '1';

$base = rtrim((string) config('app.url'), '/');
$content = app(YearlyInviteEmail::class)->content($base);
$probe = new Newsletter($content);

echo 'Audience: members paying monthly by card in Stripe, never manual payments or plans assigned by the team (worked out when it is sent).'."\n";
echo 'Today it would reach, after the skips (unsubscribed, blocked, admins, phone-only): '.app(NewsletterAudience::class)->count($probe)."\n";
echo 'Yearly discount in Billing now: '.\App\Models\SiteSetting::yearlyDiscountPercent()."% (read again when it is sent)\n";
$renderer = app(NewsletterRenderer::class);
foreach (['ar', 'en'] as $lang) {
    echo "\n--- {$lang} --- Subject: ".$renderer->subject($probe, $lang)."\n\n";
    echo $renderer->text($probe, $lang, ['preview' => true, 'name_en' => 'Sara', 'name_ar' => 'سارة'], true)."\n";
}

if (! $apply) {
    echo "\nNOTHING SAVED (preview). Run yearly-invite-draft-save to save the draft.\n";
    exit(0);
}
$draft = Newsletter::query()->where('name', YearlyInviteEmail::NAME)->latest('id')->first();
if ($draft && ($draft->status !== Newsletter::STATUS_DRAFT || (int) $draft->sent_count > 0 || $draft->deliveries()->where('is_test', false)->exists())) {
    echo "\nLEFT AS IT IS: \"{$draft->name}\" (#{$draft->id}) has started sending.\n";
    exit(0);
}
$draft ? $draft->fill($content)->save() : ($draft = Newsletter::create($content));
echo "\nSAVED AS A DRAFT: newsletter #{$draft->id}. Nothing was sent.\nAdmin: {$base}/admin/newsletter/{$draft->id}/edit\n";
