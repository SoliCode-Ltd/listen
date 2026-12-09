<?php

namespace App\Support;

use App\Services\Billing\TrialEligibilityService;
use App\Support\Api\ApiDocs;

/**
 * One page for people who look for text to speech in Claude: what they can ask for once Listen
 * is connected, the steps to connect it, what it costs and who can connect. The owner allowed
 * Claude's name on this page (CLAUDE.md, 9 December 2026): in plain text, no mark and no
 * pictures of its screens.
 *
 * The steps are the developers page's own (lang → developers.docs.mcp.claude), so the two pages
 * never disagree; the numbers are read from the studio (StudioFacts) and the plans on sale.
 * The page exists only while the MCP server runs here (AgentDiscovery::mcpAvailable).
 */
final class SeoClaudePage
{
    public const PAGE = 'claude_text_to_speech';

    public const SLUG = 'claude-text-to-speech';

    public const NAME = 'Claude';

    /** The name as Arabic speakers type it, said once beside the Latin one. */
    public const NAME_AR = 'كلود';

    public static function available(): bool
    {
        return AgentDiscovery::mcpAvailable();
    }

    /**
     * Page definitions for SeoHelper::pageDefinitions().
     *
     * @return array<string, array<string, mixed>>
     */
    public static function pageDefinitions(string $robots): array
    {
        $available = self::available();

        return [self::PAGE => [
            // What the admin and the breadcrumb call it: no name in it.
            'label' => 'Text to speech in AI apps',
            'title' => self::title('en'),
            'description' => self::description('en'),
            'robots' => $available ? $robots : 'noindex, follow',
            'path' => '/'.self::SLUG,
            'localized' => true,
            'indexable' => $available,
            'generated' => true,
            'sitemap_priority' => 0.7,
            'sitemap_change_frequency' => 'monthly',
        ]];
    }

    public static function title(string $locale): string
    {
        return $locale === 'ar'
            ? 'تحويل النص إلى كلام في '.self::NAME.' ('.self::NAME_AR.') باللهجات العربية'
            : self::NAME.' Text to Speech: Arabic Dialects and English Voices';
    }

    public static function description(string $locale): string
    {
        $dialects = StudioFacts::arabicDialects();
        $accents = StudioFacts::englishAccents();

        return $locale === 'ar'
            ? 'اربط إسمع بـ '.self::NAME.' واطلب التعليق الصوتي بكلامك العادي: '.$dialects.' لهجة عربية و'.$accents.' لكنة إنجليزية ومشاعر وحوار بين الأصوات. خمس خطوات للربط، ومن دون كتابة أي كود.'
            : 'Connect Listen to '.self::NAME.' and ask for a voice-over in plain words: '.$dialects.' Arabic dialects, '.$accents.' English accents, emotions and dialogue. Five steps to connect, no code.';
    }

    /** What the related-pages link and the AI index call the page: no name in it. */
    public static function linkLabel(string $locale): string
    {
        return $locale === 'ar' ? 'إسمع داخل تطبيقات الذكاء الاصطناعي' : 'Listen inside AI apps';
    }

    /**
     * The page's words and figures.
     *
     * @return array<string, mixed>
     */
    public static function content(string $locale): array
    {
        $ar = $locale === 'ar';
        $name = self::NAME;
        $dialects = StudioFacts::arabicDialects();
        $countries = StudioFacts::arabicCountries();
        $accents = StudioFacts::englishAccents();
        $emotions = StudioFacts::emotions();
        $styles = StudioFacts::styles();
        $environments = StudioFacts::environments();
        $speechToText = StudioFacts::speechToText();
        $dialogue = StudioFacts::dialoguePlans($locale) !== [];
        $perSecond = Credits::PER_SECOND;
        // Who can connect, said beside the button: nobody should sign up and then be refused.
        // The plans are named only while some plan on sale cannot connect.
        $plans = StudioFacts::aiAppPlans($locale);
        $today = match (true) {
            StudioFacts::everyPlanConnectsAiApps() => $ar ? ' واليوم كل الباقات المعروضة تشملها.' : ' Today, every plan on sale includes them.',
            $plans !== [] => $ar ? ' واليوم يشمل ذلك '.StudioFacts::planList($plans, 'ar').'.' : ' Today that is '.StudioFacts::planList($plans, 'en').'.',
            default => '',
        };
        $who = ($ar
            ? 'الربط يتطلب باقة مدفوعة في إسمع أو حزمة أرصدة تشمل الأصوات المميزة، بعد إتمام أول دفعة.'
            : 'Connecting needs a paid Listen plan or credit pack with the premium voices, after its first payment.').$today;

        $examples = array_values(array_filter([
            $ar
                ? ['ask' => 'اقرأ هذا الإعلان باللهجة المصرية وبصوت دافئ.', 'does' => 'يختار '.$name.' صوتاً عربياً ويضبط اللهجة المصرية والنبرة الدافئة، ثم يعطيك رابط التسجيل.']
                : ['ask' => 'Read this ad in Egyptian Arabic, in a warm voice.', 'does' => $name.' picks an Arabic voice, sets the Egyptian dialect and a warm emotion, and gives you the recording\'s link.'],
            ! $dialogue ? null : ($ar
                ? ['ask' => 'حوّل هذا النص إلى حوار بين سارة وعمر باللهجة السعودية.', 'does' => 'لكل متحدث صوته، والحوار كله في تسجيل واحد.']
                : ['ask' => 'Turn this script into a conversation between Sara and Omar, both in Saudi Arabic.', 'does' => 'Each speaker gets a voice of their own, in one recording.']),
            $ar
                ? ['ask' => 'ترجم هذه الفقرة إلى العربية واقرأها باللهجة الكويتية.', 'does' => 'يترجم إسمع النص إلى لغة الصوت ثم يقرؤه باللهجة التي طلبتها.']
                : ['ask' => 'Translate this paragraph into Arabic and read it in the Kuwaiti dialect.', 'does' => 'Listen translates the text into the voice\'s language, then reads it in the dialect you asked for.'],
            $ar
                ? ['ask' => 'أعد قراءته أبطأ قليلاً، وأعطني ملف WAV.', 'does' => 'يغيّر '.$name.' السرعة ونوع الملف ويعطيك رابطاً جديداً.']
                : ['ask' => 'Read it again a little slower, and give me a WAV file.', 'does' => $name.' changes the speed and the file type and gives you a new link.'],
            $environments < 1 ? null : ($ar
                ? ['ask' => 'اجعله كأنه يُذاع من مذياع قديم.', 'does' => 'يضيف إسمع البيئة الصوتية إلى التسجيل كله.']
                : ['ask' => 'Make it sound like an old radio.', 'does' => 'Listen adds the sound environment to the whole recording.']),
            $ar
                ? ['ask' => 'ما الأصوات النسائية المتاحة بالإنجليزية؟', 'does' => 'يعرض '.$name.' الأصوات المناسبة، فتختار منها أو تترك له الاختيار.']
                : ['ask' => 'Which female English voices do you have?', 'does' => $name.' lists the matching voices: choose one, or let it choose.'],
            $ar
                ? ['ask' => 'كم رصيداً بقي لي؟', 'does' => 'يعرض باقتك وما بقي من أرصدتك، قبل أي طلب طويل.']
                : ['ask' => 'How many credits do I have left?', 'does' => 'It shows your plan and the credits you have left, before any long job.'],
            ! $speechToText ? null : ($ar
                ? ['ask' => 'هذا رابط تسجيلي: اكتبه نصاً مع اسم كل متحدث، وأعطني ملف SRT.', 'does' => 'يحوّل إسمع التسجيل إلى نص، ويعطيك ملف الترجمة المصاحبة إن طلبته.']
                : ['ask' => 'Here is a link to my recording: write it out with who said what, and give me an SRT file.', 'does' => 'Listen turns the recording into text, with subtitles if you ask for them.']),
        ]));

        $costs = array_values(array_filter([
            $ar
                ? ['title' => 'أرصدة الاستوديو نفسها', 'body' => 'كل تسجيل يُحتسب من أرصدتك في إسمع بسعر الاستوديو نفسه: '.$perSecond.' رصيداً لكل ثانية من الصوت.']
                : ['title' => 'The same credits as the studio', 'body' => 'Every recording uses your Listen credits at the studio\'s rate: '.$perSecond.' credits for each second of audio.'],
            $ar
                ? ['title' => 'الطلب المرفوض لا يُحتسب', 'body' => 'إذا نفدت أرصدتك أخبرك '.$name.' بذلك ولم يُخصم شيء. أضف أرصدة أو رقِّ باقتك ثم اطلب مجدداً.']
                : ['title' => 'A refused request costs nothing', 'body' => 'If you run out of credits, '.$name.' says so and nothing is charged. Add credits or upgrade, then ask again.'],
            $ar
                ? ['title' => 'كل تسجيل في سجلك', 'body' => 'يظهر كل تسجيل في سجل إسمع. ويعمل رابطه طوال الأيام التي تحتفظ فيها باقتك بسجل الصوت، ويمكنك أن تطلب من '.$name.' رابطاً جديداً متى شئت.']
                : ['title' => 'Every recording in your history', 'body' => 'Each recording appears in your Listen history. Its link works for as many days as your plan keeps audio history, and you can ask '.$name.' for a new link at any time.'],
            $ar
                ? ['title' => 'أنت من يسمح ويفصل', 'body' => 'قبل السماح تقرأ ما سيستطيع '.$name.' فعله. والتطبيقات المرتبطة تظهر في لوحة التحكم ضمن واجهة المطورين، ومنها تفصل أي تطبيق.']
                : ['title' => 'You allow it, and you can disconnect it', 'body' => 'Before you allow it, you read what '.$name.' will be able to do. Connected apps are listed in your dashboard, under Developer API, where you can disconnect them.'],
            ! $speechToText ? null : ($ar
                ? ['title' => 'تحويل الصوت إلى نص', 'body' => 'تحويل تسجيل إلى نص يُحتسب من دقائق تحويل الصوت إلى نص في باقتك، لا من الأرصدة.']
                : ['title' => 'Speech to text', 'body' => 'Turning a recording into text uses your plan\'s speech to text minutes, not your credits.']),
        ]));

        // A trial is spoken of only while one is on offer.
        $trial = match (true) {
            ! app(TrialEligibilityService::class)->enabled() => '',
            $ar => ' ولا يعمل الربط خلال الفترة التجريبية المجانية.',
            default => ' It does not open during a free trial.',
        };

        $faqs = array_values(array_filter([
            [
                'question' => $ar ? 'هل يستطيع '.$name.' تحويل النص إلى كلام؟' : 'Can '.$name.' turn text into speech?',
                'answer' => $ar
                    ? 'ليس وحده: '.$name.' يكتب النص. وعند ربطه بإسمع يرسل كلماتك إلى أصوات إسمع ويعطيك رابط التسجيل، فتستمع إليه أو تحمّله.'
                    : 'Not by itself: '.$name.' writes text. Connected to Listen, it sends your words to Listen\'s voices and gives you a link to the recording, to play or download.',
            ],
            [
                // Whose plan is always said: Listen has no free plan, and nothing here may read as if it had.
                'question' => $ar ? 'هل أحتاج إلى اشتراك مدفوع في '.$name.'؟' : 'Do I need a paid '.$name.' subscription?',
                'answer' => $ar
                    ? 'لا. الربط يعمل في كل باقات '.$name.'، وبدون اشتراك فيه يقبل '.$name.' موصّلاً مخصصاً واحداً. المطلوب باقة مدفوعة في إسمع.'
                    : 'No. Connecting works on every '.$name.' plan; without a '.$name.' subscription, '.$name.' takes one custom connector. What you need is a paid Listen plan.',
            ],
            [
                'question' => $ar ? 'أي باقات إسمع تستطيع الربط؟' : 'Which Listen plans can connect?',
                'answer' => $who.$trial,
            ],
            [
                'question' => $ar ? 'هل أحتاج إلى مفتاح API أو كتابة كود؟' : 'Do I need an API key or any code?',
                'answer' => $ar
                    ? 'لا. تسجّل الدخول بحسابك في إسمع وتضغط «السماح». مفتاح API للتطبيقات التي لا تدعم تسجيل الدخول فقط.'
                    : 'No. You sign in with your Listen account and click Allow. An API key is only for apps that have no sign-in.',
            ],
            [
                'question' => $ar ? 'كم يكلف ذلك؟' : 'What does it cost?',
                'answer' => $ar
                    ? 'لا شيء فوق باقتك في إسمع: كل تسجيل يُحتسب من أرصدتك بسعر الاستوديو نفسه، '.$perSecond.' رصيداً لكل ثانية من الصوت. والطلب المرفوض لا يُخصم عنه شيء.'
                    : 'Nothing on top of your Listen plan: every recording uses your credits at the studio\'s rate, '.$perSecond.' credits for each second of audio. A refused request is not charged.',
            ],
            [
                'question' => $ar ? 'أي اللهجات العربية أستطيع أن أطلب؟' : 'Which Arabic dialects can I ask for?',
                'answer' => $ar
                    ? $dialects.' لهجة عربية من '.$countries.' دولة والفصحى، و'.$accents.' لكنة إنجليزية. اذكر اللهجة باسمها في طلبك، مصرية أو سعودية أو كويتية أو مغربية.'
                    : $dialects.' Arabic dialects from '.$countries.' countries plus Fusha, and '.$accents.' English accents. Name the dialect in your request: Egyptian, Saudi, Kuwaiti or Moroccan.',
            ],
            [
                'question' => $ar ? 'أين أجد تسجيلاتي؟' : 'Where are my recordings?',
                'answer' => $ar
                    ? 'في سجلك في إسمع، مع تسجيلات الاستوديو. ويعمل رابط كل تسجيل طوال الأيام التي تحتفظ فيها باقتك بسجل الصوت.'
                    : 'In your Listen history, beside the ones you make in the studio. Each link works for as many days as your plan keeps audio history.',
            ],
            [
                'question' => $ar ? 'هل يعمل مع تطبيقات ذكاء اصطناعي أخرى؟' : 'Does it work in other AI apps?',
                'answer' => $ar
                    ? 'نعم. أي تطبيق يدعم الموصّلات المخصصة (MCP) يرتبط بالعنوان نفسه. الخطوات العامة في صفحة المطورين.'
                    : 'Yes. Any app that supports custom connectors (MCP) connects with the same address. The general steps are on the developers page.',
            ],
        ]));

        return [
            'h1' => $ar ? 'تحويل النص إلى كلام في '.$name.' بأصوات إسمع' : 'Text to speech in '.$name.', with Listen\'s voices',
            'intro' => $ar
                ? $name.' ('.self::NAME_AR.') يكتب لك النص. اربطه بإسمع فيحوّله إلى صوت أيضاً: اطلب بكلامك العادي إعلاناً باللهجة المصرية أو تعليقاً باللهجة السعودية أو حواراً بين صوتين، فيعطيك رابطاً تستمع منه أو تحمّل الملف.'
                : $name.' writes your script. Connect Listen and it can voice it too: ask in plain words for an Egyptian ad, a Saudi narration or a two-voice dialogue, and it gives you a link to play or download.',
            'cta_primary' => $ar ? 'أنشئ حسابك' : 'Create your account',
            'cta_steps' => $ar ? 'خطوات الربط' : 'See the steps',
            'who' => $who,
            // A count the studio cannot give is left out, never shown as zero.
            'facts' => array_values(array_filter($ar
                ? [[$dialects, 'لهجة عربية'], [$accents, 'لكنة إنجليزية'], [StudioFacts::voices(), 'صوتاً'], [$emotions, 'شعوراً']]
                : [[$dialects, 'Arabic dialects'], [$accents, 'English accents'], [StudioFacts::voices(), 'voices'], [$emotions, 'emotions']],
                fn (array $fact): bool => (int) $fact[0] > 0)),

            'examples_title' => $ar ? 'ماذا تستطيع أن تطلب' : 'What you can ask for',
            'examples_intro' => $ar
                ? 'اطلب كما تطلب من إنسان، فيختار '.$name.' الصوت والإعدادات من كلامك.'
                : 'Say it as you would to a person. '.$name.' picks the voice and the settings from your words.',
            'ask_label' => $ar ? 'تطلب' : 'You ask',
            'examples' => $examples,
            'examples_note' => $ar
                ? 'الحوار والبيئات الصوتية وأنواع الملفات غير MP3 بحسب باقتك في إسمع، كما في الاستوديو.'
                : 'Dialogue, sound environments and file types other than MP3 depend on your Listen plan, as in the studio.',

            'connect_title' => $ar ? 'اربط إسمع في '.$name : 'Connect Listen in '.$name,
            'connect_intro' => (string) __('developers.docs.mcp.claude.body', [], $locale),
            'address_label' => $ar ? 'عنوان إسمع' : 'Listen\'s address',
            'copy' => $ar ? 'نسخ' : 'Copy',
            'copied' => $ar ? 'تم النسخ' : 'Copied',
            'web_title' => (string) __('developers.docs.mcp.claude.web_title', [], $locale),
            'steps' => (array) __('developers.docs.mcp.claude.steps', [], $locale),
            'team' => (string) __('developers.docs.mcp.claude.team', [], $locale),
            'code_title' => (string) __('developers.docs.mcp.claude.code_title', [], $locale),
            'code_body' => $ar
                ? 'شغّل هذا الأمر في Terminal، ثم اكتب `/mcp` في Claude Code واختر `listen` وسجّل الدخول بإسمع في المتصفح الذي يُفتح.'
                : 'Run this command in your terminal. Then type `/mcp` in Claude Code, choose `listen`, and sign in with Listen in the browser that opens.',
            'command' => ApiDocs::claudeCodeCommand(),
            'help' => $ar ? 'إذا لم يعمل شيء، أو للربط بمفتاح API:' : 'If something does not work, or to connect with an API key:',
            'help_link' => $ar ? 'صفحة المطورين' : 'the developers page',

            'cost_title' => $ar ? 'كم يكلف' : 'What it costs',
            'cost_intro' => $ar ? 'لا شيء فوق باقتك في إسمع.' : 'Nothing on top of your Listen plan.',
            'costs' => $costs,

            'voices_title' => $ar ? 'الأصوات التي يستخدمها '.$name : 'The voices '.$name.' gets',
            'voices_intro' => $ar ? 'أصوات استوديو إسمع وخياراته نفسها.' : 'The same voices and options as the Listen studio.',
            'voices' => $ar ? [
                ['title' => $dialects.' لهجة عربية من '.$countries.' دولة، والفصحى', 'body' => 'اذكر اللهجة باسمها، سعودية أو مصرية أو كويتية أو مغربية، فيتحدث بها الصوت.'],
                ['title' => $emotions.' شعوراً و'.$styles.' أسلوب أداء', 'body' => 'اطلب نبرة دافئة أو متحمسة، أو أسلوب إعلان أو بودكاست أو سرد.'],
                ['title' => $accents.' لكنة إنجليزية', 'body' => 'للمحتوى الذي يجمع العربية والإنجليزية في حساب واحد.'],
            ] : [
                ['title' => $dialects.' Arabic dialects from '.$countries.' countries, plus Fusha', 'body' => 'Name the dialect, Saudi, Egyptian, Kuwaiti or Moroccan, and the voice speaks it.'],
                ['title' => $emotions.' emotions and '.$styles.' performance styles', 'body' => 'Ask for a warm or an excited voice, or the delivery of an ad, a podcast or a narration.'],
                ['title' => $accents.' English accents', 'body' => 'For work that mixes Arabic and English in one account.'],
            ],

            'faq_title' => $ar ? 'الأسئلة الشائعة' : 'Frequently asked questions',
            'faqs' => $faqs,

            'cta_title' => $ar ? 'ابدأ بطلب واحد' : 'Start with one request',
            'cta_body' => $ar
                ? 'أنشئ حسابك، واختر باقة تشمل الأصوات المميزة، واربط إسمع في '.$name.'، ثم اطلب أول تسجيل.'
                : 'Create your account, choose a plan with the premium voices, connect Listen in '.$name.', and ask for your first recording.',
            'independent' => $ar
                ? $name.' منتج لشركة أخرى. إسمع مستقل عنها وغير تابع لها.'
                : $name.' is another company\'s product. Listen is independent and is not affiliated with it.',
        ];
    }
}
