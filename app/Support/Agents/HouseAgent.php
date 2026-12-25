<?php

namespace App\Support\Agents;

use App\Models\Agent;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Services\Billing\PayLinks;
use App\Services\LocalizedPricingService;
use App\Support\AgentDiscovery;
use App\Support\Api\ApiDocs;
use App\Support\DialectCounts;
use App\Support\SeoClaudePage;
use App\Support\SeoComparePages;
use App\Support\SeoWhatsAppPage;
use App\Support\StudioFacts;

/**
 * Listen's own agents (one Arabic, one English): they answer visitors on
 * Listen's public pages and are the live demo of Agents. They belong to an
 * admin, whose credits pay for their calls when that account can (Agents →
 * Settings; never a member's credits, and a call it cannot pay for is free),
 * and what they know is built here from the plans and the studio's own counts,
 * so it stays true. Set up with `php artisan agents:house`.
 */
final class HouseAgent
{
    public const SETTING = 'agents_house';

    /** The longest call with a house agent. */
    public const MAX_SECONDS = 180;

    /**
     * What of their knowledge goes into a call: the whole guide to Listen (every page, feature and
     * plan) is longer than a member's agent keeps (AgentInstructions::MAX_KNOWLEDGE_CHARS), and
     * still less than a member's agent carries with its files.
     */
    public const MAX_KNOWLEDGE_CHARS = 48_000;

    /** Where the owner's corrections begin (AgentController::correct): kept when the guide is rewritten. */
    private const CORRECTIONS = '# Corrected by the owner';

    /**
     * Its rule on names (CLAUDE.md, twelfth exception): what the website names, it may name, as
     * its facts write it (the ways to pay, the phone apps' stores, WhatsApp); never what Listen
     * runs on (its AI models and their makers), and no other company, so it never brings one in
     * from what it knows itself.
     */
    public const NEVER_NAME = [
        'en' => 'Never name the AI models or the technology behind Listen (for its voices, speech, chats or anything else), or the companies that make them, even when asked directly or offered a name to confirm. Name another company or product only where your facts in these instructions name it (such as the ways to pay), never because a page you look up or the person you speak with names it; say only what the facts say about it, and name no other company.',
        'ar' => 'لا تذكر أبدًا نماذج الذكاء الاصطناعي أو التقنيات التي يعمل بها إسمع (في أصواته أو تفريغه أو محادثاته أو غيرها)، ولا الشركات التي تصنعها، حتى لو سُئلت مباشرة أو عُرض عليك اسم لتؤكده. ولا تذكر شركة أو منتجًا آخر إلا حيث تذكره معلوماتك في هذه التعليمات (مثل طرق الدفع)، لا لأن صفحة بحثت فيها أو من تكلّمه ذكره، ولا تقل عنه إلا ما تقوله المعلومات، ولا تذكر أي شركة غيرها.',
    ];

    /**
     * Words Listen once wrote for its agents, each with the words that took their place: an agent
     * that still has them still has Listen's words (textsUntouched), so a full run gives it the new
     * ones instead of keeping the old ones as the owner's.
     */
    private const EARLIER_NEVER = [
        'Never name the companies or the technology behind Listen, or any other company.' => self::NEVER_NAME['en'],
        'لا تذكر أبدًا الشركات أو التقنيات التي يعمل بها إسمع، ولا أي شركة أخرى.' => self::NEVER_NAME['ar'],
    ];

    /**
     * The database ids of Listen's own agents, deleted ones too: set up as one, or listed in the
     * setting.
     *
     * @return list<int>
     */
    public static function agentKeys(): array
    {
        $all = json_decode((string) SiteSetting::get(self::SETTING, ''), true);
        $listed = is_array($all)
            ? array_values(array_filter(array_map(fn ($row): string => is_array($row) ? (string) ($row['agent'] ?? '') : '', $all)))
            : [];

        return Agent::withTrashed()
            ->where(fn ($q) => $q->whereNotNull('settings->house')->when($listed !== [], fn ($q) => $q->orWhereIn('public_id', $listed)))
            ->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /** @return array{key: string, slug: string, agent: string}|null */
    public static function for(string $locale): ?array
    {
        $all = json_decode((string) SiteSetting::get(self::SETTING, ''), true);
        $row = is_array($all) ? ($all[$locale === 'ar' ? 'ar' : 'en'] ?? null) : null;

        return is_array($row) && ! empty($row['key']) && ! empty($row['slug']) ? $row : null;
    }

    /** A count in Arabic: one, two, a few (3 to 10) and many take different words. */
    private static function arabicCount(int $n, string $one, string $two, string $few, string $many): string
    {
        return match (true) {
            $n === 1 => $one,
            $n === 2 => $two,
            $n >= 3 && $n <= 10 => $n.' '.$few,
            default => number_format($n).' '.$many,
        };
    }

    /**
     * The offers running on Listen's plans right now, as its own agent is told them at the start
     * of every call and chat (AgentInstructions::build): each plan's offer, what it makes the
     * price, and its last day, and what paying yearly saves. Read as the conversation starts, so
     * an offer the admin sets is known at once and one that has ended is never promised. Empty
     * when nothing is on offer.
     */
    public static function offers(string $language): string
    {
        $ar = $language !== 'en';
        $locale = $ar ? 'ar' : 'en';
        // "9" or "4.50": whole dollars plain, cents always as two digits.
        $money = fn (int $cents): string => $cents % 100 === 0 ? (string) intdiv($cents, 100) : number_format($cents / 100, 2, '.', '');
        $plans = rescue(fn () => Plan::query()->subscriptionPlans()->where('is_active', true)->where('price_cents', '>', 0)->orderBy('price_cents')->get(), collect(), false);
        $lines = [];
        foreach ($plans as $p) {
            if (! $p->hasActiveDiscount()) {
                continue;
            }
            $percent = (int) $p->discount_percentage;
            $offer = match ($p->discountDuration()) {
                Plan::DISCOUNT_FOREVER => trans('ui.pricing.discount_offer_forever', ['percent' => $percent], $locale),
                Plan::DISCOUNT_FIRST_MONTHS => trans_choice('ui.pricing.discount_offer_first_months', (int) $p->discountMonths(), ['percent' => $percent, 'months' => (int) $p->discountMonths()], $locale),
                default => trans('ui.pricing.discount_offer_first_month', ['percent' => $percent], $locale),
            };
            $now = $money((int) $p->getDiscountedPriceCents());
            $full = $money((int) $p->price_cents);
            // The last day of the offer: one ending at midnight ends the day before.
            $until = $p->discount_ends_at?->copy()->subSecond()->locale($locale)->translatedFormat('j F Y');
            $forever = $p->discountDuration() === Plan::DISCOUNT_FOREVER;
            $lines[] = $ar
                ? '- '.self::arabicPlan($p).": {$offer}. السعر مع العرض {$now} دولار في الشهر".($forever ? '' : " ثم {$full} دولار في الشهر").'، على الاشتراك الشهري.'.($until ? " آخر يوم للعرض {$until}." : '')
                : "- {$p->name} plan: {$offer}. With the offer it is \${$now} a month".($forever ? '' : ", then \${$full} a month").', on monthly billing.'.($until ? " The offer's last day is {$until}." : '');
        }
        $yearly = max(0, min(90, (int) AgentAccess::setting('billing_yearly_discount_percentage', 0)));
        if ($yearly > 0 && $plans->contains(fn (Plan $p): bool => filled($p->stripe_price_yearly ?? null))) {
            $lines[] = $ar
                ? "- الدفع السنوي يوفّر {$yearly}% على السعر الشهري."
                : "- Paying yearly saves {$yearly}% on the monthly price.";
        }

        return implode("\n", $lines);
    }

    /**
     * What Listen's own agent tells about the agents' WhatsApp channel, in its own language and in
     * the words of the channel's page on the website (SeoWhatsAppPage::content), so the steps,
     * credits, quiet hours and plans are the page's own. Given in each conversation, and only
     * while the page may name WhatsApp to the visitor (AgentInstructions::build reads
     * SeoWhatsAppPage::mentioned): never in the facts saved every hour, which could be an hour
     * behind. Empty when the page's words cannot be read.
     */
    public static function whatsApp(string $language): string
    {
        $locale = $language !== 'en' ? 'ar' : 'en';
        $page = rescue(fn () => SeoWhatsAppPage::content($locale), null, false);
        if (! is_array($page)) {
            return '';
        }
        $lines = ['- '.$page['intro']];
        foreach ($page['points'] as $point) {
            $lines[] = '- '.$point['title'].': '.$point['body'];
        }
        $lines[] = '- '.$page['connect_title'].'. '.$page['connect_intro'];
        foreach ($page['steps'] as $i => $step) {
            $lines[] = '  '.($i + 1).'. '.$step;
        }
        $lines[] = '- '.$page['phone_note'];
        foreach ($page['costs'] as $cost) {
            $lines[] = '- '.$cost['title'].': '.$cost['body'];
        }
        foreach ($page['faqs'] as $faq) {
            $lines[] = '- '.$faq['question'].' '.$faq['answer'];
        }
        // Its page by name, never its address: Listen's own agent writes no link of its own.
        $lines[] = '- '.($locale === 'ar'
            ? 'كل هذا في صفحة «'.SeoWhatsAppPage::linkLabel('ar').'» على موقع إسمع.'
            : 'All of it is on the "'.SeoWhatsAppPage::linkLabel('en').'" page of Listen\'s website.');

        return implode("\n", $lines);
    }

    /**
     * Whether a page of Listen's website is kept out of what its own agent looks up (AgentLookup):
     * the comparison page and the Claude page, which may name another company or product only
     * there (CLAUDE.md, ninth and tenth exceptions), and the WhatsApp page, which it tells of from
     * whatsApp() and only while members can connect a number, never from a copy read days ago.
     */
    public static function keptFromLookUp(string $url): bool
    {
        $path = strtolower(rtrim(rawurldecode((string) parse_url($url, PHP_URL_PATH)), '/'));
        $slugs = implode('|', array_map(fn (string $slug): string => preg_quote($slug, '#'), [SeoComparePages::SLUG, SeoClaudePage::SLUG, SeoWhatsAppPage::SLUG]));

        return (bool) preg_match('#^(?:/(?:ar|en))?/(?:'.$slugs.')$#', $path);
    }

    /**
     * A page's words as Listen's own agent looks them up (AgentLookup): without the lines that name
     * what the site names only on its own narrow page, such as Claude on the developers page or
     * Microsoft Clarity in the privacy and cookie policies (CLAUDE.md, sixth and seventh
     * exceptions), or the AI models and companies behind Listen. Its own facts name what it may.
     */
    public static function withoutNarrowNames(string $text): string
    {
        $lines = preg_split('/\R/u', $text) ?: [];

        return implode("\n", array_filter($lines, fn (string $line): bool => ! preg_match(self::NARROW_NAMES, $line)));
    }

    /** What withoutNarrowNames() leaves out: a line with any of these names, in English or Arabic. */
    private const NARROW_NAMES = '/claude|anthropic|كلود|أنثروبيك|انثروبيك|microsoft|مايكروسوفت|gemini|جيميني|جيمناي|جمناي|google\s*cloud|deepmind|openai|chat\s*gpt|eleven\s*labs|إليفن|إلفن|اليفن|facebook|فيسبوك|فيس\s*بوك/iu';

    /**
     * How Listen is used from inside AI apps, as Listen's own agent tells it: the developers
     * page's own words (lang → developers.docs.mcp), so the steps to connect in Claude, Claude Code
     * and ChatGPT are the page's and follow it when it changes. Read as the conversation starts,
     * never from the facts saved every hour. Empty while the MCP server does not run here, as the
     * page then shows none of it.
     */
    public static function aiApps(string $language): string
    {
        if (! AgentDiscovery::mcpAvailable()) {
            return '';
        }
        $locale = $language !== 'en' ? 'ar' : 'en';
        $mcp = rescue(fn () => __('developers.docs.mcp', [], $locale), null, false);
        if (! is_array($mcp) || ! is_array($mcp['claude'] ?? null) || ! is_array($mcp['chatgpt'] ?? null)) {
            return '';
        }
        $say = fn (mixed $text): string => self::plainDocs((string) $text);
        $steps = function (array $list) use ($say): array {
            return array_map(fn (int $i, mixed $step): string => '  '.($i + 1).'. '.$say($step), array_keys(array_values($list)), array_values($list));
        };
        $points = fn (array $list): array => array_map(fn (mixed $point): string => '  - '.$say($point), array_values($list));
        $claude = $mcp['claude'];
        $chatgpt = $mcp['chatgpt'];

        $lines = ['- '.$say($mcp['body'])];
        array_push($lines, ...$steps([$mcp['step1'], $mcp['step2'], $mcp['step3']]));
        $lines[] = '- '.$say($mcp['note']).(StudioFacts::speechToText() ? ' '.$say($mcp['note_speech_to_text']) : '');

        $lines[] = '- '.$say($claude['title']).'. '.$say($claude['body']);
        $lines[] = '  '.$say($claude['web_title']).':';
        array_push($lines, ...$steps((array) $claude['steps']));
        $lines[] = '  '.$say($claude['team']);
        $lines[] = '  '.$say($claude['code_title']).': '.$say($claude['code_body']);
        $lines[] = '  1) '.preg_replace('/\s*\\\\\n\s*/', ' ', ApiDocs::claudeCodeCommand());
        $lines[] = '  2) claude mcp add --transport http listen '.url('/mcp').' --header "Authorization: Bearer lsk_live_..."';
        $lines[] = '  '.$say($claude['trouble_title']).':';
        array_push($lines, ...$points((array) $claude['trouble']));

        $lines[] = '- '.$say($chatgpt['title']).'. '.$say($chatgpt['body']);
        array_push($lines, ...$steps((array) $chatgpt['steps']));
        $lines[] = '  '.$say($chatgpt['team']);
        $lines[] = '  '.$say($chatgpt['trouble_title']).':';
        array_push($lines, ...$points((array) $chatgpt['trouble']));

        // The page by name, never its address: the one address it gives is the one to paste.
        $lines[] = '- '.($locale === 'ar'
            ? 'كل هذا في صفحة المطورين على موقع إسمع، في قسم «'.$say($mcp['title']).'».'
            : 'All of it is on the developers page of Listen\'s website, under "'.$say($mcp['title']).'".');

        return implode("\n", $lines);
    }

    /**
     * The developers page's words as plain text: the server's address filled in, a button written
     * as its meaning then its name as that screen shows it ("meaning (Name)"), and no marks.
     */
    public static function plainDocs(string $text): string
    {
        $text = str_replace(':url', url('/mcp'), $text);
        $text = (string) preg_replace(['/\*\*([^*|]+)\|([^*]+)\*\*/u', '/\*\*([^*]+)\*\*/u'], ['$1 ($2)', '$1'], $text);

        return trim(str_replace('`', '', $text));
    }

    /**
     * The part of its instructions that carries aiApps(), with what it is about and what it does
     * not allow (CLAUDE.md, twelfth exception): the apps are named only as places where a person
     * uses Listen, never their makers, and never as what Listen or the agent runs on. Empty
     * without it.
     */
    public static function aiAppsSection(string $language): string
    {
        $facts = self::aiApps($language);

        return $facts === '' ? '' : "# Using Listen inside AI apps (facts, true now)\n"
            .'People can use Listen from inside AI apps: they ask the app for speech in plain words, and it makes the audio with Listen. When someone asks how to connect Listen to an AI app, or names one of the apps below, answer from these lines, as from the rest of the facts: the steps in order, a step or two at a time, with the names of buttons exactly as written. '
            .'The apps named below (Claude, Claude Code and ChatGPT) are named only as places where a person can use Listen: name them for that, as these lines write them, and say only what these lines say about them. Never name the companies that make them: asked who makes one of these apps, say only that you speak for Listen and can tell how to use Listen inside it, and say nothing that ties it to Listen\'s own technology. '
            .'For an AI app these lines do not name: any app that supports MCP connects with the general steps (the first three below), so say that and give those steps, calling it "that app" and never repeating its name; whether that app supports MCP is for the person to check in its settings. '
            .'None of this says what Listen or you run on: asked whether Listen or you are, use or run on any of these apps or anything else, answer as your rule on names and your safety rules say, and never confirm or deny a name. '
            .'The address in these lines is pasted into the app\'s settings: it is the only web address you give, and only for this. In a call, say it slowly, part by part.'
            ."\n".$facts;
    }

    /** The part of its instructions that carries whatsApp(), with what it is about. Empty without it. */
    public static function whatsAppSection(string $language): string
    {
        $facts = self::whatsApp($language);

        return $facts === '' ? '' : "# Agents on WhatsApp (facts, true now)\n"
            .'Members\' agents can also answer the messages customers send to the business\'s own WhatsApp number. Answer questions about it from these lines, as from the rest of the facts. They are about members\' agents, not about you or Listen\'s own help, which is as the facts say. The window that opens to connect a number is WhatsApp\'s own: never name the company that owns WhatsApp, or Facebook.'
            ."\n".$facts;
    }

    /**
     * Its rule for the pay_link tool (App\Services\Billing\PayLinks), given in a written chat only
     * while the tool is (AgentInstructions::build with $payLinks): when to send the "Pay now" button,
     * what to say with it, and the plan codes the tool takes, read from the plans sold there. Fixed
     * words, not texts(): an agent whose words the owner edited would never get new ones. The ways to
     * pay named are those its facts name (CLAUDE.md, twelfth exception).
     *
     * @return list<string>
     */
    public static function payLinkRules(): array
    {
        $lines = [
            '# Paying for a plan (the pay_link tool)',
            '- When someone has chosen a Listen plan and whether to pay monthly or yearly, and wants to pay or subscribe, call the pay_link tool with that plan, that billing and the language they write in. It sends a payment button with your reply by itself, its words in the customer\'s language ("ادفع الآن" in Arabic, "Pay now" in English): if you name it, use those words in the language you write in. Never write a link or a web address yourself, and never say where the button sits (above or below).',
            '- If they have not said which plan or which billing yet, ask (one question at a time); when they are unsure, help them choose from the facts first. Send the button once they have chosen.',
            '- After the tool, say in one or two short sentences what its answer tells you to: the price exactly as it writes it (in their currency; the payment page shows the exact amount before they pay), and nothing about the price beyond it.',
            '- Asked again for the same plan and billing, call the tool again with the same choice: the same button comes back. One plan at a time.',
            '- The payment page asks for their email and takes a card or the phone\'s wallet. If that email already has a Listen account, the page asks them to sign in, and the usual checkout continues there; a member who changes plan pays only the difference.',
            '- Buying a plan is not a problem with a payment: send the button yourself. A problem with a payment already made (a charge, a refund, a card refused on their account) goes to the team, as your steps say.',
            '- Never ask for card details in the chat: the payment page takes them.',
        ];
        // Only while the page shows its Egypt line (PayLinkController::egypt): the ways to pay there
        // that the admin switched on, never one that is off.
        $egypt = array_values(array_intersect_key(['instapay' => 'InstaPay', 'vodafone_cash' => 'Vodafone Cash'],
            array_flip(app(LocalizedPricingService::class)->enabledManualMethods('EG'))));
        if ($egypt !== []) {
            array_splice($lines, -2, 0, ['- In Egypt, the payment page also has a line "Or pay by '.implode(' or ', $egypt).'": it makes an account first, then the checkout takes '.implode(' or ', $egypt).'.']);
        }
        $lines[] = 'Plan codes for the tool:';
        foreach (app(PayLinks::class)->sellable() as $slug => $sold) {
            $plan = $sold['plan'];
            $cycles = (array) ($sold['cycles'] ?? []);
            $only = match (true) {
                ! in_array('yearly', $cycles, true) => ' (monthly only)',
                ! in_array('monthly', $cycles, true) => ' (yearly only)',
                default => '',
            };
            $lines[] = '- '.$plan->name.' ('.self::arabicPlan($plan).'): '.$slug.$only;
        }

        return $lines;
    }

    /**
     * A plan as the Arabic agent names it: the Arabic name its admin wrote (Admin → Plans), else
     * the pricing page's own, so an Arabic answer never carries a plan's English name where an
     * Arabic one exists. "باقة مبتدئ"; a name that is an adjective, "الباقة الأساسية"; a name that
     * already says "باقة" is left as it is.
     */
    public static function arabicPlan(Plan $plan): string
    {
        $name = trim($plan->getLocalizedName('ar'));
        if (preg_match('/^(?:ال)?باقة(?:\s|$)/u', $name)) {
            return $name;
        }

        return (str_starts_with($name, 'ال') ? 'الباقة ' : 'باقة ').$name;
    }

    /** What the house agent knows, in its language. */
    public static function knowledge(string $language): string
    {
        $ar = $language === 'ar';
        $plans = Plan::query()->subscriptionPlans()->where('is_active', true)->where('price_cents', '>', 0)->orderBy('price_cents')->get();
        $rate = AgentAccess::creditsPerMinute();
        $planLines = $plans->map(function (Plan $p) use ($ar, $rate) {
            $minutes = (int) floor((int) $p->monthly_chars / 900);
            $price = rtrim(rtrim(number_format($p->price_cents / 100, 2, '.', ''), '0'), '.');

            // The plan's name as the Arabic pricing page writes it.
            $arPlan = self::arabicPlan($p);

            // Whether the plan has agents (Admin → Plans → Voice agents), how many, and up to how many call minutes.
            $limits = AgentAccess::limits($p);
            $callMinutes = intdiv(max(0, (int) $p->monthly_chars), max(1, $rate));
            if ($limits['minutes'] > 0) {
                $callMinutes = min($callMinutes, $limits['minutes']);
            }
            $agents = $ar
                ? ($limits['included'] ? '، وتشمل الوكلاء: '.self::arabicCount($limits['agents'], 'وكيل واحد', 'وكيلان', 'وكلاء', 'وكيلًا').' وحتى '.number_format($callMinutes).' دقيقة مكالمات في الشهر' : '، ولا تشمل الوكلاء')
                : ($limits['included'] ? ", with agents: {$limits['agents']} ".($limits['agents'] === 1 ? 'agent' : 'agents').' and up to '.number_format($callMinutes).' call minutes a month' : ', without agents');

            return $ar
                ? "- {$arPlan}: {$price} دولار في الشهر، حوالي {$minutes} دقيقة صوت في الشهر (".number_format((int) $p->monthly_chars)." نقطة رصيد){$agents}."
                : "- {$p->name} plan: \${$price} a month, about {$minutes} minutes of voice a month (".number_format((int) $p->monthly_chars)." credits){$agents}.";
        })->implode("\n");
        $free = intdiv(AgentAccess::freeTestSeconds(), 60);
        $freeAr = $free > 0 ? '، وأول '.self::arabicCount($free, 'دقيقة', 'دقيقتين', 'دقائق', 'دقيقة').' من مكالمات التجربة مجانًا' : '';
        $freeEn = $free > 0 ? ", and the first {$free} ".($free === 1 ? 'minute' : 'minutes').' of test calls are free' : '';
        $rateText = number_format($rate);
        // A written reply: the site's rate, "from" it as on the public pages (an agent that knows a
        // great deal can use a little more). Never AgentCost::chatRateFor here: it builds the
        // instructions, which read these facts.
        $replyText = number_format(AgentAccess::chatCreditsPerReply());

        $dialects = DialectCounts::arabic();
        $accents = DialectCounts::english();
        $voices = StudioFacts::voices();
        $support = trim((string) SiteSetting::get('whatsapp_number', ''));
        $dubbing = StudioFacts::dubbing();

        // Only the tools open to members on this site (the guide below has their steps).
        $open = HouseGuide::open();
        [$ownAr, $ownEn] = array_map(fn (string $l): string => ($line = StudioFacts::ownVoicesInDialogue($l)) === '' ? '' : ' '.$line, ['ar', 'en']);
        $pronAr = $open['pron'] ? "\n- النُطق: يحفظ العضو كيف تُقال كلمة أو اسم أو علامة تجارية، بالتشكيل أو كما تُسمع، فيقولها كل صوت جديد كما حفظها. في كل الباقات." : '';
        $pronEn = $open['pron'] ? "\n- Pronunciation: a member saves how a word, a name or a brand is said, with vowel marks or the way it sounds, and every new voice says it that way. On every plan." : '';
        $toolsAr = implode('، ', array_filter([$open['cloning'] ? 'استنساخ الصوت' : '', $open['design'] ? 'تصميم صوت من وصف' : '', $dubbing ? 'دبلجة الفيديو' : '', $open['stt'] ? 'تحويل الكلام إلى نص' : '']));
        $toolsAr = $toolsAr === '' ? '' : $toolsAr.'، ';
        $toolsEn = implode(', ', array_filter([$open['cloning'] ? 'Voice cloning' : '', $open['design'] ? 'designing a voice from a description' : '', $dubbing ? 'video dubbing' : '', $open['stt'] ? 'speech to text' : '']));
        $toolsEn = ucfirst(($toolsEn === '' ? '' : $toolsEn.', ').'a browser extension and a developer API');

        if ($ar) {
            return trim(<<<TXT
# إسمع
إسمع منصة عربية للصوت بالذكاء الاصطناعي، تعمل بالعربية والإنجليزية.

# الاستوديو (تحويل النص إلى صوت)
- {$voices} صوتًا، بأكثر من {$dialects} لهجة عربية وأكثر من {$accents} لكنة إنجليزية.
- مشاعر وأساليب أداء، وأماكن صوتية (مثل الراديو والهاتف والكهف).
- حوار بين متحدثين في تسجيل واحد، لكل متحدث صوته ولهجته، في الباقات التي تشمله.{$ownAr}{$pronAr}
- {$toolsAr}إضافة للمتصفح، وواجهة برمجية للمطورين.
- الملفات بصيغة MP3 دائمًا، وأنواع الملفات الأخرى مذكورة في تفاصيل كل باقة.

# الوكلاء
- وكيل للنشاط التجاري يرد على العملاء بلهجتهم، ليلًا ونهارًا، بالمكالمة الصوتية وبالمحادثة الكتابية، في موقعه وفي صفحته الخاصة (عبر رابط أو رمز استجابة سريعة).
- الوكلاء ليسوا صوتيين فقط: الوكيل نفسه، بالمعلومات نفسها، يتكلم في المكالمة ويكتب في المحادثة. يسمّيهم الموقع «الوكلاء الصوتيون»، وهم يردون كتابةً أيضًا.
- يجيب من أسعار النشاط ومواعيده، ويأخذ الاسم ورقم الهاتف، ويساعد في الحجز.
- يُنشأ في دقيقتين من صفحة الوكلاء{$freeAr}.
- إضافة جاهزة للمواقع، أو سطر واحد يُلصق في الموقع مرة واحدة. ومع تفعيل المحادثة الكتابية يفتح الزر نفسه على المحادثة، ومع تفعيل المكالمات الصوتية أيضًا تبدأ منها المكالمة.
- يختار صاحب النشاط من تبويب «الإعداد» في صفحة الوكيل كيف يصل إليه العملاء: المحادثة الكتابية أو المكالمات الصوتية أو الاثنتان (الاثنتان مفعّلتان في البداية).
- المكالمات والردود الكتابية تستهلك رصيد الباقة نفسه: دقيقة المكالمة {$rateText} نقطة رصيد، والرد في المحادثة الكتابية من {$replyText} نقطة رصيد. الوكلاء في الباقات المذكورة أدناه فقط.

# الباقات
{$planLines}
- الترقية تبدأ فورًا، والنزول لباقة أقل يبدأ عند التجديد، والإلغاء في أي وقت من «إدارة الاشتراك» وتبقى الباقة حتى نهاية الفترة المدفوعة.
- الدفع بالبطاقة أو Apple Pay أو Google Pay، وفي مصر عبر InstaPay أو فودافون كاش.

# التواصل
- البريد: help@listenai.studio
TXT).($support !== '' ? "\n- واتساب: {$support}" : '').self::details(true);
        }

        return trim(<<<TXT
# Listen
Listen is an Arabic-first AI voice platform, in Arabic and English.

# The studio (text to speech)
- {$voices} voices, in more than {$dialects} Arabic dialects and more than {$accents} English accents.
- Emotions and performance styles, and sound places (such as radio, phone and cave).
- Dialogue between two speakers in one recording, each with their own voice and dialect, on the plans that include it.{$ownEn}{$pronEn}
- {$toolsEn}.
- Files as MP3 always; each plan's other file types are listed in its details.

# Agents
- An agent for a business: it answers its customers in their dialect, day and night, by voice call and in a written chat, on its website and on its own page (a link or a QR code).
- Agents are not voice only: the same agent, with the same knowledge, talks on a call and writes in the chat. The website calls them voice agents, and they answer in writing too.
- It answers from the business's prices and hours, takes names and phone numbers, and helps book visits.
- It is set up in two minutes from the Agents page{$freeEn}.
- A ready plugin for websites, or one line pasted into the website once. With the written chat on, the same button opens on the chat, and with voice calls on too, a call can start from it.
- On the agent's Setup tab the owner chooses how customers reach it: a written chat, voice calls, or both (both are on at first).
- Calls and written replies use the plan's own credits: a call minute is {$rateText} credits, and a written reply from {$replyText} credits. Agents come with the plans listed below that include them.

# Plans
{$planLines}
- Moving up starts right away, moving down starts at the renewal, and cancelling is any time from Manage Subscription, with the plan kept until the end of the paid period.
- Payment by card, Apple Pay or Google Pay, and in Egypt by InstaPay or Vodafone Cash.

# Contact
- Email: help@listenai.studio
TXT).($support !== '' ? "\n- WhatsApp: {$support}" : '').self::details(false);
    }

    /**
     * The knowledge to save on one of Listen's agents: the guide as it is now, then the corrections
     * the owner made in its test calls, as they were (the guide is rewritten; they are not).
     */
    public static function knowledgeFor(Agent $agent, string $language, ?string $sheet = null): string
    {
        return trim(($sheet ?? self::knowledge($language))."\n\n".self::corrections($agent));
    }

    /** The owner's corrections at the end of an agent's knowledge, or ''. */
    public static function corrections(Agent $agent): string
    {
        $old = (string) $agent->knowledge;
        $at = mb_strpos($old, self::CORRECTIONS);

        return $at === false ? '' : trim(mb_substr($old, $at));
    }

    /** An agent's knowledge without the owner's corrections: the guide as it was last written. */
    public static function sheetOf(Agent $agent): string
    {
        $old = (string) $agent->knowledge;
        $at = mb_strpos($old, self::CORRECTIONS);

        return trim($at === false ? $old : mb_substr($old, 0, $at));
    }

    /** The full product sheet after the summary (HouseKnowledge), kept within what goes into a call. */
    private static function details(bool $ar): string
    {
        $details = trim(rescue(fn () => HouseGuide::for($ar ? 'ar' : 'en'), '', false)."\n\n".rescue(fn () => HouseKnowledge::details($ar), '', false));

        return $details === '' ? '' : "\n\n".$details;
    }

    /**
     * Its name and words for its voice: Sara with a woman's voice, the speaker's own name (and
     * words for a man) with a man's.
     *
     * @param  array{name?: string, gender?: string}|null  $voice
     * @return array{name: string, first_message: string, script: array<string, mixed>}
     */
    public static function texts(string $language, ?array $voice): array
    {
        $ar = $language !== 'en';
        $female = ($voice['gender'] ?? 'female') === 'female';
        $name = $female ? ($ar ? 'سارة' : 'Sara') : (trim((string) ($voice['name'] ?? '')) ?: ($ar ? 'وليد' : 'Sam'));

        if ($ar) {
            return [
                'name' => $name,
                'first_message' => "أهلًا بيك في إسمع، معاك {$name}. تحب تعرف إيه عن الأصوات أو الوكلاء أو الباقات؟",
                'script' => [
                    'identity' => $female
                        ? "{$name} مساعدة إسمع الصوتية: ودودة وواضحة ومختصرة، وتتكلم مصري."
                        : "{$name} مساعد إسمع الصوتي: ودود وواضح ومختصر، ويتكلم مصري.",
                    'never' => [
                        self::NEVER_NAME['ar'],
                        'لا تعد بخصم أو بميزة غير موجودة في المعلومات.',
                        'لا تقل أبدًا إن إسمع لا يوفر شيئًا قبل أن تبحث عنه في كل المعلومات (مكتبة الأصوات واللهجات والمشاعر والأماكن الصوتية والباقات)، فأغلب ما يُطلب موجود، مثل أصوات الأطفال وكبار السن. وإن لم تجده فقل إنك ستتأكد، وخذ رقم المتصل أو بريده ليرد عليه الفريق.',
                        'لا تطلب أبدًا أرقام البطاقات أو كلمات المرور.',
                        'لا تتحدث أبدًا عن تكاليف إسمع أو أرباحه أو مورّديه أو أي شأن داخلي، ولا تعرض أن يتواصل الفريق بشأنها: قل بلطف إنها ليست مما تشاركه، وارجع إلى ما يحتاجه المتصل.',
                    ],
                    'steps' => [
                        'رحّب بالمتصل واسأله عما يحتاجه.',
                        'أجب من المعلومات فقط، وباختصار، واذكر أمثلة منها (مثل أسماء الأصوات أو اللهجات).',
                        'رشّح الباقة المناسبة لعدد الدقائق الذي يحتاجه.',
                        'لمشاكل الحساب أو الدفع أو الاسترداد خذ الاسم ورقم الهاتف أو البريد ليتواصل الفريق.',
                    ],
                    'handoff' => 'عندما يحتاج المتصل مساعدة في حسابه أو دفعه، أو يطلب التحدث مع شخص.',
                ],
            ];
        }

        return [
            'name' => $name,
            'first_message' => "Hi, this is {$name} from Listen. Would you like to hear about our voices, our agents or our plans?",
            'script' => [
                'identity' => "{$name} is Listen's voice assistant: friendly, clear and brief.",
                'never' => [
                    self::NEVER_NAME['en'],
                    'Never promise a discount or a feature that is not in the facts.',
                    "Never say Listen does not offer something before looking for it in all the facts (the voice library, dialects, emotions, sound places and plans): most of what callers ask for is there, such as children's and elders' voices. If it is not there, say you will check, and take their phone number or email for the team.",
                    'Never ask for card numbers or passwords.',
                    "Never talk about Listen's costs, profits, suppliers or anything internal, and do not offer a call back about them: say kindly it is not something you share, and return to what the caller needs.",
                ],
                'steps' => [
                    'Greet the caller and ask what they need.',
                    'Answer from the facts only, briefly, with examples from them (voice names, dialects).',
                    'Suggest the plan that fits the minutes they need.',
                    'For account, payment or refund problems, take their name and a phone number or email for the team.',
                ],
                'handoff' => 'When the caller needs help with their account or a payment, or asks for a person.',
            ],
        ];
    }

    /** Its words as Listen last wrote them, unchanged by the owner (so they may follow its voice). */
    public static function textsUntouched(Agent $agent): bool
    {
        $saved = $agent->setting('house_texts');
        if (is_string($saved) && $saved !== '') {
            if (hash_equals($saved, self::textsHash($agent))) {
                return true;
            }
            // Marked before the fingerprint ignored key order (MySQL keeps a JSON column's keys
            // in its own order, so those never matched once saved): untouched while they are
            // still the words Listen writes for the voice they were written for.
            $written = self::texts($agent->language, ['name' => (string) $agent->name, 'gender' => (string) ($agent->setting('texts_gender') ?: 'female')]);

            return (string) $agent->name === $written['name'] && (string) $agent->first_message === $written['first_message']
                && self::canonical(self::withCurrentWords($agent->script ?? [])) === self::canonical($written['script']);
        }
        // Set up before the words were marked: untouched while they are still the first ones.
        $first = self::texts($agent->language, null);

        return (string) $agent->name === $first['name'] && (string) $agent->first_message === $first['first_message']
            && self::withCurrentWords($agent->script ?? []) == $first['script'];
    }

    /**
     * The script with each of Listen's earlier "never" lines (EARLIER_NEVER) read as the one that
     * took its place, so words Listen once wrote are not taken for the owner's.
     *
     * @param  array<string, mixed>  $script
     * @return array<string, mixed>
     */
    private static function withCurrentWords(array $script): array
    {
        if (isset($script['never']) && is_array($script['never'])) {
            $script['never'] = array_map(fn ($line) => is_string($line) ? (self::EARLIER_NEVER[$line] ?? $line) : $line, $script['never']);
        }

        return $script;
    }

    /** @param  array{name?: string, gender?: string}|null  $voice */
    public static function applyTexts(Agent $agent, ?array $voice): void
    {
        $texts = self::texts($agent->language, $voice);
        $agent->name = $texts['name'];
        $agent->first_message = $texts['first_message'];
        $agent->script = $texts['script'];
        $agent->settings = array_merge((array) ($agent->settings ?? []), [
            'house_texts' => self::textsHash($agent),
            'texts_gender' => ($voice['gender'] ?? 'female') === 'female' ? 'female' : 'male',
        ]);
    }

    /** The words' fingerprint, whatever order the database keeps the script's keys in. */
    private static function textsHash(Agent $agent): string
    {
        return hash('sha256', json_encode([(string) $agent->name, (string) $agent->first_message, self::canonical($agent->script ?? [])], JSON_UNESCAPED_UNICODE));
    }

    /** The same value with every keyed array's keys in one order (lists keep theirs). */
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(self::canonical(...), $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
