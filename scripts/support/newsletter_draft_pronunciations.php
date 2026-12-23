<?php

/*
 * For the "Server deploy" workflow's pron-draft modes: the email announcing members' own
 * pronunciations (the «النطق» button in the studio and the demo), to every member, saved in
 * Admin → Newsletter as a draft for the owner to read and send. It never sends anything: no
 * example, no batch, no delivery row. Sending stays in the admin.
 *
 * The email is true only once the button is on for everyone (Admin → TTS Settings → Members'
 * pronunciations → On for everyone). The draft may be saved before that, so it is ready: its name
 * and its notes then say that it must wait, and so does this script's own output.
 *
 * It shows the film that announces the button (App\Support\SiteVideos, "pronunciation") as a picture
 * that opens the film on this site: mail apps play no video inside an email. The picture comes last
 * in the Arabic part, after everything there is to read, and once: the film is in Arabic, so the
 * English part does not repeat it. The script stops if this site has no such film, so a draft never
 * carries a picture that is not there.
 *
 * What it says is the panel's own: the names of the button and of its list are read from the site
 * when it runs. NL_APPLY=0 prints them, who the email would
 * reach (as a count) and the whole email as text, and changes nothing. NL_APPLY=1 saves the draft:
 * a new one, or the same draft again while it is still a draft with nothing sent. Prints no member
 * data.
 *
 *   ssh user@host 'cd ~/public_html && NL_APPLY=0 php' < scripts/support/newsletter_draft_pronunciations.php
 */

use App\Models\Newsletter;
use App\Services\Newsletter\NewsletterAudience;
use App\Services\Newsletter\NewsletterRenderer;
use App\Support\Pronunciations;
use App\Support\SiteVideos;
use Illuminate\Contracts\Console\Kernel;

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

if (! class_exists(Pronunciations::class) || ! defined(Pronunciations::class.'::ON')) {
    $fail('this site has no members\' pronunciations yet.');
}
$base = rtrim((string) config('app.url'), '/');
// The panel's own names, so the email calls things what the member will see.
$names = [];
foreach (['en', 'ar'] as $lang) {
    $names[$lang] = ['button' => (string) __('ui.dashboard.pron.button', [], $lang), 'list' => (string) __('ui.dashboard.pron.tab_list', [], $lang)];
    foreach ($names[$lang] as $key => $name) {
        if ($name === '' || str_starts_with($name, 'ui.')) {
            $fail("the panel's text \"{$key}\" could not be read in {$lang}.");
        }
    }
}
if (! class_exists(SiteVideos::class) || SiteVideos::find('pronunciation') === null) {
    $fail('this site has no pronunciation video yet (App\Support\SiteVideos): deploy it first.');
}
$mode = Pronunciations::mode();
$open = $mode === Pronunciations::ON;
// Through the demo's address: it is a free member's studio, and a paying member is sent on from it to
// their own, where the browser keeps the #part and opens the studio.
$studio = fn (string $lang): string => $base.'/'.$lang.'/demo#generateVoiceSection';
$title = 'Pronunciation: your words, said your way';

$content = [
    'name' => $title.($open ? '' : ' (wait: not on for everyone yet)'),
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
    'subject_en' => 'Introducing '.$names['en']['button'].': your words, said your way',
    'subject_ar' => 'نقدّم لك «'.$names['ar']['button'].'»: كلماتك كما تريد أن تُقال',
    'preheader_en' => 'Define once how a name, a brand or a term is said, and Listen applies it to every new voice you create.',
    'preheader_ar' => 'حدّد مرة واحدة كيف يُنطق اسم أو علامة تجارية أو مصطلح، وتطبّقه إسمع على كل صوت جديد تنشئه.',
    'eyebrow_en' => 'New feature',
    'eyebrow_ar' => 'ميزة جديدة',
    'headline_en' => 'Introducing '.$names['en']['button'],
    'headline_ar' => 'نقدّم لك ميزة «'.$names['ar']['button'].'»',
    'intro_en' => 'We are pleased to introduce **'.$names['en']['button'].'**, a new tool in the Listen studio that puts you in control of how your words are said. Define the pronunciation of a name, a brand or a term once, and Listen applies it automatically to every new voice you create.',
    'intro_ar' => 'يسرّنا أن نقدّم لك «'.$names['ar']['button'].'»، أداة جديدة في استوديو إسمع تمنحك التحكم في طريقة نُطق كلماتك. حدّد نُطق اسم أو علامة تجارية أو مصطلح مرة واحدة، وتطبّقه إسمع تلقائياً على كل صوت جديد تنشئه.',
    'highlights_en' => [],
    'highlights_ar' => [],
    'body_en' => implode("\n\n", [
        "## How it works\n".implode("\n", [
            '- **Choose the word.** Select it in your text, or type it in.',
            '- **Define how it is said.** For Arabic, select a letter and choose its vowel mark: «علم» becomes «عِلْم», «عَلَم» or «عَلِمَ». For English words and names, write the word the way it sounds.',
            '- **Save it.** The word is added to **'.$names['en']['list'].'**, where you can edit or remove it at any time.',
        ]),
        "## What it brings you\n".implode("\n", [
            '- **Consistency.** Each saved word is applied to every new voice: in the studio, the browser extension and the developer API.',
            '- **Precision.** For the most exact result, mark every letter of the word.',
            '- **Privacy.** Your saved words belong to your account alone and never affect anyone else\'s voices.',
            '- **No extra cost.** '.$names['en']['button'].' is included in your account.',
        ]),
        'Voices you have already created remain exactly as they are.',
        'To get started, open the studio and select **'.$names['en']['button'].'** above your text.',
        "Should you have any questions, simply reply to this email and our team will be glad to help.\n\nKind regards,\nThe Listen Team",
    ]),
    'body_ar' => implode("\n\n", [
        "## كيف تعمل\n".implode("\n", [
            '- **اختر الكلمة.** حدّدها في نصّك، أو اكتبها.',
            '- **حدّد نُطقها.** في العربية، اختر الحرف ثم حركته: «علم» تصبح «عِلْم» أو «عَلَم» أو «عَلِمَ». وفي الكلمات الإنجليزية والأسماء، اكتب الكلمة كما تُسمع.',
            '- **احفظها.** تُضاف الكلمة إلى **'.$names['ar']['list'].'**، ويمكنك تعديلها أو حذفها في أي وقت.',
        ]),
        "## ما الذي تضيفه لك\n".implode("\n", [
            '- **الاتساق.** تُطبَّق كل كلمة محفوظة على كل صوت جديد: في الاستوديو وإضافة المتصفح وواجهة المطورين.',
            '- **الدقة.** لأدق نتيجة، شكّل جميع حروف الكلمة.',
            '- **الخصوصية.** كلماتك المحفوظة خاصة بحسابك وحده، ولا تؤثر في أصوات أي مستخدم آخر.',
            '- **بلا تكلفة إضافية.** الميزة متاحة ضمن حسابك.',
        ]),
        'الأصوات التي أنشأتها سابقاً تبقى كما هي تماماً.',
        'للبدء، افتح الاستوديو واختر «'.$names['ar']['button'].'» أعلى النص.',
        "إن كان لديك أي استفسار، يكفي أن ترد على هذه الرسالة وسيسعد فريقنا بمساعدتك.\n\nمع خالص التحية،\nفريق منصة إسمع",
        // Last, so the member has read the whole email before the film: its picture, which opens it.
        '{video:pronunciation}',
    ]),
    'cta_label_en' => 'Open the studio',
    'cta_label_ar' => 'افتح الاستوديو',
    'cta_url_en' => $studio('en'),
    'cta_url_ar' => $studio('ar'),
    'footer_en' => 'You are receiving this because you have a Listen account.',
    'footer_ar' => 'وصلتك هذه الرسالة لأن لديك حساباً في منصة إسمع.',
    'from_name' => 'Listen',
    'from_address' => 'help@listenai.studio',
    'reply_to' => null,
    'internal_notes' => ($open
        ? 'The «النُطق» button is on for everyone.'
        : 'DO NOT SEND YET: the «النُطق» button is not on for everyone (it is "'.$mode.'"). First set Admin → TTS Settings → Members\' pronunciations to "On for everyone", then save this draft again (Server deploy → pron-draft-save) so its name loses "(wait…)".')
        .' Announces members\' own pronunciations to every member. Prepared from the site\'s own names on '.now()->toDateString().'. Nothing has been sent.',
];

echo "== On this site ==\n";
echo '  the button: "'.$names['en']['button'].'" / «'.$names['ar']['button'].'»; the list: "'.$names['en']['list'].'" / «'.$names['ar']['list']."»\n";
echo '  on for: '.($open ? 'everyone' : "\"{$mode}\" (NOT everyone: the email must wait)")."\n";
echo '  button leads to: '.$studio('ar')."\n";
echo '  the video: '.SiteVideos::url('pronunciation', 'ar')."\n";

$renderer = app(NewsletterRenderer::class);
$probe = new Newsletter($content);
echo "\n======== {$content['name']} ========\n";
echo '  to everyone; reaches '.app(NewsletterAudience::class)->count($probe)." people (after the skips)\n";
foreach (['ar', 'en'] as $lang) {
    echo "\n--- {$lang} --- Subject: ".$renderer->subject($probe, $lang)."\n\n";
    echo $renderer->text($probe, $lang, ['preview' => true, 'name_en' => 'Sara', 'name_ar' => 'سارة'], true)."\n";
}
if (! $apply) {
    echo "\nNOTHING SAVED (preview). Run pron-draft-save to save the draft.\n";
    exit(0);
}
// The same draft under either name: saved before the button was on for everyone, or after.
$draft = Newsletter::query()->where('name', 'like', $title.'%')->latest('id')->first();
if ($draft && ($draft->status !== Newsletter::STATUS_DRAFT || (int) $draft->sent_count > 0 || $draft->deliveries()->where('is_test', false)->exists())) {
    echo "\n  LEFT AS IT IS: \"{$draft->name}\" (#{$draft->id}) has started sending.\n";
    exit(0);
}
$draft ? $draft->fill($content)->save() : ($draft = Newsletter::create($content));
echo "\n  SAVED AS A DRAFT: newsletter #{$draft->id}. Nothing was sent.\n  Admin: {$base}/admin/newsletter/{$draft->id}/edit\n";
echo $open ? "\nDone. Nothing was sent.\n" : "\nDone. Nothing was sent. DO NOT SEND IT YET: the button is not on for everyone.\n";
