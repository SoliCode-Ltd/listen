<?php

namespace App\Support;

/**
 * Guides (/guides and /guides/{slug}): how-to articles for people searching how to make a
 * voice-over, in Arabic and English. Unlike the search landing pages they read as an article:
 * numbered steps with the studio's own labels, advice on writing the script, real recordings
 * and a short FAQ.
 *
 * Every figure is the studio's own (StudioFacts), every button and field is named from the
 * studio's translations (so a guide never drifts from the screen), and a feature a plan on
 * sale does not have is left out. No price, no plan to buy and no other company is named.
 */
class SeoGuides
{
    public const HUB_PAGE = 'guides';

    /**
     * Each guide: its address, the day it was published and last revised, the recordings it
     * plays (HomeController::seoSamples) and the dialect page it belongs with, if any.
     *
     * `shots` names the folder of its screens (public/images/guides/{shots}/): the studio set
     * the way the guide's own script is spoken.
     *
     * @var array<string, array{published: string, updated: string, samples: array{0: string, 1?: array<string, mixed>}, shots: string, dialect?: string}>
     */
    public const PAGES = [
        'ai-voice-over-guide' => ['published' => '2026-12-06', 'updated' => '2026-12-24', 'samples' => ['emotions'], 'shots' => 'general'],
        'egyptian-arabic-voice-over' => ['published' => '2026-12-06', 'updated' => '2026-12-06', 'samples' => ['codes'], 'shots' => 'egyptian', 'dialect' => 'egyptian'],
        'saudi-arabic-voice-over' => ['published' => '2026-12-06', 'updated' => '2026-12-06', 'samples' => ['codes'], 'shots' => 'saudi', 'dialect' => 'saudi'],
        'moroccan-darija-voice-over' => ['published' => '2026-12-06', 'updated' => '2026-12-06', 'samples' => ['codes'], 'shots' => 'moroccan', 'dialect' => 'moroccan'],
    ];

    /** @return array<int, string> */
    public static function slugs(): array
    {
        return array_keys(self::PAGES);
    }

    public static function exists(string $slug): bool
    {
        return isset(self::PAGES[$slug]);
    }

    public static function pageKey(string $slug): string
    {
        return 'guide_'.str_replace('-', '_', $slug);
    }

    public static function slugForPageKey(string $page): ?string
    {
        if (! str_starts_with($page, 'guide_')) {
            return null;
        }
        $slug = str_replace('_', '-', substr($page, 6));

        return isset(self::PAGES[$slug]) ? $slug : null;
    }

    /**
     * Page definitions for SeoHelper::pageDefinitions(): the list of guides and each guide.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function pageDefinitions(string $robots): array
    {
        $definitions = [
            self::HUB_PAGE => [
                'label' => 'Guides',
                'title' => self::hubTitle('en'),
                'description' => self::hubDescription('en'),
                'robots' => $robots,
                'path' => '/guides',
                'localized' => true,
                'indexable' => true,
                'generated' => true,
                'sitemap_priority' => 0.7,
                'sitemap_change_frequency' => 'weekly',
            ],
        ];
        foreach (self::slugs() as $slug) {
            $definitions[self::pageKey($slug)] = [
                'label' => self::title($slug, 'en'),
                'title' => self::title($slug, 'en'),
                'description' => self::description($slug, 'en'),
                'robots' => $robots,
                'path' => '/guides/'.$slug,
                'localized' => true,
                'indexable' => true,
                'generated' => true,
                'sitemap_priority' => 0.75,
                'sitemap_change_frequency' => 'monthly',
            ];
        }

        return $definitions;
    }

    public static function hubTitle(string $locale): string
    {
        return $locale === 'ar' ? 'أدلة التعليق الصوتي بالذكاء الاصطناعي' : 'Guides to AI Voice-Overs in Arabic and English';
    }

    public static function hubDescription(string $locale): string
    {
        return $locale === 'ar'
            ? 'أدلة عملية خطوة بخطوة: كيف تكتب النص، وتختار اللهجة والصوت، وتضبط الأداء، وتحصل على تعليق صوتي جاهز للنشر.'
            : 'Practical step-by-step guides: how to write the script, choose the dialect and the voice, direct the performance and get a voice-over ready to publish.';
    }

    public static function title(string $slug, string $locale): string
    {
        $ar = $locale === 'ar';

        return match ($slug) {
            'ai-voice-over-guide' => $ar
                ? 'التعليق الصوتي بالذكاء الاصطناعي: من النص إلى الملف الجاهز'
                : 'AI Voice-Over Guide: From Script to Finished Audio',
            'egyptian-arabic-voice-over' => $ar
                ? 'كيف تصنع تعليقاً صوتياً باللهجة المصرية بالذكاء الاصطناعي'
                : 'How to Make an Egyptian Arabic Voice-Over with AI',
            'saudi-arabic-voice-over' => $ar
                ? 'كيف تصنع تعليقاً صوتياً باللهجة السعودية بالذكاء الاصطناعي'
                : 'How to Make a Saudi Arabic Voice-Over with AI',
            'moroccan-darija-voice-over' => $ar
                ? 'تعليق صوتي بالدارجة المغربية بالذكاء الاصطناعي خطوة بخطوة'
                : 'How to Make a Moroccan Darija Voice-Over with AI',
            default => '',
        };
    }

    public static function description(string $slug, string $locale): string
    {
        $ar = $locale === 'ar';

        return match ($slug) {
            'ai-voice-over-guide' => $ar
                ? 'دليل عملي للتعليق الصوتي بالذكاء الاصطناعي: كيف تكتب نصاً يُسمع جيداً، وتختار اللهجة والصوت، وتضبط الأداء والمشاعر، ثم تنزّل الملف.'
                : 'A practical guide to AI voice-overs: write a script that sounds right, choose the dialect and the voice, direct the performance and emotion, then download the file.',
            'egyptian-arabic-voice-over' => $ar
                ? 'خطوات عملية لتعليق صوتي باللهجة المصرية: اختيار اللكنة والصوت، وكتابة النص كما يُنطق، وضبط الأداء، مع عينات حقيقية تسمعها.'
                : 'Step by step: choose the Egyptian accent and the voice, write the script the way it is spoken, direct the delivery, and hear real samples.',
            'saudi-arabic-voice-over' => $ar
                ? 'خطوات عملية لتعليق صوتي باللهجة السعودية: نجدي أو حجازي أو غيرهما، وكتابة النص كما يُنطق، وضبط الأداء، مع عينات حقيقية تسمعها.'
                : 'Step by step: choose Najdi, Hejazi or another Saudi accent, write the script the way Saudis say it, direct the delivery, and hear real samples.',
            'moroccan-darija-voice-over' => $ar
                ? 'خطوات عملية لتعليق صوتي بالدارجة المغربية: اختيار اللكنة والصوت، وكتابة النص بالدارجة كما تُنطق، وضبط الأداء، مع عينات حقيقية.'
                : 'Step by step: choose the Moroccan accent and the voice, write the script in Darija the way it is spoken, direct the delivery, and hear real samples.',
            default => '',
        };
    }

    /** One line about the guide, for the list of guides. */
    public static function summary(string $slug, string $locale): string
    {
        $ar = $locale === 'ar';

        return match ($slug) {
            'ai-voice-over-guide' => $ar
                ? 'من أول سطر في النص إلى ملف جاهز للنشر: الكتابة، واللهجة، والصوت، والأداء.'
                : 'From the first line of the script to a file ready to publish: writing, dialect, voice and delivery.',
            'egyptian-arabic-voice-over' => $ar
                ? 'اختيار اللكنة المصرية المناسبة، وكتابة النص بالعامية، وضبط الأداء.'
                : 'Choosing the right Egyptian accent, writing in the dialect, and directing the delivery.',
            'saudi-arabic-voice-over' => $ar
                ? 'نجدي أم حجازي أم شرقاوي، وكتابة النص بكلمات اللهجة، وضبط الأداء.'
                : 'Najdi, Hejazi or Eastern, writing in the dialect\'s own words, and directing the delivery.',
            'moroccan-darija-voice-over' => $ar
                ? 'اختيار اللكنة المغربية، وكتابة النص بالدارجة لا بالفصحى، وضبط الأداء.'
                : 'Choosing the Moroccan accent, writing in Darija rather than Fusha, and directing the delivery.',
            default => '',
        };
    }

    /**
     * The guides, for the list and for "more guides" links.
     *
     * @return array<int, array{slug: string, label: string, summary: string}>
     */
    public static function links(string $locale): array
    {
        return array_map(fn (string $slug): array => [
            'slug' => $slug,
            'label' => self::title($slug, $locale),
            'summary' => self::summary($slug, $locale),
        ], self::slugs());
    }

    /** A label of the studio's own screen, in the guide's language. */
    private static function ui(string $key, string $locale): string
    {
        return (string) __('ui.dashboard.'.$key, [], $locale);
    }

    /**
     * The studio's labels a guide's steps name, read from the studio's own translations so
     * that a guide never drifts from the screen.
     *
     * @return array<string, string>
     */
    private static function labels(string $locale): array
    {
        return [
            'tab' => self::ui('generate_new_voice', $locale),
            'language' => self::ui('voice_language', $locale),
            'dialect' => self::ui('dialect', $locale),
            'voice' => self::ui('voice_jump_label', $locale),
            'change' => self::ui('voice_jump_change', $locale),
            'style' => self::ui('performance_style', $locale),
            'emotion' => self::ui('emotion', $locale),
            'sounds' => (string) __('ui.dashboard.picker.toolbar_reactions', [], $locale),
            'pace' => (string) __('ui.dashboard.picker.toolbar_voice', [], $locale),
            'generate' => self::ui('generate_voice_now', $locale),
            'history' => self::ui('recent_voices', $locale),
            'more' => self::ui('history_more', $locale),
            'download' => self::ui('history_download', $locale),
        ];
    }

    /**
     * The guide's words: the opening, the numbered steps (each with the studio's own screen),
     * the sections after them, the FAQ and the closing call.
     *
     * A step: title, body, and optionally `image` (a screen in public/images/guides/{shots}/),
     * `caption`, `tip`, and `example` (a before and an after, shown where the screen would be).
     * A section: title, and any of `body` (paragraphs), `pairs` (a table), `rows` (a name and
     * what to know about it), `words`, `list` and `note` (paragraphs that close it).
     *
     * @return array<string, mixed>
     */
    public static function content(string $slug, string $locale): array
    {
        $ar = $locale === 'ar';
        $guide = match ($slug) {
            'ai-voice-over-guide' => self::voiceOverGuide($locale),
            'egyptian-arabic-voice-over' => self::egyptianGuide($locale),
            'saudi-arabic-voice-over' => self::saudiGuide($locale),
            'moroccan-darija-voice-over' => self::moroccanGuide($locale),
            default => [],
        };
        $steps = count($guide['steps'] ?? []);

        return [
            'h1' => self::title($slug, $locale),
            'steps_title' => $ar ? 'الخطوات' : 'The steps',
            'steps_link' => $ar ? 'انتقل إلى الخطوات' : 'See the steps',
            'contents_title' => $ar ? 'في هذا الدليل' : 'In this guide',
            'tip_label' => $ar ? 'نصيحة' : 'Tip',
            'samples_title' => $ar ? 'اسمع النتيجة' : 'Hear the result',
            'faq_title' => $ar ? 'الأسئلة الشائعة' : 'Frequently asked questions',
            'cta_primary' => $ar ? 'افتح الاستوديو' : 'Open the studio',
            'published' => self::PAGES[$slug]['published'] ?? '',
            'updated' => self::PAGES[$slug]['updated'] ?? '',
            'shots' => self::PAGES[$slug]['shots'] ?? 'general',
            'facts' => array_merge([
                [(string) $steps, $ar ? 'خطوات' : 'steps'],
                [(string) ($guide['minutes'] ?? 5), $ar ? 'دقائق للتطبيق' : 'minutes to follow'],
            ], $guide['facts'] ?? []),
        ] + $guide;
    }

    /** @return array<string, mixed> */
    private static function voiceOverGuide(string $locale): array
    {
        $ar = $locale === 'ar';
        $dialects = StudioFacts::arabicDialects();
        $accents = StudioFacts::englishAccents();
        $emotions = StudioFacts::emotions();
        $styles = StudioFacts::styles();
        $sounds = StudioFacts::soundTags();
        $dialogue = StudioFacts::dialoguePlans($locale) !== [];
        $cloning = StudioFacts::cloning();
        $design = StudioFacts::voiceDesign();
        $pronunciation = Pronunciations::enabled();
        $button = (string) trans('ui.dashboard.pron.button', [], $locale);
        $l = self::labels($locale);

        if ($ar) {
            return [
                'intro' => 'التعليق الصوتي بالذكاء الاصطناعي يحوّل نصك المكتوب إلى صوت طبيعي خلال ثوانٍ، دون استوديو تسجيل ولا مواعيد مع معلّق. هذا الدليل يأخذك من أول سطر في النص إلى ملف جاهز للنشر، مع ما يصنع الفرق بين صوت «مقروء» وصوت «مؤدّى».',
                'minutes' => 6,
                'facts' => [[(string) $dialects, 'لهجة عربية']],
                'steps' => [
                    [
                        'title' => 'اكتب النص ليُسمع، لا ليُقرأ',
                        'body' => 'اجعل الجمل قصيرة، وفي كل جملة فكرة واحدة. اقرأ النص بصوتك مرة واحدة قبل أن تبدأ: الموضع الذي تتعثر فيه أنت سيتعثر فيه المستمع.',
                        'example' => [
                            'before_label' => 'مكتوب للعين',
                            'before' => 'تأسست شركتنا عام 2015، وهي تقدّم مجموعة متكاملة من حلول التوصيل لأكثر من 3000 عميل في أنحاء المنطقة.',
                            'after_label' => 'مكتوب للأذن',
                            'after' => 'نوصّل طلبك بسرعة. منذ عام ألفين وخمسة عشر، وثق بنا أكثر من ثلاثة آلاف عميل.',
                        ],
                    ],
                    [
                        'title' => 'افتح الاستوديو والصق النص',
                        'body' => "من لوحة التحكم اختر «{$l['tab']}»، ثم الصق نصك في مربع النص.",
                        'image' => 'script',
                        'caption' => 'النص في مربع النص، وفوقه شريط الأدوات.',
                    ],
                    [
                        'title' => 'اختر اللغة ثم افتح قائمة اللهجات',
                        'body' => "من «{$l['language']}» اختر العربية أو الإنجليزية، ثم اضغط «{$l['dialect']}» بجانبها.",
                        'image' => 'dialect',
                        'caption' => "«{$l['dialect']}» بجانب «{$l['language']}».",
                    ],
                    [
                        'title' => 'اختر لهجة جمهورك',
                        'body' => "في القائمة {$dialects} لهجة عربية إلى جانب الفصحى، و{$accents} لكنة إنجليزية، مرتبة حسب البلد.",
                        'tip' => 'اكتب في مربع البحث اسم لهجة أو مدينة أو دولة لتصل إليها مباشرة.',
                        'image' => 'picker',
                        'caption' => 'قائمة اللهجات، والفصحى في أولها.',
                    ],
                    [
                        'title' => 'اختر الصوت',
                        'body' => "بجانب «{$l['voice']}» اضغط «{$l['change']}» واستمع إلى الأصوات قبل أن تختار. كل صوت ينطق أي لهجة تختارها، فاختر بحسب الشخصية: صوت دافئ للقصص والمحتوى الإنساني، وصوت واثق للإعلانات والعروض.",
                        'image' => 'voice',
                        'caption' => 'مكتبة الأصوات: صفِّ حسب الجنس والعمر ثم استمع.',
                    ],
                    [
                        'title' => 'وجّه الأداء',
                        'body' => "من «{$l['style']}» اختر كيف يُؤدّى النص كله: إعلان أو سرد قصصي أو درس. ومن «{$l['emotion']}» اختر الشعور العام. في الاستوديو {$styles} أسلوب أداء و{$emotions} شعوراً.",
                        'image' => 'style',
                        'caption' => 'أساليب الأداء مرتبة حسب الاستخدام.',
                    ],
                    [
                        'title' => 'أضف اللمسات داخل النص',
                        'body' => "ضع المؤشر حيث تريد الصوت، وافتح «{$l['sounds']}» فوق مربع النص واختر ضحكة أو تنهيدة أو همسة: تُؤدّى مرة واحدة في ذلك الموضع. ومن «{$l['pace']}» اطلب من الصوت أن يبطئ أو يسرع أو يخفض نبرته. في الاستوديو {$sounds} صوتاً تضيفه داخل النص.",
                        'image' => 'sounds',
                        'caption' => "«{$l['sounds']}» مفتوحة فوق مربع النص.",
                    ],
                    [
                        'title' => 'ولّد الصوت واستمع',
                        'body' => "اضغط «{$l['generate']}» واستمع إلى النتيجة كاملة. إن لم يعجبك موضع، عدّل الجملة نفسها أو غيّر الأسلوب وولّد من جديد.",
                        'tip' => 'عدّل النص قبل أن تغيّر الصوت: أغلب المشكلات جملة طويلة أو ترقيم ناقص.',
                        'image' => 'generate',
                    ],
                    [
                        'title' => 'نزّل الملف',
                        'body' => "تجد كل ما ولّدته في «{$l['history']}». افتح قائمة «{$l['more']}» (⋯) بجانب الصوت واضغط «{$l['download']}»، ثم ضع الملف في الفيديو أو الإعلان أو الدرس.",
                        'image' => 'history',
                        'caption' => "«{$l['download']}» في القائمة بجانب كل صوت.",
                    ],
                ],
                'sections' => array_values(array_filter([
                    [
                        'title' => 'كيف تكتب نصاً يُسمع جيداً',
                        'body' => ['أكثر ما يُفسد التعليق الصوتي نصٌّ كُتب للعين. هذه عادات بسيطة تغيّر النتيجة:'],
                        'list' => [
                            'علامات الترقيم هي أنفاس المعلّق: الفاصلة وقفة قصيرة، والنقطة وقفة أطول.',
                            'اكتب الأرقام والاختصارات كما تريد أن تُنطق إن سمعتها تُقرأ على غير ما تقصد.',
                            'ابدأ بالأهم: المستمع يقرر في الثواني الأولى هل يكمل أم لا.',
                            'إن كان النص بلهجة، فاكتبه بكلمات اللهجة نفسها، لا بالفصحى.',
                            'جملة طويلة واحدة تُتعب السامع أكثر من ثلاث جمل قصيرة.',
                        ],
                    ],
                    [
                        'title' => 'الفصحى أم اللهجة؟',
                        'rows' => [
                            ['الفصحى', 'للأخبار والمحتوى التعليمي والرسمي، وللجمهور الموزّع على أكثر من بلد.'],
                            ['اللهجة', 'للإعلانات ومحتوى التواصل، ولكل ما تريد أن يشعر المستمع بأنه موجّه إليه هو.'],
                        ],
                        'note' => ['القاعدة العملية: تكلّم كما يتكلم جمهورك. إعلان لمتجر في الرياض يُكتب ويُنطق بالسعودية، وفيديو لجمهور مصري يُكتب ويُنطق بالمصرية.'],
                    ],
                    [
                        'title' => 'أين يُستخدم التعليق الصوتي بالذكاء الاصطناعي',
                        'list' => [
                            'الإعلانات المسموعة والمرئية، بلهجة كل سوق.',
                            'مقاطع الفيديو والمحتوى القصير.',
                            'الدورات والدروس والشروحات.',
                            'الكتب الصوتية والقصص.',
                            'رسائل الرد الآلي والترحيب الهاتفي.',
                        ],
                    ],
                    $pronunciation ? [
                        'title' => 'أسماء وعلامات تجارية تُنطق كما تريد',
                        'body' => ['إن كان في النص اسم أو علامة تجارية أو مصطلح لا يُنطق كما تريد، افتح «'.$button.'» فوق النص، واختر الكلمة، وشكّل حروفها أو اكتبها كما تُسمع. تحفظها مرة واحدة، فيقولها كل صوت جديد كما حددتها.'],
                    ] : null,
                    $dialogue || $cloning || $design ? [
                        'title' => 'ما بعد الصوت الواحد',
                        'rows' => array_values(array_filter([
                            $dialogue ? ['حوار بصوتين', 'للمقابلات والبودكاست والإعلانات الحوارية: تكتب لكل متحدث سطره، وتختار صوته ولهجته.'] : null,
                            $cloning ? ['استنساخ الصوت', 'تسجّل عينة قصيرة من صوتك وتستخدمه في أي نص.'] : null,
                            $design ? ['تصميم الصوت', 'تصف الصوت الذي تتخيله بالكلمات، وتسمع عدة نسخ منه، وتحتفظ بما يعجبك.'] : null,
                        ])),
                    ] : null,
                ])),
                'samples_note' => 'عينات حقيقية وُلّدت في الاستوديو، بمشاعر وأساليب أداء مختلفة.',
                'faqs' => [
                    ['question' => 'كم يستغرق إنتاج تعليق صوتي بالذكاء الاصطناعي؟', 'answer' => 'ثوانٍ للنص القصير. أغلب الوقت يذهب إلى كتابة النص وضبط الأداء، لا إلى التوليد نفسه.'],
                    ['question' => 'هل يبدو الصوت طبيعياً أم آلياً؟', 'answer' => 'يعتمد على النص والتوجيه: نص بجمل قصيرة وترقيم واضح، مع أسلوب أداء وشعور مناسبين، يعطي صوتاً قريباً من أداء المعلّق. استمع إلى العينات في هذه الصفحة واحكم بنفسك.'],
                    ['question' => 'هل أستطيع استخدام اللهجات العربية؟', 'answer' => "نعم: {$dialects} لهجة عربية إلى جانب الفصحى. وللحصول على أفضل نتيجة اكتب النص بكلمات اللهجة نفسها."],
                    ['question' => 'هل يمكن تجربة الأصوات قبل الاشتراك؟', 'answer' => 'نعم، يحصل الأعضاء الجدد على أحرف مجانية لمرة واحدة لتجربة الأصوات، دون الحاجة إلى بطاقة.'],
                ],
                'cta_title' => 'جرّب على نصك أنت',
                'cta_body' => 'الصق نصك، اختر اللهجة والصوت، واسمع النتيجة في ثوانٍ.',
            ];
        }

        return [
            'intro' => 'An AI voice-over turns your written script into natural speech in seconds, with no recording studio and no booking a voice artist. This guide takes you from the first line of the script to a file ready to publish, and shows what separates a voice that reads from a voice that performs.',
            'minutes' => 6,
            'facts' => [[(string) $dialects, 'Arabic dialects']],
            'steps' => [
                [
                    'title' => 'Write for the ear, not the eye',
                    'body' => 'Keep sentences short, one idea in each. Read the script aloud once before you start: where you stumble, the listener will too.',
                    'example' => [
                        'before_label' => 'Written for the eye',
                        'before' => 'Founded in 2015, our company, which serves more than 3,000 customers across the region, offers a full range of delivery solutions.',
                        'after_label' => 'Written for the ear',
                        'after' => 'We deliver your order, fast. Since 2015, more than three thousand customers have trusted us.',
                    ],
                ],
                [
                    'title' => 'Open the studio and paste the script',
                    'body' => "From your dashboard choose \"{$l['tab']}\", then paste your script into the text box.",
                    'image' => 'script',
                    'caption' => 'The script in the text box, under the toolbar.',
                ],
                [
                    'title' => 'Choose the language, then open the dialect list',
                    'body' => "Under \"{$l['language']}\" pick Arabic or English, then press \"{$l['dialect']}\" beside it.",
                    'image' => 'dialect',
                    'caption' => "\"{$l['dialect']}\", beside \"{$l['language']}\".",
                ],
                [
                    'title' => 'Pick the dialect your audience speaks',
                    'body' => "The list has {$dialects} Arabic dialects besides Fusha, and {$accents} English accents, grouped by country.",
                    'tip' => 'Type a dialect, a city or a country in the search box to go straight to it.',
                    'image' => 'picker',
                    'caption' => 'The list when the language is English. With Arabic it shows the dialects.',
                ],
                [
                    'title' => 'Choose the voice',
                    'body' => "Next to \"{$l['voice']}\" press \"{$l['change']}\" and listen before you choose. Every voice speaks any dialect you pick, so choose by character: a warm voice for stories and human-interest content, a confident one for ads and presentations.",
                    'image' => 'voice',
                    'caption' => 'The voice library: filter by gender and age, then listen.',
                ],
                [
                    'title' => 'Direct the performance',
                    'body' => "Under \"{$l['style']}\" pick how the whole script is performed: an advert, a story, a lesson. Under \"{$l['emotion']}\" set the overall feeling. The studio has {$styles} performance styles and {$emotions} emotions.",
                    'image' => 'style',
                    'caption' => 'Performance styles, grouped by use.',
                ],
                [
                    'title' => 'Add touches inside the text',
                    'body' => "Put the cursor where the sound belongs, open \"{$l['sounds']}\" above the text box and choose a laugh, a sigh or a whisper: it is played once, at that spot. From \"{$l['pace']}\" ask the voice to slow down, speed up or lower its tone. The studio has {$sounds} sounds you can add inside the text.",
                    'image' => 'sounds',
                    'caption' => "\"{$l['sounds']}\", open above the text box.",
                ],
                [
                    'title' => 'Generate and listen',
                    'body' => "Press \"{$l['generate']}\" and listen to the whole result. If one spot is off, edit that sentence or change the style, and generate again.",
                    'tip' => 'Fix the script before you change the voice: most problems are a long sentence or missing punctuation.',
                    'image' => 'generate',
                ],
                [
                    'title' => 'Download the file',
                    'body' => "Everything you generate is kept under \"{$l['history']}\". Open the \"{$l['more']}\" menu (⋯) beside the voice and press \"{$l['download']}\", then drop the file into your video, ad or lesson.",
                    'image' => 'history',
                    'caption' => "\"{$l['download']}\", in the menu beside each voice.",
                ],
            ],
            'sections' => array_values(array_filter([
                [
                    'title' => 'How to write a script that sounds right',
                    'body' => ['What spoils a voice-over most is a script written for the eye. A few habits change the result:'],
                    'list' => [
                        'Punctuation is the narrator\'s breath: a comma is a short pause, a full stop a longer one.',
                        'If a number or an abbreviation is read differently from what you meant, write it the way it should be said.',
                        'Lead with what matters: a listener decides in the first seconds whether to stay.',
                        'For a dialect, write the script in the dialect\'s own words, not in Fusha.',
                        'One long sentence tires a listener more than three short ones.',
                    ],
                ],
                [
                    'title' => 'Fusha or a dialect?',
                    'rows' => [
                        ['Fusha', 'Modern Standard Arabic: for news, education, formal content and audiences spread over several countries.'],
                        ['A dialect', 'For ads, social content and anything you want the listener to feel was made for them.'],
                    ],
                    'note' => ['The working rule: speak the way your audience speaks. An ad for a shop in Riyadh is written and voiced in Saudi Arabic; a video for an Egyptian audience is written and voiced in Egyptian.'],
                ],
                [
                    'title' => 'Where AI voice-overs are used',
                    'list' => [
                        'Audio and video ads, in each market\'s own dialect.',
                        'Videos and short-form content.',
                        'Courses, lessons and explainers.',
                        'Audiobooks and stories.',
                        'Phone greetings and menu messages.',
                    ],
                ],
                $pronunciation ? [
                    'title' => 'Names and brands said your way',
                    'body' => ['When a name, a brand or a term is not said the way you want, open '.$button.' above the text, pick the word, and mark its letters or write it the way it sounds. You save it once, and every new voice says it that way.'],
                ] : null,
                $dialogue || $cloning || $design ? [
                    'title' => 'Beyond a single voice',
                    'rows' => array_values(array_filter([
                        $dialogue ? ['Two-voice dialogue', 'For interviews, podcasts and conversational ads: you write each speaker\'s lines and choose their voice and dialect.'] : null,
                        $cloning ? ['Voice cloning', 'Record a short sample of your own voice and use it for any script.'] : null,
                        $design ? ['Voice design', 'Describe the voice you imagine in words, hear several takes of it, and keep the one you like.'] : null,
                    ])),
                ] : null,
            ])),
            'samples_note' => 'Real samples generated in the studio, in different emotions and performance styles.',
            'faqs' => [
                ['question' => 'How long does an AI voice-over take to produce?', 'answer' => 'Seconds for a short script. Most of the time goes into writing the script and directing the delivery, not into the generation itself.'],
                ['question' => 'Does it sound natural or robotic?', 'answer' => 'It depends on the script and the direction: short sentences and clear punctuation, with a fitting performance style and emotion, give a result close to a narrator\'s read. Listen to the samples on this page and judge for yourself.'],
                ['question' => 'Can I use Arabic dialects?', 'answer' => "Yes: {$dialects} Arabic dialects besides Fusha. For the most natural result, write the script in the dialect's own words."],
                ['question' => 'Can I try the voices before I subscribe?', 'answer' => 'Yes. New members get one-time free characters to try the voices, no card needed.'],
            ],
            'cta_title' => 'Try it on your own script',
            'cta_body' => 'Paste your script, choose the dialect and the voice, and hear the result in seconds.',
        ];
    }

    /** @return array<string, mixed> */
    private static function egyptianGuide(string $locale): array
    {
        $ar = $locale === 'ar';
        $accents = SeoDialectPages::accents('egyptian');
        $count = count($accents);
        // "Egyptian (Cairene)" is "Cairene" here: every name on this page is Egyptian.
        $names = array_map(fn (array $a): string => str_replace(', ', ' ', (string) preg_replace('/^[^(]+\((.+)\)$/u', '$1', (string) $a[$ar ? 'ar' : 'en'])), $accents);
        $firstNames = $ar ? implode('، ', array_slice($names, 0, 3)) : "{$names[0]}, {$names[1]} and {$names[2]}";
        $emotions = StudioFacts::emotions();
        $styles = StudioFacts::styles();
        $l = self::labels($locale);
        // Formal Arabic beside the Egyptian word people say, and what it means.
        $pairs = [
            ['أريد', 'عايز', 'I want'],
            ['الآن', 'دلوقتي', 'now'],
            ['جداً', 'أوي', 'very'],
            ['ماذا؟', 'إيه؟', 'what?'],
            ['لماذا؟', 'ليه؟', 'why?'],
            ['أيضاً', 'كمان', 'also'],
            ['جيد', 'كويس', 'good'],
            ['كيف حالك؟', 'إزيك؟', 'how are you?'],
        ];

        if ($ar) {
            return [
                'intro' => 'اللهجة المصرية أكثر اللهجات العربية انتشاراً وفهماً، بفضل عقود من السينما والتلفزيون والأغاني. لذلك هي الاختيار الأول لإعلان أو فيديو يخاطب جمهوراً عربياً واسعاً. هذا الدليل يشرح كيف تحصل على تعليق صوتي مصري يبدو كابن البلد، لا فصحى بلكنة مصرية.',
                'minutes' => 5,
                'facts' => [[(string) $count, 'لكنة مصرية']],
                'steps' => [
                    [
                        'title' => 'افتح الاستوديو',
                        'body' => "من لوحة التحكم اختر «{$l['tab']}». تحت العنوان ترى الصوت المستخدم الآن، وستغيّره في الخطوة الرابعة.",
                        'image' => 'studio',
                        'caption' => "«{$l['tab']}» والصوت المستخدم.",
                    ],
                    [
                        'title' => 'اختر العربية ثم افتح قائمة اللهجات',
                        'body' => "من «{$l['language']}» اختر العربية، ثم اضغط «{$l['dialect']}» بجانبها.",
                        'image' => 'dialect',
                        'caption' => "«{$l['dialect']}» بجانب «{$l['language']}».",
                    ],
                    [
                        'title' => 'اختر لكنتك المصرية',
                        'body' => "في القائمة {$count} لكنة مصرية، منها: {$firstNames}. القاهرية هي الأكثر أماناً لجمهور عام، والصعيدية أو الإسكندرانية حين تخاطب أهلها أو تريد شخصية بعينها.",
                        'tip' => 'اكتب «مصر» في مربع البحث لتصل إليها مباشرة.',
                        'image' => 'picker',
                        'caption' => 'اللكنات المصرية في قائمة اللهجات.',
                    ],
                    [
                        'title' => 'اختر الصوت',
                        'body' => "بجانب «{$l['voice']}» اضغط «{$l['change']}» واستمع. كل صوت عربي ينطق المصرية، فاختر من يشبه من تتخيله يقول نصك: شاب لمحتوى سريع، أو صوت هادئ ناضج لإعلان بنك أو عيادة.",
                        'image' => 'voice',
                        'caption' => 'مكتبة الأصوات بعد البحث عن «قاهري»: الأصوات القاهرية.',
                    ],
                    [
                        'title' => 'اكتب النص بالعامية المصرية',
                        'body' => 'هذه أهم خطوة. اكتب كما يتكلم الناس: «عايز» لا «أريد»، و«دلوقتي» لا «الآن»، و«أوي» لا «جداً». الصوت يتبع ما تكتبه، فإن كتبت بالفصحى نطق الفصحى بنغمة مصرية.',
                        'tip' => 'اقرأ الجملة بصوتك. إن لم تكن تقولها هكذا لصاحبك، فأعد كتابتها.',
                        'image' => 'script',
                        'caption' => 'نص مكتوب كما يُنطق.',
                    ],
                    [
                        'title' => 'اضبط الأداء',
                        'body' => "من «{$l['style']}» اختر كيف يُؤدّى النص كله: إعلان أو سرد قصصي أو درس أو حوار. ومن «{$l['emotion']}» اختر الشعور.",
                        'image' => 'style',
                        'caption' => 'أساليب الأداء مرتبة حسب الاستخدام.',
                    ],
                    [
                        'title' => 'أضف ضحكة في موضعها',
                        'body' => "ضع المؤشر حيث تريد الصوت، وافتح «{$l['sounds']}» فوق مربع النص واختر ضحكة أو تنهيدة أو همسة: تُؤدّى مرة واحدة في ذلك الموضع.",
                        'image' => 'sounds',
                        'caption' => "«{$l['sounds']}» مفتوحة فوق مربع النص.",
                    ],
                    [
                        'title' => 'ولّد الصوت واستمع',
                        'body' => "اضغط «{$l['generate']}» واستمع إلى النتيجة كاملة. عدّل ما يحتاج تعديلاً ثم ولّد من جديد.",
                        'tip' => 'عدّل النص قبل أن تغيّر الصوت: أغلب المشكلات كلمة كُتبت بالفصحى.',
                        'image' => 'generate',
                    ],
                    [
                        'title' => 'نزّل الملف',
                        'body' => "تجد كل ما ولّدته في «{$l['history']}». افتح قائمة «{$l['more']}» (⋯) بجانب الصوت واضغط «{$l['download']}».",
                        'image' => 'history',
                        'caption' => "«{$l['download']}» في القائمة بجانب كل صوت.",
                    ],
                ],
                'sections' => [
                    [
                        'title' => 'اكتب كما يُنطق',
                        'body' => ['المصري يكتشف «العامية المترجمة» من أول جملة. اكتب الكلمة التي تُقال، لا مقابلها في الفصحى:'],
                        'pairs_head' => ['بالفصحى', 'بالمصرية'],
                        'pairs' => array_map(fn (array $p): array => [$p[0], $p[1]], $pairs),
                        'words_title' => 'كلمات يومية يوجَّه الصوت إلى نطقها كما تُقال',
                        'words' => SeoDialectPages::content('egyptian', 'ar')['words'] ?? [],
                        'list' => [
                            'استخدم التعبيرات اليومية، وتجنّب الجمل الرسمية الطويلة.',
                            'إن كان في النص اسم علامة أو منتج، اكتبه كما ينطقه الناس.',
                        ],
                    ],
                    [
                        'title' => 'أي لكنة مصرية تختار؟',
                        'rows' => [
                            ['القاهرية', 'الاختيار العام للإعلانات والمحتوى الموجّه إلى مصر كلها وإلى العالم العربي.'],
                            ['الصعيدية', 'حين تخاطب الصعيد، أو تريد شخصية صعيدية في قصة أو إعلان.'],
                            ['الإسكندرانية', 'للمحتوى المحلي في الإسكندرية أو لشخصية بحرية خفيفة الظل.'],
                            ['الشعبية الشبابية', 'لمحتوى التواصل السريع الموجّه إلى الشباب.'],
                        ],
                    ],
                    [
                        'title' => 'أين يُستخدم التعليق الصوتي المصري',
                        'list' => [
                            'إعلانات منصات التواصل والراديو.',
                            'مقاطع الفيديو والمحتوى القصير.',
                            'الدورات والشروحات الموجّهة إلى جمهور مصري.',
                            'رسائل الترحيب والرد الآلي للشركات.',
                        ],
                    ],
                ],
                'samples_note' => 'عينات مصرية حقيقية وُلّدت في الاستوديو.',
                'faqs' => [
                    ['question' => 'هل ينطق الصوت العامية المصرية فعلاً أم فصحى بلكنة؟', 'answer' => 'حين تختار المصرية في الاستوديو يُوجَّه الصوت إلى النطق والإيقاع المحليين. وللحصول على أفضل نتيجة اكتب النص نفسه بالعامية.'],
                    ['question' => 'كم لكنة مصرية في الاستوديو؟', 'answer' => "{$count} لكنة، منها: ".implode('، ', array_slice($names, 0, 6)).'.'],
                    ['question' => 'هل أستطيع التحكم في المشاعر والأداء؟', 'answer' => "نعم: {$emotions} شعوراً و{$styles} أسلوب أداء، ويمكنك إضافة ضحكة أو تنهيدة داخل النص."],
                    ['question' => 'هل يمكن التجربة قبل الاشتراك؟', 'answer' => 'نعم، يحصل الأعضاء الجدد على أحرف مجانية لمرة واحدة لتجربة الأصوات، دون الحاجة إلى بطاقة.'],
                ],
                'cta_title' => 'جرّب بنصك المصري',
                'cta_body' => 'الصق نصك، اختر اللكنة والصوت، واسمعه في ثوانٍ.',
            ];
        }

        return [
            'intro' => 'Egyptian Arabic is the most widely understood Arabic dialect, thanks to decades of Egyptian film, television and music. That makes it the first choice for an ad or a video that speaks to a broad Arab audience. This guide shows how to get an Egyptian voice-over that sounds like a local, not Fusha with an Egyptian accent.',
            'minutes' => 5,
            'facts' => [[(string) $count, 'Egyptian accents']],
            'steps' => [
                [
                    'title' => 'Open the studio',
                    'body' => "From your dashboard choose \"{$l['tab']}\". Under the title you see the voice in use; you will change it in step 4.",
                    'image' => 'studio',
                    'caption' => "\"{$l['tab']}\" and the voice in use.",
                ],
                [
                    'title' => 'Choose Arabic, then open the dialect list',
                    'body' => "Under \"{$l['language']}\" pick Arabic, then press \"{$l['dialect']}\" beside it.",
                    'image' => 'dialect',
                    'caption' => "\"{$l['dialect']}\", beside \"{$l['language']}\".",
                ],
                [
                    'title' => 'Pick your Egyptian accent',
                    'body' => "The list has {$count} Egyptian accents, including {$firstNames}. Cairene is the safe choice for a general audience; Saidi or Alexandrian when you speak to those regions or want a particular character.",
                    'tip' => 'Type "Egypt" in the search box to go straight to them.',
                    'image' => 'picker',
                    'caption' => 'The Egyptian accents in the dialect list.',
                ],
                [
                    'title' => 'Choose the voice',
                    'body' => "Next to \"{$l['voice']}\" press \"{$l['change']}\" and listen. Every Arabic voice speaks Egyptian, so pick the one that sounds like the person you imagine saying your script: a young voice for fast content, a calm mature one for a bank or a clinic.",
                    'image' => 'voice',
                    'caption' => 'The voice library, searched for "Cairene": the voices from Cairo.',
                ],
                [
                    'title' => 'Write the script in Egyptian Arabic',
                    'body' => 'This is the step that matters most. Write the way people talk: "عايز" for "I want", "دلوقتي" for "now", "أوي" for "very". The voice follows what you write, so a script in Fusha comes out as Fusha with an Egyptian tune.',
                    'tip' => 'Read the line aloud. If you would not say it that way to a friend, rewrite it.',
                    'image' => 'script',
                    'caption' => 'A script written the way it is spoken.',
                ],
                [
                    'title' => 'Direct the delivery',
                    'body' => "Under \"{$l['style']}\" pick how the whole script is performed: an advert, a story, a lesson or a conversation. Under \"{$l['emotion']}\" set the feeling.",
                    'image' => 'style',
                    'caption' => 'Performance styles, grouped by use.',
                ],
                [
                    'title' => 'Add a laugh where it belongs',
                    'body' => "Put the cursor where the sound belongs, open \"{$l['sounds']}\" above the text box and choose a laugh, a sigh or a whisper: it is played once, at that spot.",
                    'image' => 'sounds',
                    'caption' => "\"{$l['sounds']}\", open above the text box.",
                ],
                [
                    'title' => 'Generate and listen',
                    'body' => "Press \"{$l['generate']}\" and listen to the whole result. Fix what needs fixing and generate again.",
                    'tip' => 'Fix the script before you change the voice: most problems are a word written the Fusha way.',
                    'image' => 'generate',
                ],
                [
                    'title' => 'Download the file',
                    'body' => "Everything you generate is kept under \"{$l['history']}\". Open the \"{$l['more']}\" menu (⋯) beside the voice and press \"{$l['download']}\".",
                    'image' => 'history',
                    'caption' => "\"{$l['download']}\", in the menu beside each voice.",
                ],
            ],
            'sections' => [
                [
                    'title' => 'Write it the way it is said',
                    'body' => ['An Egyptian listener spots "translated" dialect in the first sentence. Write the word people say, not its Fusha equivalent:'],
                    'pairs_head' => ['In Fusha', 'In Egyptian', 'Meaning'],
                    'pairs' => $pairs,
                    'words_title' => 'Everyday words the voices are directed to say the way they are spoken',
                    'words' => SeoDialectPages::content('egyptian', 'en')['words'] ?? [],
                    'list' => [
                        'Use everyday expressions and avoid long formal sentences.',
                        'If the script names a brand or a product, write it the way people pronounce it.',
                    ],
                ],
                [
                    'title' => 'Which Egyptian accent should you choose?',
                    'rows' => [
                        ['Cairene', 'The general choice for ads and content aimed at all of Egypt and the wider Arab world.'],
                        ['Saidi', 'When you speak to Upper Egypt, or want an Upper Egyptian character in a story or an ad.'],
                        ['Alexandrian', 'For local content in Alexandria, or a light-hearted coastal character.'],
                        ['Street, youth', 'For fast social content aimed at young people.'],
                    ],
                ],
                [
                    'title' => 'Where Egyptian voice-overs are used',
                    'list' => [
                        'Social media and radio ads.',
                        'Videos and short-form content.',
                        'Courses and explainers for an Egyptian audience.',
                        'Company phone greetings and menu messages.',
                    ],
                ],
            ],
            'samples_note' => 'Real Egyptian samples generated in the studio.',
            'faqs' => [
                ['question' => 'Does the voice really speak Egyptian Arabic, or Fusha with an accent?', 'answer' => 'When you choose Egyptian in the studio, the voice is directed to use local pronunciation and rhythm. For the most natural result, write the script itself in the dialect.'],
                ['question' => 'How many Egyptian accents does the studio have?', 'answer' => "{$count}, including ".implode(', ', array_slice($names, 0, 6)).'.'],
                ['question' => 'Can I control emotion and delivery?', 'answer' => "Yes: {$emotions} emotions and {$styles} performance styles, and you can add a laugh or a sigh inside the text."],
                ['question' => 'Can I try it before I subscribe?', 'answer' => 'Yes. New members get one-time free characters to try the voices, no card needed.'],
            ],
            'cta_title' => 'Try it with your Egyptian script',
            'cta_body' => 'Paste your script, choose the accent and the voice, and hear it in seconds.',
        ];
    }

    /**
     * An accent's short name in the guide's language: "Saudi (Najdi)" is "Najdi" and
     * "Moroccan (Aroubi, rural)" is "Aroubi" on a page where every name is of that country; a
     * country's general accent keeps its plain name.
     *
     * @return array<string, string> code => name
     */
    private static function accentNames(string $dialect, string $locale): array
    {
        $names = [];
        foreach (SeoDialectPages::accents($dialect) as $a) {
            $name = (string) $a[$locale === 'ar' ? 'ar' : 'en'];
            $names[$a['code']] = explode(', ', (string) preg_replace('/^[^(]+\((.+)\)$/u', '$1', $name))[0];
        }

        return $names;
    }

    /**
     * A dialect guide's nine steps, the same studio path as the Egyptian guide; only the words
     * about the dialect differ ($d).
     *
     * @param  array<string, string>  $d
     * @return array<int, array<string, string>>
     */
    private static function dialectSteps(string $locale, array $d): array
    {
        $l = self::labels($locale);

        if ($locale === 'ar') {
            return [
                ['title' => 'افتح الاستوديو', 'body' => "من لوحة التحكم اختر «{$l['tab']}». تحت العنوان ترى الصوت المستخدم الآن، وستغيّره في الخطوة الرابعة.", 'image' => 'studio', 'caption' => "«{$l['tab']}» والصوت المستخدم."],
                ['title' => 'اختر العربية ثم افتح قائمة اللهجات', 'body' => "من «{$l['language']}» اختر العربية، ثم اضغط «{$l['dialect']}» بجانبها.", 'image' => 'dialect', 'caption' => "«{$l['dialect']}» بجانب «{$l['language']}»."],
                ['title' => $d['pick_title'], 'body' => $d['pick_body'], 'tip' => $d['pick_tip'], 'image' => 'picker', 'caption' => $d['pick_caption']],
                ['title' => 'اختر الصوت', 'body' => "بجانب «{$l['voice']}» اضغط «{$l['change']}» واستمع. {$d['voice_body']}", 'tip' => $d['voice_tip'], 'image' => 'voice', 'caption' => $d['voice_caption']],
                ['title' => $d['script_title'], 'body' => $d['script_body'], 'tip' => $d['script_tip'], 'image' => 'script', 'caption' => 'نص مكتوب كما يُنطق.'],
                ['title' => 'اضبط الأداء', 'body' => "من «{$l['style']}» اختر كيف يُؤدّى النص كله: إعلان أو سرد قصصي أو درس أو حوار. ومن «{$l['emotion']}» اختر الشعور.", 'image' => 'style', 'caption' => 'أساليب الأداء مرتبة حسب الاستخدام.'],
                ['title' => 'أضف ضحكة في موضعها', 'body' => "ضع المؤشر حيث تريد الصوت، وافتح «{$l['sounds']}» فوق مربع النص واختر ضحكة أو تنهيدة أو همسة: تُؤدّى مرة واحدة في ذلك الموضع.", 'image' => 'sounds', 'caption' => "«{$l['sounds']}» مفتوحة فوق مربع النص."],
                ['title' => 'ولّد الصوت واستمع', 'body' => "اضغط «{$l['generate']}» واستمع إلى النتيجة كاملة. عدّل ما يحتاج تعديلاً ثم ولّد من جديد.", 'tip' => 'عدّل النص قبل أن تغيّر الصوت: أغلب المشكلات كلمة كُتبت بالفصحى.', 'image' => 'generate'],
                ['title' => 'نزّل الملف', 'body' => "تجد كل ما ولّدته في «{$l['history']}». افتح قائمة «{$l['more']}» (⋯) بجانب الصوت واضغط «{$l['download']}».", 'image' => 'history', 'caption' => "«{$l['download']}» في القائمة بجانب كل صوت."],
            ];
        }

        return [
            ['title' => 'Open the studio', 'body' => "From your dashboard choose \"{$l['tab']}\". Under the title you see the voice in use; you will change it in step 4.", 'image' => 'studio', 'caption' => "\"{$l['tab']}\" and the voice in use."],
            ['title' => 'Choose Arabic, then open the dialect list', 'body' => "Under \"{$l['language']}\" pick Arabic, then press \"{$l['dialect']}\" beside it.", 'image' => 'dialect', 'caption' => "\"{$l['dialect']}\", beside \"{$l['language']}\"."],
            ['title' => $d['pick_title'], 'body' => $d['pick_body'], 'tip' => $d['pick_tip'], 'image' => 'picker', 'caption' => $d['pick_caption']],
            ['title' => 'Choose the voice', 'body' => "Next to \"{$l['voice']}\" press \"{$l['change']}\" and listen. {$d['voice_body']}", 'tip' => $d['voice_tip'], 'image' => 'voice', 'caption' => $d['voice_caption']],
            ['title' => $d['script_title'], 'body' => $d['script_body'], 'tip' => $d['script_tip'], 'image' => 'script', 'caption' => 'A script written the way it is spoken.'],
            ['title' => 'Direct the delivery', 'body' => "Under \"{$l['style']}\" pick how the whole script is performed: an advert, a story, a lesson or a conversation. Under \"{$l['emotion']}\" set the feeling.", 'image' => 'style', 'caption' => 'Performance styles, grouped by use.'],
            ['title' => 'Add a laugh where it belongs', 'body' => "Put the cursor where the sound belongs, open \"{$l['sounds']}\" above the text box and choose a laugh, a sigh or a whisper: it is played once, at that spot.", 'image' => 'sounds', 'caption' => "\"{$l['sounds']}\", open above the text box."],
            ['title' => 'Generate and listen', 'body' => "Press \"{$l['generate']}\" and listen to the whole result. Fix what needs fixing and generate again.", 'tip' => 'Fix the script before you change the voice: most problems are a word written the Fusha way.', 'image' => 'generate'],
            ['title' => 'Download the file', 'body' => "Everything you generate is kept under \"{$l['history']}\". Open the \"{$l['more']}\" menu (⋯) beside the voice and press \"{$l['download']}\".", 'image' => 'history', 'caption' => "\"{$l['download']}\", in the menu beside each voice."],
        ];
    }

    /** @return array<string, mixed> */
    private static function saudiGuide(string $locale): array
    {
        $ar = $locale === 'ar';
        $count = count(SeoDialectPages::accents('saudi'));
        $n = self::accentNames('saudi', $locale);
        $emotions = StudioFacts::emotions();
        $styles = StudioFacts::styles();
        // Formal Arabic, the Najdi word people say, and what it means.
        $pairs = [
            ['أريد', 'أبي', 'I want'],
            ['الآن', 'الحين', 'now'],
            ['ماذا؟', 'وش؟', 'what?'],
            ['لماذا؟', 'ليش؟', 'why?'],
            ['جداً', 'مرّه', 'very'],
            ['جيد', 'زين', 'good'],
            ['نعم', 'إيه', 'yes'],
            ['كيف حالك؟', 'وش علومك؟', 'how are you?'],
        ];
        // Hejazi says the same things in its own words (ArabicDialects::MARKERS, ar-SA-HJ).
        $hejazi = ['إيش', 'أبغى', 'دحين', 'كدا', 'مرّة'];

        if ($ar) {
            return [
                'intro' => 'لا توجد لهجة سعودية واحدة: النجدية في الرياض والقصيم، والحجازية في جدة ومكة، والشرقاوية في الأحساء والدمام، والجنوبية في أبها وجازان، ولكل منها كلماتها ونغمتها. والمستمع السعودي يعرف من أول جملة هل يكلّمه ابن بلده أم نصٌّ بالفصحى بلكنة سعودية. هذا الدليل يشرح كيف تختار لكنة جمهورك، وتكتب النص كما يُقال.',
                'minutes' => 5,
                'facts' => [[(string) $count, 'لكنة سعودية']],
                'steps' => self::dialectSteps($locale, [
                    'pick_title' => 'اختر لكنتك السعودية',
                    'pick_body' => "في القائمة {$count} لكنة سعودية، منها: {$n['ar-SA']} و{$n['ar-SA-HJ']} و{$n['ar-SA-EA']}. النجدية للرياض ووسط المملكة، والحجازية لجدة والغرب، والشرقاوية للأحساء والدمام. وفي الجدول أدناه بقية اللكنات.",
                    'pick_tip' => 'اكتب «سعودي» في مربع البحث لتصل إليها مباشرة.',
                    'pick_caption' => 'اللكنات السعودية في قائمة اللهجات.',
                    'voice_body' => 'كل صوت عربي ينطق السعودية، فاختر من يشبه من تتخيله يقول نصك: صوت شاب حيوي لمقهى أو متجر أزياء، وصوت هادئ رزين لبنك أو جهة خدمية.',
                    'voice_tip' => 'اكتب «سعودي» في بحث المكتبة لترى الأصوات السعودية أولاً.',
                    'voice_caption' => 'مكتبة الأصوات بعد البحث عن «سعودي»: الأصوات السعودية.',
                    'script_title' => 'اكتب النص بكلمات اللهجة',
                    'script_body' => 'هذه أهم خطوة. اكتب كما يتكلم الناس: «أبي» لا «أريد»، و«الحين» لا «الآن»، و«وش» لا «ماذا». وإن اخترت الحجازية فاكتب كلماتها هي: «أبغى» و«دحين» و«إيش». الصوت يتبع ما تكتبه، فإن كتبت بالفصحى نطق الفصحى بنغمة سعودية.',
                    'script_tip' => 'اقرأ الجملة بصوتك. إن لم تكن تقولها هكذا في المجلس، فأعد كتابتها.',
                ]),
                'sections' => [
                    [
                        'title' => 'اكتب كما يُنطق',
                        'body' => ['السعودي يلتقط «اللهجة المترجمة» من أول جملة. اكتب الكلمة التي تُقال، لا مقابلها في الفصحى. هذه كلمات نجدية:'],
                        'pairs_head' => ['بالفصحى', 'بالنجدية'],
                        'pairs' => array_map(fn (array $p): array => [$p[0], $p[1]], $pairs),
                        'words_title' => 'وإن اخترت الحجازية فهذه كلماتها',
                        'words' => $hejazi,
                        'list' => [
                            'النجدية والحجازية تختلفان في كلمات كثيرة: اختر لكنة واحدة واكتب النص كله بكلماتها.',
                            'إن كان في النص اسم علامة أو منتج، اكتبه كما ينطقه الناس.',
                        ],
                    ],
                    [
                        'title' => 'أي لكنة سعودية تختار؟',
                        'rows' => [
                            [$n['ar-SA'], 'الرياض ووسط المملكة، بإيقاع ثابت منخفض. اختيار آمن حين يكون جمهورك المملكة كلها.'],
                            [$n['ar-SA-HJ'], 'جدة ومكة والمنطقة الغربية، بإيقاع سريع منغّم.'],
                            [$n['ar-SA-EA'], 'الأحساء والدمام، وهي قريبة من البحرينية والكويتية.'],
                            [$n['ar-SA-SO'], 'عسير وجازان، بكلمات الجنوب ونغمته.'],
                            [$n['ar-SA-QS'].' و'.$n['ar-SA-NO'].' و'.$n['ar-SA-NB'], 'لشخصية من القصيم أو حائل أو البادية، في دراما أو قصة أو إعلان بطابع تراثي.'],
                        ],
                    ],
                    [
                        'title' => 'أين يُستخدم التعليق الصوتي السعودي',
                        'list' => [
                            'إعلانات منصات التواصل والراديو.',
                            'مقاطع الفيديو والمحتوى القصير.',
                            'الدورات والشروحات الموجّهة إلى جمهور سعودي.',
                            'رسائل الترحيب والرد الآلي للشركات.',
                        ],
                    ],
                ],
                'samples_note' => 'عينات سعودية حقيقية وُلّدت في الاستوديو.',
                'faqs' => [
                    ['question' => 'هل ينطق الصوت اللهجة السعودية فعلاً أم فصحى بلكنة؟', 'answer' => 'حين تختار لكنة سعودية في الاستوديو يُوجَّه الصوت إلى النطق والإيقاع المحليين. وللحصول على أفضل نتيجة اكتب النص نفسه بكلمات اللهجة.'],
                    ['question' => 'كم لكنة سعودية في الاستوديو؟', 'answer' => "{$count} لكنة، منها: ".implode('، ', array_slice(array_values($n), 0, 6)).'.'],
                    ['question' => 'هل أستطيع التحكم في المشاعر والأداء؟', 'answer' => "نعم: {$emotions} شعوراً و{$styles} أسلوب أداء، ويمكنك إضافة ضحكة أو تنهيدة داخل النص."],
                    ['question' => 'هل يمكن التجربة قبل الاشتراك؟', 'answer' => 'نعم، يحصل الأعضاء الجدد على أحرف مجانية لمرة واحدة لتجربة الأصوات، دون الحاجة إلى بطاقة.'],
                ],
                'cta_title' => 'جرّب بنصك السعودي',
                'cta_body' => 'الصق نصك، اختر اللكنة والصوت، واسمعه في ثوانٍ.',
            ];
        }

        return [
            'intro' => 'Saudi Arabic is not one accent: Najdi in Riyadh and Qassim, Hejazi in Jeddah and Makkah, Eastern in Al-Ahsa and Dammam, Southern in Abha and Jazan, each with its own words and melody. A Saudi listener knows from the first sentence whether they are hearing someone from home or Fusha with a Saudi accent. This guide shows how to choose the accent your audience speaks and write the script the way it is said.',
            'minutes' => 5,
            'facts' => [[(string) $count, 'Saudi accents']],
            'steps' => self::dialectSteps($locale, [
                'pick_title' => 'Pick your Saudi accent',
                'pick_body' => "The list has {$count} Saudi accents, including {$n['ar-SA']}, {$n['ar-SA-HJ']} and {$n['ar-SA-EA']}. Najdi suits Riyadh and central Saudi Arabia, Hejazi Jeddah and the west, Eastern Al-Ahsa and Dammam. The table below covers the rest.",
                'pick_tip' => 'Type "Saudi" in the search box to go straight to them.',
                'pick_caption' => 'The Saudi accents in the dialect list.',
                'voice_body' => 'Every Arabic voice speaks Saudi, so pick the one that sounds like the person you imagine saying your script: a lively young voice for a café or a fashion brand, a calm, steady one for a bank or a public service.',
                'voice_tip' => 'Type "Saudi" in the library\'s search to see the Saudi voices first.',
                'voice_caption' => 'The voice library, searched for "Saudi": the Saudi voices.',
                'script_title' => 'Write the script in the dialect\'s own words',
                'script_body' => 'This is the step that matters most. Write the way people talk: "أبي" for "I want", "الحين" for "now", "وش" for "what". For Hejazi, use its own words: "أبغى", "دحين", "إيش". The voice follows what you write, so a script in Fusha comes out as Fusha with a Saudi tune.',
                'script_tip' => 'Read the line aloud. If you would not say it that way in a majlis, rewrite it.',
            ]),
            'sections' => [
                [
                    'title' => 'Write it the way it is said',
                    'body' => ['A Saudi listener spots "translated" dialect in the first sentence. Write the word people say, not its Fusha equivalent. These are Najdi words:'],
                    'pairs_head' => ['In Fusha', 'In Najdi', 'Meaning'],
                    'pairs' => $pairs,
                    'words_title' => 'If you choose Hejazi, these are its words',
                    'words' => $hejazi,
                    'list' => [
                        'Najdi and Hejazi use different words for many things: pick one accent and keep the whole script in its words.',
                        'If the script names a brand or a product, write it the way people pronounce it.',
                    ],
                ],
                [
                    'title' => 'Which Saudi accent should you choose?',
                    'rows' => [
                        [$n['ar-SA'], 'Riyadh and central Saudi Arabia, with a steady, low rhythm. A safe choice when your audience is the whole country.'],
                        [$n['ar-SA-HJ'], 'Jeddah, Makkah and the west, quick and sing-song.'],
                        [$n['ar-SA-EA'], 'Al-Ahsa and Dammam, close to Bahraini and Kuwaiti speech.'],
                        [$n['ar-SA-SO'], 'Asir and Jazan, with southern words and rhythm.'],
                        [$n['ar-SA-QS'].', '.$n['ar-SA-NO'].' and '.$n['ar-SA-NB'], 'For a character from Qassim, Hail or the desert tribes, in drama, a story or an ad with a heritage feel.'],
                    ],
                ],
                [
                    'title' => 'Where Saudi voice-overs are used',
                    'list' => [
                        'Social media and radio ads.',
                        'Videos and short-form content.',
                        'Courses and explainers for a Saudi audience.',
                        'Company phone greetings and menu messages.',
                    ],
                ],
            ],
            'samples_note' => 'Real Saudi samples generated in the studio.',
            'faqs' => [
                ['question' => 'Does the voice really speak Saudi Arabic, or Fusha with an accent?', 'answer' => 'When you choose a Saudi accent in the studio, the voice is directed to use local pronunciation and rhythm. For the most natural result, write the script itself in the dialect\'s words.'],
                ['question' => 'How many Saudi accents does the studio have?', 'answer' => "{$count}, including ".implode(', ', array_slice(array_values($n), 0, 6)).'.'],
                ['question' => 'Can I control emotion and delivery?', 'answer' => "Yes: {$emotions} emotions and {$styles} performance styles, and you can add a laugh or a sigh inside the text."],
                ['question' => 'Can I try it before I subscribe?', 'answer' => 'Yes. New members get one-time free characters to try the voices, no card needed.'],
            ],
            'cta_title' => 'Try it with your Saudi script',
            'cta_body' => 'Paste your script, choose the accent and the voice, and hear it in seconds.',
        ];
    }

    /** @return array<string, mixed> */
    private static function moroccanGuide(string $locale): array
    {
        $ar = $locale === 'ar';
        $count = count(SeoDialectPages::accents('moroccan'));
        $n = self::accentNames('moroccan', $locale);
        $emotions = StudioFacts::emotions();
        $styles = StudioFacts::styles();
        // Formal Arabic, the Darija word people say, and what it means.
        $pairs = [
            ['أريد', 'بغيت', 'I want'],
            ['الآن', 'دابا', 'now'],
            ['كثيراً', 'بزاف', 'a lot'],
            ['جيد', 'مزيان', 'good'],
            ['كيف؟', 'كيفاش؟', 'how?'],
            ['لماذا؟', 'علاش؟', 'why?'],
            ['حسناً', 'واخا', 'okay'],
            ['هل…؟', 'واش…؟', 'is it…? (a question)'],
        ];
        // The general Moroccan accent's words (ArabicDialects::MARKERS, ar-MA).
        $words = ['واش', 'بغيت', 'دابا', 'بزاف', 'ديال', 'مزيان'];

        if ($ar) {
            return [
                'intro' => 'الدارجة المغربية سريعة الإيقاع، تُسقط الحركات القصيرة، وفيها كلمات أمازيغية وفرنسية وإسبانية. لذلك يسمع المغربي الفرق فوراً بين نص مكتوب بالدارجة ونص بالفصحى قُرئ بلكنة مغربية. هذا الدليل يشرح كيف تختار اللكنة، وتكتب النص بالدارجة كما تُقال، وتحصل على تعليق صوتي مغربي فعلاً.',
                'minutes' => 5,
                'facts' => [[(string) $count, 'لكنات مغربية']],
                'steps' => self::dialectSteps($locale, [
                    'pick_title' => 'اختر لكنتك المغربية',
                    'pick_body' => "في القائمة {$count} لكنات مغربية، منها: {$n['ar-MA-MK']} و{$n['ar-MA-FS']} و{$n['ar-MA-NO']}. اللكنة العامة «{$n['ar-MA']}»، دارجة الدار البيضاء والرباط، تناسب أغلب المحتوى، واختر لكنة مدينة حين تخاطب أهلها أو تريد شخصية بعينها.",
                    'pick_tip' => 'اكتب «مغربي» في مربع البحث لتصل إليها مباشرة.',
                    'pick_caption' => 'اللكنات المغربية في قائمة اللهجات.',
                    'voice_body' => 'كل صوت عربي ينطق الدارجة، فاختر من يشبه من تتخيله يقول نصك: صوت شاب حيوي لمحتوى التواصل، وصوت هادئ لبنك أو عيادة.',
                    'voice_tip' => 'اكتب «مغربي» في بحث المكتبة لترى الأصوات المغربية أولاً.',
                    'voice_caption' => 'مكتبة الأصوات بعد البحث عن «مغربي»: الأصوات المغربية.',
                    'script_title' => 'اكتب النص بالدارجة',
                    'script_body' => 'هذه أهم خطوة. اكتب كما يتكلم الناس: «بغيت» لا «أريد»، و«دابا» لا «الآن»، و«بزاف» لا «كثيراً». واكتب بالحروف العربية كما تُنطق الكلمة. الصوت يتبع ما تكتبه، فإن كتبت بالفصحى نطق الفصحى بنغمة مغربية.',
                    'script_tip' => 'اقرأ الجملة بصوتك. إن لم تكن تقولها هكذا في الدار، فأعد كتابتها.',
                ]),
                'sections' => [
                    [
                        'title' => 'اكتب كما يُنطق',
                        'body' => ['المغربي يلتقط «الدارجة المترجمة» من أول جملة. اكتب الكلمة التي تُقال، لا مقابلها في الفصحى:'],
                        'pairs_head' => ['بالفصحى', 'بالدارجة'],
                        'pairs' => array_map(fn (array $p): array => [$p[0], $p[1]], $pairs),
                        'words_title' => 'كلمات يومية يوجَّه الصوت إلى نطقها كما تُقال',
                        'words' => $words,
                        'list' => [
                            'اكتب بالحروف العربية، لا بالحروف اللاتينية والأرقام كما في المحادثات.',
                            'الكلمات الفرنسية التي يقولها الناس فعلاً تبقى في النص: اكتبها بالحروف العربية كما تُنطق.',
                            'إن كان في النص اسم علامة أو منتج، اكتبه كما ينطقه الناس.',
                        ],
                    ],
                    [
                        'title' => 'أي لكنة مغربية تختار؟',
                        'rows' => [
                            [$n['ar-MA'], 'دارجة الدار البيضاء والرباط: الاختيار العام للمحتوى الموجّه إلى المغرب كله.'],
                            [$n['ar-MA-MK'], 'مراكش، بنغمة عريضة ممدودة.'],
                            [$n['ar-MA-FS'], 'فاس، بنغمة المدينة العتيقة الرقيقة.'],
                            [$n['ar-MA-NO'], 'تطوان وطنجة، بكلمات إسبانية ونغمة جبلية شمالية.'],
                            [$n['ar-MA-OR'], 'وجدة، وهي قريبة من لهجة غرب الجزائر.'],
                            [$n['ar-MA-SS'], 'أكادير والجنوب، بلكنة متأثرة بالأمازيغية.'],
                            [$n['ar-MA-SA'].' و'.$n['ar-MA-AR'].' و'.$n['ar-MA-DR'], 'للصحراء أو البادية أو وادي درعة، أو لشخصية من هناك.'],
                        ],
                    ],
                    [
                        'title' => 'أين يُستخدم التعليق الصوتي بالدارجة',
                        'list' => [
                            'إعلانات منصات التواصل والراديو.',
                            'مقاطع الفيديو والمحتوى القصير.',
                            'الدورات والشروحات الموجّهة إلى جمهور مغربي.',
                            'رسائل الترحيب والرد الآلي للشركات.',
                        ],
                    ],
                ],
                'samples_note' => 'عينات مغربية حقيقية وُلّدت في الاستوديو.',
                'faqs' => [
                    ['question' => 'هل ينطق الصوت الدارجة المغربية فعلاً أم فصحى بلكنة؟', 'answer' => 'حين تختار لكنة مغربية في الاستوديو يُوجَّه الصوت إلى النطق والإيقاع المحليين. وللحصول على أفضل نتيجة اكتب النص نفسه بالدارجة.'],
                    ['question' => 'كم لكنة مغربية في الاستوديو؟', 'answer' => "{$count} لكنات، منها: ".implode('، ', array_slice(array_values($n), 0, 6)).'.'],
                    ['question' => 'هل أستطيع التحكم في المشاعر والأداء؟', 'answer' => "نعم: {$emotions} شعوراً و{$styles} أسلوب أداء، ويمكنك إضافة ضحكة أو تنهيدة داخل النص."],
                    ['question' => 'هل يمكن التجربة قبل الاشتراك؟', 'answer' => 'نعم، يحصل الأعضاء الجدد على أحرف مجانية لمرة واحدة لتجربة الأصوات، دون الحاجة إلى بطاقة.'],
                ],
                'cta_title' => 'جرّب بنصك بالدارجة',
                'cta_body' => 'الصق نصك، اختر اللكنة والصوت، واسمعه في ثوانٍ.',
            ];
        }

        return [
            'intro' => 'Moroccan Darija is fast, drops short vowels and mixes in Amazigh, French and Spanish words. That is why a Moroccan hears at once the difference between a script written in Darija and a Fusha script read with a Moroccan accent. This guide shows how to choose the accent, write the script in Darija the way it is said, and get a voice-over that truly sounds Moroccan.',
            'minutes' => 5,
            'facts' => [[(string) $count, 'Moroccan accents']],
            'steps' => self::dialectSteps($locale, [
                'pick_title' => 'Pick your Moroccan accent',
                'pick_body' => "The list has {$count} Moroccan accents, including {$n['ar-MA-MK']}, {$n['ar-MA-FS']} and {$n['ar-MA-NO']}. The general \"{$n['ar-MA']}\" accent, the Darija of Casablanca and Rabat, suits most content; pick a city's accent when you speak to its people or want a particular character.",
                'pick_tip' => 'Type "Moroccan" in the search box to go straight to them.',
                'pick_caption' => 'The Moroccan accents in the dialect list.',
                'voice_body' => 'Every Arabic voice speaks Darija, so pick the one that sounds like the person you imagine saying your script: a lively young voice for social content, a calm one for a bank or a clinic.',
                'voice_tip' => 'Type "Moroccan" in the library\'s search to see the Moroccan voices first.',
                'voice_caption' => 'The voice library, searched for "Moroccan": the Moroccan voices.',
                'script_title' => 'Write the script in Darija',
                'script_body' => 'This is the step that matters most. Write the way people talk: "بغيت" for "I want", "دابا" for "now", "بزاف" for "a lot". Write it in Arabic letters, the way each word is said. The voice follows what you write, so a script in Fusha comes out as Fusha with a Moroccan tune.',
                'script_tip' => 'Read the line aloud. If you would not say it that way at home, rewrite it.',
            ]),
            'sections' => [
                [
                    'title' => 'Write it the way it is said',
                    'body' => ['A Moroccan listener spots "translated" Darija in the first sentence. Write the word people say, not its Fusha equivalent:'],
                    'pairs_head' => ['In Fusha', 'In Darija', 'Meaning'],
                    'pairs' => $pairs,
                    'words_title' => 'Everyday words the voices are directed to say the way they are spoken',
                    'words' => $words,
                    'list' => [
                        'Write in Arabic letters, not in the Latin letters and numbers people use in chats.',
                        'French words people really use can stay: write them in Arabic letters, the way they are said.',
                        'If the script names a brand or a product, write it the way people pronounce it.',
                    ],
                ],
                [
                    'title' => 'Which Moroccan accent should you choose?',
                    'rows' => [
                        [$n['ar-MA'], 'The Darija of Casablanca and Rabat: the general choice for content aimed at all of Morocco.'],
                        [$n['ar-MA-MK'], 'Marrakech, with its broad, drawn intonation.'],
                        [$n['ar-MA-FS'], 'Fes, with the refined melody of the old city.'],
                        [$n['ar-MA-NO'], 'Tetouan and Tangier, with Spanish loanwords and the northern Jebli melody.'],
                        [$n['ar-MA-OR'], 'Oujda, close to western Algerian speech.'],
                        [$n['ar-MA-SS'], 'Agadir and the south, with an Amazigh-influenced accent.'],
                        [$n['ar-MA-SA'].', '.$n['ar-MA-AR'].' and '.$n['ar-MA-DR'], 'For the Sahara, the rural plains or the Draa valley, or a character from there.'],
                    ],
                ],
                [
                    'title' => 'Where Darija voice-overs are used',
                    'list' => [
                        'Social media and radio ads.',
                        'Videos and short-form content.',
                        'Courses and explainers for a Moroccan audience.',
                        'Company phone greetings and menu messages.',
                    ],
                ],
            ],
            'samples_note' => 'Real Moroccan samples generated in the studio.',
            'faqs' => [
                ['question' => 'Does the voice really speak Moroccan Darija, or Fusha with an accent?', 'answer' => 'When you choose a Moroccan accent in the studio, the voice is directed to use local pronunciation and rhythm. For the most natural result, write the script itself in Darija.'],
                ['question' => 'How many Moroccan accents does the studio have?', 'answer' => "{$count}, including ".implode(', ', array_slice(array_values($n), 0, 6)).'.'],
                ['question' => 'Can I control emotion and delivery?', 'answer' => "Yes: {$emotions} emotions and {$styles} performance styles, and you can add a laugh or a sigh inside the text."],
                ['question' => 'Can I try it before I subscribe?', 'answer' => 'Yes. New members get one-time free characters to try the voices, no card needed.'],
            ],
            'cta_title' => 'Try it with your Darija script',
            'cta_body' => 'Paste your script, choose the accent and the voice, and hear it in seconds.',
        ];
    }
}
