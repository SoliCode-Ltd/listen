<?php

namespace App\Support;

use App\Support\Agents\AgentAccess;
use App\Support\InApp\InApp;
use App\Support\WhatsApp\WhatsAppAccess;

/**
 * One page for people who look for an AI agent that answers WhatsApp: what it answers, how it
 * behaves, the three steps to connect a number, what it costs and which plans have it. The owner
 * allowed WhatsApp's name on the public site (CLAUDE.md, eleventh exception, extended on
 * 10 December 2026): in plain text, no mark, and never its maker's name.
 *
 * It exists only while members can really connect a number (WhatsAppAccess::advertised) and a
 * plan with agents is on sale; otherwise it is a 404, out of the sitemap and of llms.txt. Every
 * figure is read where the studio reads it: the credits a reply (AgentAccess::chatCreditsPerReply),
 * the quiet hours after the owner writes (WhatsAppAccess::pauseHours), the plans with agents
 * (AgentAccess::plansOnSale) and the dialects (StudioFacts). Credits a reply, never a price in
 * money: the page is kept by Cloudflare for every visitor, whatever their country's currency.
 */
final class SeoWhatsAppPage
{
    public const PAGE = 'whatsapp_ai_agent';

    public const SLUG = 'whatsapp-ai-agent';

    /** The line the voice agents' features gain while it is open (SeoHelper::voiceAgentFeatures). */
    public const FEATURE = [
        'en' => 'Answers the messages customers send to your WhatsApp Business number, day and night; you can step in any time',
        'ar' => 'يرد على الرسائل التي يرسلها عملاؤك إلى رقمك في واتساب للأعمال، ليلًا ونهارًا، وتستطيع أن تتدخل متى شئت',
    ];

    public static function available(): bool
    {
        return WhatsAppAccess::advertised() && AgentAccess::cheapestPlan() !== null;
    }

    /**
     * Whether a page may say so to the visitor in front of it: while the page exists, and never
     * inside the apps (the footer and the pricing page show there too). Search engines and AI
     * tools are told by available() alone.
     */
    public static function mentioned(): bool
    {
        return self::available() && ! InApp::active();
    }

    /**
     * Page definitions for SeoHelper::pageDefinitions(): cheap, as it is read many times a request.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function pageDefinitions(string $robots): array
    {
        $available = self::available();

        return [self::PAGE => [
            'label' => 'AI agent for WhatsApp',
            'title' => self::title('en'),
            'description' => self::description('en'),
            'robots' => $available ? $robots : 'noindex, follow',
            'path' => '/'.self::SLUG,
            'localized' => true,
            'indexable' => $available,
            'generated' => true,
            'sitemap_priority' => 0.8,
            'sitemap_change_frequency' => 'monthly',
        ]];
    }

    public static function title(string $locale): string
    {
        return $locale === 'ar'
            ? 'وكيل ذكاء اصطناعي يرد على واتساب نشاطك بالعربية والإنجليزية'
            : 'WhatsApp AI Agent: Answers Your Customers in Arabic and English';
    }

    public static function description(string $locale): string
    {
        $dialects = StudioFacts::arabicDialects();

        return $locale === 'ar'
            ? 'وكيل ذكي يرد على الرسائل التي يرسلها عملاؤك إلى رقمك في واتساب للأعمال، ليلًا ونهارًا، بلهجة تختارها من '.StudioFacts::arabicCount($dialects, 'لهجة عربية', 'لهجات عربية', 'لهجة عربية').' وبالإنجليزية. اربطه في ثلاث خطوات ومن دون كتابة أي كود.'
            : 'An AI agent that answers the messages customers send to your WhatsApp Business number, day and night, in one of '.$dialects.' Arabic dialects or in English. Connect it in three steps, no code.';
    }

    /** What links to the page call it, where they name it. */
    public static function linkLabel(string $locale): string
    {
        return $locale === 'ar' ? 'وكيل ذكي على واتساب' : 'AI agent for WhatsApp';
    }

    /**
     * Whether a line of llms.txt is one this page adds (its link, its "- WhatsApp:" line or its
     * feature), so a copy saved in the admin while it was open can drop them once it closes.
     */
    public static function isOurLlmsLine(string $line): bool
    {
        $line = trim($line);

        return str_contains($line, '/'.self::SLUG)
            || str_starts_with($line, '- WhatsApp: ')
            || str_contains($line, self::FEATURE['en']);
    }

    /**
     * The page's own node in the structured data: the WhatsApp agent, a part of the voice agents.
     *
     * @return array<string, mixed>
     */
    public static function structuredData(string $id, string $agentsId, string $organizationId, string $locale): array
    {
        $ar = $locale === 'ar';

        return [
            '@type' => 'SoftwareApplication',
            '@id' => $id,
            'name' => $ar ? 'وكيل إسمع الذكي على واتساب' : 'Listen AI agent for WhatsApp',
            'alternateName' => $ar ? ['رد آلي على واتساب بالذكاء الاصطناعي', 'وكيل خدمة عملاء على واتساب'] : ['AI WhatsApp auto reply', 'WhatsApp AI customer service agent'],
            'url' => SeoHelper::pageUrl(self::PAGE, $locale),
            'applicationCategory' => 'BusinessApplication',
            'applicationSubCategory' => 'AI chat agent for WhatsApp',
            'operatingSystem' => 'Web',
            'description' => self::description($locale),
            'isPartOf' => ['@id' => $agentsId],
            'publisher' => ['@id' => $organizationId],
            'inLanguage' => ['ar', 'en'],
            'featureList' => array_column(self::content($locale)['points'], 'title'),
            'audience' => ['@type' => 'BusinessAudience', 'audienceType' => $ar ? 'الأنشطة التجارية التي تتواصل مع عملائها على واتساب' : 'Businesses whose customers write to them on WhatsApp'],
        ];
    }

    /**
     * The page's words and figures.
     *
     * @return array<string, mixed>
     */
    public static function content(string $locale): array
    {
        $ar = $locale === 'ar';
        $credits = AgentAccess::chatCreditsPerReply();
        $hours = WhatsAppAccess::pauseHours();
        $hoursText = trans_choice('agents.whatsapp.hours', $hours, [], $locale);
        $dialects = StudioFacts::arabicDialects();
        $plans = array_column(AgentAccess::plansOnSale($locale), 'name');
        $planList = $plans === [] ? '' : StudioFacts::planList($plans, $locale);
        $creditsAr = number_format($credits).' رصيد';
        $button = __('agents.whatsapp.connect', [], $locale);
        $liveTab = __('agents.tabs.live', [], $locale);
        $chatsTab = __('agents.tabs.conversations', [], $locale);
        $customersTab = __('agents.tabs.customers', [], $locale);

        return [
            'h1' => $ar ? 'وكيل ذكي يرد على واتساب نشاطك' : 'An AI agent that answers your WhatsApp',
            'intro' => $ar
                ? 'يرد وكيلك في إسمع على الرسائل التي يرسلها عملاؤك إلى رقمك في واتساب للأعمال، ليلًا ونهارًا. يعرف نشاطك مما علّمته إياه، ويكتب باللهجة التي اخترتها له، وتستطيع أن تتدخل في أي محادثة متى شئت.'
                : 'Your Listen agent answers the messages customers send to your WhatsApp Business number, day and night. It knows your business from what you taught it, writes in the dialect you chose for it, and you can step into any chat at any time.',
            'cta_primary' => $ar ? 'أنشئ وكيلك' : 'Create your agent',
            'cta_steps' => $ar ? 'كيف تربطه' : 'How to connect it',
            'facts' => [
                ['24/7', $ar ? 'يرد ليلًا ونهارًا' : 'answers day and night'],
                ['3', $ar ? 'خطوات للربط، بلا كود' : 'steps to connect, no code'],
                [$ar ? 'من '.number_format($credits) : 'From '.number_format($credits), $ar ? 'رصيد للرد الواحد' : 'credits a reply'],
            ],
            'stage' => $ar
                ? ['business' => 'عيادة الابتسامة', 'agent' => 'وكيل ذكي', 'ask' => 'السلام عليكم، عندكم ميعاد يوم السبت الصبح؟', 'reply' => 'وعليكم السلام! أيوه، عندنا الساعة ١٠ أو ١١ ونص يوم السبت. أنهي ميعاد يناسبك؟', 'saved' => 'حُفظ الطلب لفريقك']
                : ['business' => 'Harbour Dental', 'agent' => 'AI agent', 'ask' => 'Hi, do you have anything on Saturday morning?', 'reply' => 'Hi! Yes, we have 10:00 or 11:30 on Saturday. Which one suits you?', 'saved' => 'Request saved for your team'],
            'examples_title' => $ar ? 'ما الذي يرد عليه' : 'What it answers',
            'examples_intro' => $ar
                ? 'كل ما يسأل عنه عملاؤك كل يوم، من المعلومات التي أعطيتها لوكيلك ومن صفحات موقعك.'
                : 'What your customers ask every day, from the facts you gave your agent and from your website\'s pages.',
            'ask_label' => $ar ? 'العميل يكتب' : 'The customer writes',
            'examples' => $ar ? [
                ['ask' => 'بكام تنظيف الأسنان؟ وفاتحين الجمعة؟', 'does' => 'يرد من الأسعار والمواعيد التي أعطيته إياها، ويقول بصراحة حين لا يعرف.'],
                ['ask' => 'عايز أحجز يوم السبت الساعة ١٠', 'does' => 'يحفظ الطلب لفريقك مع اسم العميل، ورقمه في واتساب يُضاف وحده.'],
                ['ask' => 'Hi, do you speak English?', 'does' => 'يرد بالإنجليزية على من يكتب بالإنجليزية، وباللهجة التي اخترتها لمن يكتب بالعربية.'],
                ['ask' => 'وين موقعكم؟ عطوني رابط الحجز', 'does' => 'يرسل روابط موقعك وحساباتك التي أضفتها، ولا يخترع رابطًا.'],
            ] : [
                ['ask' => 'How much is a cleaning, and are you open on Friday?', 'does' => 'It answers from the prices and hours you gave it, and says so plainly when it doesn\'t know.'],
                ['ask' => 'I\'d like to book Saturday at 10.', 'does' => 'It saves the request for your team with the customer\'s name; their WhatsApp number is added by itself.'],
                ['ask' => 'مرحبا، عندكم توصيل؟', 'does' => 'It answers Arabic in the dialect you chose for it, and English in English.'],
                ['ask' => 'Where are you? Send me the booking link.', 'does' => 'It sends the links to your website and accounts that you added, and never makes one up.'],
            ],
            'how_title' => $ar ? 'كيف يعمل' : 'How it works',
            'how_intro' => $ar ? 'وكيل واحد لكل قنواتك: المعرفة نفسها، والقواعد نفسها.' : 'One agent for all your channels: the same knowledge, the same rules.',
            'points' => $ar ? [
                ['title' => 'يعرف نشاطك', 'body' => 'يستعمل ما علّمته لوكيلك وصفحات موقعك، كما يفعل في موقعك وفي المكالمات.'],
                ['title' => 'لا يبدأ بالكتابة أبدًا', 'body' => 'يرد فقط على من يراسلك، ولا يرسل رسائل دعائية.'],
                ['title' => 'تتدخل متى شئت', 'body' => 'اكتب للعميل بنفسك، من تطبيق واتساب للأعمال على هاتفك أو من تبويب «'.$chatsTab.'»، فيصمت الوكيل معه '.$hoursText.' ويعرف ما كتبت.'],
                ['title' => 'الصور والرسائل الصوتية', 'body' => 'يفهم الصور التي يرسلها العملاء ويستمع إلى رسائلهم الصوتية حتى دقيقتين، ثم يرد كتابةً. ولا يفتح الفيديو والملفات بعد: يقول ذلك بلطف ويطلب من العميل أن يكتب.'],
                ['title' => 'كل محادثة أمامك', 'body' => 'تظهر كل محادثة في تبويب «'.$chatsTab.'» بما كُتب فيها، والطلبات التي حفظها لفريقك في تبويب «'.$customersTab.'».'],
            ] : [
                ['title' => 'It knows your business', 'body' => 'It uses what you taught your agent and your website\'s pages, as it does on your website and on calls.'],
                ['title' => 'It never writes first', 'body' => 'It only answers people who write to you, and sends no marketing messages.'],
                ['title' => 'You step in any time', 'body' => 'Write to the customer yourself, from the WhatsApp Business app on your phone or from the '.$chatsTab.' tab, and the agent stays quiet with them for '.$hoursText.', knowing what you wrote.'],
                ['title' => 'Photos and voice notes', 'body' => 'It looks at the photos customers send and listens to their voice messages, up to 2 minutes, then answers in writing. It doesn\'t open videos or files yet: it says so politely and asks the customer to write.'],
                ['title' => 'Every chat in front of you', 'body' => 'Every chat shows in the '.$chatsTab.' tab with what was written, and the requests it saved for your team are in '.$customersTab.'.'],
            ],
            'connect_title' => $ar ? 'اربطه في ثلاث خطوات' : 'Connect it in three steps',
            'connect_intro' => $ar
                ? 'من صفحة وكيلك، في تبويب «'.$liveTab.'»، بلا مطوّر وبلا كود.'
                : 'From your agent\'s page, on the '.$liveTab.' tab: no developer, no code.',
            'steps' => $ar ? [
                'اضغط «'.$button.'» في صفحة وكيلك.',
                'في النافذة التي تُفتح، سجّل الدخول واختر نشاطك.',
                'اختر الرقم الذي يراسلك عليه عملاؤك، أو أضف رقمًا. وبعدها يرد وكيلك.',
            ] : [
                'Press “'.$button.'” on your agent\'s page.',
                'In the window that opens, sign in and choose your business.',
                'Choose the number your customers write to, or add one. Your agent answers from then on.',
            ],
            'phone_note' => $ar
                ? 'رقمك في تطبيق واتساب للأعمال يبقى فيه: تستمر في الرد من هاتفك، ويرد الوكيل حين لا تفعل.'
                : 'A number on the WhatsApp Business app stays there: you keep replying from your phone, and the agent answers when you don\'t.',
            'cost_title' => $ar ? 'كم يكلف' : 'What it costs',
            'cost_intro' => $ar ? 'من أرصدة باقتك نفسها، ولا شيء غيرها.' : 'From your plan\'s own credits, and nothing else.',
            'costs' => array_values(array_filter([
                $ar
                    ? ['title' => 'من '.$creditsAr.' للرد', 'body' => 'كل رد يستهلك من أرصدتك كما يفعل الرد في محادثة موقعك. وقد يزيد قليلًا لوكيل يعرف الكثير.']
                    : ['title' => 'From '.number_format($credits).' credits a reply', 'body' => 'Each reply uses your credits, the same as a reply in your website\'s chat. It can be a little more for an agent that knows a lot.'],
                $ar
                    ? ['title' => 'الرد الذي لا يصل لا يُحتسب', 'body' => 'إذا لم يصل رد إلى العميل، تعود أرصدته إليك.']
                    : ['title' => 'A reply that isn\'t delivered costs nothing', 'body' => 'If a reply can\'t reach the customer, its credits come back to you.'],
                $planList === '' ? null : ($ar
                    ? ['title' => 'الباقات التي تشمله', 'body' => 'يعمل مع كل باقة فيها الوكلاء: '.$planList.'.']
                    : ['title' => 'Plans that include it', 'body' => 'It works with every plan that has agents: '.$planList.'.']),
            ])),
            'faq_title' => $ar ? 'أسئلة شائعة' : 'Questions',
            'faqs' => [
                [
                    'question' => $ar ? 'هل يستطيع الذكاء الاصطناعي الرد على رسائل واتساب نشاطي؟' : 'Can an AI agent answer my business\'s WhatsApp messages?',
                    'answer' => $ar
                        ? 'نعم. يرد وكيلك في إسمع على الرسائل التي تصل إلى رقمك في واتساب للأعمال، ليلًا ونهارًا، من المعلومات التي أعطيته إياها.'
                        : 'Yes. Your Listen agent answers the messages that reach your WhatsApp Business number, day and night, from the facts you gave it.',
                ],
                [
                    'question' => $ar ? 'هل أحتاج إلى واجهة واتساب للأعمال البرمجية أو إلى مطوّر؟' : 'Do I need the WhatsApp Business API or a developer?',
                    'answer' => $ar
                        ? 'لا. تضغط «'.$button.'» في صفحة وكيلك، وتسجّل الدخول، وتختار رقمك. ثلاث خطوات ومن دون كود.'
                        : 'No. You press “'.$button.'” on your agent\'s page, sign in and choose your number. Three steps, no code.',
                ],
                [
                    'question' => $ar ? 'هل أبقى أستعمل تطبيق واتساب للأعمال على هاتفي؟' : 'Can I keep using the WhatsApp Business app on my phone?',
                    'answer' => $ar
                        ? 'نعم، إذا كان رقمك فيه. تستمر في الرد من هاتفك، ويصمت الوكيل مع العميل '.$hoursText.' بعد ردك.'
                        : 'Yes, if your number is on it. You keep replying from your phone, and the agent stays quiet with that customer for '.$hoursText.' after you write.',
                ],
                [
                    'question' => $ar ? 'هل يرد باللهجات العربية؟' : 'Does it answer in Arabic dialects?',
                    'answer' => $ar
                        ? 'نعم. يكتب باللهجة التي تختارها لوكيلك من '.StudioFacts::arabicCount($dialects, 'لهجة عربية', 'لهجات عربية', 'لهجة عربية').'، ويرد بالإنجليزية على من يكتب بالإنجليزية.'
                        : 'Yes. It writes in the dialect you choose for your agent, from '.$dialects.' Arabic dialects, and answers English in English.',
                ],
                [
                    'question' => $ar ? 'هل يفهم الصور ويسمع الرسائل الصوتية؟' : 'Can it see photos and hear voice messages?',
                    'answer' => $ar
                        ? 'نعم. يفهم الصور ويستمع إلى الرسائل الصوتية حتى دقيقتين، ويرد كتابةً بلغة العميل، والرد عليها يستهلك الرصيد نفسه كأي رد آخر. ولا يفتح الفيديو والملفات بعد: يقول ذلك للعميل بلطف ويطلب منه أن يكتب. وتجد في المحادثة كل رسالة، مع كلمات كل رسالة صوتية.'
                        : 'Yes. It looks at photos and listens to voice messages up to 2 minutes long, and answers in writing, in the customer\'s language, for the same credits as any other reply. It doesn\'t open videos or files yet: it tells the customer so politely and asks them to write. You see every message in the chat, with the words of each voice message.',
                ],
                [
                    'question' => $ar ? 'هل يراسل العملاء أولًا؟' : 'Does it message customers first?',
                    'answer' => $ar ? 'لا. يرد فقط على من يراسلك، ولا يرسل رسائل دعائية.' : 'No. It only answers people who write to you, and sends no marketing messages.',
                ],
                [
                    'question' => $ar ? 'كم يكلف؟' : 'What does it cost?',
                    'answer' => ($ar
                        ? 'كل رد يستهلك من '.$creditsAr.' من أرصدة باقتك، كالرد في محادثة موقعك. والرد الذي لا يصل تعود أرصدته إليك.'
                        : 'Each reply uses from '.number_format($credits).' credits of your plan, the same as a reply in your website\'s chat. A reply that isn\'t delivered gives its credits back.')
                        .($planList === '' ? '' : ($ar ? ' ويعمل مع '.$planList.'.' : ' It works with '.$planList.'.')),
                ],
            ],
            'cta_title' => $ar ? 'دع وكيلك يرد على واتساب' : 'Let your agent answer your WhatsApp',
            'cta_body' => $ar
                ? 'أنشئ وكيلك، علّمه نشاطك، ثم اربط رقمك من تبويب «'.$liveTab.'».'
                : 'Create your agent, teach it your business, then connect your number from the '.$liveTab.' tab.',
            'agents_link' => $ar ? 'عن الوكلاء الصوتيين' : 'About voice agents',
        ];
    }
}
