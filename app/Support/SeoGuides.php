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
     * @var array<string, array{published: string, updated: string, samples: array{0: string, 1?: array<string, mixed>}, dialect?: string}>
     */
    public const PAGES = [
        'ai-voice-over-guide' => ['published' => '2026-12-06', 'updated' => '2026-12-06', 'samples' => ['emotions']],
        'egyptian-arabic-voice-over' => ['published' => '2026-12-06', 'updated' => '2026-12-06', 'samples' => ['codes'], 'dialect' => 'egyptian'],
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
     * The guide's words: the opening, the numbered steps, the sections after them, the FAQ and
     * the closing call.
     *
     * @return array<string, mixed>
     */
    public static function content(string $slug, string $locale): array
    {
        $ar = $locale === 'ar';
        $common = [
            'eyebrow' => $ar ? 'دليل' : 'Guide',
            'h1' => self::title($slug, $locale),
            'steps_title' => $ar ? 'الخطوات' : 'The steps',
            'samples_title' => $ar ? 'اسمع النتيجة' : 'Hear the result',
            'faq_title' => $ar ? 'الأسئلة الشائعة' : 'Frequently asked questions',
            'cta_primary' => $ar ? 'افتح الاستوديو' : 'Open the studio',
            'published' => self::PAGES[$slug]['published'] ?? '',
            'updated' => self::PAGES[$slug]['updated'] ?? '',
        ];

        return $common + match ($slug) {
            'ai-voice-over-guide' => self::voiceOverGuide($locale),
            'egyptian-arabic-voice-over' => self::egyptianGuide($locale),
            default => [],
        };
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
        $tab = self::ui('generate_new_voice', $locale);
        $language = self::ui('voice_language', $locale);
        $dialect = self::ui('dialect', $locale);
        $voice = self::ui('voice_jump_label', $locale);
        $change = self::ui('voice_jump_change', $locale);
        $style = self::ui('performance_style', $locale);
        $emotion = self::ui('emotion', $locale);
        $reactions = (string) __('ui.dashboard.picker.toolbar_reactions', [], $locale);
        $pace = (string) __('ui.dashboard.picker.toolbar_voice', [], $locale);
        $generate = self::ui('generate_voice_now', $locale);
        $history = self::ui('tab_history', $locale);
        $download = self::ui('history_download', $locale);

        if ($ar) {
            return [
                'intro' => 'التعليق الصوتي بالذكاء الاصطناعي يحوّل نصك المكتوب إلى صوت طبيعي خلال ثوانٍ، دون استوديو تسجيل ولا مواعيد مع معلّق. هذا الدليل يأخذك من أول سطر في النص إلى ملف جاهز للنشر، مع ما يصنع الفرق بين صوت «مقروء» وصوت «مؤدّى».',
                'minutes' => 6,
                'steps' => [
                    ['title' => 'اكتب النص ليُسمع، لا ليُقرأ', 'body' => 'اجعل الجمل قصيرة، وفي كل جملة فكرة واحدة. اقرأ النص بصوتك مرة واحدة قبل أن تبدأ: الموضع الذي تتعثر فيه أنت سيتعثر فيه المستمع.'],
                    ['title' => 'افتح الاستوديو والصق النص', 'body' => "من لوحة التحكم اختر «{$tab}»، ثم الصق نصك في مربع النص.", 'image' => 'script'],
                    ['title' => 'اختر اللغة واللهجة', 'body' => "من «{$language}» اختر العربية أو الإنجليزية، ومن «{$dialect}» اختر لهجة جمهورك. في الاستوديو {$dialects} لهجة عربية إلى جانب الفصحى، و{$accents} لكنة إنجليزية.", 'image' => 'settings'],
                    ['title' => 'اختر الصوت', 'body' => "بجانب «{$voice}» اضغط «{$change}» واستمع إلى الأصوات قبل أن تختار. الصوت الدافئ يناسب القصص والمحتوى الإنساني، والصوت الواثق يناسب الإعلانات والعروض."],
                    ['title' => 'وجّه الأداء', 'body' => "من «{$style}» اختر أسلوباً مثل الإعلان أو السرد القصصي أو التعليم، ومن «{$emotion}» اختر الشعور العام للنص. في الاستوديو {$styles} أسلوب أداء و{$emotions} شعوراً."],
                    ['title' => 'أضف اللمسات داخل النص', 'body' => "من «{$reactions}» أضف ضحكة أو تنهيدة أو همسة في الموضع الذي تريده، ومن «{$pace}» اطلب من الصوت أن يبطئ أو يسرع أو يخفض نبرته. في الاستوديو {$sounds} صوتاً تكتبه داخل النص."],
                    ['title' => 'ولّد الصوت واستمع', 'body' => "اضغط «{$generate}» واستمع إلى النتيجة كاملة. إن لم يعجبك موضع، عدّل الجملة نفسها أو غيّر الأسلوب وولّد من جديد."],
                    ['title' => 'نزّل الملف', 'body' => "تجد كل ما ولّدته في «{$history}». اضغط «{$download}» لتحصل على الملف وتضعه في الفيديو أو الإعلان أو الدرس."],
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
                        'body' => [
                            'الفصحى تناسب الأخبار والمحتوى التعليمي والرسمي والجمهور الموزّع على أكثر من بلد. اللهجة تناسب الإعلانات ومحتوى التواصل وكل ما تريد أن يشعر المستمع بأنه موجّه إليه هو.',
                            'القاعدة العملية: تكلّم كما يتكلم جمهورك. إعلان لمتجر في الرياض يُكتب ويُنطق بالسعودية، وفيديو لجمهور مصري يُكتب ويُنطق بالمصرية.',
                        ],
                    ],
                    [
                        'title' => 'أين يُستخدم التعليق الصوتي بالذكاء الاصطناعي',
                        'list' => [
                            'الإعلانات المسموعة والمرئية، بلهجة كل سوق.',
                            'فيديوهات يوتيوب والمحتوى القصير.',
                            'الدورات والدروس والشروحات.',
                            'الكتب الصوتية والقصص.',
                            'رسائل الرد الآلي والترحيب الهاتفي.',
                        ],
                    ],
                    $dialogue || $cloning ? [
                        'title' => 'ما بعد الصوت الواحد',
                        'list' => array_values(array_filter([
                            $dialogue ? 'حوار بصوتين: للمقابلات والبودكاست والإعلانات الحوارية، تكتب لكل متحدث سطره.' : null,
                            $cloning ? 'استنساخ الصوت: تسجّل عينة قصيرة من صوتك وتستخدمه في أي نص.' : null,
                        ])),
                    ] : null,
                ])),
                'samples_note' => 'عينات حقيقية وُلّدت في الاستوديو، بمشاعر وأساليب أداء مختلفة.',
                'faqs' => [
                    ['question' => 'كم يستغرق إنتاج تعليق صوتي بالذكاء الاصطناعي؟', 'answer' => 'ثوانٍ للنص القصير. أغلب الوقت يذهب إلى كتابة النص وضبط الأداء، لا إلى التوليد نفسه.'],
                    ['question' => 'هل يبدو الصوت طبيعياً أم آلياً؟', 'answer' => 'يعتمد على النص والتوجيه: نص بجمل قصيرة وترقيم واضح، مع أسلوب أداء وشعور مناسبين، يعطي صوتاً قريباً من أداء المعلّق. استمع إلى العينات في هذه الصفحة واحكم بنفسك.'],
                    ['question' => 'هل أستطيع استخدام اللهجات العربية؟', 'answer' => "نعم: {$dialects} لهجة عربية إلى جانب الفصحى. وللحصول على أفضل نتيجة اكتب النص بكلمات اللهجة نفسها."],
                    ['question' => 'هل يمكن تجربة الأصوات قبل الاشتراك؟', 'answer' => 'نعم، يمكن للأعضاء الجدد تجربة الأصوات مرة واحدة في العرض التجريبي.'],
                ],
                'cta_title' => 'جرّب على نصك أنت',
                'cta_body' => 'الصق نصك، اختر اللهجة والصوت، واسمع النتيجة في ثوانٍ.',
            ];
        }

        return [
            'intro' => 'An AI voice-over turns your written script into natural speech in seconds, with no recording studio and no booking a voice artist. This guide takes you from the first line of the script to a file ready to publish, and shows what separates a voice that reads from a voice that performs.',
            'minutes' => 6,
            'steps' => [
                ['title' => 'Write for the ear, not the eye', 'body' => 'Keep sentences short, one idea in each. Read the script aloud once before you start: where you stumble, the listener will too.'],
                ['title' => 'Open the studio and paste the script', 'body' => "From your dashboard choose \"{$tab}\", then paste your script into the text box.", 'image' => 'script'],
                ['title' => 'Choose the language and the dialect', 'body' => "Under \"{$language}\" pick Arabic or English, and under \"{$dialect}\" pick the dialect your audience speaks. The studio has {$dialects} Arabic dialects besides Fusha, and {$accents} English accents.", 'image' => 'settings'],
                ['title' => 'Choose the voice', 'body' => "Next to \"{$voice}\" press \"{$change}\" and listen before you choose. A warm voice suits stories and human-interest content; a confident one suits ads and presentations."],
                ['title' => 'Direct the performance', 'body' => "Under \"{$style}\" pick a style such as advert, storytelling or teaching, and under \"{$emotion}\" set the overall feeling. The studio has {$styles} performance styles and {$emotions} emotions."],
                ['title' => 'Add touches inside the text', 'body' => "From \"{$reactions}\" add a laugh, a sigh or a whisper exactly where you want it, and from \"{$pace}\" ask the voice to slow down, speed up or lower its tone. The studio has {$sounds} sounds you can write into the text."],
                ['title' => 'Generate and listen', 'body' => "Press \"{$generate}\" and listen to the whole result. If one spot is off, edit that sentence or change the style and generate again."],
                ['title' => 'Download the file', 'body' => "Everything you generate is kept under \"{$history}\". Press \"{$download}\" to get the file and drop it into your video, ad or lesson."],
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
                    'body' => [
                        'Fusha (Modern Standard Arabic) suits news, education, formal content and audiences spread over several countries. A dialect suits ads, social content and anything you want the listener to feel was made for them.',
                        'The working rule: speak the way your audience speaks. An ad for a shop in Riyadh is written and voiced in Saudi Arabic; a video for an Egyptian audience is written and voiced in Egyptian.',
                    ],
                ],
                [
                    'title' => 'Where AI voice-overs are used',
                    'list' => [
                        'Audio and video ads, in each market\'s own dialect.',
                        'YouTube videos and short-form content.',
                        'Courses, lessons and explainers.',
                        'Audiobooks and stories.',
                        'Phone greetings and menu messages.',
                    ],
                ],
                $dialogue || $cloning ? [
                    'title' => 'Beyond a single voice',
                    'list' => array_values(array_filter([
                        $dialogue ? 'Two-voice dialogue: for interviews, podcasts and conversational ads, you write each speaker\'s lines.' : null,
                        $cloning ? 'Voice cloning: record a short sample of your own voice and use it for any script.' : null,
                    ])),
                ] : null,
            ])),
            'samples_note' => 'Real samples generated in the studio, in different emotions and performance styles.',
            'faqs' => [
                ['question' => 'How long does an AI voice-over take to produce?', 'answer' => 'Seconds for a short script. Most of the time goes into writing the script and directing the delivery, not into the generation itself.'],
                ['question' => 'Does it sound natural or robotic?', 'answer' => 'It depends on the script and the direction: short sentences and clear punctuation, with a fitting performance style and emotion, give a result close to a narrator\'s read. Listen to the samples on this page and judge for yourself.'],
                ['question' => 'Can I use Arabic dialects?', 'answer' => "Yes: {$dialects} Arabic dialects besides Fusha. For the most natural result, write the script in the dialect's own words."],
                ['question' => 'Can I try the voices before I subscribe?', 'answer' => 'Yes. New members can try the voices once in the demo.'],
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
        $names = array_map(fn (array $a): string => (string) $a[$ar ? 'ar' : 'en'], $accents);
        $firstNames = implode($ar ? '، ' : ', ', array_slice($names, 0, 4));
        $emotions = StudioFacts::emotions();
        $styles = StudioFacts::styles();
        $tab = self::ui('generate_new_voice', $locale);
        $language = self::ui('voice_language', $locale);
        $dialect = self::ui('dialect', $locale);
        $voice = self::ui('voice_jump_label', $locale);
        $change = self::ui('voice_jump_change', $locale);
        $style = self::ui('performance_style', $locale);
        $emotion = self::ui('emotion', $locale);
        $reactions = (string) __('ui.dashboard.picker.toolbar_reactions', [], $locale);
        $generate = self::ui('generate_voice_now', $locale);
        $history = self::ui('tab_history', $locale);
        $download = self::ui('history_download', $locale);

        if ($ar) {
            return [
                'intro' => 'اللهجة المصرية أكثر اللهجات العربية انتشاراً وفهماً، بفضل عقود من السينما والتلفزيون والأغاني. لذلك هي الاختيار الأول لإعلان أو فيديو يخاطب جمهوراً عربياً واسعاً. هذا الدليل يشرح كيف تحصل على تعليق صوتي مصري يبدو كابن البلد، لا فصحى بلكنة مصرية.',
                'minutes' => 5,
                'steps' => [
                    ['title' => 'افتح الاستوديو', 'body' => "من لوحة التحكم اختر «{$tab}»."],
                    ['title' => 'اختر العربية ثم اللكنة المصرية', 'body' => "من «{$language}» اختر العربية، ومن «{$dialect}» اختر المصرية. في الاستوديو {$count} لكنة مصرية، منها: {$firstNames}. القاهرية هي الأكثر أماناً لجمهور عام، والصعيدية أو الإسكندرانية حين تخاطب أهلها أو تريد شخصية بعينها.", 'image' => 'settings'],
                    ['title' => 'اختر الصوت', 'body' => "بجانب «{$voice}» اضغط «{$change}» واستمع. اختر الصوت الذي يشبه من تتخيله يقول نصك: شاب لمحتوى سريع، أو صوت هادئ ناضج لإعلان بنك أو عيادة."],
                    ['title' => 'اكتب النص بالعامية المصرية', 'body' => 'هذه أهم خطوة. اكتب كما يتكلم الناس: «عايز» لا «أريد»، و«دلوقتي» لا «الآن»، و«أوي» لا «جداً». الصوت يتبع ما تكتبه، فإن كتبت بالفصحى نطق الفصحى بنغمة مصرية.', 'image' => 'script-egyptian'],
                    ['title' => 'اضبط الأداء', 'body' => "من «{$style}» اختر الأسلوب: إعلان، سرد قصصي، تعليم أو حوار. ومن «{$emotion}» اختر الشعور. ومن «{$reactions}» أضف ضحكة في موضعها إن كان النص خفيف الدم."],
                    ['title' => 'ولّد واستمع ثم نزّل', 'body' => "اضغط «{$generate}». استمع إلى النتيجة كاملة، وعدّل ما يحتاج تعديلاً ثم ولّد من جديد. بعدها تجد الملف في «{$history}»، ومنه «{$download}»."],
                ],
                'sections' => [
                    [
                        'title' => 'اكتب كما يُنطق',
                        'body' => ['المصري يكتشف «العامية المترجمة» من أول جملة. هذه كلمات يومية يوجَّه الصوت إلى نطقها كما تُقال:'],
                        'words' => SeoDialectPages::content('egyptian', 'ar')['words'] ?? [],
                        'list' => [
                            'اكتب الكلمة كما تُقال، لا كما تُكتب في الفصحى.',
                            'استخدم التعبيرات اليومية، وتجنّب الجمل الرسمية الطويلة.',
                            'إن كان في النص اسم علامة أو منتج، اكتبه كما ينطقه الناس.',
                        ],
                    ],
                    [
                        'title' => 'أي لكنة مصرية تختار؟',
                        'list' => [
                            'القاهرية: الاختيار العام للإعلانات والمحتوى الموجّه إلى مصر كلها وإلى العالم العربي.',
                            'الصعيدية: حين تخاطب الصعيد، أو تريد شخصية صعيدية في قصة أو إعلان.',
                            'الإسكندرانية: للمحتوى المحلي في الإسكندرية أو لشخصية بحرية خفيفة الظل.',
                            'الشعبية الشبابية: لمحتوى التواصل السريع الموجّه إلى الشباب.',
                        ],
                    ],
                    [
                        'title' => 'أين يُستخدم التعليق الصوتي المصري',
                        'list' => [
                            'إعلانات السوشيال ميديا والراديو.',
                            'فيديوهات يوتيوب وتيك توك.',
                            'الدورات والشروحات الموجّهة إلى جمهور مصري.',
                            'رسائل الترحيب والرد الآلي للشركات.',
                        ],
                    ],
                ],
                'samples_note' => 'عينات مصرية حقيقية وُلّدت في الاستوديو.',
                'faqs' => [
                    ['question' => 'هل ينطق الصوت العامية المصرية فعلاً أم فصحى بلكنة؟', 'answer' => 'حين تختار المصرية في الاستوديو يُوجَّه الصوت إلى النطق والإيقاع المحليين. وللحصول على أفضل نتيجة اكتب النص نفسه بالعامية.'],
                    ['question' => 'كم لكنة مصرية في الاستوديو؟', 'answer' => "{$count} لكنة، منها: ".implode('، ', array_slice($names, 0, 6)).'.'],
                    ['question' => 'هل أستطيع التحكم في المشاعر والأداء؟', 'answer' => "نعم: {$emotions} شعوراً و{$styles} أسلوب أداء، ويمكنك كتابة الضحكة أو التنهيدة داخل النص."],
                    ['question' => 'هل يمكن التجربة قبل الاشتراك؟', 'answer' => 'نعم، يمكن للأعضاء الجدد تجربة الأصوات مرة واحدة في العرض التجريبي.'],
                ],
                'cta_title' => 'جرّب بنصك المصري',
                'cta_body' => 'الصق نصك، اختر اللكنة والصوت، واسمعه في ثوانٍ.',
            ];
        }

        return [
            'intro' => 'Egyptian Arabic is the most widely understood Arabic dialect, thanks to decades of Egyptian film, television and music. That makes it the first choice for an ad or a video that speaks to a broad Arab audience. This guide shows how to get an Egyptian voice-over that sounds like a local, not Fusha with an Egyptian accent.',
            'minutes' => 5,
            'steps' => [
                ['title' => 'Open the studio', 'body' => "From your dashboard choose \"{$tab}\"."],
                ['title' => 'Choose Arabic, then the Egyptian accent', 'body' => "Under \"{$language}\" pick Arabic, and under \"{$dialect}\" pick Egyptian. The studio has {$count} Egyptian accents, including {$firstNames}. Cairene is the safe choice for a general audience; Saidi or Alexandrian when you speak to those regions or want a particular character.", 'image' => 'settings'],
                ['title' => 'Choose the voice', 'body' => "Next to \"{$voice}\" press \"{$change}\" and listen. Pick the voice that sounds like the person you imagine saying your script: a young voice for fast content, a calm mature one for a bank or a clinic."],
                ['title' => 'Write the script in Egyptian Arabic', 'body' => 'This is the step that matters most. Write the way people talk: "عايز" for "I want", "دلوقتي" for "now", "أوي" for "very". The voice follows what you write, so a script in Fusha comes out as Fusha with an Egyptian tune.', 'image' => 'script-egyptian'],
                ['title' => 'Direct the delivery', 'body' => "Under \"{$style}\" pick the style: advert, storytelling, teaching or conversation. Under \"{$emotion}\" set the feeling. From \"{$reactions}\" add a laugh where it belongs if the script is playful."],
                ['title' => 'Generate, listen, then download', 'body' => "Press \"{$generate}\". Listen to the whole result, fix what needs fixing and generate again. The file is then under \"{$history}\", where you press \"{$download}\"."],
            ],
            'sections' => [
                [
                    'title' => 'Write it the way it is said',
                    'body' => ['An Egyptian listener spots "translated" dialect in the first sentence. These are everyday words the voices are directed to say the way they are spoken:'],
                    'words' => SeoDialectPages::content('egyptian', 'en')['words'] ?? [],
                    'list' => [
                        'Write each word as it is said, not as it is spelled in Fusha.',
                        'Use everyday expressions and avoid long formal sentences.',
                        'If the script names a brand or a product, write it the way people pronounce it.',
                    ],
                ],
                [
                    'title' => 'Which Egyptian accent should you choose?',
                    'list' => [
                        'Cairene: the general choice for ads and content aimed at all of Egypt and the wider Arab world.',
                        'Saidi: when you speak to Upper Egypt, or want an Upper Egyptian character in a story or an ad.',
                        'Alexandrian: for local content in Alexandria, or a light-hearted coastal character.',
                        'Street, youth: for fast social content aimed at young people.',
                    ],
                ],
                [
                    'title' => 'Where Egyptian voice-overs are used',
                    'list' => [
                        'Social media and radio ads.',
                        'YouTube and short-form videos.',
                        'Courses and explainers for an Egyptian audience.',
                        'Company phone greetings and menu messages.',
                    ],
                ],
            ],
            'samples_note' => 'Real Egyptian samples generated in the studio.',
            'faqs' => [
                ['question' => 'Does the voice really speak Egyptian Arabic, or Fusha with an accent?', 'answer' => 'When you choose Egyptian in the studio, the voice is directed to use local pronunciation and rhythm. For the most natural result, write the script itself in the dialect.'],
                ['question' => 'How many Egyptian accents does the studio have?', 'answer' => "{$count}, including ".implode(', ', array_slice($names, 0, 6)).'.'],
                ['question' => 'Can I control emotion and delivery?', 'answer' => "Yes: {$emotions} emotions and {$styles} performance styles, and you can write a laugh or a sigh into the text."],
                ['question' => 'Can I try it before I subscribe?', 'answer' => 'Yes. New members can try the voices once in the demo.'],
            ],
            'cta_title' => 'Try it with your Egyptian script',
            'cta_body' => 'Paste your script, choose the accent and the voice, and hear it in seconds.',
        ];
    }
}
