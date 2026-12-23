<?php

/*
 * For the "Server deploy" workflow's saudi-draft modes: the two emails to Saudi companies (a
 * first email and one follow-up), Arabic first then English, saved in Admin → Newsletter as
 * drafts for the owner to read and send. It never sends anything: no example, no batch, no
 * delivery row. Sending stays in the admin.
 *
 *   "Saudi companies 1, list 2: Saudi voices"  links to the site's own Saudi voice samples, the
 *       Saudi dialects, what can be made with them, and a button to the Saudi page. Each sample's
 *       link opens its page on the site (VoiceShares::shareSample: the speaker, the dialect, a
 *       play button and a button to try Listen), which counts its plays and the accounts made
 *       after it. The first list's email ("Saudi companies 1: Saudi voices", sent) linked to the
 *       audio files themselves and is left as it was sent.
 *   "Saudi companies 2: follow-up"     one short follow-up, asking for a line of their own script.
 *       Left as it is once it has been saved.
 *
 * Only what is true on this site goes in: the samples are the ones the site plays (active, with
 * their audio file here), the counts are the site's own, rounded down, and a tool is listed only
 * when it is open to everyone here. No prices, no trial, no other company's name. The recipients
 * are company addresses published for business enquiries, which the owner pastes in the admin
 * ("Only the addresses I list"); the drafts are saved with none.
 *
 * NL_APPLY=0 prints both emails as text, the samples chosen and what was left out, and changes
 * nothing (a sample with no link yet shows a stand-in address). NL_APPLY=1 makes the samples'
 * links (kept under the first admin; a sample that has one keeps it) and saves the drafts: new
 * ones, or the first email again while it is still a draft with nothing sent. Prints no member data.
 *
 *   ssh user@host 'cd ~/public_html && NL_APPLY=0 php' < scripts/support/newsletter_draft_saudi.php
 */

use App\Models\Newsletter;
use App\Models\User;
use App\Models\VoiceSample;
use App\Services\Newsletter\NewsletterRenderer;
use App\Services\Sharing\VoiceShares;
use App\Support\Agents\AgentAccess;
use App\Support\SeoDialectPages;
use App\Support\StudioFacts;
use App\Support\VideoDubbing;
use App\Support\VoiceCloningAccess;
use App\Support\VoiceDesign;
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
$fail = function (string $why): never {
    echo "STOPPED: {$why}\n";
    exit(1);
};
$base = rtrim((string) config('app.url'), '/');
$safe = function (callable $check): bool {
    try {
        return (bool) $check();
    } catch (Throwable) {
        return false;
    }
};

// What is open to everyone on this site now.
$open = [
    'dubbing' => $safe(fn () => VideoDubbing::audience() === VideoDubbing::AUDIENCE_EVERYONE),
    'cloning' => $safe(fn () => StudioFacts::cloning() && VoiceCloningAccess::audience() === VoiceCloningAccess::AUDIENCE_EVERYONE),
    'design' => $safe(fn () => VoiceDesign::shownOnSite(null)),
    'agents' => $safe(fn () => AgentAccess::openTo(null)),
    'stt' => $safe(fn () => StudioFacts::speechToText()),
];
$dialects = StudioFacts::roundedDown(StudioFacts::arabicDialects());
$countries = StudioFacts::arabicCountries();
$accents = StudioFacts::roundedDown(StudioFacts::englishAccents());
$arVoices = StudioFacts::roundedDown(StudioFacts::arabicVoices());
$allVoices = [
    'en' => $arVoices > 0 ? 'more than '.$arVoices.' Arabic voices' : 'all of our Arabic voices',
    'ar' => $arVoices > 0 ? 'أكثر من '.StudioFacts::arabicCount($arVoices, 'صوت عربي', 'أصوات عربية', 'صوتاً عربياً') : 'كل أصواتنا العربية',
];

// The Saudi dialects the site names, Najdi first, as the Saudi page lists them.
$saudi = SeoDialectPages::accents('saudi');
if (count($saudi) < 2) {
    $fail('the Saudi dialects could not be read.');
}
// "Saudi (Najdi)" → "Najdi"; "Saudi (Faifi, mountains)" → "Faifi" in English, where a list uses commas.
$saudiName = function (array $accent, string $lang): string {
    $name = trim((string) preg_replace('/^.*\((.+)\)\s*$/u', '$1', (string) $accent[$lang]));

    return $lang === 'en' ? trim(explode(',', $name)[0]) : $name;
};
$byCode = [];
foreach ($saudi as $accent) {
    $byCode[strtoupper((string) $accent['code'])] = $accent;
}
$saudiCount = count($saudi);
$names = ['en' => array_map(fn ($a) => $saudiName($a, 'en'), $saudi), 'ar' => array_map(fn ($a) => $saudiName($a, 'ar'), $saudi)];
$joinEn = fn (array $items): string => count($items) > 1 ? implode(', ', array_slice($items, 0, -1)).' and '.end($items) : (string) ($items[0] ?? '');
$joinAr = fn (array $items): string => count($items) > 1 ? implode('، ', array_slice($items, 0, -1)).' و'.end($items) : (string) ($items[0] ?? '');

// The site's own Saudi samples: active, the voices the site plays (hero and dialogues), with
// their audio file on this server. Featured first, one single voice per Saudi dialect and at
// most two dialogues, up to eight in all.
$hasFile = function (?string $path): bool {
    $path = ltrim(trim((string) $path), '/');

    return $path !== '' && (is_file(public_path($path)) || is_file(storage_path('app/public/'.$path)));
};
$samples = VoiceSample::query()->active()->whereIn('category', ['hero', 'dialogue'])->where('provider', 'gemini')
    ->where('language', 'ar')->orderByDesc('is_featured')->ordered()->get()
    ->filter(fn (VoiceSample $s): bool => str_starts_with(strtoupper((string) $s->dialect), 'AR-SA') && $hasFile($s->audio_path));
$picked = [];
$seenDialect = [];
$dialogues = 0;
$leftOut = [];
foreach ($samples as $s) {
    $dialect = strtoupper((string) $s->dialect);
    $isDialogue = $s->category === 'dialogue';
    if (count($picked) >= 8 || ($isDialogue && $dialogues >= 2) || (! $isDialogue && isset($seenDialect[$dialect])) || ! isset($byCode[$dialect])) {
        $leftOut[] = "#{$s->id} {$s->title}";

        continue;
    }
    $isDialogue ? $dialogues++ : $seenDialect[$dialect] = true;
    $picked[] = $s;
}
if (count($picked) < 3) {
    $fail('fewer than three Saudi voice samples with their audio file were found here, so the email would have little to play.');
}
// Each sample's page on the site (the one a member's Share makes), in place of the bare audio file.
// Saving makes the links that are missing; a preview shows a stand-in for those.
$shares = app(VoiceShares::class);
if (! VoiceShares::adminReady()) {
    $fail('the shared voices tables are not on this site yet.');
}
$admin = User::query()->where('is_admin', true)->orderBy('id')->first();
if ($apply && $admin === null) {
    $fail('no admin account to keep the samples\' links under.');
}
$pageOf = [];
$linksMade = 0;
foreach ($picked as $s) {
    $link = $shares->sampleLink($s);
    if ($apply && ($link === null || ! $shares->works($link))) {
        try {
            $made = $shares->shareSample($admin, $s, 'ar');
        } catch (DomainException) {
            $fail("no link could be made for sample #{$s->id} {$s->title}.");
        }
        $link = $made['share'];
        $linksMade += $made['existed'] ? 0 : 1;
    }
    foreach (['ar', 'en'] as $lang) {
        // Written out here, not with VoiceShares::url(): run from the command line that built the
        // address without the slash before the link's own part ("/ar/sAb12..."), which opens nothing.
        $pageOf[$s->id][$lang] = $base.'/'.$lang.'/s/'.($link !== null && $shares->works($link) ? $link->token : 'MadeOnSave');
    }
}
$seconds = fn (VoiceSample $s, string $lang): string => (int) $s->duration_seconds > 0
    ? ($lang === 'ar' ? StudioFacts::arabicCount((int) $s->duration_seconds, 'ثانية', 'ثوانٍ', 'ثانية') : (int) $s->duration_seconds.' seconds')
    : '';
// "- **Najdi**: [Radio ad](https://.../en/s/Ab12Cd34Ef), 17 seconds"; a dialogue says it has two voices.
$sampleLines = function (string $lang) use ($picked, $byCode, $saudiName, $seconds, $pageOf): string {
    return implode("\n", array_map(function (VoiceSample $s) use ($lang, $byCode, $saudiName, $seconds, $pageOf): string {
        $dialect = $saudiName($byCode[strtoupper((string) $s->dialect)], $lang);
        $title = trim((string) ($lang === 'ar' ? ($s->title_ar ?: $s->title) : $s->title));
        $two = $s->category === 'dialogue' ? ($lang === 'ar' ? 'حوار بصوتين، ' : 'two voices, ') : '';
        $length = $seconds($s, $lang);

        return '- **'.$dialect.'**: ['.$title.']('.$pageOf[$s->id][$lang].')'
            .(($two.$length) !== '' ? ($lang === 'ar' ? '، ' : ', ').$two.$length : '');
    }, $picked));
};

$tools = [
    'en' => array_filter([
        '- **Studio**: write in Arabic or English, pick the voice and dialect, and download the audio',
        $open['dubbing'] ? '- **Video dubbing**: every line re-voiced in the dialect or accent you choose, while the music and sound effects stay' : null,
        $open['cloning'] && $open['design'] ? '- **Voice cloning and design**: your spokesperson\'s voice, recorded with their consent, or a new voice you describe in words'
            : ($open['cloning'] ? '- **Voice cloning**: your spokesperson\'s voice, recorded with their consent' : ($open['design'] ? '- **Voice design**: a new voice you describe in words' : null)),
        $open['agents'] ? '- **Voice agents**: answer your customers in their dialect from a button on your website or a link of its own' : null,
        $open['stt'] ? '- **Speech to text**: meetings, interviews and videos written out, with who said what and subtitles' : null,
        '- **Developer API**: Arabic and English speech inside your own apps',
    ]),
    'ar' => array_filter([
        '- **الاستوديو**: اكتبوا النص بالعربية أو الإنجليزية، واختاروا الصوت واللهجة، وحمّلوا الملف الصوتي',
        $open['dubbing'] ? '- **دبلجة الفيديو**: يُعاد أداء كل جملة باللهجة أو اللكنة التي تختارونها، وتبقى الموسيقى والمؤثرات' : null,
        $open['cloning'] && $open['design'] ? '- **استنساخ الصوت وتصميمه**: صوت المتحدث باسمكم بعد تسجيل موافقته، أو صوت جديد تصفونه بالكلمات'
            : ($open['cloning'] ? '- **استنساخ الصوت**: صوت المتحدث باسمكم بعد تسجيل موافقته' : ($open['design'] ? '- **تصميم الصوت**: صوت جديد تصفونه بالكلمات' : null)),
        $open['agents'] ? '- **الوكلاء الصوتيون**: يردّون على عملائكم بلهجتهم من زر في موقعكم أو من رابط خاص' : null,
        $open['stt'] ? '- **تحويل الكلام إلى نص**: الاجتماعات والمقابلات والفيديوهات مكتوبة، مع اسم كل متحدث وملفات الترجمة' : null,
        '- **واجهة المطورين**: لإضافة الكلام العربي والإنجليزي إلى تطبيقاتكم',
    ]),
];

$footer = [
    'en' => 'You are receiving this email from Listen, a service of SoliCode Ltd, because your company publishes this address for business enquiries. We will send one follow-up at most. To stop our emails, click Unsubscribe below or reply with "stop", and we will not write to you again. To reach us, simply reply to this email.',
    'ar' => 'وصلتكم هذه الرسالة من إسمع، وهي خدمة من SoliCode Ltd، لأن شركتكم تنشر هذا العنوان للتواصل التجاري. سنرسل رسالة متابعة واحدة على الأكثر. لإيقاف رسائلنا اضغطوا «إلغاء الاشتراك» أدناه أو ردّوا بكلمة «إيقاف»، ولن نراسلكم بعدها. وللتواصل معنا يكفي الرد على هذه الرسالة.',
];

$common = [
    'status' => Newsletter::STATUS_DRAFT,
    'audience' => Newsletter::AUDIENCE_CUSTOM,
    'plan_id' => null,
    'plan_ids' => [],
    'custom_emails' => null,
    'exclude_blocked' => true,
    'exclude_unsubscribed' => true,
    'exclude_already_sent' => true,
    'skip_phone_accounts' => true,
    'exclude_admins' => true,
    'language' => Newsletter::LANGUAGE_BOTH,
    'bilingual_order' => 'ar_en',
    'from_name' => 'Listen',
    'from_address' => 'help@listenai.studio',
    'reply_to' => null,
];

$lines = fn (array $texts): array => array_map(fn (string $text): array => ['text' => $text], $texts);
$others = $saudiCount - 2;
$othersAr = StudioFacts::arabicCount($others, 'لهجة سعودية أخرى', 'لهجات سعودية أخرى', 'لهجة سعودية أخرى');
$saudiCountAr = StudioFacts::arabicCount($saudiCount, 'لهجة سعودية', 'لهجات سعودية', 'لهجة سعودية');
$pageEn = $base.'/en/arabic-dialects/saudi';
$pageAr = $base.'/ar/arabic-dialects/saudi';

$drafts = [];

$drafts[] = array_merge($common, [
    'name' => 'Saudi companies 1, list 2: Saudi voices',
    'subject_en' => 'Your brand in '.$names['en'][0].', '.$names['en'][1].' and '.$others.' more Saudi dialects',
    'subject_ar' => 'علامتكم التجارية بال'.$names['ar'][0].' وال'.$names['ar'][1].' و'.$othersAr,
    'preheader_en' => 'Hear a '.$names['en'][0].' radio ad, a Saudi podcast and voices from across the Kingdom, each under half a minute.',
    'preheader_ar' => 'اسمعوا إعلاناً إذاعياً '.$names['ar'][0].'اً وبودكاست سعودياً وأصواتاً من مناطق المملكة، كلٌّ منها أقل من نصف دقيقة.',
    'eyebrow_en' => 'Voice samples for teams in Saudi Arabia',
    'eyebrow_ar' => 'عينات صوتية لفرق العمل في السعودية',
    'headline_en' => 'From Riyadh to Jeddah, Abha and Al-Ahsa: your brand in your audience\'s dialect',
    'headline_ar' => 'من الرياض إلى جدة وأبها والأحساء: صوت علامتكم بلهجة جمهوركم',
    'intro_en' => 'We\'re Listen, an Arabic-first AI voice platform. If your company makes ads, social videos, welcome messages or training in Arabic and English, here are Saudi voices to hear for yourself. Each link plays straight away.',
    'intro_ar' => 'نحن فريق إسمع، منصة أصوات بالذكاء الاصطناعي تبدأ بالعربية. إذا كانت شركتكم تُعدّ إعلانات أو محتوى للسوشيال ميديا أو رسائل ترحيب أو دورات تدريبية بالعربية والإنجليزية، فهذه أصوات سعودية لتسمعوها بأنفسكم، وكل رابط يعمل مباشرة.',
    'body_en' => implode("\n\n", [
        "## Hear them for yourself\n".$sampleLines('en'),
        "## Saudi Arabia, in every dialect\n".implode("\n", [
            '- **'.$saudiCount.' Saudi dialects**: '.$joinEn($names['en']),
            '- **Every voice speaks every dialect**: choose from '.$allVoices['en'].', men and women of every age',
            '- **Modern Standard Arabic and English too**: MSA for official and training content, and English in British, American, Indian, Filipino and Arabic accents',
        ]),
        "## What you can make\n".implode("\n", $tools['en']),
        'Ramadan starts in February. If Ramadan content is in your plans, now is a good time to try the voices before production begins.',
        'Need a plan for your team, or more minutes? Reply with how much audio you make each month, and we\'ll answer by email.',
    ]),
    'body_ar' => implode("\n\n", [
        "## اسمعوها بأنفسكم\n".$sampleLines('ar'),
        "## السعودية بكل لهجاتها\n".implode("\n", [
            '- **'.$saudiCountAr.'**: '.$joinAr($names['ar']),
            '- **كل صوت يتحدث كل اللهجات**: اختاروا من '.$allVoices['ar'].'، رجالاً ونساءً ومن كل الأعمار',
            '- **والفصحى والإنجليزية أيضاً**: الفصحى للمحتوى الرسمي والتدريب، والإنجليزية بلكنات بريطانية وأمريكية وهندية وفلبينية وبلكنة عربية',
        ]),
        "## ما الذي تصنعونه بها\n".implode("\n", $tools['ar']),
        'يبدأ رمضان في فبراير. إن كان محتوى رمضان ضمن خطتكم، فهذا وقت مناسب لتجربة الأصوات قبل بدء الإنتاج.',
        'تحتاجون باقة لفريقكم أو دقائق أكثر؟ ردّوا على هذه الرسالة بكمية الصوت التي تنتجونها كل شهر، وسنرد عليكم بالبريد.',
    ]),
    'highlights_en' => $lines(array_filter([
        $dialects.'+ Arabic dialects from '.$countries.' countries, and '.$accents.'+ English accents',
        $open['cloning'] ? 'No voice is cloned without a consent recording' : null,
    ])),
    'highlights_ar' => $lines(array_filter([
        'أكثر من '.$dialects.' لهجة عربية من '.$countries.' دولة، وأكثر من '.$accents.' لكنة إنجليزية',
        $open['cloning'] ? 'لا يُستنسخ أي صوت إلا بتسجيل موافقة صاحبه' : null,
    ])),
    'cta_label_en' => 'Hear every Saudi dialect',
    'cta_label_ar' => 'استمعوا إلى كل اللهجات السعودية',
    'cta_url_en' => $pageEn,
    'cta_url_ar' => $pageAr,
    'footer_en' => $footer['en'],
    'footer_ar' => $footer['ar'],
    'internal_notes' => 'Saudi companies, email 1 of 2. Send Sunday to Tuesday, 09:00 to 11:00 Riyadh time (the Saudi work week is Sunday to Thursday). Recipients: paste the company addresses (published for business enquiries only) under "Only the addresses I list". Add every "stop" / «إيقاف» reply to Newsletter → Unsubscribes. Each sample links to its page on the site (Content → Shared voices → Shared by admins shows its plays): never stop those links or switch those samples off, or the links in the emails stop opening. Prepared from the site\'s figures and samples on '.now()->toDateString().'. Nothing has been sent.',
]);

$drafts[] = array_merge($common, [
    'name' => 'Saudi companies 2: follow-up',
    'subject_en' => 'One line of your script, in a Saudi voice',
    'subject_ar' => 'سطر من نصكم، بصوت سعودي',
    'preheader_en' => 'Send us one line, and we\'ll send it back voiced in the Saudi dialect you choose.',
    'preheader_ar' => 'أرسلوا لنا سطراً واحداً، ونعيده إليكم مسموعاً باللهجة السعودية التي تختارونها.',
    'eyebrow_en' => 'A short follow-up',
    'eyebrow_ar' => 'متابعة قصيرة',
    'headline_en' => 'Hear your own words',
    'headline_ar' => 'اسمعوا كلماتكم أنتم',
    'intro_en' => 'We wrote to you recently with Saudi voice samples. The easiest way to judge them is to hear your own script.',
    'intro_ar' => 'راسلناكم مؤخراً بعينات صوتية سعودية، وأسهل طريقة للحكم عليها أن تسمعوا نصكم أنتم.',
    'body_en' => implode("\n\n", [
        "Reply with one or two lines from an ad, a welcome message or a training video, and tell us the voice you want:\n".implode("\n", [
            '- **'.$names['en'][0].', '.$names['en'][1].' or another Saudi dialect**: in any of our Arabic voices, man or woman',
            '- **Modern Standard Arabic**: for official and training content',
            '- **English**: in a British, Indian or Arabic accent',
        ]),
        'We\'ll reply with the audio file. With Ramadan in February, this is a good moment to try the voices before production starts.',
    ]),
    'body_ar' => implode("\n\n", [
        "ردّوا على هذه الرسالة بسطر أو سطرين من إعلان أو رسالة ترحيب أو فيديو تدريبي، واذكروا الصوت الذي تريدونه:\n".implode("\n", [
            '- **ال'.$names['ar'][0].' أو ال'.$names['ar'][1].' أو أي لهجة سعودية أخرى**: بأي صوت من أصواتنا العربية، رجلاً أو امرأة',
            '- **الفصحى**: للمحتوى الرسمي والتدريب',
            '- **الإنجليزية**: بلكنة بريطانية أو هندية أو بلكنة عربية',
        ]),
        'وسنرد عليكم بالملف الصوتي. ورمضان يبدأ في فبراير، فهذا وقت مناسب لتجربة الأصوات قبل بدء الإنتاج.',
    ]),
    'highlights_en' => $lines(['Just reply to this email; you don\'t need an account']),
    'highlights_ar' => $lines(['يكفي الرد على هذه الرسالة، ولا حاجة إلى إنشاء حساب']),
    'cta_label_en' => 'Hear the Saudi voices',
    'cta_label_ar' => 'استمعوا إلى الأصوات السعودية',
    'cta_url_en' => $pageEn,
    'cta_url_ar' => $pageAr,
    'footer_en' => 'This is the one follow-up we mentioned, and we won\'t write again unless you reply. It comes from Listen, a service of SoliCode Ltd, because your company publishes this address for business enquiries. To stop our emails, click Unsubscribe below or reply with "stop".',
    'footer_ar' => 'هذه رسالة المتابعة الوحيدة التي ذكرناها، ولن نراسلكم بعدها ما لم تردّوا علينا. وصلتكم من إسمع، وهي خدمة من SoliCode Ltd، لأن شركتكم تنشر هذا العنوان للتواصل التجاري. لإيقاف رسائلنا اضغطوا «إلغاء الاشتراك» أدناه أو ردّوا بكلمة «إيقاف».',
    'internal_notes' => 'Saudi companies, email 2 of 2. Send about a week after email 1, Sunday to Tuesday, 09:00 to 11:00 Riyadh time, to the same list minus everyone who replied or asked to stop. Its offer (we voice a line of their script) means making that audio for each reply. Prepared on '.now()->toDateString().'. Nothing has been sent.',
]);

echo "== What this site offers everyone now ==\n";
foreach ($open as $tool => $isOpen) {
    echo '  '.str_pad($tool, 8).($isOpen ? 'open: in the email' : 'not open to everyone: left out')."\n";
}
echo "  counts: {$dialects}+ Arabic dialects from {$countries} countries, {$accents}+ English accents, {$arVoices}+ Arabic voices, {$saudiCount} Saudi dialects\n";
echo '  samples in the email: '.count($picked).' ('.implode(', ', array_map(fn ($s) => "#{$s->id} {$s->dialect} {$s->title}", $picked)).")\n";
echo '  sample pages: '.implode(', ', array_map(fn ($s) => "#{$s->id} ".$pageOf[$s->id]['ar'], $picked)).($apply ? " ({$linksMade} made now)" : '')."\n";
foreach ($pageOf as $id => $pages) {
    foreach ($pages as $lang => $page) {
        if (preg_match('#^https?://[^/]+/'.$lang.'/s/[A-Za-z0-9]{10,16}$#', $page) !== 1) {
            $fail("sample #{$id}'s page address is not one the site opens: {$page}");
        }
    }
}
echo '  samples left out: '.($leftOut === [] ? 'none' : implode(', ', $leftOut))."\n";

$renderer = app(NewsletterRenderer::class);
foreach ($drafts as $content) {
    $draft = Newsletter::query()->where('name', $content['name'])->latest('id')->first();
    $probe = new Newsletter($content);
    echo "\n======== {$content['name']} ========\n";
    foreach (['ar', 'en'] as $lang) {
        echo "--- {$lang} --- Subject: ".$renderer->subject($probe, $lang)."\n\n".$renderer->text($probe, $lang, ['preview' => true], true)."\n\n";
    }
    if (! $apply) {
        continue;
    }
    // The follow-up has no sample links: once saved it is the owner's to edit.
    if ($draft && $content['name'] === 'Saudi companies 2: follow-up') {
        echo "  LEFT AS IT IS: \"{$draft->name}\" (#{$draft->id}) is already saved.\n";

        continue;
    }
    if ($draft && ($draft->status !== Newsletter::STATUS_DRAFT || (int) $draft->sent_count > 0 || $draft->deliveries()->where('is_test', false)->exists())) {
        echo "  LEFT AS IT IS: \"{$draft->name}\" (#{$draft->id}) has started sending.\n";

        continue;
    }
    // A draft saved again keeps the addresses the owner has pasted in.
    if ($draft) {
        unset($content['custom_emails']);
    }
    $draft ? $draft->fill($content)->save() : ($draft = Newsletter::create($content));
    echo "  SAVED AS A DRAFT: newsletter #{$draft->id}. Nothing was sent.\n  Admin: {$base}/admin/newsletter/{$draft->id}/edit\n";
}

echo $apply ? "\nDone. Nothing was sent.\n" : "\nNOTHING SAVED (preview). Run saudi-draft-save to save the drafts.\n";
