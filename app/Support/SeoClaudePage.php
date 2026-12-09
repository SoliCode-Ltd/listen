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
 * never disagree; the numbers are read from the studio (StudioFacts) and the plans on sale,
 * and what each plan gives from the code that applies it (AiAppPlans). Nothing is a written
 * figure: a plan or a catalogue edited in the admin changes the page by itself.
 * The page exists only while the MCP server runs here (AgentDiscovery::mcpAvailable).
 */
final class SeoClaudePage
{
    public const PAGE = 'claude_text_to_speech';

    public const SLUG = 'claude-text-to-speech';

    public const NAME = 'Claude';

    /** The name as Arabic speakers type it, said once beside the Latin one. */
    public const NAME_AR = 'كلود';

    /**
     * What a dearer plan adds on a row, as a sentence lists it, most telling first: English
     * and Arabic for an option the cheaper plans do not have, then English and Arabic for a
     * row every plan has and a dearer one has more of. Credits are the minutes, said once.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    private const ADDS = [
        AiAppPlans::MINUTES => ['more minutes of audio a month', 'دقائق صوت أكثر في الشهر', 'more minutes of audio a month', 'دقائق صوت أكثر في الشهر'],
        AiAppPlans::MAX_TEXT => ['longer texts in one request', 'نصوصاً أطول في الطلب الواحد', 'longer texts in one request', 'نصوصاً أطول في الطلب الواحد'],
        AiAppPlans::FORMATS => ['more file types', 'أنواع ملفات أكثر', 'more file types', 'أنواع ملفات أكثر'],
        AiAppPlans::DIALOGUE => ['dialogue between voices', 'الحوار بين الأصوات', 'dialogue between voices', 'الحوار بين الأصوات'],
        AiAppPlans::ENVIRONMENTS => ['sound environments', 'البيئات الصوتية', 'sound environments', 'البيئات الصوتية'],
        AiAppPlans::DIRECTION => ['your own direction for the delivery', 'توجيهك الخاص للأداء', 'your own direction for the delivery', 'توجيهك الخاص للأداء'],
        AiAppPlans::CLONED => ['your cloned voices', 'أصواتك المستنسخة', 'more cloned voices', 'أصواتاً مستنسخة أكثر'],
        AiAppPlans::HISTORY => ['a longer audio history', 'سجل صوت لمدة أطول', 'a longer audio history', 'سجل صوت لمدة أطول'],
        AiAppPlans::SPEECH_TO_TEXT => ['speech to text', 'تحويل الصوت إلى نص', 'more speech to text minutes', 'دقائق أكثر لتحويل الصوت إلى نص'],
        AiAppPlans::MONTHLY => ['more recordings a month', 'تسجيلات أكثر في الشهر', 'more recordings a month', 'تسجيلات أكثر في الشهر'],
        AiAppPlans::DAILY => ['more recordings a day', 'تسجيلات أكثر في اليوم', 'more recordings a day', 'تسجيلات أكثر في اليوم'],
    ];

    /** How many of them one sentence names before "and more". */
    private const ADDS_SAID = 6;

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
        $dialogue = AiAppPlans::plansWith(AiAppPlans::DIALOGUE, $locale) !== [];
        // As many steps as the developers page lists.
        $steps = count((array) __('developers.docs.mcp.claude.steps', [], $locale));

        return $locale === 'ar'
            ? 'اربط إسمع بـ '.self::NAME.' واطلب التعليق الصوتي بكلامك العادي: '.StudioFacts::arabicCount($dialects, 'لهجة عربية', 'لهجات عربية', 'لهجة عربية').' و'.StudioFacts::arabicCount($accents, 'لكنة إنجليزية', 'لكنات إنجليزية', 'لكنة إنجليزية').($dialogue ? ' ومشاعر وحوار بين الأصوات' : ' ومشاعر وأساليب أداء').'. '.StudioFacts::arabicCount($steps, 'خطوة', 'خطوات', 'خطوة').' للربط، ومن دون كتابة أي كود.'
            : 'Connect Listen to '.self::NAME.' and ask for a voice-over in plain words: '.$dialects.' Arabic dialects, '.$accents.' English accents, '.($dialogue ? 'emotions and dialogue' : 'emotions and styles').'. '.$steps.' steps to connect, no code.';
    }

    /** The Arabic noun alone, in the form its number asks for (StudioFacts::arabicCount). */
    private static function noun(int $count, string $singular, string $plural, string $accusative): string
    {
        return substr(StudioFacts::arabicCount($count, $singular, $plural, $accusative), strlen($count.' '));
    }

    /**
     * "a, b and c".
     *
     * @param  array<int, string>  $items
     */
    private static function listed(array $items): string
    {
        $last = array_pop($items);

        return $items === [] ? (string) $last : implode(', ', $items).' and '.$last;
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
        $perSecond = Credits::PER_SECOND;
        // What each plan that connects gives, from the code that applies it (AiAppPlans).
        $table = AiAppPlans::table($locale);
        $planCount = count($table['plans']);
        $dialogue = AiAppPlans::plansWith(AiAppPlans::DIALOGUE, $locale) !== [];
        $environment = $environments > 0 && isset(AudioEffects::ALL['radio']) && AiAppPlans::plansWith(AiAppPlans::ENVIRONMENTS, $locale) !== [];
        $format = AiAppPlans::otherFormat();
        $dialogueMax = AiAppPlans::dialogueMaxText();
        // A request only some plans answer says which, beside it; one every plan answers says nothing.
        $only = function (string $key, ?string $with = null) use ($planCount, $ar, $locale): ?string {
            $names = AiAppPlans::plansWith($key, $locale, $with);
            if ($names === [] || count($names) >= $planCount) {
                return null;
            }
            // Every plan from one up, as plans mostly go: "From the Pro plan up".
            $from = count($names) > 1 ? AiAppPlans::from($key, $locale, $with) : null;
            if ($from !== null) {
                return $ar ? 'من باقة '.$from.' فما فوق' : 'From the '.$from.' plan up';
            }

            return $ar ? 'في '.StudioFacts::planList($names, 'ar') : 'On '.StudioFacts::planList($names, 'en');
        };
        // What a dearer plan adds: only the rows on which no dearer plan gives less, the first few by name.
        $adds = [];
        $growing = AiAppPlans::growing();
        foreach (self::ADDS as $key => $words) {
            if (isset($growing[$key])) {
                $adds[] = $words[($growing[$key]['every'] ? 2 : 0) + ($ar ? 1 : 0)];
            }
        }
        $adds = array_values(array_unique($adds));
        $more = count($adds) > self::ADDS_SAID;
        $adds = array_slice($adds, 0, self::ADDS_SAID);
        $differs = array_filter($table['rows'], fn (array $row): bool => $row['differs']) !== [];
        $same = $ar ? 'كل الباقات التي تستطيع الربط تستخدم الأصوات واللهجات والمشاعر نفسها.' : 'Every plan that connects uses the same voices, dialects and emotions.';
        $plansIntro = $same.match (true) {
            $planCount < 2 => '',
            $adds !== [] => $ar
                ? ' والباقة الأعلى تضيف: '.implode('، و', $adds).($more ? '، وغير ذلك' : '').'.'
                : ' A higher plan adds: '.($more ? implode(', ', $adds).' and more' : self::listed($adds)).'.',
            $differs => $ar ? ' وتختلف الباقات في ما يعرضه هذا الجدول.' : ' The plans differ in what this table lists.',
            default => $ar ? ' واليوم تعطي كلها الشيء نفسه في '.$name.'.' : ' Today they all give the same in '.$name.'.',
        };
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
                : ['ask' => 'Turn this script into a conversation between Sara and Omar, both in Saudi Arabic.', 'does' => 'Each speaker gets a voice of their own, in one recording.'])
                + ['only' => $only(AiAppPlans::DIALOGUE)],
            $ar
                ? ['ask' => 'ترجم هذه الفقرة إلى العربية واقرأها باللهجة الكويتية.', 'does' => 'يترجم إسمع النص إلى لغة الصوت ثم يقرؤه باللهجة التي طلبتها.']
                : ['ask' => 'Translate this paragraph into Arabic and read it in the Kuwaiti dialect.', 'does' => 'Listen translates the text into the voice\'s language, then reads it in the dialect you asked for.'],
            // A file type besides MP3 is asked for only while a plan that connects gives one.
            $format === null
                ? ($ar
                    ? ['ask' => 'أعد قراءته أبطأ قليلاً.', 'does' => 'يغيّر '.$name.' السرعة ويعطيك رابطاً جديداً.']
                    : ['ask' => 'Read it again a little slower.', 'does' => $name.' changes the speed and gives you a new link.'])
                : ($ar
                    ? ['ask' => 'أعد قراءته أبطأ قليلاً، وأعطني الملف بصيغة '.$format.'.', 'does' => 'يغيّر '.$name.' السرعة ونوع الملف ويعطيك رابطاً جديداً.']
                    : ['ask' => 'Read it again a little slower, and give it to me as '.$format.'.', 'does' => $name.' changes the speed and the file type and gives you a new link.'])
                    + ['only' => $only(AiAppPlans::FORMATS, $format)],
            ! $environment ? null : ($ar
                ? ['ask' => 'اجعله كأنه يُذاع من مذياع قديم.', 'does' => 'يضيف إسمع البيئة الصوتية إلى التسجيل كله.']
                : ['ask' => 'Make it sound like an old radio.', 'does' => 'Listen adds the sound environment to the whole recording.'])
                + ['only' => $only(AiAppPlans::ENVIRONMENTS)],
            $ar
                ? ['ask' => 'ما الأصوات النسائية المتاحة بالإنجليزية؟', 'does' => 'يعرض '.$name.' الأصوات المناسبة، فتختار منها أو تترك له الاختيار.']
                : ['ask' => 'Which female English voices do you have?', 'does' => $name.' lists the matching voices: choose one, or let it choose.'],
            $ar
                ? ['ask' => 'كم رصيداً بقي لي؟', 'does' => 'يعرض باقتك وما بقي من أرصدتك، قبل أي طلب طويل.']
                : ['ask' => 'How many credits do I have left?', 'does' => 'It shows your plan and the credits you have left, before any long job.'],
            ! $speechToText ? null : ($ar
                ? ['ask' => 'هذا رابط تسجيلي: اكتبه نصاً مع اسم كل متحدث، وأعطني ملف SRT.', 'does' => 'يحوّل إسمع التسجيل إلى نص، ويعطيك ملف الترجمة المصاحبة إن طلبته.']
                : ['ask' => 'Here is a link to my recording: write it out with who said what, and give me an SRT file.', 'does' => 'Listen turns the recording into text, with subtitles if you ask for them.'])
                + ['only' => $only(AiAppPlans::SPEECH_TO_TEXT)],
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
            $planCount < 2 ? null : [
                'question' => $ar ? 'هل تعطي الباقة الأعلى في إسمع أكثر داخل '.$name.'؟' : 'Does a higher Listen plan give more in '.$name.'?',
                'answer' => match (true) {
                    $adds !== [] => ($ar ? 'نعم. ' : 'Yes. ').$plansIntro,
                    $differs => $plansIntro,
                    default => ($ar ? 'لا. ' : 'No. ').$plansIntro,
                },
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
                    ? StudioFacts::arabicCount($dialects, 'لهجة عربية', 'لهجات عربية', 'لهجة عربية').' من '.StudioFacts::arabicCount($countries, 'دولة', 'دول', 'دولة').' والفصحى، و'.StudioFacts::arabicCount($accents, 'لكنة إنجليزية', 'لكنات إنجليزية', 'لكنة إنجليزية').'. اذكر اللهجة باسمها في طلبك، مصرية أو سعودية أو كويتية أو مغربية.'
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
                ? $name.' ('.self::NAME_AR.') يكتب لك النص. اربطه بإسمع فيحوّله إلى صوت أيضاً: اطلب بكلامك العادي إعلاناً باللهجة المصرية أو تعليقاً باللهجة السعودية'.($dialogue ? ' أو حواراً بين صوتين' : '').'، فيعطيك رابطاً تستمع منه أو تحمّل الملف.'
                : $name.' writes your script. Connect Listen and it can voice it too: ask in plain words for '.($dialogue ? 'an Egyptian ad, a Saudi narration or a two-voice dialogue' : 'an Egyptian ad or a Saudi narration').', and it gives you a link to play or download.',
            'cta_primary' => $ar ? 'أنشئ حسابك' : 'Create your account',
            'cta_steps' => $ar ? 'خطوات الربط' : 'See the steps',
            'who' => $who,
            // A count the studio cannot give is left out, never shown as zero.
            'facts' => array_values(array_filter($ar
                ? [
                    [$dialects, self::noun($dialects, 'لهجة عربية', 'لهجات عربية', 'لهجة عربية')],
                    [$accents, self::noun($accents, 'لكنة إنجليزية', 'لكنات إنجليزية', 'لكنة إنجليزية')],
                    [StudioFacts::voices(), self::noun(StudioFacts::voices(), 'صوت', 'أصوات', 'صوتاً')],
                    [$emotions, self::noun($emotions, 'شعور', 'مشاعر', 'شعوراً')],
                ]
                : [[$dialects, 'Arabic dialects'], [$accents, 'English accents'], [StudioFacts::voices(), 'voices'], [$emotions, 'emotions']],
                fn (array $fact): bool => (int) $fact[0] > 0)),

            'examples_title' => $ar ? 'ماذا تستطيع أن تطلب' : 'What you can ask for',
            'examples_intro' => $ar
                ? 'اطلب كما تطلب من إنسان، فيختار '.$name.' الصوت والإعدادات من كلامك.'
                : 'Say it as you would to a person. '.$name.' picks the voice and the settings from your words.',
            'ask_label' => $ar ? 'تطلب' : 'You ask',
            'examples' => $examples,
            // Said only while some request above is answered on some plans and not on others.
            'examples_note' => array_filter($examples, fn (array $example): bool => ($example['only'] ?? null) !== null) === [] ? null : ($ar
                ? 'بعض الطلبات تحتاج إلى باقة تشملها، كما يبيّن الجدول التالي.'
                : 'Some requests need a plan that includes them, as the next table shows.'),

            // Shown while a plan that connects is on sale. No prices: they follow the visitor's country.
            'plans' => $planCount < 1 || $table['rows'] === [] ? null : [
                'title' => $ar ? 'ماذا تعطيك كل باقة من إسمع في '.$name : 'What each Listen plan gives you in '.$name,
                'intro' => $plansIntro,
                'corner' => $ar ? 'ما تحصل عليه' : 'What you get',
                'names' => $table['plans'],
                'rows' => $table['rows'],
                'none' => $ar ? 'غير مشمول' : 'Not included',
                // A dialogue's own limit, lower than the row above it says for one voice.
                'dialogue' => match (true) {
                    $dialogueMax === null => null,
                    $dialogueMax[0] === $dialogueMax[1] => $ar
                        ? 'الحوار بين الأصوات يقبل حتى '.number_format($dialogueMax[1]).' حرف في الطلب الواحد.'
                        : 'A dialogue between voices takes up to '.number_format($dialogueMax[1]).' characters in one request.',
                    default => $ar
                        ? 'الحوار بين الأصوات يقبل من '.number_format($dialogueMax[0]).' إلى '.number_format($dialogueMax[1]).' حرف في الطلب الواحد، بحسب الباقة.'
                        : 'A dialogue between voices takes up to '.number_format($dialogueMax[0]).' to '.number_format($dialogueMax[1]).' characters in one request, by plan.',
                },
                // On a phone the dearer plans wait to the side.
                'swipe' => $ar ? 'اسحب الجدول جانباً لترى كل الباقات.' : 'Swipe the table sideways to see every plan.',
                'note' => $ar ? 'هذا الجدول يُقرأ من الباقات كما هي الآن. الأسعار وحزم الأرصدة في' : 'This table is read from the plans as they are now. Prices and credit packs are on',
                'link' => $ar ? 'صفحة الأسعار' : 'the pricing page',
            ],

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
                ['title' => StudioFacts::arabicCount($dialects, 'لهجة عربية', 'لهجات عربية', 'لهجة عربية').' من '.StudioFacts::arabicCount($countries, 'دولة', 'دول', 'دولة').'، والفصحى', 'body' => 'اذكر اللهجة باسمها، سعودية أو مصرية أو كويتية أو مغربية، فيتحدث بها الصوت.'],
                ['title' => StudioFacts::arabicCount($emotions, 'شعور', 'مشاعر', 'شعوراً').' و'.StudioFacts::arabicCount($styles, 'أسلوب أداء', 'أساليب أداء', 'أسلوب أداء'), 'body' => 'اطلب نبرة دافئة أو متحمسة، أو أسلوب إعلان أو بودكاست أو سرد.'],
                ['title' => StudioFacts::arabicCount($accents, 'لكنة إنجليزية', 'لكنات إنجليزية', 'لكنة إنجليزية'), 'body' => 'للمحتوى الذي يجمع العربية والإنجليزية في حساب واحد.'],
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
