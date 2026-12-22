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
 * What it says is the panel's own: the name of the button, of its list and the number of words a
 * member can keep are read from the site when it runs. NL_APPLY=0 prints them, who the email would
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
use Illuminate\Contracts\Console\Kernel;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$fail = function (string $why): never {
    echo "STOPPED: {$why}\n";
    exit(1);
};
$apply = getenv('NL_APPLY') === '1';

if (! class_exists(Pronunciations::class) || ! defined(Pronunciations::class.'::ON')) {
    $fail('this site has no members\' pronunciations yet.');
}
$base = rtrim((string) config('app.url'), '/');
$limit = (int) Pronunciations::LIMIT;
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
if ($limit < 1) {
    $fail('the number of words a member can keep could not be read.');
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
    'subject_en' => 'New in Listen: show it once how a word is said',
    'subject_ar' => 'جديد في إسمع: حدّد نطق الكلمة مرة واحدة',
    'preheader_en' => 'Mark a word\'s vowels, or write it the way it sounds. Every new voice you make uses it.',
    'preheader_ar' => 'شكّل الكلمة أو اكتبها كما تُسمع، وتُستخدم في كل صوت جديد تنشئه.',
    'eyebrow_en' => 'New',
    'eyebrow_ar' => 'جديد',
    'headline_en' => 'Your words, said your way',
    'headline_ar' => 'كلماتك، بنطقك أنت',
    'intro_en' => 'Names, brands and words with more than one reading no longer need fixing in every text. Open **'.$names['en']['button'].'** in the studio, show Listen once how a word is said, and every new voice you make uses it.',
    'intro_ar' => 'الأسماء والعلامات التجارية والكلمات التي لها أكثر من قراءة لم تعد تحتاج إلى تصحيح في كل نص. افتح «'.$names['ar']['button'].'» في الاستوديو، وحدّد مرة واحدة كيف تُقال الكلمة، وتُستخدم في كل صوت جديد تنشئه.',
    'highlights_en' => [],
    'highlights_ar' => [],
    'body_en' => implode("\n\n", [
        "## How it works\n".implode("\n", [
            '- **Pick the word.** Tap it in your text, or type it.',
            '- **Show how it is said.** In Arabic, tap a letter and choose its vowel mark: «علم» becomes «عِلْم», «عَلَم» or «عَلِمَ». In English, or for a name, write it the way it sounds.',
            '- **Save it.** It joins **'.$names['en']['list'].'**, where you can change or remove it at any time.',
        ]),
        "## Good to know\n".implode("\n", [
            '- For the most exact result, mark every letter of the word.',
            '- Your saved words are used in every new voice: in the studio, the browser extension and the developer API.',
            '- Saving is free, and you can keep up to '.$limit.' words.',
            '- Your words are yours alone: they never change how a word is said for anyone else.',
            '- Voices you already made stay as they are.',
        ]),
        "If you have any questions, just reply to this email. We are happy to help.\n\nBest regards,\nThe Listen team",
    ]),
    'body_ar' => implode("\n\n", [
        "## كيف تعمل\n".implode("\n", [
            '- **اختر الكلمة.** اضغط عليها في نصّك، أو اكتبها.',
            '- **حدّد نطقها.** في العربية، اضغط على الحرف واختر حركته: «علم» تصبح «عِلْم» أو «عَلَم» أو «عَلِمَ». وفي الإنجليزية أو في الأسماء، اكتبها كما تُسمع.',
            '- **احفظها.** تنضم إلى **'.$names['ar']['list'].'**، ويمكنك تعديلها أو حذفها في أي وقت.',
        ]),
        "## من المفيد أن تعرف\n".implode("\n", [
            '- لأدق نتيجة، شكّل كل حروف الكلمة.',
            '- كلماتك المحفوظة تُستخدم في كل صوت جديد: في الاستوديو وإضافة المتصفح وواجهة المطورين.',
            '- الحفظ مجاني، ويمكنك حفظ حتى '.$limit.' كلمة.',
            '- كلماتك لك وحدك: لا تغيّر نطق أي كلمة عند غيرك.',
            '- أصواتك السابقة تبقى كما هي.',
        ]),
        "إن كان لديك أي سؤال، يكفي أن ترد على هذه الرسالة، ويسعدنا مساعدتك.\n\nمع أطيب التحيات،\nفريق منصة إسمع",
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
        ? 'The «النطق» button is on for everyone.'
        : 'DO NOT SEND YET: the «النطق» button is not on for everyone (it is "'.$mode.'"). First set Admin → TTS Settings → Members\' pronunciations to "On for everyone", then save this draft again (Server deploy → pron-draft-save) so its name loses "(wait…)".')
        .' Announces members\' own pronunciations to every member. Prepared from the site\'s own names and figures on '.now()->toDateString().'. Nothing has been sent.',
];

echo "== On this site ==\n";
echo '  the button: "'.$names['en']['button'].'" / «'.$names['ar']['button'].'»; the list: "'.$names['en']['list'].'" / «'.$names['ar']['list']."»; words a member can keep: {$limit}\n";
echo '  on for: '.($open ? 'everyone' : "\"{$mode}\" (NOT everyone: the email must wait)")."\n";
echo '  button leads to: '.$studio('ar')."\n";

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
