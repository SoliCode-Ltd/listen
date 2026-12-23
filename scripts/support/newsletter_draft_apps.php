<?php

/*
 * For the "Server deploy" workflow's apps-draft modes: the email announcing the Listen apps for
 * iPhone and Android (Android was never announced by email), to every member, saved in
 * Admin → Newsletter as a draft for the owner to read and send. It never sends anything: no
 * example, no batch, no delivery row. Sending stays in the admin.
 *
 * No button: the stores' own badges instead, as in the footer ({store_badges}, which the owner
 * approved for newsletters: CLAUDE.md), each leading to the app through /android and /ios.
 *
 * Its figures and its list of features are the site's own, read when it runs: a feature that is
 * not open to everyone is left out. NL_APPLY=0 prints them, who the email would reach (as a count)
 * and the whole email as text, and changes nothing. NL_APPLY=1 saves the draft: a new one, or the
 * same draft again while it is still a draft with nothing sent. Prints no member data.
 *
 *   ssh user@host 'cd ~/public_html && NL_APPLY=0 php' < scripts/support/newsletter_draft_apps.php
 */

use App\Models\Newsletter;
use App\Services\Newsletter\NewsletterAudience;
use App\Services\Newsletter\NewsletterRenderer;
use App\Support\Agents\AgentAccess;
use App\Support\StudioFacts;
use App\Support\VoiceCloningAccess;
use App\Support\VoiceDesign;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Route;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// An error anywhere stops the check as FAILED (left to Laravel, it would be shown and the run would still pass).
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'The check stopped on an error: '.$e::class.' ('.basename($e->getFile()).':'.$e->getLine().', code '.$e->getCode().")\nFAILED\n");
    exit(1);
});

$fail = function (string $why): never {
    echo "STOPPED: {$why}\n";
    exit(1);
};
$apply = getenv('NL_APPLY') === '1';

$base = rtrim((string) config('app.url'), '/');
foreach (['ios' => 'ios_app', 'android' => 'android_app'] as $short => $app) {
    if (! Route::has('app.store.'.$short)) {
        $fail("the short link /{$short} is not on this site yet.");
    }
    if (! str_starts_with((string) config("services.{$app}.store_url"), 'https://')) {
        $fail("there is no store address for /{$short}.");
    }
}
if (! defined(NewsletterRenderer::class.'::STORE_BADGES')) {
    $fail('this site cannot show the store badges in an email yet.');
}
foreach (['google-play-badge-en.png', 'google-play-badge-ar.png', 'app-store-badge-en.png', 'app-store-badge-ar.png'] as $file) {
    if (! is_file(public_path('images/partners/'.$file))) {
        $fail("the badge picture {$file} is not on this site yet.");
    }
}
$iphone = $base.'/ios';
$android = $base.'/android';

// What is true on this site now.
$dialects = StudioFacts::roundedDown(StudioFacts::arabicDialects());
$accents = StudioFacts::roundedDown(StudioFacts::englishAccents());
$voices = StudioFacts::roundedDown(StudioFacts::voices());
if ($dialects < 10 || $accents < 10 || $voices < 10) {
    $fail('the dialect, accent or voice counts could not be read.');
}
$cloning = VoiceCloningAccess::audience() === VoiceCloningAccess::AUDIENCE_EVERYONE && StudioFacts::cloning();
$design = VoiceDesign::audience() === VoiceDesign::AUDIENCE_EVERYONE && VoiceDesign::anyPlanIncludes();
$agents = AgentAccess::audience() === AgentAccess::AUDIENCE_EVERYONE;
$stt = StudioFacts::speechToText();
$dialogue = StudioFacts::dialoguePlans('en') !== [];

$features = [
    'en' => array_filter([
        '- **Text to speech** in '.$dialects.'+ Arabic dialects and '.$accents.'+ English accents, with '.$voices.'+ voices to choose from.',
        '- **Emotion and style**: laughter, whispers, excitement and more, so every line sounds the way you mean it.',
        $dialogue ? '- **Conversations** between two voices, for dialogue, interviews and ads.' : null,
        $design ? '- **Voice design**: describe a voice in a sentence and hear it.' : null,
        $cloning ? '- **Voice cloning**: record a short sample and use your own voice for any text.' : null,
        $stt ? '- **Speech to text**: turn a recording into an editable transcript, with every speaker labelled.' : null,
        $agents ? '- **Voice agents** that answer your customers in their own dialect.' : null,
        '- **Your history**: every voice you have made, ready to play, download and share.',
    ]),
    'ar' => array_filter([
        '- **تحويل النص إلى صوت** بأكثر من '.$dialects.' لهجة عربية و'.$accents.' لكنة إنجليزية، مع أكثر من '.StudioFacts::arabicCount($voices, 'صوت', 'أصوات', 'صوتاً').' تختار منها.',
        '- **المشاعر والأساليب**: ضحك وهمس وحماس وغيرها، ليُقال كل سطر كما تريده تماماً.',
        $dialogue ? '- **حوار بين صوتين** للحوارات والمقابلات والإعلانات.' : null,
        $design ? '- **تصميم الأصوات**: صِف الصوت في جملة واسمعه.' : null,
        $cloning ? '- **استنساخ الصوت**: سجّل عينة قصيرة واستخدم صوتك في أي نص.' : null,
        $stt ? '- **تحويل الصوت إلى نص**: حوّل أي تسجيل إلى نص قابل للتعديل، مع اسم كل متحدث.' : null,
        $agents ? '- **وكلاء صوتيون** يردّون على عملائك بلهجتهم.' : null,
        '- **سجلّك**: كل صوت صنعته، جاهز للاستماع والتنزيل والمشاركة.',
    ]),
];

$content = [
    'name' => 'Listen apps: iPhone and Android',
    'status' => Newsletter::STATUS_DRAFT,
    'audience' => Newsletter::AUDIENCE_ALL,
    'plan_id' => null,
    'plan_ids' => null,
    'custom_emails' => null,
    'exclude_blocked' => true,
    'exclude_unsubscribed' => true,
    'exclude_already_sent' => true,
    'skip_phone_accounts' => true,
    'exclude_admins' => true,
    'language' => Newsletter::LANGUAGE_BOTH,
    'bilingual_order' => 'ar_en',
    'subject_en' => 'Listen is now on iPhone and Android',
    'subject_ar' => 'تطبيق إسمع الآن على الآيفون والأندرويد',
    'preheader_en' => 'Your voices, your history and your credits, now in your pocket.',
    'preheader_ar' => 'أصواتك وسجلّك ورصيدك، الآن في جيبك.',
    'eyebrow_en' => 'New',
    'eyebrow_ar' => 'جديد',
    'headline_en' => 'Listen, now in your pocket',
    'headline_ar' => 'إسمع، الآن في جيبك',
    'intro_en' => 'Listen now has its own app for iPhone and Android. Sign in with the account you already have and everything is there: your voices, your history and your credits. Type a line, choose a dialect, and hear it in seconds, wherever you are.',
    'intro_ar' => 'أصبح لمنصة إسمع تطبيق خاص على الآيفون والأندرويد. سجّل الدخول بحسابك الحالي وستجد كل شيء في مكانه: أصواتك وسجلّك ورصيدك. اكتب سطراً، واختر اللهجة، واسمعه في ثوانٍ، أينما كنت.',
    'highlights_en' => [],
    'highlights_ar' => [],
    'body_en' => implode("\n\n", [
        "## Get Listen on your phone\n\n".NewsletterRenderer::STORE_BADGES,
        "## What you can do in the app\n".implode("\n", $features['en']),
        'Your plan works the same in the app as on the website: the same features, the same credits, one account.',
        "If you have any questions, just reply to this email. We are happy to help.\n\nBest regards,\nThe Listen team",
    ]),
    'body_ar' => implode("\n\n", [
        "## حمّل إسمع على هاتفك\n\n".NewsletterRenderer::STORE_BADGES,
        "## ما يمكنك فعله في التطبيق\n".implode("\n", $features['ar']),
        'باقتك في التطبيق كما هي على الموقع: الميزات نفسها، والرصيد نفسه، وحساب واحد.',
        "إن كان لديك أي سؤال، يكفي أن ترد على هذه الرسالة، ويسعدنا مساعدتك.\n\nمع أطيب التحيات،\nفريق منصة إسمع",
    ]),
    // No button: the stores' badges above, one for each phone.
    'cta_label_en' => '',
    'cta_label_ar' => '',
    'cta_url_en' => '',
    'cta_url_ar' => '',
    'footer_en' => 'You are receiving this because you have a Listen account.',
    'footer_ar' => 'وصلتك هذه الرسالة لأن لديك حساباً في منصة إسمع.',
    'from_name' => 'Listen',
    'from_address' => 'help@listenai.studio',
    'reply_to' => null,
    'internal_notes' => 'Announces both apps (Android was never announced by email), to every member. The stores\' badges lead to the apps through listenai.studio/ios and /android. Prepared from the site\'s figures on '.now()->toDateString().'. Nothing has been sent.',
];

echo "== On this site ==\n";
echo "  dialects {$dialects}+, accents {$accents}+, voices {$voices}+\n";
echo '  in the list: '.implode(', ', array_keys(array_filter(['dialogue' => $dialogue, 'voice design' => $design, 'voice cloning' => $cloning, 'speech to text' => $stt, 'agents' => $agents])))."\n";
echo "  links: {$iphone} -> ".config('services.ios_app.store_url')."\n         {$android} -> ".config('services.android_app.store_url')."\n";

$renderer = app(NewsletterRenderer::class);
$probe = new Newsletter($content);
echo "\n======== {$content['name']} ========\n";
echo '  to everyone; reaches '.app(NewsletterAudience::class)->count($probe)." people (after the skips)\n";
foreach (['ar', 'en'] as $lang) {
    echo "\n--- {$lang} --- Subject: ".$renderer->subject($probe, $lang)."\n\n";
    echo $renderer->text($probe, $lang, ['preview' => true, 'name_en' => 'Sara', 'name_ar' => 'سارة'], true)."\n";
}
if (! $apply) {
    echo "\nNOTHING SAVED (preview). Run apps-draft-save to save the draft.\n";
    exit(0);
}
$draft = Newsletter::query()->where('name', $content['name'])->latest('id')->first();
if ($draft && ($draft->status !== Newsletter::STATUS_DRAFT || (int) $draft->sent_count > 0 || $draft->deliveries()->where('is_test', false)->exists())) {
    echo "\n  LEFT AS IT IS: \"{$draft->name}\" (#{$draft->id}) has started sending.\n";
    exit(0);
}
$draft ? $draft->fill($content)->save() : ($draft = Newsletter::create($content));
echo "\n  SAVED AS A DRAFT: newsletter #{$draft->id}. Nothing was sent.\n  Admin: {$base}/admin/newsletter/{$draft->id}/edit\n\nDone. Nothing was sent.\n";
