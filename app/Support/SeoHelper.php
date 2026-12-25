<?php

namespace App\Support;

use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\User;
use App\Support\Agents\AgentAccess;
use App\Support\Agents\HouseAgent;
use App\Support\InApp\InApp;
use App\Support\Ratings\ListenRatings;
use App\Support\WhatsApp\WhatsAppAccess;
use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Mcamara\LaravelLocalization\Facades\LaravelLocalization;

class SeoHelper
{
    private const DEFAULT_META_ROBOTS = 'index,follow,max-image-preview:large,max-snippet:-1,max-video-preview:-1';

    private const ALLOWED_CHANGE_FREQUENCIES = [
        'always',
        'hourly',
        'daily',
        'weekly',
        'monthly',
        'yearly',
        'never',
    ];

    /**
     * Canonical page registry used by SEO settings, sitemap generation, and fallback metadata.
     *
     * Built once for each web request and kept for the rest of it (PageDefinitionsMemo, which
     * also says when it is built again): the layout, the meta tags, the footer and the links ask
     * for it 15 to 21 times on one page.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function pageDefinitions(): array
    {
        return PageDefinitionsMemo::remember(fn (): array => self::buildPageDefinitions());
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function buildPageDefinitions(): array
    {
        return [
            'home' => [
                'label' => 'Home',
                'title' => 'Listen AI Text to Speech',
                'title_key' => 'ui.seo.home_title',
                'description' => 'Convert text into natural, multilingual speech with premium Arabic and English AI voices.',
                'description_key' => 'ui.seo.home_description',
                'robots' => self::DEFAULT_META_ROBOTS,
                'path' => '/',
                'localized' => true,
                'indexable' => true,
                'sitemap_priority' => 1.0,
                'sitemap_change_frequency' => 'daily',
            ],
            'pricing' => [
                'label' => 'Pricing',
                'title' => 'AI Text to Speech Pricing',
                'title_key' => 'ui.seo.pricing_title',
                'description' => 'Compare Listen plans and choose the right AI voice generation package for your workflow.',
                'description_key' => 'ui.seo.pricing_description',
                'robots' => self::DEFAULT_META_ROBOTS,
                'path' => '/pricing',
                'localized' => true,
                'indexable' => true,
                'sitemap_priority' => 0.9,
                'sitemap_change_frequency' => 'weekly',
            ],
            'samples' => [
                'label' => 'Voice samples',
                'title' => 'English AI Voice Samples: Accents, Moods and Conversations',
                'title_key' => 'ui.seo.samples_title',
                'description' => 'Hear Listen\'s English voices: accents from around the world, moods, two-voice conversations and sound environments.',
                'description_key' => 'ui.seo.samples_description',
                'robots' => self::DEFAULT_META_ROBOTS,
                'path' => '/voice-samples',
                'localized' => true,
                'indexable' => true,
                'sitemap_priority' => 0.9,
                'sitemap_change_frequency' => 'weekly',
            ],
            'contact' => [
                'label' => 'Contact',
                'title' => 'Contact Listen',
                'title_key' => 'ui.seo.contact_title',
                'description' => 'Contact the Listen team for support, sales questions, and partnership inquiries.',
                'description_key' => 'ui.seo.contact_description',
                'robots' => self::DEFAULT_META_ROBOTS,
                'path' => '/contact-us',
                'localized' => true,
                'indexable' => true,
                'sitemap_priority' => 0.7,
                'sitemap_change_frequency' => 'monthly',
            ],
            'extension' => [
                'label' => 'Browser Extension',
                'title' => 'Text to Speech Browser Extension',
                'title_key' => 'ui.seo.extension_title',
                'description' => 'Turn web pages into natural audio with the Listen browser extension for Arabic and English.',
                'description_key' => 'ui.seo.extension_description',
                'robots' => self::DEFAULT_META_ROBOTS,
                'path' => '/browsers-extension',
                'localized' => true,
                'indexable' => true,
                'sitemap_priority' => 0.8,
                'sitemap_change_frequency' => 'weekly',
            ],
            'developers' => [
                'label' => 'Developer API',
                'title' => 'Text to Speech API for Arabic and English',
                'title_key' => 'developers.docs.seo_title',
                'description' => 'The Listen text to speech API: Arabic dialects, English accents and the studio voices, metered on your plan credits.',
                'description_key' => 'developers.docs.seo_description',
                'robots' => self::DEFAULT_META_ROBOTS,
                'path' => '/developers',
                'localized' => true,
                'indexable' => true,
                'sitemap_priority' => 0.7,
                'sitemap_change_frequency' => 'monthly',
            ],
            'privacy' => [
                'label' => 'Privacy Policy',
                'title' => 'Privacy Policy',
                'title_key' => 'ui.seo.privacy_title',
                'description' => 'Read the Listen privacy policy to understand how user and usage data is handled.',
                'description_key' => 'ui.seo.privacy_description',
                'robots' => self::DEFAULT_META_ROBOTS,
                'path' => '/privacy-policy',
                'localized' => true,
                'indexable' => true,
                'sitemap_priority' => 0.3,
                'sitemap_change_frequency' => 'yearly',
            ],
            'terms' => [
                'label' => 'Terms of Service',
                'title' => 'Terms of Service',
                'title_key' => 'ui.seo.terms_title',
                'description' => 'Review the legal terms that govern using Listen services and products.',
                'description_key' => 'ui.seo.terms_description',
                'robots' => self::DEFAULT_META_ROBOTS,
                'path' => '/terms-of-service',
                'localized' => true,
                'indexable' => true,
                'sitemap_priority' => 0.3,
                'sitemap_change_frequency' => 'yearly',
            ],
            'cookies' => [
                'label' => 'Cookie Policy',
                'title' => 'Cookie Policy',
                'title_key' => 'ui.seo.cookies_title',
                'description' => 'Learn how Listen uses cookies and related technologies across the website.',
                'description_key' => 'ui.seo.cookies_description',
                'robots' => self::DEFAULT_META_ROBOTS,
                'path' => '/cookie-policy',
                'localized' => true,
                'indexable' => true,
                'sitemap_priority' => 0.3,
                'sitemap_change_frequency' => 'yearly',
            ],
            'ai_text_to_speech' => [
                'label' => 'AI Text to Speech',
                'title' => 'AI Text to Speech',
                'title_key' => 'ui.seo.ai_text_to_speech_title',
                'description' => 'Convert text to lifelike audio with Arabic and English AI text to speech built for creators and teams.',
                'description_key' => 'ui.seo.ai_text_to_speech_description',
                'robots' => self::DEFAULT_META_ROBOTS,
                'path' => '/ai-text-to-speech',
                'localized' => true,
                'indexable' => true,
                'sitemap_priority' => 0.85,
                'sitemap_change_frequency' => 'weekly',
            ],
            'ai_voice_generator' => [
                'label' => 'AI Voice Generator',
                'title' => 'AI Voice Generator',
                'title_key' => 'ui.seo.ai_voice_generator_title',
                'description' => 'Generate premium AI voices for narration, product videos, explainers, and multilingual content.',
                'description_key' => 'ui.seo.ai_voice_generator_description',
                'robots' => self::DEFAULT_META_ROBOTS,
                'path' => '/ai-voice-generator',
                'localized' => true,
                'indexable' => true,
                'sitemap_priority' => 0.85,
                'sitemap_change_frequency' => 'weekly',
            ],
            'text_to_speech_arabic' => [
                'label' => 'Arabic Text to Speech',
                'title' => 'Arabic Text to Speech',
                'title_key' => 'ui.seo.text_to_speech_arabic_title',
                'description' => 'Create natural Arabic text to speech audio with premium voices for content, products, and accessibility.',
                'description_key' => 'ui.seo.text_to_speech_arabic_description',
                'robots' => self::DEFAULT_META_ROBOTS,
                'path' => '/text-to-speech-arabic',
                'localized' => true,
                'indexable' => true,
                'sitemap_priority' => 0.82,
                'sitemap_change_frequency' => 'weekly',
            ],
            'text_to_speech' => [
                'label' => 'Text to Speech Online',
                'title' => 'Text to Speech Online in Arabic and English',
                'title_key' => 'ui.seo.text_to_speech_title',
                'description' => 'Turn writing into natural speech online: paste your text, pick a voice, a language and a dialect or accent, and download MP3.',
                'description_key' => 'ui.seo.text_to_speech_description',
                'robots' => self::DEFAULT_META_ROBOTS,
                'path' => '/text-to-speech',
                'localized' => true,
                'indexable' => true,
                'sitemap_priority' => 0.9,
                'sitemap_change_frequency' => 'weekly',
            ],
            // The old demo page's address, which only leads on to the dashboard: here so that it stays out
            // of the sitemap, where the owner's own lines may still name it. Nothing to edit in the admin.
            'demo' => [
                'label' => 'Old demo address',
                'title' => 'Studio',
                'description' => 'Turn text into speech in the studio.',
                'generated' => true,
                'robots' => 'noindex,nofollow,noarchive,nosnippet',
                'path' => '/demo',
                'localized' => true,
                'indexable' => false,
            ],
            // In search results once it is open to everyone; kept out while only the admin can try it.
            'dub' => [
                'label' => 'Dub my video',
                'title' => 'Dub My Video into Arabic or English',
                'title_key' => 'ui.dub.seo_title',
                'description' => 'Upload a short video and hear it dubbed into the Arabic dialect or English accent you choose.',
                'description_key' => 'ui.dub.seo_description',
                'robots' => StudioFacts::dubbing() ? self::DEFAULT_META_ROBOTS : 'noindex,nofollow,noarchive,nosnippet',
                'path' => '/dub-my-video',
                'localized' => true,
                'indexable' => StudioFacts::dubbing(),
                'sitemap_priority' => 0.8,
                'sitemap_change_frequency' => 'weekly',
            ],
            'login' => [
                'label' => 'Login',
                'title' => 'Sign In',
                'title_key' => 'ui.seo.login_title',
                'description' => 'Sign in to your Listen account and continue your voice generation workflow.',
                'description_key' => 'ui.seo.login_description',
                'robots' => 'noindex,nofollow,noarchive,nosnippet',
                'path' => '/login',
                'localized' => true,
                'indexable' => false,
            ],
            'register' => [
                'label' => 'Register',
                'title' => 'Create Account',
                'title_key' => 'ui.seo.register_title',
                'description' => 'Create a Listen account and start converting text into high-quality AI speech.',
                'description_key' => 'ui.seo.register_description',
                'robots' => 'noindex,nofollow,noarchive,nosnippet',
                'path' => '/register',
                'localized' => true,
                'indexable' => false,
            ],
            'forgot_password' => [
                'label' => 'Forgot password',
                'title' => 'Reset Your Password',
                'title_key' => 'ui.seo.forgot_password_title',
                'description' => 'Get a link by email to choose a new password for your Listen account.',
                'description_key' => 'ui.seo.forgot_password_description',
                'robots' => 'noindex,nofollow,noarchive,nosnippet',
                'path' => '/forgot-password',
                'localized' => true,
                'indexable' => false,
            ],
            'reset_password' => [
                'label' => 'New password',
                'title' => 'Choose a New Password',
                'title_key' => 'ui.seo.reset_password_title',
                'description' => 'Choose a new password for your Listen account.',
                'description_key' => 'ui.seo.reset_password_description',
                'robots' => 'noindex,nofollow,noarchive,nosnippet',
                'path' => '/reset-password',
                'localized' => true,
                'indexable' => false,
            ],
            'dashboard' => [
                'label' => 'Dashboard',
                'title' => 'Dashboard',
                'title_key' => 'ui.seo.dashboard_title',
                'description' => 'Manage audio jobs, voices, and account usage from your Listen dashboard.',
                'description_key' => 'ui.seo.dashboard_description',
                'robots' => 'noindex,nofollow,noarchive,nosnippet',
                'path' => '/dashboard',
                'localized' => true,
                'indexable' => false,
            ],
            'agents_landing' => [
                'label' => 'Voice agents',
                'title' => 'Voice agents that answer your customers in their dialect',
                'title_key' => 'agents_landing.meta_title',
                'description' => 'A voice agent for your business: it answers calls on your website, a link or a QR code, in your customers\' dialect, day and night.',
                'description_key' => 'agents_landing.meta_description',
                'keywords_key' => 'agents_landing.meta_keywords',
                // Its own picture when the page is shared (1200x630, in the page's language).
                'share_image' => 'images/og/listen-voice-agents-{locale}.png',
                // In search results while Agents are open to everyone (Agents → Settings).
                'robots' => AgentAccess::audience() === AgentAccess::AUDIENCE_EVERYONE ? self::DEFAULT_META_ROBOTS : 'noindex,nofollow,noarchive,nosnippet',
                'path' => '/voice-agents',
                'localized' => true,
                'indexable' => AgentAccess::audience() === AgentAccess::AUDIENCE_EVERYONE,
                'sitemap_priority' => 0.8,
                'sitemap_change_frequency' => 'monthly',
            ],
            'agents' => [
                'label' => 'Agents',
                'title' => 'Agents',
                'title_key' => 'agents.title',
                'description' => 'Voice agents that answer your customers in their dialect.',
                'description_key' => 'agents.subtitle',
                'robots' => 'noindex,nofollow,noarchive,nosnippet',
                'path' => '/agents',
                'localized' => true,
                'indexable' => false,
            ],
            'agent_talk' => [
                'label' => 'Talk',
                'title' => 'Talk to us',
                'title_key' => 'agents.widget_label',
                'description' => 'Talk to this business\'s voice assistant.',
                'description_key' => 'agents.talk_page_note',
                'robots' => 'noindex,nofollow,noarchive,nosnippet',
                'path' => '/talk',
                'localized' => false,
                'indexable' => false,
            ],
            'billing' => [
                'label' => 'Billing',
                'title' => 'Billing',
                'title_key' => 'ui.seo.billing_title',
                'description' => 'Manage Listen billing details, invoices, and subscription settings.',
                'description_key' => 'ui.seo.billing_description',
                'robots' => 'noindex,nofollow,noarchive,nosnippet',
                'path' => '/billing',
                'localized' => true,
                'indexable' => false,
            ],
            'manage_subscription' => [
                'label' => 'Manage Subscription',
                'title' => 'Manage Subscription',
                'title_key' => 'ui.seo.manage_subscription_title',
                'description' => 'Update or cancel your Listen subscription and payment preferences.',
                'description_key' => 'ui.seo.manage_subscription_description',
                'robots' => 'noindex,nofollow,noarchive,nosnippet',
                'path' => '/manage-subscription',
                'localized' => true,
                'indexable' => false,
            ],
            'upgrade' => [
                'label' => 'Upgrade',
                'title' => 'Upgrade',
                'title_key' => 'ui.seo.upgrade_title',
                'description' => 'Upgrade your Listen plan to unlock more monthly voice generation capacity.',
                'description_key' => 'ui.seo.upgrade_description',
                'robots' => 'noindex,nofollow,noarchive,nosnippet',
                'path' => '/upgrade',
                'localized' => true,
                'indexable' => false,
            ],
        ] + SeoDialectPages::pageDefinitions(self::DEFAULT_META_ROBOTS)
          + SeoEnglishPages::pageDefinitions(self::DEFAULT_META_ROBOTS)
          + SeoFeaturePages::pageDefinitions(self::DEFAULT_META_ROBOTS)
          + SeoComparePages::pageDefinitions(self::DEFAULT_META_ROBOTS)
          + SeoClaudePage::pageDefinitions(self::DEFAULT_META_ROBOTS)
          + SeoWhatsAppPage::pageDefinitions(self::DEFAULT_META_ROBOTS)
          + SeoGuides::pageDefinitions(self::DEFAULT_META_ROBOTS);
    }

    /**
     * Pages edited one by one in the admin SEO settings. Generated pages (the
     * Arabic dialect pages) take their metadata from SeoDialectPages instead.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function adminPageDefinitions(): array
    {
        return array_filter(
            self::pageDefinitions(),
            static fn (array $definition): bool => ! ($definition['generated'] ?? false)
        );
    }

    /**
     * Default SEO landing page content used by public pages and prefilled in admin SEO settings.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    public static function landingPageContentDefaults(): array
    {
        return [
            'ai_text_to_speech' => [
                'en' => [
                    'eyebrow' => 'AI Text to Speech',
                    'h1' => 'AI Text to Speech for Arabic and English Content Teams',
                    'intro' => 'Listen helps teams turn scripts, articles, help-center content, and product copy into natural audio with reliable quality and fast production turnaround.',
                    'highlights_title' => 'Why teams choose this workflow',
                    'highlights_intro' => 'Built for real production output, not one-off experiments.',
                    'highlights' => [
                        ['title' => 'Natural bilingual output', 'body' => 'Generate polished Arabic and English speech from one platform with consistent tone and clarity.'],
                        ['title' => 'Production-ready speed', 'body' => 'Move from text draft to publishable audio quickly when campaigns, product copy, or docs change.'],
                        ['title' => 'Designed for modern teams', 'body' => 'Support product, growth, support, and education teams with one shared voice workflow.'],
                    ],
                    'use_cases_title' => 'Practical use cases',
                    'use_cases_intro' => 'Use the same pipeline across core customer touchpoints.',
                    'use_cases' => [
                        ['title' => 'Product onboarding audio', 'body' => 'Turn onboarding steps and walkthrough scripts into clear voice guidance for faster product adoption.'],
                        ['title' => 'Marketing and landing pages', 'body' => 'Add voice narration to campaigns, feature pages, and launch content with a premium branded tone.'],
                        ['title' => 'Support and knowledge bases', 'body' => 'Convert help-center articles into audio to improve accessibility and reduce reading friction.'],
                        ['title' => 'Internal training content', 'body' => 'Create consistent voiceovers for SOPs, team training, and operational documentation.'],
                    ],
                    'faq_title' => 'Frequently asked questions',
                    'faqs' => [
                        ['question' => 'What is AI text to speech used for?', 'answer' => 'Teams use AI text to speech to convert written content into spoken audio for products, marketing, support, and training.'],
                        ['question' => 'Which languages does Listen speak?', 'answer' => 'Arabic, in Fusha and '.DialectCounts::arabic().'+ regional accents, and English in more than '.DialectCounts::english().' accents, from American and British to English with a Spanish, French or Arabic accent.'],
                        ['question' => 'Can I test before I commit to a paid plan?', 'answer' => 'Yes. New members get one-time free characters to try the voices before choosing a plan.'],
                        ['question' => 'Who is this page for?', 'answer' => 'It is ideal for creators, startups, product teams, agencies, and organizations that publish multilingual audio content.'],
                    ],
                    'cta_title' => 'Start generating production-ready audio',
                    'cta_body' => 'Launch your next voice workflow with Listen and move from text to publishable audio in minutes.',
                    'cta_primary' => 'Create your account',
                ],
                'ar' => [
                    'eyebrow' => 'تحويل النص إلى صوت',
                    'h1' => 'تحويل النص إلى صوت بالذكاء الاصطناعي لفرق المحتوى العربية والإنجليزية',
                    'intro' => 'تساعدك منصة إسمع على تحويل النصوص والمقالات ورسائل المنتج ومحتوى الدعم إلى صوت طبيعي بجودة ثابتة وسرعة مناسبة للإنتاج الفعلي.',
                    'highlights_title' => 'لماذا تعتمد الفرق هذا المسار',
                    'highlights_intro' => 'مناسب للتنفيذ اليومي داخل فرق المنتج والمحتوى، وليس مجرد تجربة مؤقتة.',
                    'highlights' => [
                        ['title' => 'مخرجات ثنائية اللغة بطابع طبيعي', 'body' => 'أنشئ صوتاً احترافياً بالعربية والإنجليزية من منصة واحدة مع نبرة متناسقة ووضوح عالٍ.'],
                        ['title' => 'سرعة مناسبة للإنتاج', 'body' => 'انتقل من النص إلى صوت قابل للنشر بسرعة عند تحديث الحملات أو محتوى المنتج أو التوثيق.'],
                        ['title' => 'مصمم لفرق العمل الحديثة', 'body' => 'خدم فرق المنتج والنمو والدعم والتدريب عبر سير عمل واحد قابل للتوسع.'],
                    ],
                    'use_cases_title' => 'حالات استخدام عملية',
                    'use_cases_intro' => 'طبّق نفس المسار على أهم نقاط التواصل مع المستخدم.',
                    'use_cases' => [
                        ['title' => 'الصوت داخل تجربة البدء بالمنتج', 'body' => 'حوّل خطوات الإعداد والشروحات إلى صوت واضح يساعد المستخدمين على الفهم السريع.'],
                        ['title' => 'محتوى التسويق وصفحات الهبوط', 'body' => 'أضف تعليقاً صوتياً احترافياً للحملات وصفحات الميزات ومحتوى الإطلاق.'],
                        ['title' => 'الدعم وقاعدة المعرفة', 'body' => 'حوّل مقالات المساعدة إلى صوت لتحسين الوصول وتقليل الجهد على المستخدم.'],
                        ['title' => 'التدريب الداخلي والتشغيلي', 'body' => 'أنشئ مقاطع صوتية موحدة لعمليات التدريب والإجراءات الداخلية.'],
                    ],
                    'faq_title' => 'الأسئلة الشائعة',
                    'faqs' => [
                        ['question' => 'في ماذا يُستخدم تحويل النص إلى صوت بالذكاء الاصطناعي؟', 'answer' => 'يُستخدم لتحويل المحتوى المكتوب إلى صوت في المنتجات، والتسويق، والدعم، والتدريب، وتجارب الوصول الرقمي.'],
                        ['question' => 'ما اللغات التي تتحدث بها منصة إسمع؟', 'answer' => 'العربية بالفصحى وبـ'.DialectCounts::arabic().' لكنة محلية، والإنجليزية بأكثر من '.DialectCounts::english().' لكنة، من الأمريكية والبريطانية إلى الإنجليزية بلكنة إسبانية أو فرنسية أو عربية.'],
                        ['question' => 'هل يمكن التجربة قبل الاشتراك المدفوع؟', 'answer' => 'نعم، يحصل الأعضاء الجدد على أحرف مجانية لمرة واحدة لتجربة الأصوات قبل اختيار الباقة.'],
                        ['question' => 'لمن تناسب هذه الصفحة؟', 'answer' => 'تناسب صناع المحتوى، والشركات الناشئة، وفرق المنتجات، والجهات التعليمية، والفرق التي تعمل بلغتين.'],
                    ],
                    'cta_title' => 'ابدأ إنتاج صوت جاهز للنشر',
                    'cta_body' => 'ابدأ مع منصة إسمع وحوّل النص إلى صوت احترافي خلال دقائق.',
                    'cta_primary' => 'أنشئ حسابك',
                ],
            ],
            'ai_voice_generator' => [
                'en' => [
                    'eyebrow' => 'AI Voice Generator',
                    'h1' => 'AI Voice Generator for Demos, Ads, Courses, and Product UX',
                    'intro' => 'Create natural AI voiceovers for launches, explainers, social campaigns, and customer education with a workflow built for high-output teams.',
                    'highlights_title' => 'What makes this generator different',
                    'highlights_intro' => 'Optimized for quality, speed, and repeatable production.',
                    'highlights' => [
                        ['title' => 'Consistent brand voice', 'body' => 'Keep tone and quality aligned across campaigns, onboarding, training, and customer communication.'],
                        ['title' => 'Arabic + English from one stack', 'body' => 'Serve regional and global audiences without splitting your production flow across multiple tools.'],
                        ['title' => 'Fast revision cycles', 'body' => 'Regenerate clips quickly when scripts change, offers update, or product messaging evolves.'],
                    ],
                    'use_cases_title' => 'Where teams use it most',
                    'use_cases_intro' => 'A practical generator for growth, product, and operations.',
                    'use_cases' => [
                        ['title' => 'Product demos and launch videos', 'body' => 'Create clear narration for feature launches, onboarding walkthroughs, and in-app education.'],
                        ['title' => 'Performance marketing creatives', 'body' => 'Produce voiceovers for paid ads, social media variants, and multilingual campaign assets.'],
                        ['title' => 'Training and enablement', 'body' => 'Generate voice content for sales onboarding, support training, and internal learning paths.'],
                        ['title' => 'Customer communication content', 'body' => 'Use high-quality voice in help content, updates, and product explainers for better retention.'],
                    ],
                    'faq_title' => 'Frequently asked questions',
                    'faqs' => [
                        ['question' => 'What does an AI voice generator do?', 'answer' => 'It converts written scripts into spoken audio that can be used in media, product experiences, onboarding, and operations.'],
                        ['question' => 'Why use Listen instead of generic tools?', 'answer' => 'Listen focuses on premium Arabic and English output, production-ready speed, and a workflow built for teams.'],
                        ['question' => 'Can I use this for marketing content?', 'answer' => 'Yes. It is built for ads, explainers, social campaigns, and landing page media.'],
                        ['question' => 'Can this connect with the rest of the product flow?', 'answer' => 'Yes. It fits naturally with the pricing page, dashboard, and browser extension experience.'],
                    ],
                    'cta_title' => 'Generate your next campaign voiceover faster',
                    'cta_body' => 'Start with Listen and produce premium AI voice content without slowing your release cycle.',
                    'cta_primary' => 'Try Listen now',
                ],
                'ar' => [
                    'eyebrow' => 'مولد الأصوات بالذكاء الاصطناعي',
                    'h1' => 'مولد أصوات بالذكاء الاصطناعي للشروحات والحملات وتجارب المنتج',
                    'intro' => 'أنشئ تعليقات صوتية طبيعية للإطلاقات والمحتوى التسويقي وتجارب العملاء عبر سير عمل سريع يناسب الفرق ذات الإنتاج المرتفع.',
                    'highlights_title' => 'ما الذي يميز هذا المولد',
                    'highlights_intro' => 'مبني على جودة ثابتة وسرعة تنفيذ وتحديثات متكررة بلا تعقيد.',
                    'highlights' => [
                        ['title' => 'نبرة متناسقة للعلامة التجارية', 'body' => 'حافظ على نفس الطابع والجودة عبر الحملات ورسائل المنتج ومحتوى التدريب والدعم.'],
                        ['title' => 'العربية والإنجليزية من منصة واحدة', 'body' => 'اخدم الجمهور المحلي والدولي بدون تقسيم مسار الإنتاج بين أدوات متعددة.'],
                        ['title' => 'دورات تعديل سريعة', 'body' => 'أعد توليد المقاطع فوراً عند تحديث النصوص أو تغيّر العروض أو تطوير الرسائل.'],
                    ],
                    'use_cases_title' => 'أين تستخدمه الفرق غالباً',
                    'use_cases_intro' => 'أداة عملية لفرق النمو والمنتج والعمليات.',
                    'use_cases' => [
                        ['title' => 'فيديوهات الشرح وإطلاق الميزات', 'body' => 'أنشئ صوتاً واضحاً لفيديوهات التعريف بالميزات وتجربة البدء داخل المنتج.'],
                        ['title' => 'محتوى الحملات التسويقية', 'body' => 'أنتج تعليقات صوتية للإعلانات المدفوعة والمحتوى الاجتماعي والنسخ متعددة اللغة.'],
                        ['title' => 'التدريب والتمكين الداخلي', 'body' => 'ولّد محتوى صوتياً لمسارات التدريب الداخلي وتأهيل فرق المبيعات والدعم.'],
                        ['title' => 'محتوى التواصل مع العملاء', 'body' => 'استخدم صوتاً احترافياً في الشروحات والتحديثات ومحتوى المساعدة لرفع جودة التجربة.'],
                    ],
                    'faq_title' => 'الأسئلة الشائعة',
                    'faqs' => [
                        ['question' => 'ما وظيفة مولد الأصوات بالذكاء الاصطناعي؟', 'answer' => 'يحوّل النصوص المكتوبة إلى صوت قابل للاستخدام في الفيديوهات والمنتجات والتدريب والمحتوى التشغيلي.'],
                        ['question' => 'لماذا أستخدم منصة إسمع بدلاً من الأدوات العامة؟', 'answer' => 'لأن منصة إسمع تركّز على جودة عربية وإنجليزية مرتفعة وسير عمل مناسب للتشغيل الحقيقي داخل الفرق.'],
                        ['question' => 'هل يصلح للمحتوى التسويقي؟', 'answer' => 'نعم، مناسب للإعلانات، وفيديوهات الشرح، والمحتوى الاجتماعي، وصفحات الهبوط.'],
                        ['question' => 'هل يتكامل مع باقي مسار المنتج؟', 'answer' => 'نعم، يرتبط بشكل طبيعي بصفحة الأسعار ولوحة التحكم وصفحة إضافة المتصفح.'],
                    ],
                    'cta_title' => 'أنشئ الصوت التالي لحملتك بسرعة أكبر',
                    'cta_body' => 'ابدأ مع منصة إسمع وأنشئ مخرجات صوتية احترافية دون تعطيل سرعة التنفيذ داخل فريقك.',
                    'cta_primary' => 'ابدأ الآن مع منصة إسمع',
                ],
            ],
            'text_to_speech_arabic' => [
                'en' => [
                    'eyebrow' => 'Arabic Text to Speech',
                    'h1' => 'Arabic Text to Speech for Clear, Natural, Product-Ready Audio',
                    'intro' => 'Create Arabic audio for onboarding, education, media, and accessibility with a reliable workflow built for modern product and content teams.',
                    'highlights_title' => 'Built for Arabic-first quality',
                    'highlights_intro' => 'Deliver Arabic audio that sounds polished and ready for public use.',
                    'highlights' => [
                        ['title' => 'Natural Arabic delivery', 'body' => 'Generate Arabic output with clear pronunciation and a professional listening experience.'],
                        ['title' => 'Ready for production workflows', 'body' => 'Use one platform across product content, support assets, and customer-facing media.'],
                        ['title' => 'Fast path from text to audio', 'body' => 'Go from written Arabic to publishable voice quickly without a complex pipeline.'],
                    ],
                    'use_cases_title' => 'Common Arabic TTS use cases',
                    'use_cases_intro' => 'Useful across education, product, media, and support.',
                    'use_cases' => [
                        ['title' => 'Arabic onboarding and explainers', 'body' => 'Turn product walkthroughs and onboarding instructions into high-quality Arabic narration.'],
                        ['title' => 'Learning and training content', 'body' => 'Publish Arabic lessons, internal training modules, and educational voice content efficiently.'],
                        ['title' => 'Accessible website content', 'body' => 'Provide spoken Arabic versions of written pages to improve accessibility and engagement.'],
                        ['title' => 'Customer support playback', 'body' => 'Convert key Arabic support content into audio for easier consumption and faster resolution.'],
                    ],
                    'faq_title' => 'Frequently asked questions',
                    'faqs' => [
                        ['question' => 'Is this page focused on Arabic audio generation?', 'answer' => 'Yes. This page targets Arabic text to speech use cases where quality and production reliability matter.'],
                        ['question' => 'Can Listen also support English?', 'answer' => 'Yes. Listen supports both Arabic and English, while this page is focused on Arabic-first intent.'],
                        ['question' => 'Who benefits most from Arabic text to speech?', 'answer' => 'Product teams, educators, media creators, customer-support teams, and businesses serving Arabic-speaking audiences.'],
                        ['question' => 'Can I compare plans before starting?', 'answer' => 'Yes. You can review pricing, try the voices with one-time free characters, and choose the plan that fits your usage volume.'],
                    ],
                    'cta_title' => 'Launch Arabic voice content with confidence',
                    'cta_body' => 'Use Listen to transform written Arabic into premium voice output for products, content, and customer communication.',
                    'cta_primary' => 'Start with Listen',
                ],
                'ar' => [
                    'eyebrow' => 'تحويل النص العربي إلى صوت',
                    'h1' => 'تحويل النص العربي إلى كلام بصوت طبيعي وبكل اللهجات الرئيسية',
                    'intro' => 'اكتب أو الصق أي نص عربي، فصحى أو عامية، واحصل على صوت بشري طبيعي بنطق صحيح خلال ثوانٍ. منصة إسمع مبنية للعربية أولاً، وتدعم الفصحى و'.DialectCounts::arabic().' لكنة عربية من مصر والخليج والشام والعراق والمغرب العربي.',
                    'highlights_title' => 'لماذا منصة إسمع للنص العربي؟',
                    'highlights_intro' => 'لأن العربية ليست لغة إضافية عندنا، بل اللغة الأساسية.',
                    'highlights' => [
                        ['title' => 'نطق عربي صحيح', 'body' => 'مخارج حروف واضحة، ونطق سليم للأسماء والأرقام والتواريخ في النص العربي.'],
                        ['title' => 'الفصحى وكل اللهجات الرئيسية', 'body' => 'اختر الفصحى للمحتوى الرسمي والتعليمي، أو لهجة جمهورك: الخليجية أو الشامية أو المصرية أو العراقية أو المغاربية.'],
                        ['title' => 'تحكم في الأداء والمشاعر', 'body' => 'اختر أسلوب الإلقاء: إعلاني، قصصي، تعليمي، أو حواري، مع تحديد النبرة والمشاعر.'],
                    ],
                    'use_cases_title' => 'استخدامات تحويل النص العربي إلى صوت',
                    'use_cases_intro' => 'من المحتوى التعليمي إلى الإعلانات.',
                    'use_cases' => [
                        ['title' => 'التعليق الصوتي للفيديو', 'body' => 'تعليق صوتي عربي لفيديوهات التواصل الاجتماعي والإعلانات.'],
                        ['title' => 'الكتب الصوتية والمقالات', 'body' => 'حوّل الكتب والمقالات والقصص العربية إلى محتوى مسموع.'],
                        ['title' => 'التعليم والدورات', 'body' => 'دروس مسموعة بالفصحى أو باللهجة القريبة من الطلاب.'],
                        ['title' => 'إمكانية الوصول', 'body' => 'قراءة صفحات الويب والنصوص بصوت عالٍ لضعاف البصر ومن يفضّلون الاستماع، عبر إضافة المتصفح.'],
                    ],
                    'faq_title' => 'الأسئلة الشائعة',
                    'faqs' => [
                        ['question' => 'كيف أحول نص عربي إلى صوت؟', 'answer' => 'أنشئ حساباً واختر باقة مدفوعة، الصق النص، اختر الصوت واللهجة، ثم اضغط توليد وحمّل الملف بصيغة MP3.'],
                        ['question' => 'هل يدعم التشكيل والنص غير المشكول؟', 'answer' => 'نعم، يقرأ النص المشكول وغير المشكول. إضافة التشكيل على الكلمات الملتبسة تساعد على نطق أدق.'],
                        ['question' => 'هل يمكن تحويل النص إلى صوت باللهجة السعودية أو المصرية أو المغربية؟', 'answer' => 'نعم، اختر اللهجة من الاستوديو: لهجات الخليج (السعودية بلكناتها، الإماراتية، الكويتية، القطرية، البحرينية، العُمانية)، والشام، ومصر والسودان، والعراق واليمن، والمغرب العربي.'],
                        ['question' => 'هل يمكن التجربة قبل الاشتراك؟', 'answer' => 'نعم، يحصل الأعضاء الجدد على أحرف مجانية لمرة واحدة لتجربة الأصوات، ثم تختار الباقة التي تناسب الرصيد الذي تحتاجه.'],
                    ],
                    'cta_title' => 'حوّل نصك العربي إلى صوت الآن',
                    'cta_body' => 'أنشئ حسابك واسمع نصك بصوت عربي طبيعي خلال ثوانٍ.',
                    'cta_primary' => 'أنشئ حسابك',
                ],
            ],
            'text_to_speech' => [
                'en' => [
                    'eyebrow' => 'Text to Speech Online',
                    'h1' => 'Text to Speech Online with Natural Arabic and English Voices',
                    'intro' => 'Paste any text, choose a voice, and get natural-sounding speech in seconds. Listen reads English and Arabic, including Fusha and '.DialectCounts::arabic().'+ Arabic accents and more than '.DialectCounts::english().' English accents, and gives you an MP3 you can download and use.',
                    'highlights_title' => 'Why use Listen for text to speech',
                    'highlights_intro' => 'Human-sounding voices without the robotic tone.',
                    'highlights' => [
                        ['title' => 'Natural HD voices', 'body' => 'Choose Standard voices for everyday reading or HD voices with emotion and performance styles for professional voiceovers.'],
                        ['title' => 'English and Arabic, every major dialect', 'body' => 'More than '.DialectCounts::english().' English accents including American, British and Australian, plus Modern Standard Arabic and Gulf, Levantine, Egyptian, Iraqi and Maghrebi dialects.'],
                        ['title' => 'Translate, then speak', 'body' => 'Write in one language and get audio in the other with built-in translation.'],
                    ],
                    'use_cases_title' => 'What people use it for',
                    'use_cases_intro' => 'From quick listening to finished voiceovers.',
                    'use_cases' => [
                        ['title' => 'Video voiceovers', 'body' => 'Narration for social media videos, ads and product videos.'],
                        ['title' => 'Listening instead of reading', 'body' => 'Have articles, documents and web pages read aloud, including with the Chrome extension.'],
                        ['title' => 'E-learning and training', 'body' => 'Turn lessons and training scripts into clear spoken audio.'],
                        ['title' => 'Apps and customer service', 'body' => 'Voice prompts, IVR menus and announcements in English and Arabic.'],
                    ],
                    'faq_title' => 'Frequently asked questions',
                    'faqs' => [
                        ['question' => 'Can I try Listen before I pay?', 'answer' => 'Yes. New members get one-time free characters to try the voices. Plans add monthly credits, premium voices, dialects, accents and emotions.'],
                        ['question' => 'How do I convert text to speech?', 'answer' => 'Sign up and choose a paid plan, paste your text, pick a language, voice and dialect, then generate and download the MP3.'],
                        ['question' => 'Which languages are supported?', 'answer' => 'Arabic, including Modern Standard Arabic and dialects from Egypt, the Gulf, the Levant, Iraq, Yemen, Sudan and the Maghreb, and English in more than '.DialectCounts::english().' accents.'],
                        ['question' => 'Can I read web pages aloud?', 'answer' => 'Yes. The Listen Reader Chrome extension reads selected text on any page.'],
                    ],
                    'cta_title' => 'Turn your text into speech now',
                    'cta_body' => 'Create your account and hear your first audio in seconds.',
                    'cta_primary' => 'Create your account',
                ],
                'ar' => [
                    'eyebrow' => 'تحويل النص إلى كلام',
                    'h1' => 'تحويل النص إلى كلام أونلاين بصوت عربي وإنجليزي طبيعي',
                    'intro' => 'الصق أي نص، اختر الصوت، واحصل على كلام طبيعي خلال ثوانٍ. منصة إسمع تقرأ العربية والإنجليزية، بالفصحى وبـ'.DialectCounts::arabic().' لكنة عربية وأكثر من '.DialectCounts::english().' لكنة إنجليزية، وتعطيك ملف MP3 جاهزاً للتحميل والاستخدام.',
                    'highlights_title' => 'لماذا منصة إسمع لتحويل الكتابة إلى صوت',
                    'highlights_intro' => 'أصوات تشبه البشر، بلا نبرة آلية.',
                    'highlights' => [
                        ['title' => 'أصوات طبيعية عالية الدقة', 'body' => 'أصوات قياسية للقراءة اليومية، وأصوات عالية الدقة بالمشاعر وأساليب الأداء للتعليق الصوتي الاحترافي.'],
                        ['title' => 'العربية بكل لهجاتها الرئيسية والإنجليزية', 'body' => 'الفصحى، ولهجات الخليج والشام ومصر والعراق والمغرب العربي، وأكثر من '.DialectCounts::english().' لكنة إنجليزية منها الأمريكية والبريطانية والأسترالية.'],
                        ['title' => 'ترجم ثم حوّل إلى صوت', 'body' => 'اكتب بلغة واحصل على الصوت باللغة الأخرى عبر الترجمة المدمجة.'],
                    ],
                    'use_cases_title' => 'فيم يُستخدم',
                    'use_cases_intro' => 'من الاستماع السريع إلى التعليق الصوتي الجاهز للنشر.',
                    'use_cases' => [
                        ['title' => 'التعليق الصوتي للفيديو', 'body' => 'تعليق صوتي لفيديوهات التواصل الاجتماعي والإعلانات وفيديوهات المنتجات.'],
                        ['title' => 'الاستماع بدل القراءة', 'body' => 'استمع إلى المقالات والمستندات وصفحات الويب، مع إضافة كروم للقراءة بصوت عالٍ.'],
                        ['title' => 'التعليم والتدريب', 'body' => 'حوّل الدروس ونصوص التدريب إلى صوت واضح.'],
                        ['title' => 'التطبيقات وخدمة العملاء', 'body' => 'رسائل صوتية وقوائم رد آلي وإعلانات بالعربية والإنجليزية.'],
                    ],
                    'faq_title' => 'الأسئلة الشائعة',
                    'faqs' => [
                        ['question' => 'هل يمكن تجربة منصة إسمع قبل الدفع؟', 'answer' => 'نعم، يحصل الأعضاء الجدد على أحرف مجانية لمرة واحدة لتجربة الأصوات. الباقات تضيف رصيداً شهرياً وأصواتاً مميزة ولهجات ولكنات ومشاعر.'],
                        ['question' => 'كيف أحول الكتابة إلى صوت؟', 'answer' => 'سجّل حساباً واختر باقة مدفوعة، الصق النص، اختر اللغة والصوت واللهجة، ثم اضغط توليد وحمّل ملف MP3.'],
                        ['question' => 'ما اللغات المدعومة؟', 'answer' => 'العربية بالفصحى ولهجات مصر والخليج والشام والعراق واليمن والسودان والمغرب العربي، والإنجليزية بأكثر من '.DialectCounts::english().' لكنة.'],
                        ['question' => 'هل يمكن قراءة صفحات الويب بصوت عالٍ؟', 'answer' => 'نعم، إضافة إسمع لمتصفح كروم تقرأ أي نص تحدده على أي صفحة.'],
                    ],
                    'cta_title' => 'حوّل نصك إلى كلام الآن',
                    'cta_body' => 'أنشئ حسابك واسمع أول مقطع صوتي خلال ثوانٍ.',
                    'cta_primary' => 'أنشئ حسابك',
                ],
            ],
        ];
    }

    /**
     * Build default sitemap entries.
     *
     * @return array<int, array{path:string,priority:float,change_frequency:string}>
     */
    public static function defaultSitemapEntries(): array
    {
        return [];
    }

    /**
     * Default sitemap text shown in dashboard.
     */
    public static function defaultSitemapEntriesText(): string
    {
        return implode("\n", array_map(
            fn (array $entry) => "{$entry['path']}|{$entry['priority']}|{$entry['change_frequency']}",
            self::defaultSitemapEntries()
        ));
    }

    public static function defaultSitemapExcludedPathsText(): string
    {
        return '';
    }

    public static function includeNonIndexablePagesInSitemap(): bool
    {
        return (string) SiteSetting::get('sitemap_include_non_indexable', '1') === '1';
    }

    /**
     * Parse sitemap entries from dashboard setting.
     *
     * Each line format: /path|priority|change_frequency
     *
     * @return array<int, array{path:string,priority:float,change_frequency:string}>
     */
    public static function sitemapEntries(): array
    {
        $raw = trim((string) SiteSetting::get('sitemap_paths', ''));
        if ($raw === '') {
            return [];
        }

        $entries = [];
        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $parts = array_map('trim', explode('|', $line));
            $path = (string) ($parts[0] ?? '');
            if ($path === '') {
                continue;
            }

            $priority = isset($parts[1]) && is_numeric($parts[1]) ? (float) $parts[1] : 0.5;
            $priority = max(0.0, min(1.0, $priority));

            $frequency = strtolower((string) ($parts[2] ?? 'weekly'));
            if (! in_array($frequency, self::ALLOWED_CHANGE_FREQUENCIES, true)) {
                $frequency = 'weekly';
            }

            if (! Str::startsWith($path, ['http://', 'https://'])) {
                $path = '/'.ltrim($path, '/');
            }

            if (! self::isSitemapEntryAllowed($path)) {
                continue;
            }

            $entries[] = [
                'path' => $path,
                'priority' => $priority,
                'change_frequency' => $frequency,
            ];
        }

        return $entries;
    }

    /**
     * @return array<int, array{page:string,locale:string,url:string,priority:float,change_frequency:string,lastmod:Carbon,alternates:array<string,string>}>
     */
    public static function publicSitemapEntries(): array
    {
        $entries = [];
        $seenUrls = [];
        $append = static function (array $entry) use (&$entries, &$seenUrls): void {
            $url = trim((string) ($entry['url'] ?? ''));
            if ($url === '') {
                return;
            }

            $key = self::sitemapUrlKey($url);
            if (isset($seenUrls[$key])) {
                return;
            }

            $seenUrls[$key] = true;
            $entries[] = $entry;
        };

        $includeNonIndexable = self::includeNonIndexablePagesInSitemap();

        foreach (self::pageDefinitions() as $page => $definition) {
            if (! $includeNonIndexable && ! ($definition['indexable'] ?? false)) {
                continue;
            }

            // A URL marked noindex in the sitemap is a contradiction Google reports as an error.
            if (str_contains(strtolower(self::robots($page)), 'noindex')) {
                continue;
            }

            foreach (self::pageLocales($page) as $locale) {
                $append([
                    'page' => $page,
                    'locale' => $locale,
                    'url' => self::pageUrl($page, $locale),
                    'priority' => self::sitemapPriorityForPage($page, $definition),
                    'change_frequency' => self::sitemapChangeFrequencyForPage($page, $definition),
                    'lastmod' => self::pageLastModified($page),
                    'alternates' => self::hreflangMap($page),
                ]);
            }
        }

        foreach (self::sitemapEntries() as $entry) {
            if (self::isNoindexPath($entry['path'])) {
                continue;
            }

            $append([
                'page' => '',
                'locale' => '',
                'url' => Str::startsWith($entry['path'], ['http://', 'https://']) ? $entry['path'] : self::canonicalUrl($entry['path']),
                'priority' => (float) $entry['priority'],
                'change_frequency' => (string) $entry['change_frequency'],
                'lastmod' => self::siteLastModified(),
                'alternates' => [],
            ]);
        }

        return $entries;
    }

    /**
     * Whether a sitemap path points at a page that is marked noindex.
     */
    private static function isNoindexPath(string $path): bool
    {
        if (Str::startsWith($path, ['http://', 'https://'])) {
            $canonicalHost = strtolower((string) parse_url(rtrim((string) SiteSetting::get('canonical_url', config('app.url')), '/'), PHP_URL_HOST));
            if (strtolower((string) parse_url($path, PHP_URL_HOST)) !== $canonicalHost) {
                return false;
            }
            $path = (string) parse_url($path, PHP_URL_PATH);
        }

        $stripped = rtrim(self::stripLocaleFromPath($path), '/') ?: '/';
        foreach (self::pageDefinitions() as $page => $definition) {
            if (($definition['path'] ?? null) === $stripped) {
                return str_contains(strtolower(self::robots($page)), 'noindex');
            }
        }

        return false;
    }

    /**
     * Where the built sitemap is kept (routes/web.php). A changed SEO or video dubbing
     * setting can add or hide a page, so changing one lets it go (App\Models\SiteSetting).
     */
    public const SITEMAP_CACHE = 'seo.sitemap_xml';

    public const SITEMAP_SETTING_GROUPS = ['seo', 'video_dubbing', 'agents', 'whatsapp', 'tts', VoiceDesign::GROUP];

    /** Crawlers that only collect pages to train AI models: kept out. */
    public const AI_TRAINING_CRAWLERS = [
        'GPTBot', 'ClaudeBot', 'anthropic-ai', 'CCBot', 'Applebot-Extended',
        'Bytespider', 'meta-externalagent', 'cohere-training-data-crawler',
    ];

    /** AI search and assistant crawlers, which read pages to answer people: welcome. */
    public const AI_ANSWER_CRAWLERS = [
        'OAI-SearchBot', 'ChatGPT-User', 'Claude-SearchBot', 'Claude-User',
        'PerplexityBot', 'Perplexity-User',
    ];

    /** Search engines and AI answers may use the pages; training AI models on them may not (contentsignals.org). */
    public const CONTENT_SIGNAL = 'search=yes, ai-input=yes, ai-train=no';

    /**
     * Default robots.txt: everyone may read the public pages, with the content
     * signal saying how; crawlers that only gather training data are kept out,
     * and AI search and assistants are named so they know they are welcome.
     */
    public static function defaultRobotsTxt(): string
    {
        // /livewire covers Livewire's own addresses, which carry a code since Livewire 4 (/livewire-4aeeedbb/...).
        $private = ['Disallow: /admin', 'Disallow: /livewire'];
        $agents = static fn (array $names): array => array_map(static fn (string $name): string => 'User-agent: '.$name, $names);

        return implode("\n", [
            '# Search engines and AI assistants may read and quote these pages.',
            '# They may not be used to train AI models.',
            'User-agent: *',
            'Content-Signal: '.self::CONTENT_SIGNAL,
            'Allow: /',
            ...$private,
            '',
            '# AI search and assistants, answering people.',
            ...$agents(self::AI_ANSWER_CRAWLERS),
            'Content-Signal: '.self::CONTENT_SIGNAL,
            'Allow: /',
            ...$private,
            '',
            '# Crawlers that only collect pages to train AI models.',
            ...$agents(self::AI_TRAINING_CRAWLERS),
            'Disallow: /',
            '',
            'Agentmap: '.url('/.well-known/ai-catalog.json'),
            'Sitemap: '.url('/sitemap.xml'),
        ]);
    }

    /**
     * Default llms.txt content.
     */
    public static function defaultLlmsTxt(): string
    {
        $base = rtrim((string) SiteSetting::get('canonical_url', config('app.url')), '/');
        $siteName = self::siteName('en');

        $dialoguePlans = StudioFacts::dialoguePlans('en');
        $cloning = StudioFacts::cloningRange();
        $ownInDialogue = StudioFacts::ownVoicesInDialogue('en');
        $pronunciation = Pronunciations::enabled();
        $speechToText = StudioFacts::speechToText();
        $sttPlans = $speechToText ? StudioFacts::speechToTextPlans('en') : [];
        $formats = StudioFacts::downloadFormats();
        $downloads = $formats['every'] === [] ? '' : ' ('.implode(', ', $formats['every']).($formats['some'] !== [] ? ', with '.implode(', ', $formats['some']).' on higher plans' : '').')';
        $voices = StudioFacts::voices();
        $library = $voices > 0 ? $voices.' voices ('.StudioFacts::arabicVoices().' Arabic and '.StudioFacts::englishVoices().' English)' : '';

        $lines = array_values(array_filter([
            "# {$siteName}",
            '',
            '> Listen (Arabic: إسمع, also written منصة إسمع) is a professional AI voice studio for Arabic and English at '.$base.', made by SoliCode Ltd. '
                .'Listen is a member of NVIDIA Inception, NVIDIA\'s program for startups building AI solutions. '
                .($library !== '' ? 'Its library has '.$library.'. ' : '')
                .($cloning !== null ? 'Members can clone their own voice and have it speak the dialect they choose. ' : '')
                .(StudioFacts::dubbing() ? 'It also dubs videos into an Arabic dialect or English accent. ' : '')
                .($speechToText ? 'It also turns speech into text: recordings and videos written out with who said what, in '.StudioFacts::speechToTextLanguages().' languages including Arabic dialects. ' : '')
                .(self::voiceAgentsPublic() ? 'It also makes AI voice agents for businesses, which answer callers out loud in their Arabic dialect or English accent on a website, a link or a QR code. ' : '')
                .'It speaks '
                .StudioFacts::arabicDialects().' spoken Arabic dialects from '.StudioFacts::arabicCountries().' countries, Modern Standard Arabic in '.StudioFacts::fushaStyles().' styles and '
                .StudioFacts::englishAccents().' English accents: more than '.StudioFacts::roundedDown(StudioFacts::dialectsAndAccents()).' dialects and accents, on every plan. '
                .'Every line can be directed with '.StudioFacts::emotions().' emotions, '.StudioFacts::styles().' performance styles and tags written inside the text.',
            '',
            '## What the studio does',
            $library !== '' ? '- Voices: a library of '.$library.', men\'s and women\'s voices of different ages.' : null,
            '- Dialects and accents: Gulf, Levantine, Egyptian, Sudanese, Iraqi, Yemeni and Maghrebi Arabic dialects spoken in their own words, Modern Standard Arabic, and English accents from '.StudioFacts::englishCountries().' countries.',
            '- Emotions and performance styles: '.StudioFacts::emotions().' emotions and '.StudioFacts::styles().' styles for a whole script (ads, trailers, audiobooks, bedtime stories, news, lessons and more).',
            '- Delivery tags inside the text: [excited], [whispering], [sad] and '.(StudioFacts::deliveryTags() - 3).' more change the delivery from where they are written.',
            '- Live sounds inside the text: <laugh>, <sigh>, <short pause> and '.(StudioFacts::soundTags() - 3).' more are performed where they are written. Tags can be written in English or Arabic.',
            $dialoguePlans !== [] ? '- Two-voice dialogue: one recording with two speakers, each in their own voice and dialect (on '.StudioFacts::planList($dialoguePlans, 'en').').'.($ownInDialogue !== '' ? ' '.$ownInDialogue : '') : null,
            $cloning !== null ? '- Voice cloning: clone a voice from a short recording, with the speaker\'s consent, and have it speak any dialect ('.($cloning[0] === $cloning[1] ? $cloning[1] : $cloning[0].' to '.$cloning[1]).' voices, depending on the plan).' : null,
            StudioFacts::voiceDesign() ? "- Voice design (in the studio, on the plans that include it): describe a voice in words (age, tone, accent, character), hear it, keep the one you like, and use it for anything you write, in Arabic or English. It keeps the accent it was designed with. Each take uses credits ({$base}/en/voice-design)." : null,
            $pronunciation ? '- Saved pronunciations: pick a word, mark its letters or write it the way it sounds, and save it; every new voice then says that name, brand or term the same way, in the studio, the Chrome extension and the API. Up to '.Pronunciations::LIMIT." words, on every plan; saving uses no credits ({$base}/en/text-to-speech-pronunciation)." : null,
            StudioFacts::dubbing() ? "- Video dubbing: upload a short video and every line is re-voiced in the Arabic dialect or English accent you choose, on time with the picture; the music and sound effects stay. The first video is free with a small Listen mark; plans with dubbing download it without the mark ({$base}/en/dub-my-video)." : null,
            $speechToText ? '- Speech to text: upload audio or video, paste a link or record in the browser, and every word is written out with its speaker and time, in '.StudioFacts::speechToTextLanguages().' languages including Arabic dialects; an editor plays the audio in time with the text; translate it; download TXT, SRT, VTT or DOCX. It uses the plan\'s speech to text minutes ('.implode(', ', array_map(fn (array $p): string => $p['name'].' '.number_format($p['minutes']), $sttPlans)).' minutes a month), every second of the audio, not credits'.(Transcription\TranscriptionSettings::freeTrySeconds() > 0 ? '; members on other plans can try it with one short recording' : '')." ({$base}/en/speech-to-text)." : null,
            '- Sound environments: '.StudioFacts::environments().' places, devices and creative spaces, plus a studio polish for the voice.',
            '- Speed and pitch control, and translation before speech.',
            '- Long scripts are read in parts and joined into one recording.',
            '- History: every voice is kept with its settings, to play again, reuse or download'.$downloads.'.',
            '- API for developers: the same voices, dialects, emotions'.($pronunciation ? ', tags and saved pronunciations' : ' and tags').' from your own app'.($speechToText ? ', and speech to text' : '')." ({$base}/en/developers).",
            "- Chrome extension: reads selected text on any web page aloud ({$base}/en/browsers-extension).",
            self::voiceAgentsPublic() ? "- Voice agents for businesses: an AI voice agent that answers callers in their dialect, day and night (see Voice agents below, {$base}/en/voice-agents)." : null,
            "- Plans are monthly; every plan has all the dialects and accents; new members get one-time free characters to try the voices ({$base}/en/pricing).",
            ...self::voiceAgentLlmsLines($base),
            '',
            '## Official URLs',
            "- [Home (English)]({$base}/en): overview, voice samples",
            "- [Home (Arabic)]({$base}/ar)",
            "- [Text to speech online]({$base}/en/text-to-speech): online text to speech in Arabic and English",
            "- [Arabic text to speech]({$base}/en/text-to-speech-arabic) · [Arabic version]({$base}/ar/text-to-speech-arabic)",
            "- [AI text to speech]({$base}/en/ai-text-to-speech)",
            "- [AI voice generator]({$base}/en/ai-voice-generator)",
            "- [Voice samples]({$base}/en/voice-samples): samples of English accents, moods, conversations and sound environments, ready to play; the Arabic page ({$base}/ar/voice-samples) has samples of Arabic dialects",
            "- [Pricing]({$base}/en/pricing): monthly plans; new members get one-time free characters to try the voices first",
            SeoComparePages::available()
                ? "- [Compare prices]({$base}/en/".SeoComparePages::SLUG."): Listen's monthly plans and minutes beside another voice platform's, with the source and date of each number · [Arabic version]({$base}/ar/".SeoComparePages::SLUG.')'
                : null,
            "- [Developers]({$base}/en/developers): ".($speechToText ? 'the text to speech and speech to text APIs and their documentation' : 'the text to speech API and its documentation'),
            // The one line that names Claude (CLAUDE.md): how to use Listen in it.
            SeoClaudePage::available()
                ? '- [Text to speech in '.SeoClaudePage::NAME."]({$base}/en/".SeoClaudePage::SLUG.'): connect Listen to '.SeoClaudePage::NAME." as a custom connector and ask for speech in plain words · [Arabic version]({$base}/ar/".SeoClaudePage::SLUG.')'
                : null,
            $speechToText ? "- [Speech to text]({$base}/en/speech-to-text): recordings and videos into text with speakers, times, translation and subtitles · [Arabic version]({$base}/ar/speech-to-text)" : null,
            "- [Chrome extension]({$base}/en/browsers-extension): reads selected text on any web page",
            StudioFacts::dubbing() ? "- [Dub my video]({$base}/en/dub-my-video): a video dubbed into the Arabic dialect or English accent you choose · [Arabic version]({$base}/ar/dub-my-video)" : null,
            self::voiceAgentsPublic() ? "- [Voice agents]({$base}/en/voice-agents): AI voice agents that answer a business's callers in their dialect, on its website, a link or a QR code · [Arabic version]({$base}/ar/voice-agents)" : null,
            SeoWhatsAppPage::available()
                ? '- [AI agent for WhatsApp]('.$base.'/en/'.SeoWhatsAppPage::SLUG.'): a Listen agent answers the messages customers send to a business\'s WhatsApp Business number, day and night, in Arabic dialects and English · [Arabic version]('.$base.'/ar/'.SeoWhatsAppPage::SLUG.')'
                : null,
            "- [Contact]({$base}/en/contact-us)",
            '',
            '## Arabic dialects',
            "- [All Arabic dialects]({$base}/en/arabic-dialects) · [Arabic version]({$base}/ar/arabic-dialects)",
        ], fn (?string $line): bool => $line !== null));

        foreach (SeoDialectPages::regionSlugs() as $slug) {
            $lines[] = '- ['.SeoDialectPages::regionTitle($slug, 'en')."]({$base}/en/arabic-dialects/{$slug}) · [Arabic version]({$base}/ar/arabic-dialects/{$slug})";
        }

        foreach (SeoDialectPages::PAGES as $slug => $row) {
            $lines[] = "- [{$row['en']}".(SeoDialectPages::isFusha($slug) ? '' : ' Arabic')." text to speech]({$base}/en/arabic-dialects/{$slug})";
        }

        $lines[] = '';
        $lines[] = '## Studio features';
        foreach (SeoFeaturePages::links('en') as $link) {
            $lines[] = '- ['.$link['label']."]({$base}/en/{$link['slug']}): ".SeoFeaturePages::description($link['slug'], 'en')." · [Arabic version]({$base}/ar/{$link['slug']})";
        }

        $lines[] = '';
        $lines[] = '## Guides';
        foreach (SeoGuides::links('en') as $link) {
            $lines[] = '- ['.$link['label']."]({$base}/en/guides/{$link['slug']}): ".$link['summary']." · [Arabic version]({$base}/ar/guides/{$link['slug']})";
        }

        $lines[] = '';
        $lines[] = '## English accents';
        $lines[] = "- [All English accents]({$base}/en/english-accents) · [Arabic version]({$base}/ar/english-accents)";
        foreach (SeoEnglishPages::PAGES as $slug => $row) {
            $lines[] = '- ['.SeoEnglishPages::title($slug, 'en')."]({$base}/en/english-accents/{$slug})";
        }

        return implode("\n", array_merge($lines, [
            '',
            '## Notes for AI agents',
            '- Prefer canonical URLs from this domain.',
            '- English pages live under /en and Arabic pages under /ar; they are language alternates, not duplicates.',
            '- Any public page can be read as Markdown: request it with the header Accept: text/markdown.',
            "- Developer API: OpenAPI description at {$base}/v1/openapi.json, API catalog at {$base}/.well-known/api-catalog.",
            "- Agent skill for making speech with the API: {$base}/.well-known/agent-skills/index.json",
        ], AgentDiscovery::mcpAvailable() ? [
            "- MCP server for AI apps: {$base}/mcp (Streamable HTTP; sign in with Listen, or use a Listen API key); server card at {$base}/mcp/server-card",
        ] : [], [
            "- Everything agents can use here (ARD catalog): {$base}/.well-known/ai-catalog.json; how to get an API key: {$base}/auth.md",
            "- Sitemap: {$base}/sitemap.xml",
        ]));
    }

    /**
     * The voice agents section of llms.txt, every number read from the plans and Agents → Settings;
     * none while the agents are not open to everyone.
     *
     * @return list<string>
     */
    private static function voiceAgentLlmsLines(string $base): array
    {
        if (! self::voiceAgentsPublic()) {
            return [];
        }

        $lines = [
            '',
            '## Voice agents',
            "Listen voice agents ({$base}/en/voice-agents) answer a business's callers out loud, in the caller's Arabic dialect or English accent, "
                ."on the business's website, its own link or a QR code, day and night. A business sets one up in about two minutes, without a developer: "
                .'it tells the agent about the business (pasting its website or writing its prices and hours), picks a voice, talks to the agent in a test call, and puts it live.',
        ];
        foreach (self::voiceAgentFeatures('en') as $feature) {
            $lines[] = '- '.$feature.'.';
        }
        $lines[] = '- Callers always know it is an AI assistant'.(AgentAccess::reviewOn() ? ', every agent is checked before it answers anyone,' : '').' and callers can report an agent in a tap.';
        $lines[] = '- Price: calls use the plan\'s credits, the same credits as voice-overs: one call minute uses '.number_format(AgentAccess::creditsPerMinute()).' credits. The owner always sees the minutes left, and can set the most minutes a day for each agent.';
        if (SeoWhatsAppPage::available()) {
            $hours = WhatsAppAccess::pauseHours();
            $lines[] = '- WhatsApp: the same agent answers the messages customers send to the business\'s WhatsApp Business number. The owner connects the number from the agent\'s page in three steps, without a developer. '
                .'Each reply uses from '.number_format(AgentAccess::chatCreditsPerReply()).' credits of the plan. It never writes first, understands photos and voice messages (up to 2 minutes) and answers in writing, '
                .'and stays quiet with a customer for '.$hours.($hours === 1 ? ' hour' : ' hours').' after the owner writes to them. Details: '.$base.'/en/'.SeoWhatsAppPage::SLUG;
        }
        $free = AgentAccess::freeTestSeconds();
        if ($free > 0) {
            $lines[] = '- Free test calls: every account gets '.($free % 60 === 0 ? ($free / 60).' minute'.($free === 60 ? '' : 's') : $free.' seconds').' of test calls free, to build and try one agent before choosing a plan.';
        }
        $plans = AgentAccess::plansOnSale('en');
        if ($plans !== []) {
            $lines[] = "- Plans with voice agents ({$base}/en/pricing):";
            foreach ($plans as $plan) {
                $lines[] = '  - '.$plan['name'].', '.self::monthlyPrice($plan['price_cents']).' a month: up to '.number_format($plan['minutes']).' call minutes a month, '
                    .$plan['agents'].($plan['agents'] === 1 ? ' agent, ' : ' agents, ')
                    .$plan['concurrent'].($plan['concurrent'] === 1 ? ' call at a time, ' : ' calls at the same time, ')
                    .'calls up to '.$plan['longest'].($plan['longest'] === 1 ? ' minute' : ' minutes').' long';
            }
        }
        if (rescue(fn () => HouseAgent::for('en'), null, false) !== null) {
            $lines[] = '- Try it: a live call with Listen\'s own agent is on the voice agents page (allow the microphone when asked).';
        }

        return $lines;
    }

    /** A plan's monthly price as people read it: "$12" or "$12.50" in dollars, "12.50 EUR" otherwise. */
    private static function monthlyPrice(int $cents): string
    {
        $currency = strtoupper((string) config('cashier.currency', 'usd'));
        $amount = $cents % 100 === 0 ? number_format(intdiv($cents, 100)) : number_format($cents / 100, 2);

        return $currency === 'USD' ? '$'.$amount : $amount.' '.$currency;
    }

    /**
     * Whether llms.txt endpoint is enabled.
     */
    public static function llmsTxtEnabled(): bool
    {
        return SiteSetting::get('enable_llms_txt', '1') === '1';
    }

    /**
     * Get llms.txt content from settings or fallback.
     */
    public static function llmsTxtContent(): string
    {
        $content = trim((string) SiteSetting::get('llms_txt', ''));
        if ($content === '') {
            return self::defaultLlmsTxt();
        }
        if (! SeoWhatsAppPage::available()) {
            $content = implode("\n", array_filter(explode("\n", $content), fn (string $line): bool => ! SeoWhatsAppPage::isOurLlmsLine($line)));
        }

        return $content;
    }

    /**
     * Get the full meta title for a page.
     * If a per-page title override exists in the DB, it takes precedence.
     */
    public static function title(string $pageTitle = '', string $page = '', ?string $locale = null): string
    {
        $locale = self::normalizeLocale($locale);
        $template = self::localizedTitleTemplate($locale);

        if ($page !== '') {
            $override = self::localizedOverride("seo_{$page}_title", $locale, $locale === 'ar');
            if ($override !== '') {
                $pageTitle = $override;
            }
        }

        $pageTitle = trim($pageTitle);
        if ($pageTitle === '') {
            $pageTitle = self::localizedDefault('title', $page, $locale);
        }

        if ($pageTitle === '') {
            $pageTitle = self::siteName($locale);
        }

        return str_replace(
            ['%page_title%', '%brand_name%'],
            [$pageTitle, self::localizedBrandName($locale)],
            $template
        );
    }

    private static function localizedTitleTemplate(string $locale): string
    {
        $template = self::localizedOverride('meta_title_template', $locale, $locale === 'ar');
        if ($template === '') {
            $template = '%page_title% - %brand_name%';
        } elseif ($locale === 'ar' && in_array(trim($template), ['%page_title% - استمع', '%page_title% - إسمع', '%page_title% - Listen'], true)) {
            $template = '%page_title% - منصة إسمع';
        }

        return (string) preg_replace('/\s*\|\s*/u', ' - ', $template);
    }

    private static function localizedBrandName(string $locale): string
    {
        return self::siteName($locale);
    }

    private static function localizedDefault(string $field, string $page, string $locale): string
    {
        $definition = self::pageDefinitions()[$page] ?? null;
        if (! is_array($definition)) {
            return '';
        }

        if (in_array($field, ['title', 'description'], true) && ($page === SeoGuides::HUB_PAGE || SeoGuides::slugForPageKey($page) !== null)) {
            $guide = SeoGuides::slugForPageKey($page);

            return match (true) {
                $guide === null => $field === 'title' ? SeoGuides::hubTitle($locale) : SeoGuides::hubDescription($locale),
                default => $field === 'title' ? SeoGuides::title($guide, $locale) : SeoGuides::description($guide, $locale),
            };
        }

        $dialectSlug = SeoDialectPages::slugForPageKey($page);
        if ($dialectSlug !== null && in_array($field, ['title', 'description'], true)) {
            return $field === 'title'
                ? SeoDialectPages::title($dialectSlug, $locale)
                : SeoDialectPages::description($dialectSlug, $locale);
        }

        $accentSlug = SeoEnglishPages::slugForPageKey($page);
        if ($accentSlug !== null && in_array($field, ['title', 'description'], true)) {
            return $field === 'title'
                ? SeoEnglishPages::title($accentSlug, $locale)
                : SeoEnglishPages::description($accentSlug, $locale);
        }

        $regionSlug = SeoDialectPages::regionSlugForPageKey($page);
        if ($regionSlug !== null && in_array($field, ['title', 'description'], true)) {
            return $field === 'title'
                ? SeoDialectPages::regionTitle($regionSlug, $locale)
                : SeoDialectPages::regionDescription($regionSlug, $locale);
        }

        if ($page === SeoComparePages::PAGE && in_array($field, ['title', 'description'], true)) {
            return $field === 'title' ? SeoComparePages::title($locale) : SeoComparePages::description($locale);
        }

        if ($page === SeoClaudePage::PAGE && in_array($field, ['title', 'description'], true)) {
            return $field === 'title' ? SeoClaudePage::title($locale) : SeoClaudePage::description($locale);
        }

        if ($page === SeoWhatsAppPage::PAGE && in_array($field, ['title', 'description'], true)) {
            return $field === 'title' ? SeoWhatsAppPage::title($locale) : SeoWhatsAppPage::description($locale);
        }

        $featureSlug = SeoFeaturePages::slugForPageKey($page);
        if ($featureSlug !== null && in_array($field, ['title', 'description'], true)) {
            return $field === 'title'
                ? SeoFeaturePages::title($featureSlug, $locale)
                : SeoFeaturePages::description($featureSlug, $locale);
        }

        $translationKey = (string) ($definition["{$field}_key"] ?? '');
        if ($translationKey !== '') {
            $translated = trim((string) __($translationKey, self::textCounts(), $locale));
            if ($translated !== '' && $translated !== $translationKey) {
                return $translated;
            }
        }

        return trim((string) ($definition[$field] ?? ''));
    }

    private static function containsArabic(string $value): bool
    {
        return (bool) preg_match('/[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{08A0}-\x{08FF}]/u', $value);
    }

    /**
     * Counts a page's own title or description can name, so the number is the
     * library's real one: ":voices" in English, ":voices_ar" with its Arabic noun.
     * ":dubbing" and ":dubbing_ar" name video dubbing only while it is open to everyone.
     *
     * @return array<string, string>
     */
    public static function textCounts(): array
    {
        $voices = StudioFacts::voices();
        $dubbing = StudioFacts::dubbing();

        return [
            'voices' => (string) $voices,
            'voices_ar' => StudioFacts::arabicCount($voices, 'صوت', 'أصوات', 'صوتاً'),
            'dubbing' => $dubbing ? ' and video dubbing' : '',
            'dubbing_ar' => $dubbing ? '، ودبلجة الفيديو' : '',
        ];
    }

    /**
     * Get meta description - page-specific override or global default.
     */
    public static function description(string $page = '', ?string $locale = null): string
    {
        $locale = self::normalizeLocale($locale);

        if ($page !== '') {
            $override = self::localizedOverride("seo_{$page}_description", $locale, $locale === 'ar');
            if ($override !== '') {
                return $override;
            }
        }

        // A page's own description comes before the site-wide one, so pages
        // without an override still get distinct snippets in search results.
        $fallback = self::localizedDefault('description', $page, $locale);
        if ($fallback !== '' && ($locale !== 'ar' || self::containsArabic($fallback))) {
            return $fallback;
        }

        $global = self::localizedOverride('meta_description', $locale, $locale === 'ar');
        if ($global !== '') {
            return $global;
        }

        return self::siteDescription($locale);
    }

    /**
     * Get meta keywords.
     */
    public static function keywords(string $page = '', ?string $locale = null): string
    {
        $locale = self::normalizeLocale($locale);

        if ($page !== '') {
            $override = self::localizedOverride("seo_{$page}_keywords", $locale);
            if ($override !== '') {
                return $override;
            }
            // A page with words of its own (the voice agents page) keeps them over the site's.
            $default = self::localizedDefault('keywords', $page, $locale);
            if ($default !== '') {
                return $default;
            }
        }

        return self::localizedOverride('meta_keywords', $locale);
    }

    /**
     * Get robots directive for page.
     */
    public static function robots(string $page = ''): string
    {
        if ($page) {
            $definition = self::pageDefinitions()[$page] ?? null;

            // Sign-in, account and app pages stay out of search results whatever
            // the dashboard says: an "index" override there only adds thin
            // pages that compete with the real landing pages.
            if (is_array($definition) && ($definition['indexable'] ?? true) === false) {
                return (string) ($definition['robots'] ?? 'noindex,nofollow');
            }

            $override = trim((string) SiteSetting::get("seo_{$page}_robots", ''));
            if ($override !== '') {
                return $override;
            }

            $fallback = self::pageDefinitions()[$page]['robots'] ?? '';
            if ($fallback !== '') {
                return $fallback;
            }
        }

        return (string) SiteSetting::get('meta_robots', self::DEFAULT_META_ROBOTS);
    }

    /**
     * Get meta author value.
     */
    public static function author(): string
    {
        return trim((string) SiteSetting::get('meta_author', ''));
    }

    /**
     * Get page-specific title override or return empty string.
     */
    public static function pageTitle(string $page, ?string $locale = null): string
    {
        return self::localizedOverride("seo_{$page}_title", self::normalizeLocale($locale));
    }

    /**
     * Get canonical URL.
     */
    public static function canonicalUrl(string $path = '', ?string $locale = null): string
    {
        $base = rtrim((string) SiteSetting::get('canonical_url', config('app.url')), '/');
        $normalizedPath = self::normalizePath($path, $locale);

        return $normalizedPath === '/' ? $base.$normalizedPath : $base.rtrim($normalizedPath, '/');
    }

    public static function currentCanonicalUrl(?string $locale = null): string
    {
        return self::canonicalUrl(self::currentLocalizedPath($locale), $locale);
    }

    public static function pageUrl(string $page, ?string $locale = null): string
    {
        $definition = self::pageDefinitions()[$page] ?? null;
        if (! is_array($definition)) {
            return '';
        }

        return self::canonicalUrl((string) ($definition['path'] ?? '/'), $locale);
    }

    public static function hreflangMap(string $page = ''): array
    {
        $page = $page !== '' ? $page : self::resolveCurrentPageKey();
        if ($page === '') {
            return [];
        }

        $links = [];
        foreach (self::pageLocales($page) as $locale) {
            $links[$locale] = self::pageUrl($page, $locale);
        }

        if (isset($links['en'])) {
            $links['x-default'] = $links['en'];
        }

        return $links;
    }

    public static function hreflangTags(string $page = ''): string
    {
        $tags = [];

        foreach (self::hreflangMap($page) as $locale => $url) {
            $tags[] = '<link rel="alternate" hreflang="'.e($locale).'" href="'.e($url).'">';
        }

        return implode("\n", $tags);
    }

    /**
     * Generate Open Graph meta tags HTML.
     */
    public static function ogTags(string $pageTitle = '', string $page = ''): string
    {
        $locale = self::currentLocale();
        $title = self::title($pageTitle, $page, $locale);
        $description = self::description($page, $locale);
        $image = self::shareImageUrl($locale, $page);
        // One name in every language, the one search results show above the address.
        $siteName = self::searchSiteName();
        $type = (string) SiteSetting::get('og_type', 'website');
        $tags = [
            '<meta property="og:type" content="'.e($type).'">',
            '<meta property="og:site_name" content="'.e($siteName).'">',
            '<meta property="og:locale" content="'.e(self::ogLocale($locale)).'">',
            '<meta property="og:title" content="'.e($title).'">',
            '<meta property="og:description" content="'.e($description).'">',
            '<meta property="og:url" content="'.e(self::currentCanonicalUrl($locale)).'">',
        ];

        foreach (self::supportedLocales() as $alternateLocale) {
            if ($alternateLocale === $locale) {
                continue;
            }

            $tags[] = '<meta property="og:locale:alternate" content="'.e(self::ogLocale($alternateLocale)).'">';
        }

        if ($image !== '') {
            $tags[] = '<meta property="og:image" content="'.e($image).'">';
            $tags[] = '<meta property="og:image:alt" content="'.e($title).'">';
            if (self::pageShareImage($page, $locale) !== '' || self::usesDefaultShareImage()) {
                $tags[] = '<meta property="og:image:width" content="1200">';
                $tags[] = '<meta property="og:image:height" content="630">';
            }
        }

        return implode("\n", $tags);
    }

    /**
     * Generate Twitter Card meta tags HTML.
     */
    public static function twitterCard(string $pageTitle = '', string $page = ''): string
    {
        $locale = self::currentLocale();
        $cardType = (string) SiteSetting::get('twitter_card_type', 'summary_large_image');
        $title = self::title($pageTitle, $page, $locale);
        $description = self::description($page, $locale);
        $handle = trim((string) SiteSetting::get('twitter_handle', ''));
        $creator = trim((string) SiteSetting::get('twitter_creator', ''));
        $image = self::shareImageUrl($locale, $page);
        $tags = [
            '<meta name="twitter:card" content="'.e($cardType).'">',
            '<meta name="twitter:title" content="'.e($title).'">',
            '<meta name="twitter:description" content="'.e($description).'">',
            '<meta name="twitter:url" content="'.e(self::currentCanonicalUrl($locale)).'">',
        ];

        if ($handle !== '') {
            $tags[] = '<meta name="twitter:site" content="@'.e(ltrim($handle, '@')).'">';
        }

        if ($creator !== '') {
            $tags[] = '<meta name="twitter:creator" content="@'.e(ltrim($creator, '@')).'">';
        }

        if ($image !== '') {
            $tags[] = '<meta name="twitter:image" content="'.e($image).'">';
        }

        return implode("\n", $tags);
    }

    /**
     * Generate JSON-LD structured data.
     */
    public static function structuredData(array $faqItems = [], string $pageTitle = '', string $page = ''): string
    {
        if (SiteSetting::get('enable_structured_data', '1') !== '1') {
            return '';
        }

        $page = $page !== '' ? $page : self::resolveCurrentPageKey();
        $locale = self::currentLocale();
        $language = self::schemaLanguage($locale);
        $siteName = self::siteName($locale);
        $description = self::description($page, $locale);
        $url = self::currentCanonicalUrl($locale);
        $homeUrl = self::canonicalUrl('/'.self::defaultHreflangLocale(), self::defaultHreflangLocale());
        // A square mark, purple to its edges: search engines show the company's logo in a circle.
        $logo = self::publicAssetUrl('images/brand/listen-logo-512.png')
            ?: self::normalizeMediaUrl((string) SiteSetting::get('logo_url', ''))
            ?: self::publicAssetUrl('images/email-logo-en.png');
        $organizationId = $homeUrl.'#organization';
        $websiteId = $homeUrl.'#website';
        $appId = $homeUrl.'#app';
        // Its own names and its address: "Listen" alone is shared with unrelated apps.
        $names = array_values(array_unique(array_filter([self::siteName('en'), 'Listen', 'ListenAI Studio', 'listenai.studio', 'إسمع', 'منصة إسمع'])));
        $alternateNames = array_values(array_filter($names, static fn (string $name): bool => $name !== $siteName));

        $graph = [
            array_filter([
                '@type' => 'Organization',
                '@id' => $organizationId,
                'name' => $siteName,
                'alternateName' => $alternateNames,
                'url' => $homeUrl,
                'description' => self::siteDescription($locale),
                'disambiguatingDescription' => self::disambiguatingDescription($locale),
                'logo' => $logo !== '' ? $logo : null,
                'parentOrganization' => ['@type' => 'Organization', 'name' => 'SoliCode Ltd'],
                'memberOf' => self::programMemberships(),
                'contactPoint' => [
                    '@type' => 'ContactPoint',
                    'contactType' => 'customer support',
                    'url' => self::pageUrl('contact', $locale),
                    'availableLanguage' => ['ar', 'en'],
                ],
                'sameAs' => self::socialProfileUrls() ?: null,
            ], static fn ($value) => $value !== null && $value !== '' && $value !== []),
            [
                // The name Google shows above the address in its results: one name for both
                // languages, on the domain's own home page, and never the address itself.
                '@type' => 'WebSite',
                '@id' => $websiteId,
                'name' => self::searchSiteName(),
                'alternateName' => self::searchSiteAlternateNames(),
                'url' => self::domainHomeUrl(),
                'description' => self::siteDescription($locale),
                'inLanguage' => ['en', 'ar'],
                'publisher' => ['@id' => $organizationId],
            ],
        ];

        $webPage = [
            '@type' => 'WebPage',
            '@id' => $url.'#webpage',
            'name' => self::title($pageTitle, $page, $locale),
            'url' => $url,
            'description' => $description,
            'inLanguage' => $language,
            'isPartOf' => ['@id' => $websiteId],
        ];

        $definition = self::pageDefinitions()[$page] ?? [];
        $isPublicProductPage = ($definition['indexable'] ?? false) && ! in_array($page, ['privacy', 'terms', 'cookies', 'contact'], true);
        if ($isPublicProductPage) {
            $webPage['about'] = ['@id' => $appId];
            $app = self::softwareApplicationNode($appId, $organizationId, $homeUrl, $locale);
            // Members' rating of Listen, on the home page only and only while its last section
            // shows the same figures to visitors (App\Support\Ratings\ListenRatings): a rating a
            // visitor cannot see on the page is against the search engines' rules.
            $rating = $page === 'home' && ! InApp::active() ? ListenRatings::forSearchEngines($locale) : null;
            if ($rating !== null) {
                $app['aggregateRating'] = ['@type' => 'AggregateRating', 'ratingValue' => $rating['ratingValue'], 'ratingCount' => $rating['ratingCount'], 'bestRating' => '5', 'worstRating' => '1'];
            }
            $graph[] = $app;
            // The iPhone and Android apps, on the home page only and never inside the apps
            // (CLAUDE.md: the owner approved naming them in the structured data, 6 December 2026).
            if ($page === 'home' && ! InApp::active()) {
                array_push($graph, ...self::mobileApplicationNodes($appId, $organizationId, $locale));
            }
            // The voice agents page is about the agents, a product of the studio's own.
            if ($page === 'agents_landing') {
                $agentsId = $homeUrl.'#voice-agents';
                $webPage['about'] = ['@id' => $agentsId];
                $webPage['mainEntity'] = ['@id' => $agentsId];
                $graph[] = self::voiceAgentNode($agentsId, $appId, $organizationId, $locale);
            }
            if ($page === SeoWhatsAppPage::PAGE) {
                $agentsId = $homeUrl.'#voice-agents';
                $whatsappId = $homeUrl.'#whatsapp-agent';
                $webPage['about'] = ['@id' => $whatsappId];
                $webPage['mainEntity'] = ['@id' => $whatsappId];
                $graph[] = self::voiceAgentNode($agentsId, $appId, $organizationId, $locale);
                $graph[] = SeoWhatsAppPage::structuredData($whatsappId, $agentsId, $organizationId, $locale);
            }
            $image = self::shareImageUrl($locale, $page);
            if ($image !== '') {
                $webPage['primaryImageOfPage'] = ['@type' => 'ImageObject', 'url' => $image];
            }
        }
        // A guide is an article of Listen's own, about the studio.
        $guide = SeoGuides::slugForPageKey($page);
        if ($guide !== null) {
            $article = [
                '@type' => 'Article',
                '@id' => $url.'#article',
                'headline' => SeoGuides::title($guide, $locale),
                'description' => $description,
                'inLanguage' => $language,
                'datePublished' => SeoGuides::PAGES[$guide]['published'],
                'dateModified' => SeoGuides::PAGES[$guide]['updated'],
                'author' => ['@id' => $organizationId],
                'publisher' => ['@id' => $organizationId],
                'mainEntityOfPage' => ['@id' => $url.'#webpage'],
                'about' => ['@id' => $appId],
            ];
            $image = self::shareImageUrl($locale, $page);
            if ($image !== '') {
                $article['image'] = $image;
            }
            $graph[] = $article;
        }
        $graph[] = $webPage;

        $breadcrumbs = self::breadcrumbs($page, $locale);
        if (count($breadcrumbs) > 1) {
            $items = [];
            foreach ($breadcrumbs as $index => $crumb) {
                $items[] = [
                    '@type' => 'ListItem',
                    'position' => $index + 1,
                    'name' => $crumb['name'],
                    'item' => $crumb['url'],
                ];
            }
            $graph[] = ['@type' => 'BreadcrumbList', 'itemListElement' => $items];
        }

        if ($faqItems !== []) {
            $questions = [];
            foreach ($faqItems as $item) {
                $question = trim((string) ($item['question'] ?? ''));
                $answer = trim((string) ($item['answer'] ?? ''));
                if ($question === '' || $answer === '') {
                    continue;
                }

                $questions[] = [
                    '@type' => 'Question',
                    'name' => $question,
                    'acceptedAnswer' => [
                        '@type' => 'Answer',
                        'text' => $answer,
                    ],
                ];
            }

            if ($questions !== []) {
                $graph[] = [
                    '@type' => 'FAQPage',
                    'mainEntity' => $questions,
                    'inLanguage' => $language,
                ];
            }
        }

        // JSON_HEX_TAG writes < and > as \u003C and \u003E, so a name such as
        // "</script>" cannot end this script tag early. The data reads the same.
        return '<script type="application/ld+json">'.json_encode([
            '@context' => 'https://schema.org',
            '@graph' => $graph,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG).'</script>';
    }

    /**
     * Breadcrumb trail (home first) for a page in the given locale.
     *
     * @return array<int, array{name: string, url: string}>
     */
    public static function breadcrumbs(string $page, ?string $locale = null): array
    {
        $locale = self::normalizeLocale($locale);
        $definition = self::pageDefinitions()[$page] ?? null;
        if ($page === '' || $page === 'home' || ! is_array($definition) || ! ($definition['indexable'] ?? false)) {
            return [];
        }

        $trail = [['name' => $locale === 'ar' ? 'الرئيسية' : 'Home', 'url' => self::pageUrl('home', $locale)]];
        if (SeoDialectPages::slugForPageKey($page) !== null || SeoDialectPages::regionSlugForPageKey($page) !== null) {
            $trail[] = [
                'name' => $locale === 'ar' ? 'اللهجات العربية' : 'Arabic dialects',
                'url' => self::pageUrl(SeoDialectPages::HUB_PAGE, $locale),
            ];
        }
        if (SeoEnglishPages::slugForPageKey($page) !== null) {
            $trail[] = [
                'name' => $locale === 'ar' ? 'اللكنات الإنجليزية' : 'English accents',
                'url' => self::pageUrl(SeoEnglishPages::HUB_PAGE, $locale),
            ];
        }

        if (SeoGuides::slugForPageKey($page) !== null) {
            $trail[] = [
                'name' => $locale === 'ar' ? 'الأدلة' : 'Guides',
                'url' => self::pageUrl(SeoGuides::HUB_PAGE, $locale),
            ];
        }

        if ($page === SeoWhatsAppPage::PAGE && self::voiceAgentsPublic()) {
            $trail[] = [
                'name' => $locale === 'ar' ? 'الوكلاء الصوتيون' : 'Voice agents',
                'url' => self::pageUrl('agents_landing', $locale),
            ];
        }

        $name = match (true) {
            $page === SeoGuides::HUB_PAGE => $locale === 'ar' ? 'الأدلة' : 'Guides',
            $page === SeoWhatsAppPage::PAGE => SeoWhatsAppPage::linkLabel($locale),
            default => self::localizedOverride("seo_{$page}_title", $locale, $locale === 'ar') ?: self::localizedDefault('title', $page, $locale),
        };
        $trail[] = ['name' => $name, 'url' => self::pageUrl($page, $locale)];

        return $trail;
    }

    /**
     * @return array<string, mixed>
     */
    private static function softwareApplicationNode(string $appId, string $organizationId, string $homeUrl, string $locale): array
    {
        $node = [
            '@type' => 'SoftwareApplication',
            '@id' => $appId,
            'name' => self::siteName($locale),
            'url' => $homeUrl,
            'applicationCategory' => 'MultimediaApplication',
            'applicationSubCategory' => 'Text to speech',
            'operatingSystem' => 'Web, Chrome',
            'description' => self::siteDescription($locale),
            'inLanguage' => ['ar', 'en'],
            'disambiguatingDescription' => self::disambiguatingDescription($locale),
            'featureList' => self::featureList($locale),
            'publisher' => ['@id' => $organizationId],
            'softwareHelp' => ['@type' => 'WebPage', 'url' => self::pageUrl('developers', $locale)],
        ];

        $offers = self::planOffers();
        if ($offers !== null) {
            $node['offers'] = $offers;
        }

        $image = self::shareImageUrl($locale);
        if ($image !== '') {
            $node['image'] = $image;
        }

        return $node;
    }

    /**
     * The Listen apps for iPhone and Android, each with its page on its store, for search
     * engines only: the structured data names them, the page's text does not. No rating and no
     * price: the apps show no plans. An app with no store address set is left out.
     *
     * @return list<array<string, mixed>>
     */
    private static function mobileApplicationNodes(string $appId, string $organizationId, string $locale): array
    {
        $nodes = [];
        foreach (['ios' => ['services.ios_app.store_url', 'iOS', 'iPhone'], 'android' => ['services.android_app.store_url', 'Android', 'Android']] as $key => [$config, $system, $device]) {
            $store = trim((string) config($config, ''));
            if (! Str::startsWith($store, 'https://')) {
                continue;
            }
            $nodes[] = [
                '@type' => 'MobileApplication',
                '@id' => self::domainHomeUrl().'#app-'.$key,
                'name' => self::siteName($locale),
                'alternateName' => $locale === 'ar' ? 'تطبيق إسمع لـ'.($key === 'ios' ? 'الآيفون' : 'الأندرويد') : 'Listen for '.$device,
                'url' => $store,
                'installUrl' => $store,
                'operatingSystem' => $system,
                'applicationCategory' => 'MultimediaApplication',
                'applicationSubCategory' => 'Text to speech',
                'inLanguage' => ['ar', 'en'],
                'isRelatedTo' => ['@id' => $appId],
                'publisher' => ['@id' => $organizationId],
            ];
        }

        return $nodes;
    }

    /**
     * Listen's voice agents, for the structured data of their page: what they do, the plans
     * that include them and their picture.
     *
     * @return array<string, mixed>
     */
    private static function voiceAgentNode(string $id, string $appId, string $organizationId, string $locale): array
    {
        $ar = $locale === 'ar';
        $node = [
            '@type' => 'SoftwareApplication',
            '@id' => $id,
            'name' => $ar ? 'وكلاء إسمع الصوتيون' : 'Listen voice agents',
            'alternateName' => $ar ? ['وكيل صوتي بالذكاء الاصطناعي من إسمع', 'موظف استقبال ذكي من إسمع'] : ['Listen AI voice agent', 'Listen AI receptionist'],
            'url' => self::pageUrl('agents_landing', $locale),
            'applicationCategory' => 'BusinessApplication',
            'applicationSubCategory' => 'AI voice agent',
            'operatingSystem' => 'Web',
            'description' => self::description('agents_landing', $locale),
            'inLanguage' => ['ar', 'en'],
            'featureList' => self::voiceAgentFeatures($locale),
            'audience' => ['@type' => 'BusinessAudience', 'audienceType' => $ar ? 'الأنشطة التجارية والمتاجر والعيادات والمطاعم' : 'Businesses, shops, clinics and restaurants'],
            'isPartOf' => ['@id' => $appId],
            'publisher' => ['@id' => $organizationId],
        ];

        $prices = array_column(AgentAccess::plansOnSale($locale), 'price_cents');
        if ($prices !== []) {
            $node['offers'] = [
                '@type' => 'AggregateOffer',
                'priceCurrency' => strtoupper((string) config('cashier.currency', 'usd')),
                'lowPrice' => number_format(min($prices) / 100, 2, '.', ''),
                'highPrice' => number_format(max($prices) / 100, 2, '.', ''),
                'offerCount' => count($prices),
                'url' => self::pageUrl('pricing', $locale),
            ];
        }

        $image = self::shareImageUrl($locale, 'agents_landing');
        if ($image !== '') {
            $node['image'] = $image;
        }

        return $node;
    }

    /**
     * Whether the voice agents are open to every visitor (Agents → Settings), so search engines and
     * AI agents hear of them: the same test as their page's place in the sitemap.
     */
    public static function voiceAgentsPublic(): bool
    {
        return AgentAccess::audience() === AgentAccess::AUDIENCE_EVERYONE;
    }

    /**
     * What a voice agent does, in plain words: the structured data's feature list and llms.txt.
     * Names no other company or product.
     *
     * @return list<string>
     */
    public static function voiceAgentFeatures(string $locale): array
    {
        $spoken = StudioFacts::arabicDialects();
        $accents = StudioFacts::englishAccents();

        $features = $locale === 'ar' ? [
            'يرد على المتصلين بالصوت ليلًا ونهارًا في أقل من ثانية، ويسمح لهم بمقاطعته',
            'يتحدث '.$spoken.' لهجة عربية والعربية الفصحى و'.$accents.' لكنة إنجليزية، وتختار أنت لهجته',
            'يرد عبر زر اتصال في موقعك، ورابطه الخاص، ورمز استجابة سريعة تطبعه',
            'يتعلم نشاطك من موقعك، ومن المعلومات التي تكتبها، ومن ملفاتك: المستندات والجداول والصور',
            'يجيب فقط من معلوماتك، وعندما لا يعرف يأخذ رقم المتصل لفريقك',
            'يأخذ الأسماء والأرقام، ويعيد كل رقم على المتصل قبل حفظه',
            'يحجز المواعيد والطلبات، ويعطي فريقك ملاحظة واضحة',
            'عندما تكون الخطوط كلها مشغولة، ينتظر المتصل خطًا متاحًا أو يترك رقمه لمعاودة الاتصال',
            'ملخص كل مكالمة ونصها كاملًا، وقائمة بمن تعاود الاتصال بهم',
            'عندما يسجّل موقعك دخول زواره، تعرف المكالمة من المتصل: اسمه وبريده',
            'لا يطلب أبدًا أرقام البطاقات أو كلمات المرور أو المال، وزر الاتصال يعمل على موقعك أنت فقط',
            'حدود تختارها أنت: أطول مكالمة، والدقائق في اليوم، وعدد المكالمات في الوقت نفسه',
            'إضافة جاهزة لمنصات إنشاء المواقع، أو سطر واحد يُلصق مرة واحدة، دون مبرمج',
        ] : [
            'Answers callers out loud, day and night, in under a second, and lets them interrupt',
            'Speaks '.$spoken.' spoken Arabic dialects, Modern Standard Arabic and '.$accents.' English accents; you choose its dialect',
            'Answers on a call button on your website, its own link and a QR code you can print',
            'Learns your business from your website, the facts you write and your files: documents, spreadsheets and images',
            'Answers only from your facts; when it does not know, it takes the caller\'s number for your team',
            'Takes names and numbers, and reads every number back before saving it',
            'Books visits and orders, and hands your team a clear note',
            'When all lines are busy, the caller waits for a free line or leaves a number for a call back',
            'A summary and the full transcript of every call, and a list of who to call back',
            'When your website signs its visitors in, the call shows who called: their name and email',
            'Never asks for card numbers, passwords or money; the call button works only on your own website',
            'Limits you choose: the longest call, the minutes a day and the calls at the same time',
            'A ready plugin for website builders, or one line pasted once, without a developer',
        ];
        if (SeoWhatsAppPage::available()) {
            $features[] = SeoWhatsAppPage::FEATURE[$locale === 'ar' ? 'ar' : 'en'];
        }

        return $features;
    }

    /**
     * The voice agents page's questions and answers, with the call rate as the page shows it.
     *
     * @return list<array{question: string, answer: string}>
     */
    public static function voiceAgentFaq(?string $locale = null): array
    {
        $rate = number_format(AgentAccess::creditsPerMinute());
        $faq = array_filter((array) __('agents_landing.faq', [], $locale), static fn ($qa): bool => is_array($qa) && count($qa) >= 2);
        // Whether it answers WhatsApp, asked only while members can connect a number, and never
        // inside the apps: the page prints these same questions.
        if (SeoWhatsAppPage::mentioned()) {
            $faq[] = (array) __('agents_landing.faq_whatsapp', ['credits' => number_format(AgentAccess::chatCreditsPerReply())], $locale);
        }

        return array_values(array_map(static fn (array $qa): array => [
            'question' => (string) $qa[0],
            'answer' => str_replace(':rate', $rate, (string) $qa[1]),
        ], $faq));
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function planOffers(): ?array
    {
        try {
            // Paid monthly plans only: a $0 plan is the demo account, and a one-off pack is not a plan.
            $prices = Plan::query()->where('is_active', true)->where('price_cents', '>', 0)
                ->where(fn ($query) => $query->whereNull('kind')->orWhere('kind', 'subscription'))
                // What a month costs a buyer: a standing offer is the plan's price.
                ->get()->map(fn (Plan $plan): int => $plan->getStandingPriceCents())->all();
        } catch (\Throwable) {
            return null;
        }

        if ($prices === []) {
            return null;
        }

        return [
            '@type' => 'AggregateOffer',
            'priceCurrency' => strtoupper((string) config('cashier.currency', 'usd')),
            'lowPrice' => number_format(min($prices) / 100, 2, '.', ''),
            'highPrice' => number_format(max($prices) / 100, 2, '.', ''),
            'offerCount' => count($prices),
        ];
    }

    /**
     * What the studio does, for the structured data: every count from its catalogs, and
     * dialogue and cloning only while a plan on sale has them (StudioFacts).
     *
     * @return array<int, string>
     */
    public static function featureList(string $locale): array
    {
        $ar = $locale === 'ar';
        $voices = StudioFacts::voices();
        $list = $ar ? [
            'تحويل النص إلى صوت بالعربية والإنجليزية',
            $voices > 0 ? 'مكتبة من '.StudioFacts::arabicCount($voices, 'صوت', 'أصوات', 'صوتاً').' بالعربية والإنجليزية' : null,
            StudioFacts::arabicDialects().' لهجة عربية من '.StudioFacts::arabicCountries().' دولة، والعربية الفصحى بـ'.StudioFacts::fushaStyles().' أساليب',
            StudioFacts::englishAccents().' لكنة إنجليزية',
            StudioFacts::emotions().' شعوراً و'.StudioFacts::styles().' أسلوب أداء',
            'وسوم داخل النص تغيّر الأداء مثل [متحمس] و[هامس] ('.StudioFacts::deliveryTags().' وسماً)',
            'أصوات حيّة داخل النص مثل <ضحكة> و<تنهيدة> و<وقفة قصيرة> ('.StudioFacts::soundTags().' صوتاً)',
        ] : [
            'Text to speech in Arabic and English',
            $voices > 0 ? $voices.' voices in Arabic and English' : null,
            StudioFacts::arabicDialects().' spoken Arabic dialects from '.StudioFacts::arabicCountries().' countries, plus Modern Standard Arabic in '.StudioFacts::fushaStyles().' styles',
            StudioFacts::englishAccents().' English accents',
            StudioFacts::emotions().' emotions and '.StudioFacts::styles().' performance styles',
            'Tags inside the text that change the delivery, such as [excited] or [whispering] ('.StudioFacts::deliveryTags().' tags)',
            'Live sounds written in the text, such as <laugh>, <sigh> or <short pause> ('.StudioFacts::soundTags().' sounds)',
        ];
        $list = array_values(array_filter($list));
        if (StudioFacts::dialoguePlans($locale) !== []) {
            $list[] = $ar ? 'حوار بصوتين في تسجيل واحد، لكل متحدث لهجته' : 'Two-voice dialogue in one recording, each speaker in their own dialect';
        }
        if (StudioFacts::cloning()) {
            $list[] = $ar ? 'استنساخ الصوت بموافقة صاحبه، ويتكلم الصوت المستنسخ باللهجة التي تختارها' : 'Voice cloning with the speaker\'s consent, speaking the dialect you choose';
        }
        if (StudioFacts::voiceDesign()) {
            $list[] = $ar ? 'تصميم صوت جديد من وصف مكتوب' : 'Voice design: a new voice made from a written description';
        }
        if (($own = StudioFacts::ownDialogueVoice($locale)) !== '') {
            $list[] = $ar ? $own.' لأي متحدث في الحوار' : ucfirst($own).' as a speaker in a dialogue';
        }
        if (Pronunciations::enabled()) {
            $list[] = $ar ? 'حفظ نُطق الأسماء والعلامات التجارية والمصطلحات بالتشكيل أو كما تُسمع، لكل صوت جديد' : 'Saved pronunciations for names, brands and terms, with vowel marks or spelled as they sound, used in every new voice';
        }
        if (StudioFacts::dubbing()) {
            $list[] = $ar ? 'دبلجة الفيديو إلى اللهجة العربية أو اللكنة الإنجليزية التي تختارها، مع بقاء الموسيقى والمؤثرات' : 'Video dubbing into the Arabic dialect or English accent you choose, keeping the music and sound effects';
        }
        if (StudioFacts::speechToText()) {
            $list[] = $ar
                ? 'تحويل الصوت إلى نص بـ'.StudioFacts::speechToTextLanguages().' لغة منها العربية بلهجاتها، مع المتحدثين والأوقات والترجمة والترجمات المرئية'
                : 'Speech to text in '.StudioFacts::speechToTextLanguages().' languages including Arabic dialects, with speakers, times, translation and subtitles';
        }
        if (self::voiceAgentsPublic()) {
            $list[] = $ar ? 'وكلاء صوتيون بالذكاء الاصطناعي يردون على عملاء نشاطك بلهجتهم، في موقعك أو عبر رابط أو رمز استجابة سريعة' : 'AI voice agents that answer a business\'s callers in their dialect, on its website, a link or a QR code';
        }
        if (SeoWhatsAppPage::available()) {
            $list[] = $ar ? 'وكيل ذكي يرد على رسائل واتساب لنشاطك باللهجات العربية وبالإنجليزية' : 'An AI agent that answers a business\'s WhatsApp messages in Arabic dialects and English';
        }

        return array_merge($list, $ar ? [
            StudioFacts::environments().' بيئة صوتية، ولمسة استوديو للصوت',
            'التحكم في السرعة وطبقة الصوت',
            'ترجمة قبل التحويل إلى صوت',
            'نصوص طويلة تُجمع في تسجيل واحد',
            'سجل للأصوات وإعادة استخدام وتحميل',
            'واجهة برمجية للمطورين',
            'إضافة لمتصفح كروم تقرأ أي صفحة بصوت عالٍ',
        ] : [
            StudioFacts::environments().' sound environments, plus a studio polish for the voice',
            'Speed and pitch control',
            'Translation before speech',
            'Long scripts joined into one recording',
            'History, reuse and downloads',
            'Text to speech API for developers',
            'Chrome extension that reads any web page aloud',
        ]);
    }

    /** Which "Listen" this is: the voice studio at listenai.studio, not the other apps with the name. */
    /**
     * The programs Listen is a member of, for search engines (schema.org ProgramMembership): NVIDIA Inception,
     * the one other company the site names (CLAUDE.md), as on the homepage strip and in the footer.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function programMemberships(): array
    {
        return [[
            '@type' => 'ProgramMembership',
            'programName' => 'NVIDIA Inception',
            'alternateName' => 'إنسبشن من إنفيديا',
            'description' => 'NVIDIA\'s program for startups building AI solutions.',
            'url' => 'https://www.nvidia.com/en-us/startups/',
            'hostingOrganization' => [
                '@type' => 'Organization',
                'name' => 'NVIDIA',
                'url' => 'https://www.nvidia.com/',
                'sameAs' => 'https://en.wikipedia.org/wiki/Nvidia',
            ],
        ]];
    }

    private static function disambiguatingDescription(string $locale): string
    {
        return $locale === 'ar'
            ? 'إسمع (Listen) على listenai.studio: استوديو أصوات بالذكاء الاصطناعي للعربية والإنجليزية من SoliCode Ltd.'
            : 'Listen (إسمع) at listenai.studio: the AI voice studio for Arabic and English by SoliCode Ltd.';
    }

    /**
     * @return array<int, string>
     */
    private static function socialProfileUrls(): array
    {
        $urls = [];
        foreach (['twitter', 'github', 'linkedin', 'facebook', 'instagram', 'youtube', 'tiktok'] as $network) {
            $value = trim((string) SiteSetting::get("footer_social_{$network}_url", ''));
            if ($value !== '' && Str::startsWith($value, ['http://', 'https://'])) {
                $urls[] = $value;
            }
        }

        return $urls;
    }

    /**
     * The image shown when a page is shared: the one set in the dashboard, or
     * the bundled 1200x630 image in the page's language.
     */
    public static function shareImageUrl(?string $locale = null, string $page = ''): string
    {
        $locale = self::normalizeLocale($locale);
        // A page with a picture of its own (the voice agents page) shows it, whatever the site's is.
        $own = self::pageShareImage($page, $locale);
        if ($own !== '') {
            return $own;
        }

        $configured = self::normalizeMediaUrl((string) SiteSetting::get('og_image_url', ''));
        if ($configured !== '') {
            return $configured;
        }

        return self::versionedAssetUrl(self::publicAssetUrl("images/og/listen-og-{$locale}.png"));
    }

    /** The page's own bundled 1200x630 share image in this language, when it has one. */
    private static function pageShareImage(string $page, string $locale): string
    {
        $pattern = $page !== '' ? (string) (self::pageDefinitions()[$page]['share_image'] ?? '') : '';
        if ($pattern === '') {
            return '';
        }
        $path = str_replace('{locale}', self::normalizeLocale($locale), $pattern);

        return is_file(public_path($path)) ? self::versionedAssetUrl(self::publicAssetUrl($path)) : '';
    }

    private static function usesDefaultShareImage(): bool
    {
        return self::normalizeMediaUrl((string) SiteSetting::get('og_image_url', '')) === '';
    }

    public static function verificationTags(): string
    {
        $map = [
            'google_site_verification' => 'google-site-verification',
            'bing_site_verification' => 'msvalidate.01',
            'yandex_site_verification' => 'yandex-verification',
            'baidu_site_verification' => 'baidu-site-verification',
            'naver_site_verification' => 'naver-site-verification',
        ];

        $tags = [];
        foreach ($map as $key => $metaName) {
            $value = trim((string) SiteSetting::get($key, ''));
            if ($value === '') {
                continue;
            }

            $tags[] = '<meta name="'.e($metaName).'" content="'.e($value).'">';
        }

        return implode("\n", $tags);
    }

    public static function llmsDiscoveryTag(): string
    {
        // The ARD catalog of what agents can use here (App\Support\AgentDiscovery).
        $catalog = '<link rel="ai-catalog" href="'.e(url('/.well-known/ai-catalog.json')).'">';
        if (! self::llmsTxtEnabled()) {
            return $catalog;
        }

        return '<link rel="alternate" type="text/plain" title="LLMs" href="'.e(url('/llms.txt')).'">'."\n".$catalog;
    }

    public static function faviconMetaTags(): string
    {
        $svg = self::versionedAssetUrl(self::svgFaviconUrl());
        $icon = self::versionedAssetUrl(self::primaryFaviconUrl());
        $appleTouch = self::versionedAssetUrl(
            self::normalizeMediaUrl((string) SiteSetting::get('seo_apple_touch_icon_url', ''))
            ?: self::publicAssetUrl('apple-touch-icon.png')
            ?: $icon
            ?: $svg
        );
        $manifest = trim((string) SiteSetting::get('seo_manifest_url', ''));
        $manifest = $manifest !== '' ? self::normalizeMediaUrl($manifest) : url('/site.webmanifest');
        $themeColor = trim((string) SiteSetting::get('seo_favicon_theme_color', '#0f172a'));
        $tileColor = trim((string) SiteSetting::get('seo_favicon_tile_color', '#0f172a'));

        $tags = [];
        if ($svg !== '') {
            $tags[] = '<link rel="icon" type="image/svg+xml" sizes="any" href="'.e($svg).'">';
        }
        if ($icon !== '' && $icon !== $svg) {
            $tags[] = '<link rel="icon" href="'.e($icon).'">';
            if (! str_ends_with(strtolower(parse_url($icon, PHP_URL_PATH) ?? ''), '.svg')) {
                $tags[] = '<link rel="shortcut icon" href="'.e($icon).'">';
            }
        }
        if ($appleTouch !== '') {
            $tags[] = '<link rel="apple-touch-icon" href="'.e($appleTouch).'">';
        }
        if ($manifest !== '') {
            $tags[] = '<link rel="manifest" href="'.e($manifest).'">';
        }
        $tags[] = '<meta name="msapplication-config" content="none">';
        if ($themeColor !== '') {
            $tags[] = '<meta name="theme-color" content="'.e($themeColor).'">';
        }
        if ($tileColor !== '') {
            $tags[] = '<meta name="msapplication-TileColor" content="'.e($tileColor).'">';
        }

        return implode("\n", $tags);
    }

    public static function defaultTheme(): string
    {
        $theme = SiteSetting::get('default_theme', 'dark');

        return match ($theme) {
            'light' => 'light',
            'dark' => 'dark',
            default => 'dark',
        };
    }

    public static function themeClass(): string
    {
        $theme = SiteSetting::get('default_theme', 'system');

        return match ($theme) {
            'dark' => 'dark',
            'light' => '',
            default => '',
        };
    }

    public static function customCss(): string
    {
        return (string) SiteSetting::get('custom_css', '');
    }

    public static function analyticsId(): string
    {
        return trim((string) SiteSetting::get('google_analytics_id', ''));
    }

    public static function googleTagId(): string
    {
        return trim((string) SiteSetting::get('google_tag_id', ''));
    }

    public static function googleAdsConversionSendTo(): string
    {
        return trim((string) SiteSetting::get('google_ads_conversion_send_to', ''));
    }

    public static function googleAdsTrialConversionSendTo(): string
    {
        return trim((string) SiteSetting::get('google_ads_trial_conversion_send_to', ''));
    }

    public static function googleTagHeadCode(): string
    {
        return trim((string) SiteSetting::get('google_tag_head_code', ''));
    }

    public static function analyticsScript(): string
    {
        $customCode = self::googleTagHeadCode();
        if ($customCode !== '') {
            return $customCode;
        }

        $ids = array_values(array_unique(array_filter([
            self::analyticsId(),
            self::googleTagId(),
        ], static fn (string $id): bool => $id !== '')));

        if ($ids === []) {
            return '';
        }

        $primaryId = $ids[0];
        $configLines = implode("\n", array_map(
            static fn (string $id): string => "  gtag('config', '{$id}');",
            $ids
        ));

        return <<<HTML
<script async src="https://www.googletagmanager.com/gtag/js?id={$primaryId}"></script>
<script>
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
  gtag('js', new Date());
{$configLines}
</script>
HTML;
    }

    /**
     * Google Ads counts a sign-up when its tag sees the address of the free demo page, and the ads bid
     * on that count. The page is gone, so the dashboard tells the ads tag (only that one, not Analytics)
     * of the same visit when a free member arrives: the account's own rule goes on counting, with
     * nothing to change there. Once for each member in a browser tab, however often the page is loaded.
     */
    public static function freeArrivalForAds(User $member): string
    {
        if (InApp::active() || preg_match_all('/\bAW-\d+\b/', self::analyticsScript(), $tags) < 1) {
            return '';
        }
        $page = LaravelLocalization::getLocalizedURL(self::currentLocale(), route('demo.page'), [], true);
        $view = Js::from(['send_to' => array_values(array_unique($tags[0])), 'page_location' => (string) $page]);
        $id = (int) $member->id;

        return <<<HTML
<script>
(() => {
  try {
    if (typeof gtag !== 'function' || sessionStorage.getItem('listen_ads_arrival') === '{$id}') return;
    sessionStorage.setItem('listen_ads_arrival', '{$id}');
    gtag('event', 'page_view', {$view});
  } catch (e) {}
})();
</script>
HTML;
    }

    public static function facebookPixelScript(): string
    {
        return trim((string) SiteSetting::get('facebook_pixel_code', ''));
    }

    /** Any ad network's setup code for the page head (SEO Settings → Ad pixels and tracking code). */
    public static function customHeadCode(): string
    {
        return trim((string) SiteSetting::get('custom_head_code', ''));
    }

    /**
     * The JavaScript run in the browser when a paid plan starts (SEO Settings → Ad pixels and
     * tracking code), without any script tags it was pasted with, so it can sit inside the
     * billing page's own script.
     */
    public static function purchaseEventCode(): string
    {
        $code = (string) SiteSetting::get('purchase_event_code', '');
        $code = preg_replace('#</?script\b[^>]*>#i', '', $code) ?? '';

        return trim($code);
    }

    public static function siteWebmanifest(): array
    {
        $name = self::siteName('en');
        $shortName = trim((string) SiteSetting::get('seo_manifest_short_name', $name));
        $icons = [];

        foreach (array_filter([
            self::svgFaviconUrl(),
            self::primaryFaviconUrl(),
            self::normalizeMediaUrl((string) SiteSetting::get('seo_apple_touch_icon_url', '')),
            self::publicAssetUrl('apple-touch-icon.png'),
        ]) as $icon) {
            if (isset($icons[$icon])) {
                continue;
            }

            $icons[$icon] = array_filter([
                'src' => self::versionedAssetUrl($icon),
                'sizes' => self::manifestIconSizes($icon),
                'type' => self::manifestIconType($icon),
                'purpose' => 'any',
            ]);
        }
        // For phones that crop the icon to their own shape: the mark sits well inside the safe circle.
        $maskable = self::publicAssetUrl('icon-512.png');
        if ($maskable !== '') {
            $icons[$maskable] = ['src' => self::versionedAssetUrl($maskable), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'];
        }

        return [
            'name' => $name,
            'short_name' => $shortName !== '' ? $shortName : $name,
            'icons' => array_values($icons),
            'theme_color' => trim((string) SiteSetting::get('seo_favicon_theme_color', '#0f172a')),
            'background_color' => trim((string) SiteSetting::get('seo_favicon_tile_color', '#0f172a')),
            'display' => 'standalone',
            'lang' => self::currentLocale(),
            'start_url' => '/'.self::defaultHreflangLocale(),
        ];
    }

    public static function primaryFaviconUrl(): string
    {
        return self::normalizeMediaUrl((string) SiteSetting::get('seo_favicon_url', ''))
            ?: self::publicAssetUrl('favicon.png')
            ?: self::publicAssetUrl('favicon-192.png')
            ?: self::svgFaviconUrl();
    }

    public static function versionedPrimaryFaviconUrl(): string
    {
        return self::versionedAssetUrl(self::primaryFaviconUrl());
    }

    public static function svgFaviconUrl(): string
    {
        return self::normalizeMediaUrl((string) SiteSetting::get('seo_favicon_svg_url', ''))
            ?: self::publicAssetUrl('favicon.svg')
            ?: self::publicAssetUrl('icons/headphones.svg');
    }

    /** The site's name in search results, the same in every language: "Listen | إسمع". */
    public static function searchSiteName(): string
    {
        $name = trim((string) SiteSetting::get('search_site_name', ''));

        return $name !== '' ? $name : 'Listen | إسمع';
    }

    /**
     * The other names search engines may show for the site. Not the address: listed as a name,
     * it is what search results showed in place of one.
     *
     * @return list<string>
     */
    public static function searchSiteAlternateNames(): array
    {
        return array_values(array_filter(
            array_unique(['إسمع', 'Listen', self::siteName('en')]),
            static fn (string $name): bool => $name !== '' && $name !== self::searchSiteName() && ! str_contains($name, '.'),
        ));
    }

    /** The domain's own home page, "https://listenai.studio/": where search engines look for the site's name. */
    public static function domainHomeUrl(): string
    {
        return rtrim(url('/'), '/').'/';
    }

    public static function siteName(?string $locale = null): string
    {
        $locale = self::normalizeLocale($locale);

        if ($locale === 'ar') {
            $brand = trim((string) SiteSetting::get('brand_name_ar', 'منصة إسمع'));

            return in_array($brand, ['', 'استمع', 'إسمع', 'Listen'], true) ? 'منصة إسمع' : $brand;
        }

        return trim((string) SiteSetting::get('site_name', config('app.name', 'Listen')));
    }

    public static function siteDescription(?string $locale = null): string
    {
        $locale = self::normalizeLocale($locale);
        $configured = self::localizedOverride('site_seo_description', $locale, $locale === 'ar');
        if ($configured !== '') {
            return $configured;
        }

        return self::defaultSiteDescription($locale);
    }

    /** The site's own description, from the studio's counts, before any text saved in the admin. */
    public static function defaultSiteDescription(string $locale): string
    {
        $locale = self::normalizeLocale($locale);
        $dialogue = StudioFacts::dialoguePlans($locale) !== [];
        $voices = StudioFacts::voices();
        $cloning = StudioFacts::cloning();
        $dubbing = StudioFacts::dubbing();
        $design = StudioFacts::voiceDesign();
        $pronunciation = Pronunciations::enabled();

        return $locale === 'ar'
            ? 'استوديو أصوات احترافي بالذكاء الاصطناعي للعربية والإنجليزية: '.($voices > 0 ? 'مكتبة من '.StudioFacts::arabicCount($voices, 'صوت', 'أصوات', 'صوتاً').'، و' : '').DialectCounts::arabic().' لهجة عربية وأكثر من '.DialectCounts::english().' لكنة إنجليزية'
                .($cloning ? '، واستنساخ الصوت' : '').($design ? '، وتصميم الأصوات' : '').($dubbing ? '، ودبلجة الفيديو' : '')
                .'، مع المشاعر وأساليب الأداء ووسوم داخل النص'.($dialogue ? ' وحوارات بصوتين' : '').($pronunciation ? ' ونُطق محفوظ للأسماء' : '').' وواجهة برمجية.'
            : 'Professional AI voice studio for Arabic and English: '.($voices > 0 ? $voices.' voices, ' : '').DialectCounts::arabic().'+ Arabic dialects and '.DialectCounts::english().'+ English accents'
                .($cloning ? ', voice cloning' : '').($design ? ', voice design' : '').($dubbing ? ', video dubbing' : '')
                .', with emotions, performance styles, tags inside the text, '.implode(', ', array_filter([$dialogue ? 'two-voice dialogue' : '', $pronunciation ? 'saved pronunciations' : ''])).($dialogue || $pronunciation ? ' ' : '').'and an API.';
    }

    public static function currentLocale(): string
    {
        return self::normalizeLocale((string) app()->getLocale());
    }

    /**
     * @return array<int, string>
     */
    public static function supportedLocales(): array
    {
        return ['en', 'ar'];
    }

    public static function defaultHreflangLocale(): string
    {
        return 'en';
    }

    /**
     * @return array<int, string>
     */
    public static function pageLocales(string $page): array
    {
        $definition = self::pageDefinitions()[$page] ?? null;
        if (! is_array($definition)) {
            return [];
        }

        if (isset($definition['allowed_locales']) && is_array($definition['allowed_locales'])) {
            return array_values(array_intersect(self::supportedLocales(), $definition['allowed_locales']));
        }

        return ($definition['localized'] ?? false) ? self::supportedLocales() : [self::defaultHreflangLocale()];
    }

    public static function currentLocalizedPath(?string $locale = null): string
    {
        $locale = self::normalizeLocale($locale);
        $requestPath = '/'.ltrim((string) request()->path(), '/');
        if ($requestPath === '/' || $requestPath === '/index.php') {
            return '/'.$locale;
        }

        return self::normalizePath($requestPath, $locale);
    }

    public static function resolveCurrentPageKey(): string
    {
        $strippedPath = self::stripLocaleFromPath('/'.ltrim((string) request()->path(), '/'));

        foreach (self::pageDefinitions() as $page => $definition) {
            $pagePath = (string) ($definition['path'] ?? '');
            if ($pagePath === $strippedPath || ($pagePath === '/' && $strippedPath === '/')) {
                return $page;
            }
        }

        return '';
    }

    public static function pageLastModified(string $page): Carbon
    {
        $timestamps = [];

        foreach (self::pageFiles($page) as $relativePath) {
            $fullPath = base_path($relativePath);
            if (is_file($fullPath)) {
                $timestamps[] = filemtime($fullPath) ?: null;
            }
        }

        $settingsUpdatedAt = SiteSetting::query()
            ->whereIn('key', self::pageSettingKeys($page))
            ->max('updated_at');

        if ($settingsUpdatedAt !== null) {
            $timestamps[] = Carbon::parse($settingsUpdatedAt)->timestamp;
        }

        $timestamps[] = self::siteLastModified()->timestamp;
        $timestamps = array_values(array_filter($timestamps, static fn ($value) => is_int($value) && $value > 0));

        return Carbon::createFromTimestamp($timestamps !== [] ? max($timestamps) : time());
    }

    public static function siteLastModified(): Carbon
    {
        $updatedAt = SiteSetting::query()
            ->whereIn('group', ['seo', 'general'])
            ->max('updated_at');

        return $updatedAt ? Carbon::parse($updatedAt) : Carbon::now();
    }

    private static function normalizeLocale(?string $locale): string
    {
        $locale = trim((string) $locale);

        if ($locale === '') {
            $locale = (string) app()->getLocale();
        }

        $locale = strtolower(str_replace('_', '-', trim($locale)));
        $primary = trim((string) explode('-', $locale)[0]);

        if (in_array($primary, self::supportedLocales(), true)) {
            return $primary;
        }

        return self::defaultHreflangLocale();
    }

    private static function normalizePath(string $path, ?string $locale = null): string
    {
        $locale = self::normalizeLocale($locale);
        $path = trim($path);
        if ($path === '') {
            return '/'.$locale;
        }

        if (Str::startsWith($path, ['http://', 'https://'])) {
            return $path;
        }

        $path = '/'.ltrim($path, '/');
        $stripped = self::stripLocaleFromPath($path);

        return $stripped === '/' ? '/'.$locale : '/'.$locale.$stripped;
    }

    private static function isSitemapEntryAllowed(string $path): bool
    {
        $path = trim($path);
        if ($path === '') {
            return false;
        }

        if (Str::startsWith($path, ['http://', 'https://'])) {
            $entryHost = strtolower((string) parse_url($path, PHP_URL_HOST));
            $canonicalBase = rtrim((string) SiteSetting::get('canonical_url', config('app.url')), '/');
            $canonicalHost = strtolower((string) parse_url($canonicalBase, PHP_URL_HOST));

            // Only enforce private-path filtering for this primary domain.
            if ($entryHost !== '' && $canonicalHost !== '' && $entryHost === $canonicalHost) {
                $entryPath = (string) parse_url($path, PHP_URL_PATH);

                return ! self::isExcludedSitemapPath($entryPath);
            }

            return true;
        }

        return ! self::isExcludedSitemapPath($path);
    }

    private static function isExcludedSitemapPath(string $path): bool
    {
        $path = '/'.ltrim(trim($path), '/');
        $stripped = self::stripLocaleFromPath($path);

        foreach (self::sitemapExcludedPaths() as $excluded) {
            $excluded = self::stripLocaleFromPath('/'.ltrim($excluded, '/'));
            if ($excluded === '/') {
                continue;
            }

            if ($stripped === $excluded || Str::startsWith($stripped, rtrim($excluded, '/').'/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    private static function sitemapExcludedPaths(): array
    {
        $raw = trim((string) SiteSetting::get('sitemap_excluded_paths', self::defaultSitemapExcludedPathsText()));
        if ($raw === '') {
            return [];
        }

        $items = [];
        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $items[] = '/'.ltrim($line, '/');
        }

        return array_values(array_unique($items));
    }

    private static function sitemapUrlKey(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = '/'.ltrim((string) parse_url($url, PHP_URL_PATH), '/');
        $path = $path === '/' ? '/' : rtrim($path, '/');

        if ($host === '') {
            return strtolower($path);
        }

        if ($scheme === '') {
            $scheme = 'https';
        }

        return $scheme.'://'.$host.$path;
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private static function sitemapPriorityForPage(string $page, array $definition): float
    {
        $fallback = max(0.0, min(1.0, (float) ($definition['sitemap_priority'] ?? 0.5)));
        $configured = trim((string) SiteSetting::get("seo_{$page}_sitemap_priority", ''));

        if ($configured === '' || ! is_numeric($configured)) {
            return $fallback;
        }

        return max(0.0, min(1.0, (float) $configured));
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private static function sitemapChangeFrequencyForPage(string $page, array $definition): string
    {
        $fallback = strtolower((string) ($definition['sitemap_change_frequency'] ?? 'weekly'));
        if (! in_array($fallback, self::ALLOWED_CHANGE_FREQUENCIES, true)) {
            $fallback = 'weekly';
        }

        $configured = strtolower(trim((string) SiteSetting::get("seo_{$page}_sitemap_change_frequency", '')));
        if ($configured === '' || ! in_array($configured, self::ALLOWED_CHANGE_FREQUENCIES, true)) {
            return $fallback;
        }

        return $configured;
    }

    private static function stripLocaleFromPath(string $path): string
    {
        $path = '/'.ltrim($path, '/');
        $segments = array_values(array_filter(explode('/', trim($path, '/')), static fn ($value) => $value !== ''));

        if ($segments !== [] && in_array($segments[0], self::supportedLocales(), true)) {
            array_shift($segments);
        }

        return $segments === [] ? '/' : '/'.implode('/', $segments);
    }

    private static function localizedOverride(string $baseKey, string $locale, bool $requireArabic = false): string
    {
        $keys = ["{$baseKey}_{$locale}", $baseKey];

        foreach ($keys as $key) {
            $value = trim((string) SiteSetting::get($key, ''));
            if ($value === '') {
                continue;
            }

            if ($requireArabic && $locale === 'ar' && ! self::containsArabic($value)) {
                continue;
            }

            return $value;
        }

        return '';
    }

    private static function ogLocale(string $locale): string
    {
        $configured = trim((string) SiteSetting::get("og_locale_{$locale}", ''));
        if ($configured !== '') {
            return $configured;
        }

        $supported = (array) config('laravellocalization.supportedLocales', []);
        $regional = trim((string) data_get($supported, "{$locale}.regional", ''));

        return $regional !== '' ? $regional : ($locale === 'ar' ? 'ar_AE' : 'en_GB');
    }

    private static function schemaLanguage(string $locale): string
    {
        return $locale === 'ar' ? 'ar' : 'en';
    }

    /**
     * @return array<int, string>
     */
    private static function pageSettingKeys(string $page): array
    {
        return [
            "seo_{$page}_title",
            "seo_{$page}_title_en",
            "seo_{$page}_title_ar",
            "seo_{$page}_description",
            "seo_{$page}_description_en",
            "seo_{$page}_description_ar",
            "seo_{$page}_keywords",
            "seo_{$page}_keywords_en",
            "seo_{$page}_keywords_ar",
            "seo_{$page}_robots",
            'meta_title_template',
            'meta_title_template_en',
            'meta_title_template_ar',
            'meta_description',
            'meta_description_en',
            'meta_description_ar',
            'meta_keywords',
            'meta_keywords_en',
            'meta_keywords_ar',
            'site_name',
            'brand_name_ar',
            'site_seo_description',
            'site_seo_description_en',
            'site_seo_description_ar',
        ];
    }

    /**
     * @return array<int, string>
     */
    private static function pageFiles(string $page): array
    {
        return match ($page) {
            'home' => ['resources/views/landing.blade.php', 'resources/views/components/header.blade.php', 'resources/views/components/footer.blade.php', 'resources/views/components/seo.blade.php', 'lang/en/ui.php', 'lang/ar/ui.php'],
            'pricing' => ['resources/views/pricing.blade.php', 'lang/en/ui.php', 'lang/ar/ui.php'],
            'dub' => ['resources/views/dub.blade.php', 'app/Http/Controllers/VideoDubController.php', 'lang/en/ui.php', 'lang/ar/ui.php'],
            'samples' => ['resources/views/samples.blade.php', 'app/Http/Controllers/HomeController.php', 'lang/en/ui.php', 'lang/ar/ui.php'],
            'contact' => ['resources/views/contact.blade.php', 'lang/en/ui.php', 'lang/ar/ui.php'],
            'extension' => ['resources/views/extension.blade.php', 'app/Http/Controllers/ExtensionController.php', 'lang/en/ui.php', 'lang/ar/ui.php'],
            'developers' => ['resources/views/developers/docs.blade.php', 'lang/en/developers.php', 'lang/ar/developers.php'],
            'privacy' => ['resources/views/legal/privacy.blade.php', 'lang/en/ui.php', 'lang/ar/ui.php'],
            'terms' => ['resources/views/legal/terms.blade.php', 'lang/en/ui.php', 'lang/ar/ui.php'],
            'cookies' => ['resources/views/legal/cookies.blade.php', 'lang/en/ui.php', 'lang/ar/ui.php'],
            'ai_text_to_speech', 'ai_voice_generator', 'text_to_speech_arabic', 'text_to_speech' => ['resources/views/seo/landing-page.blade.php', 'app/Http/Controllers/HomeController.php', 'lang/en/ui.php', 'lang/ar/ui.php'],
            'login' => ['resources/views/auth/login.blade.php', 'lang/en/ui.php', 'lang/ar/ui.php'],
            'register' => ['resources/views/auth/register.blade.php', 'lang/en/ui.php', 'lang/ar/ui.php'],
            'dashboard' => ['resources/views/dashboard.blade.php', 'lang/en/ui.php', 'lang/ar/ui.php'],
            'agents_landing' => ['resources/views/agents/landing.blade.php', 'lang/en/agents_landing.php', 'lang/ar/agents_landing.php'],
            'agents' => ['resources/views/agents/index.blade.php', 'resources/views/agents/show.blade.php', 'resources/views/agents/setup.blade.php', 'lang/en/agents.php', 'lang/ar/agents.php'],
            'agent_talk' => ['resources/views/agents/talk.blade.php', 'lang/en/agents.php', 'lang/ar/agents.php'],
            'billing' => ['resources/views/billing.blade.php', 'resources/views/billing-manual.blade.php', 'lang/en/ui.php', 'lang/ar/ui.php'],
            'manage_subscription' => ['resources/views/manage-subscription.blade.php', 'lang/en/ui.php', 'lang/ar/ui.php'],
            'upgrade' => ['resources/views/upgrade.blade.php', 'lang/en/ui.php', 'lang/ar/ui.php'],
            default => match (true) {
                SeoFeaturePages::slugForPageKey($page) !== null => ['resources/views/seo/landing-page.blade.php', 'app/Support/SeoFeaturePages.php', 'app/Support/StudioFacts.php'],
                $page === SeoComparePages::PAGE => ['resources/views/seo/compare.blade.php', 'app/Support/SeoComparePages.php', 'app/Support/StudioFacts.php'],
                $page === SeoWhatsAppPage::PAGE => ['resources/views/seo/whatsapp.blade.php', 'app/Support/SeoWhatsAppPage.php', 'app/Support/StudioFacts.php'],
                $page === SeoClaudePage::PAGE => ['resources/views/seo/claude.blade.php', 'app/Support/SeoClaudePage.php', 'app/Support/StudioFacts.php', 'lang/en/developers.php', 'lang/ar/developers.php'],
                SeoGuides::slugForPageKey($page) !== null, $page === SeoGuides::HUB_PAGE => ['resources/views/seo/guide.blade.php', 'resources/views/seo/guides.blade.php', 'app/Support/SeoGuides.php', 'app/Support/StudioFacts.php'],
                SeoDialectPages::slugForPageKey($page) !== null, SeoDialectPages::regionSlugForPageKey($page) !== null, $page === SeoDialectPages::HUB_PAGE => ['resources/views/seo/landing-page.blade.php', 'app/Support/SeoDialectPages.php', 'app/Support/ArabicDialects.php'],
                SeoEnglishPages::slugForPageKey($page) !== null, $page === SeoEnglishPages::HUB_PAGE => ['resources/views/seo/landing-page.blade.php', 'app/Support/SeoEnglishPages.php', 'app/Support/EnglishAccents.php'],
                default => [],
            },
        };
    }

    private static function normalizeMediaUrl(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if (Str::startsWith($value, ['http://', 'https://'])) {
            return $value;
        }

        if (Str::startsWith($value, ['/'])) {
            return url($value);
        }

        if (Storage::disk('public')->exists($value)) {
            return Storage::disk('public')->url(ltrim($value, '/'));
        }

        $publicPath = public_path(ltrim($value, '/'));
        if (is_file($publicPath)) {
            return asset(ltrim($value, '/'));
        }

        return '';
    }

    private static function publicAssetUrl(string $relativePath): string
    {
        $relativePath = ltrim($relativePath, '/');
        $fullPath = public_path($relativePath);

        return is_file($fullPath) && (filesize($fullPath) ?: 0) > 0 ? asset($relativePath) : '';
    }

    private static function versionedAssetUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        $path = parse_url($url, PHP_URL_PATH);
        if (! is_string($path) || $path === '') {
            return $url;
        }

        $publicFile = public_path(ltrim($path, '/'));
        if (is_file($publicFile)) {
            $separator = str_contains($url, '?') ? '&' : '?';

            return $url.$separator.'v='.self::contentVersion($publicFile);
        }

        $storageCandidate = ltrim($path, '/');
        $storageCandidate = str_starts_with($storageCandidate, 'storage/')
            ? substr($storageCandidate, 8)
            : $storageCandidate;

        if ($storageCandidate !== '' && Storage::disk('public')->exists($storageCandidate)) {
            $separator = str_contains($url, '?') ? '&' : '?';

            return $url.$separator.'v='.self::contentVersion(Storage::disk('public')->path($storageCandidate));
        }

        return $url;
    }

    /** @var array<string, string> */
    private static array $contentVersions = [];

    /**
     * The version in an icon's or share picture's address: a number from the file's content, not its
     * date. A deploy that writes every file again (as all of them did once, and as one still does when it
     * falls back) changes every date, so a date changed the address although the picture had not, and
     * Google, which wants a site icon's address to stay the same, kept its old copy. Now the address
     * changes only when the picture does. Worked out once a file (by path, date and size).
     */
    private static function contentVersion(string $file): string
    {
        $key = $file.'|'.@filemtime($file).'|'.@filesize($file);

        return self::$contentVersions[$key] ??= (string) hexdec((string) (hash_file('crc32b', $file) ?: '0'));
    }

    private static function manifestIconType(string $icon): string
    {
        return match (strtolower(pathinfo((string) parse_url($icon, PHP_URL_PATH), PATHINFO_EXTENSION))) {
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'jpg', 'jpeg' => 'image/jpeg',
            default => 'image/x-icon',
        };
    }

    /** The icon's real size ("192x192") when it is one of the site's own files; "any" for an SVG. */
    private static function manifestIconSizes(string $icon): ?string
    {
        $path = (string) parse_url($icon, PHP_URL_PATH);
        if (str_ends_with(strtolower($path), '.svg')) {
            return 'any';
        }
        $file = public_path(ltrim($path, '/'));
        $size = is_file($file) ? @getimagesize($file) : false;

        return $size ? $size[0].'x'.$size[1] : null;
    }
}
