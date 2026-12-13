<?php

namespace App\Services\Billing;

use App\Http\Middleware\CaptureAdClickId;
use App\Http\Middleware\CaptureReferralVisit;
use App\Mcp\ConnectedApps;
use App\Models\Agent;
use App\Models\AgentConversation;
use App\Models\ApiKey;
use App\Models\AppDevice;
use App\Models\PayLink;
use App\Models\Plan;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppThread;
use App\Services\Acquisition\VisitSources;
use App\Services\Agents\AgentChats;
use App\Services\LocalizedPricingService;
use App\Services\WhatsApp\WhatsAppReplies;
use App\Support\Acquisition\Touch;
use App\Support\Agents\AgentAccess;
use App\Support\Auth\DeviceCookie;
use App\Support\Auth\MemberSessions;
use App\Support\EmailVerification;
use App\Support\LiveServer;
use App\Support\WhatsApp\WhatsAppAccess;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The "Pay now" links Listen's own agents (Raed and Sara) send in a written chat, when a
 * customer has chosen a plan and how to pay for it: the agent's pay_link tool, the price it
 * is told (worked out as the checkout works it out), the link itself and the limits on making
 * them. The payment and the account it makes are PayLinkCheckout's.
 *
 * A link's address carries its token, so it is never kept in clear: the transcript keeps the
 * link's id, and the address is read back from the link when a reply is shown again. Also
 * here: what a pay link's account needs from the paying visitor's request, and the guard that
 * keeps such an account from paying with its saved card while that card may not be its own.
 */
class PayLinks
{
    public const DAYS = 7;                 // a link's life

    public const PER_CONVERSATION = 3;     // distinct links one conversation may mint

    public const PER_VISITOR_DAY = 6;      // distinct links one visitor (website visitor or WhatsApp thread) may mint a day

    public const PER_NETWORK_DAY = 12;     // distinct links one network address may mint a day (website channels, where the visitor string is the browser's own choice)

    public const PER_SITE_DAY = 300;       // links minted a day site-wide; above it the tool answers unavailable (against card testing from many addresses)

    public const NETWORK = 'pay';          // the links item's network: the widget draws it as a button

    /** The website's own chat channels, where the visitor's network address is known. */
    private const WEBSITE_CHANNELS = ['chat', 'chat_link'];

    public function __construct(
        private readonly CheckoutPlans $plans,
        private readonly LocalizedPricingService $pricing,
    ) {}

    /**
     * The kill switch, a server that may act on customers (never staging, which runs live's Stripe
     * keys on a copy of live's rows), not paused by the site-wide decline breaker, the table and
     * Stripe's keys.
     */
    public function enabled(): bool
    {
        return (bool) config('listen.pay_links.enabled', false)
            && LiveServer::allowsCustomerActions()
            && ! Cache::has(PayLinkCheckout::PAUSED_KEY)
            && PayLink::ready()
            && CheckoutPlans::stripeReady();
    }

    /**
     * Whether this written chat is given the pay_link tool: Listen's own agent owned by an
     * admin, a written channel, never inside the apps (this message's flag or the
     * conversation's), and on WhatsApp only once whatsapp_messages.pay_link_id exists.
     */
    public function offeredIn(Agent $agent, AgentConversation $conversation, bool $inApp): bool
    {
        return $this->enabled()
            && (bool) $agent->setting('house')
            && (bool) $agent->user?->is_admin
            && in_array($conversation->channel, AgentChats::CHANNELS, true)
            && ! $inApp
            && empty(((array) ($conversation->reservation ?? []))['app'] ?? null)
            && ($conversation->channel !== AgentChats::WHATSAPP || WhatsAppMessage::keepsPayLink())
            && $this->sellable() !== [];
    }

    /**
     * Plans sold here, cheapest first, as the checkout sells them: an active paid plan, with
     * each billing that has its Stripe price.
     *
     * @return array<string, array{plan: Plan, cycles: list<string>}>
     */
    public function sellable(): array
    {
        $sold = [];
        $plans = Plan::query()->subscriptionPlans()
            ->where('is_active', true)
            ->where('price_cents', '>', 0)
            ->orderBy('price_cents')
            ->get();

        foreach ($plans as $plan) {
            $slug = (string) $plan->slug;
            $cycles = array_values(array_filter(['monthly', 'yearly'], fn (string $cycle): bool => $this->plans->priceId($slug, $cycle) !== ''));
            if ($cycles !== []) {
                $sold[$slug] = ['plan' => $plan, 'cycles' => $cycles];
            }
        }

        return $sold;
    }

    /**
     * The plans' prices in this conversation's own currency, for Listen's own agents' written chats:
     * their saved facts and offers are in dollars, and a customer in Egypt or the Gulf must hear the
     * price the pricing and payment pages show them. The same quote as the Pay now button, so the
     * chat and the page agree. Null where the visitor's prices are in dollars anyway (nothing to
     * change), or nothing is sold. Kept ten minutes per country and language.
     */
    public function localPrices(AgentConversation $conversation, string $locale): ?string
    {
        $locale = $locale === 'en' ? 'en' : 'ar';
        $country = strtoupper(trim((string) $conversation->country));

        return Cache::remember('pay-links:local-prices:'.($country !== '' ? $country : 'none').':'.$locale, 600, function () use ($conversation, $locale): ?string {
            $context = $this->pricing->contextForCountry($conversation->country);
            $lines = [];
            $converted = false;
            $currency = '';
            foreach ($this->sellable() as $slug => $sold) {
                $parts = [];
                $name = '';
                foreach ($sold['cycles'] as $cycle) {
                    $quote = $this->quote($slug, $cycle, $context, $locale);
                    if ($quote === null) {
                        continue;
                    }
                    $converted = $converted || (bool) $quote['is_converted'];
                    $currency = (string) $quote['currency'];
                    $name = (string) $quote['plan_name'];
                    $offer = $quote['offer'] !== null ? (string) preg_replace('/[.\s]+$/u', '', trim((string) $quote['offer'])) : '';
                    $parts[] = $quote['amount_formatted'].' '.($cycle === 'yearly' ? 'a year' : 'a month').($offer !== '' ? ' ('.$offer.')' : '');
                }
                if ($parts !== []) {
                    $lines[] = '- '.$name.': '.implode('; ', $parts);
                }
            }
            if (! $converted || $lines === []) {
                return null;
            }

            return implode("\n", array_merge([
                '# Prices in this customer\'s currency ('.$currency.')',
                'This customer pays in '.$currency.'. Give them every price, offer and saving in '.$currency.', exactly as written here: never in dollars, and never the dollar prices in your facts and offers above, which are for customers who pay in dollars. Give dollars only if they ask for dollars. The payment page shows the exact amount before they pay.',
            ], $lines));
        });
    }

    /** The full monthly price, converted as the pricing page does, while a monthly offer runs. */
    private function originalPrice(Plan $model, string $cycle, array $plan, array $countryContext, string $offerPrice): ?string
    {
        if ($cycle !== 'monthly' || empty($plan['has_discount']) || (int) $model->price_cents <= 0) {
            return null;
        }
        $full = (string) ($this->pricing->convertedQuoteFromUsd((int) $model->price_cents, 'monthly', $countryContext, 'stripe', app()->getLocale())['amount_formatted'] ?? '');

        return $full !== '' && $full !== $offerPrice ? $full : null;
    }

    /**
     * The tool's declaration (in the form LiveSession::tools gives them), or null when nothing is
     * sold. Its words stay the same from one reply to the next while the plans do: a model that
     * caches the start of a chat reads the tools first.
     *
     * @return array<string, mixed>|null
     */
    public function declaration(): ?array
    {
        $slugs = array_keys($this->sellable());
        if ($slugs === []) {
            return null;
        }

        return [
            'name' => 'pay_link',
            'description' => 'Send the customer a payment button for a Listen plan, once they have chosen the plan and whether to pay monthly or yearly and want to pay or subscribe. The button opens Listen\'s own payment page: they enter their email and pay there, and their account is made once they pay. One plan at a time. Never write a link yourself: the button is sent with your reply by itself.',
            'parameters' => [
                'type' => 'OBJECT',
                'properties' => [
                    'plan' => ['type' => 'STRING', 'enum' => $slugs, 'description' => 'The plan they chose, by its code (the codes are in your instructions under "# Paying for a plan").'],
                    'cycle' => ['type' => 'STRING', 'enum' => ['monthly', 'yearly'], 'description' => 'How they chose to pay: monthly or yearly.'],
                    'language' => ['type' => 'STRING', 'enum' => ['ar', 'en'], 'description' => 'The language the customer writes in: the payment page opens in it.'],
                ],
                'required' => ['plan', 'cycle'],
            ],
        ];
    }

    /**
     * The tool, run from AgentChats only. Returns what the model hears, with `links` for the chat
     * (AgentChats takes them off before the model reads the result): no other key ever holds the
     * address, and no string names a company. $network is sha256 of the visitor's network address
     * on the website channels, '' on WhatsApp (the thread is the visitor there).
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function forAgent(AgentConversation $conversation, array $args, string $network = ''): array
    {
        if (! $this->enabled()) {
            return self::unavailable();
        }

        $slug = mb_strtolower(trim((string) ($args['plan'] ?? '')));
        $cycle = mb_strtolower(trim((string) ($args['cycle'] ?? '')));
        $sold = $this->sellable();
        if (! isset($sold[$slug]) || ! in_array($cycle, $sold[$slug]['cycles'], true)) {
            return [
                'result' => 'unknown_plan',
                'say' => 'That plan or billing is not one that can be paid here. Tell them which plans can (from your facts) and ask which they want.',
            ];
        }

        $language = mb_strtolower(trim((string) ($args['language'] ?? '')));
        $locale = in_array($language, ['ar', 'en'], true)
            ? $language
            : ((string) $conversation->agent?->language === 'en' ? 'en' : 'ar');

        $quote = $this->quote($slug, $cycle, $this->pricing->contextForCountry($conversation->country), $locale);
        if ($quote === null) {
            return self::unavailable();
        }

        $link = $this->mint($conversation, $sold[$slug]['plan'], $cycle, $locale, $quote, $network);
        if (is_array($link)) {
            return $link;
        }

        $item = $this->item($link, $locale);
        if ($item === null) {
            return self::unavailable();
        }

        $plan = (string) $quote['plan_name'];
        $price = ($quote['is_converted'] ? 'about ' : '').$quote['amount_formatted'].' '.($cycle === 'yearly' ? 'a year' : 'a month');
        // The sentence's own full stop goes (unicode-aware: Arabic letters share bytes with other marks).
        $offer = $quote['offer'] !== null ? (string) preg_replace('/[.\s]+$/u', '', trim((string) $quote['offer'])) : null;
        // The button's own words, in the page's language: the reply names it as the customer sees it.
        $label = self::buttonLabel($locale);
        $start = 'A payment button for the '.$plan.' plan, paid '.$cycle.', is sent with your reply; its words are "'.$label.'". In one or two short sentences, in the customer\'s language: say the price is '.$price;
        $end = ' If you name the button, call it exactly "'.$label.'", never by words in another language. Never write a link or a web address, and never say where the button sits.';

        // A signed-in member (the website chat says who it is) opens their own account's checkout:
        // no account is made for them.
        $say = ! empty($conversation->caller)
            ? $start.($offer !== null && $offer !== '' ? ', '.$offer : '')
                .', and that the button opens their own account\'s checkout for that plan, where a member who changes plan pays only the difference.'.$end
            : $start.' (the payment page shows the exact amount in their currency before they pay)'
                .($offer !== null && $offer !== '' ? ', that '.$offer : '')
                .', that the page asks for their email and takes a card or the phone\'s wallet, and that their Listen account is made once they pay. If they already have a Listen account, the page asks them to sign in first.'.$end;

        return [
            'result' => 'sent',
            'plan' => $plan,
            'billing' => $cycle,
            'price' => $price,
            'offer' => $quote['offer'],
            'say' => $say,
            'links' => [$item],
        ];
    }

    /**
     * The price a plan is paid at here, as the checkout works it out (CheckoutPlans::plan), with a
     * fingerprint the Pay POST must send back unchanged, so the price shown is the price charged.
     * Null when the plan or cycle is not sold.
     *
     * Worked out in the link's language: the offer's sentence and the amount are written as the
     * page in that language shows them, wherever the tool runs (the agent API, Meta's webhook and
     * the console run in the default language).
     *
     * @return array{plan_slug: string, plan_name: string, cycle: string, price_id: string, coupon_id: ?string,
     *   base_usd_cents: int, amount_formatted: string, currency: string, charge_currency: string,
     *   is_converted: bool, base_usd_formatted: string, offer: ?string, fingerprint: string}|null
     */
    public function quote(string $slug, string $cycle, array $countryContext, string $locale): ?array
    {
        if (! in_array($cycle, ['monthly', 'yearly'], true)) {
            return null;
        }

        $previous = app()->getLocale();
        app()->setLocale($locale === 'en' ? 'en' : 'ar');
        try {
            $plan = $this->plans->plan($slug, $countryContext);
            $entry = is_array($plan) ? ($plan[$cycle] ?? null) : null;
            $priceId = trim((string) ($entry['price_id'] ?? ''));
            $baseCents = (int) ($entry['base_usd_cents'] ?? 0);
            $model = $plan !== null ? Plan::query()->where('slug', $slug)->first() : null;
            if (! is_array($entry) || $priceId === '' || $baseCents <= 0 || $model === null) {
                return null;
            }

            $couponId = $this->plans->couponId($model, $cycle);
            $chargeCurrency = strtoupper((string) ($entry['charge_currency'] ?? 'USD'));

            return [
                'plan_slug' => $slug,
                'plan_name' => (string) ($plan['localized_name'] ?? $plan['name'] ?? $slug),
                'cycle' => $cycle,
                'price_id' => $priceId,
                'coupon_id' => $couponId,
                'base_usd_cents' => $baseCents,
                'amount_formatted' => (string) ($entry['amount_formatted'] ?? ''),
                'currency' => (string) ($entry['currency'] ?? 'USD'),
                'charge_currency' => $chargeCurrency,
                'is_converted' => (bool) ($entry['is_converted'] ?? false),
                'base_usd_formatted' => (string) ($entry['base_usd_formatted'] ?? ''),
                'offer' => $cycle === 'monthly' && ! empty($plan['has_discount']) ? ($plan['discount_terms']['monthly'] ?? null) : null,
                // The plan's full monthly price in the same currency, crossed out beside the offer
                // price as on the pricing page; null without an offer.
                'original_formatted' => $this->originalPrice($model, $cycle, $plan, $countryContext, (string) ($entry['amount_formatted'] ?? '')),
                // No language in it: the same price is the same fingerprint on either page.
                'fingerprint' => sha1((string) json_encode([$priceId, $couponId, $baseCents, $chargeCurrency])),
            ];
        } finally {
            app()->setLocale($previous);
        }
    }

    /**
     * The links item for a chat, or null when the link's address cannot be read.
     *
     * @return array{network: string, url: string, label: string, pay_link: int}|null
     */
    public function item(PayLink $link, string $locale): ?array
    {
        $url = $link->url($locale);
        if ($url === null) {
            return null;
        }

        return ['network' => self::NETWORK, 'url' => $url, 'label' => self::buttonLabel($locale), 'pay_link' => (int) $link->id];
    }

    /**
     * For the transcript: pay items keep their id, label and network, with url '' (a link's token is
     * kept only encrypted on its row, and the transcript is shown and fed back to the model); other
     * links unchanged.
     *
     * @param  array<int, mixed>  $links
     * @return list<mixed>
     */
    public static function forTranscript(array $links): array
    {
        return array_values(array_map(function (mixed $item): mixed {
            if (! self::isPay($item)) {
                return $item;
            }

            return ['network' => self::NETWORK, 'url' => '', 'label' => (string) ($item['label'] ?? ''), 'pay_link' => (int) $item['pay_link']];
        }, $links));
    }

    /**
     * A reply given again: each pay item gets its address back, or is left out when its link
     * can no longer be paid (or its address cannot be read).
     *
     * @param  array<int, mixed>  $links
     * @return list<mixed>
     */
    public static function withUrls(array $links): array
    {
        $kept = [];
        foreach ($links as $item) {
            if (! self::isPay($item)) {
                $kept[] = $item;

                continue;
            }

            $link = PayLink::ready() ? PayLink::query()->find((int) $item['pay_link']) : null;
            $url = $link !== null && $link->payable() ? $link->url() : null;
            if ($url !== null) {
                $kept[] = ['network' => self::NETWORK, 'url' => $url, 'label' => self::buttonLabel((string) $link->locale), 'pay_link' => (int) $link->id];
            }
        }

        return $kept;
    }

    /**
     * The transcript's line for a links turn: the addresses of other links, one a line, as
     * before; "Pay now · {plan}, {cycle}" for a pay item, never its address.
     *
     * @param  array<int, mixed>  $links
     */
    public static function transcriptText(array $links): string
    {
        $lines = [];
        foreach ($links as $item) {
            if (! self::isPay($item)) {
                // As the line always read (implode of array_column): an item with no address adds none.
                array_push($lines, ...array_column([$item], 'url'));

                continue;
            }

            $link = PayLink::ready() ? PayLink::query()->with('plan')->find((int) $item['pay_link']) : null;
            $plan = $link !== null ? (string) ($link->plan?->name ?: Str::headline((string) $link->plan_slug)) : '';
            $lines[] = (string) __('pay_link.transcript', [
                'plan' => $plan !== '' ? $plan : '—',
                'cycle' => (string) ($link?->billing_cycle ?? ''),
            ], 'en');
        }

        return implode("\n", $lines);
    }

    /**
     * Stripe metadata on the link's customer and subscription.
     *
     * @return array<string, string>
     */
    public static function metadata(PayLink $link): array
    {
        return [
            'listen_purpose' => 'pay_link',
            'listen_pay_link_id' => (string) $link->id,
            'listen_plan_slug' => (string) $link->plan_slug,
            'listen_billing_cycle' => (string) $link->billing_cycle,
        ];
    }

    /**
     * What the account will need, read from the paying visitor's request: the account may be
     * made later without it (Stripe's webhook, the sweep), and must still be the visitor's.
     *
     * The address is $request->ip(), as sign-up's and every limiter's: the forwarding headers can
     * be sent by anyone. The ChatGPT context's page is the pay page without its token: the
     * Pay POST's Referer is the page itself, with the token in its path.
     *
     * @return array<string, mixed>
     */
    public function capture(Request $request, PayLink $link): array
    {
        $gclid = CaptureAdClickId::fromRequest($request);
        $referral = trim((string) $request->cookie(CaptureReferralVisit::COOKIE_NAME, ''));
        $tracked = CaptureAdClickId::mayTrack($request);

        return array_filter([
            'ip' => $request->ip(),
            'device' => DeviceCookie::idFrom($request),
            'referral' => $referral !== '' ? $referral : null,
            'user_agent' => mb_substr(trim((string) $request->userAgent()), 0, 512),
            'visits' => $tracked ? self::visitsWithLink(app(VisitSources::class)->read($request), $link) : null,
            'gclid' => $gclid,
            'gclid_at' => $gclid !== null ? now()->toIso8601String() : null,
            'chatgpt' => app(ChatGptAdsConversions::class)->context($request, [
                'plan_id' => $link->plan_slug.'_'.$link->billing_cycle,
                'event_id' => null,
                'source_url' => rtrim((string) config('app.url'), '/').'/'.($link->locale === 'en' ? 'en' : 'ar').'/pay',
            ]),
        ], fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
    }

    /**
     * This account was made by a pay link: the id of the card that link paid with, or null.
     * Asked once per account in a request; nothing is asked before the table is there.
     */
    public static function payLinkCard(?User $user): ?string
    {
        return self::madeBy($user)['card'] ?? null;
    }

    /** Whether a pay link made this account (it paid, and the account was made for it). */
    public static function madeByPayLink(?User $user): bool
    {
        return self::madeBy($user) !== null;
    }

    /**
     * Whether this member must enter a card again before a saved-card charge. Only for an account a
     * pay link made, whose typed email may be someone else's (who must not spend on the payer's
     * card), and then while either holds:
     * - its email is not yet confirmed; or
     * - the card that would be charged ($cardId) is still the pay link's own card: the mailbox's
     *   owner can confirm the email, or join with Google, without the payer. It lifts once the member
     *   makes another card the default (billing's card update, a checkout or extra credits with a new
     *   card saved). An unknown $cardId (null) counts as the link's card.
     */
    public static function needsCardAgain(?User $user, ?string $cardId): bool
    {
        if (! self::madeByPayLink($user)) {
            return false;
        }

        return ! EmailVerification::isVerified($user) || $cardId === null || $cardId === self::payLinkCard($user);
    }

    /**
     * The first Google, Apple or Firebase sign-in joined to an account a pay link made: every
     * other way into the account ends before the one joining is signed in. Its remember-me token
     * changes and its saved sessions end (MemberSessions::endAll). The payer was signed in on an
     * email that may be someone else's, and the mailbox's owner, joining, must not share the
     * account with them.
     *
     * Called where a sign-in joins an account by its email, before the join writes its id, so it
     * acts only while the account has none of the three. While the password is still the one the
     * site set (passwordAsMade: nobody knows it), it changes too, so a session kept outside the
     * session table (another session driver) ends on its next page (AuthenticateSession). A
     * password someone chose since (a reset, which only the mailbox's owner can make) is left
     * alone. Every other account is left exactly as it was.
     */
    public static function beforeFirstJoin(User $user): void
    {
        if (filled($user->google_id) || filled($user->apple_id) || filled($user->firebase_uid) || ! self::madeByPayLink($user)) {
            return;
        }

        $fill = ['remember_token' => Str::random(60)];
        $asMade = self::passwordAsMade($user);
        if ($asMade) {
            $fill['password'] = Hash::make(Str::password(32));
        }
        $user->forceFill($fill)->save();
        MemberSessions::endAll($user);
        if ($asMade) {
            // Nobody has chosen a password yet, so whatever the account holds was left by its payer.
            self::endPayerAccess($user);
        }
        Log::info('Pay link account: its first Google or Apple sign-in ended its other sessions.', ['user_id' => $user->id]);
    }

    /**
     * Every way into the account a signed-in payer can leave behind beyond a session: developer
     * keys, the extension's key, AI apps connected with "Sign in with Listen" (their tokens too),
     * and phones that get its notices. Called where the account changes hands while the payer
     * may still hold it (the first join above, and a password reset while the password is as
     * made): a payer who typed someone else's address must not keep reading that person's
     * history or voices. What the mailbox's owner makes afterwards is theirs and stays. Also used
     * at the first Google or Apple join of a never-confirmed account that never paid
     * (App\Services\Auth\FirstJoin).
     */
    public static function endPayerAccess(User $user): void
    {
        ApiKey::query()->where('user_id', $user->id)->active()->get()
            ->each(fn (ApiKey $key) => $key->isConnectedApp() ? ConnectedApps::disconnect($key) : $key->revoke());
        if (filled($user->api_key_hash)) {
            $user->revokeApiKey();
        }
        AppDevice::query()->where('user_id', $user->id)->delete();
        Log::info('Account changed hands: the earlier holder\'s keys, connected apps and phones were let go.', ['user_id' => $user->id]);
    }

    /**
     * Whether the account's password is still the one finish() or Change set (pay_links.password_check):
     * nobody knows it, so changing it locks nobody out. False for every other account, and before
     * the pay_links table exists.
     */
    public static function passwordAsMade(User $user): bool
    {
        if ((int) ($user->id ?? 0) <= 0 || ! PayLink::ready()) {
            return false;
        }

        $check = (string) PayLink::query()
            ->where('user_id', $user->id)
            ->where('created_account', true)
            ->value('password_check');

        return $check !== '' && hash_equals($check, hash('sha256', (string) $user->password));
    }

    /**
     * After a link's account is made and its plan is on: a link sent on WhatsApp gets its thread
     * one short line from Listen ("your plan is active", no email, price or account detail), once,
     * only while WhatsApp allows a free-form message, and never from a server that may not act on
     * customers or while the admin has stopped the replies. The website's chat gets nothing.
     */
    public function afterClaim(PayLink $link): void
    {
        // Never from a server that may not act on customers, and never once the admin pressed
        // "Stop all WhatsApp replies now" or stopped the agents: send() checks those only for the
        // agent's own replies.
        if ($link->channel !== AgentChats::WHATSAPP || ! $link->whatsapp_thread_id || ! WhatsAppAccess::ready()
            || ! LiveServer::allowsCustomerActions() || WhatsAppAccess::stopped() || AgentAccess::callsStopped()) {
            return;
        }
        $thread = WhatsAppThread::query()->find($link->whatsapp_thread_id);
        $number = $thread?->number;
        // Only while WhatsApp allows a free-form message (24 hours from the customer's last), and only
        // where the business may write: a short line, with no email, price or account detail.
        if (! $thread || ! $number || ! $thread->windowOpen() || ! $number->isOn() || ! WhatsAppAccess::allows($number->user)) {
            return;
        }
        $out = WhatsAppMessage::query()->create([
            'whatsapp_thread_id' => $thread->id,
            'direction' => WhatsAppMessage::OUT,
            'type' => 'text',
            'body' => (string) __('pay_link.whatsapp_paid', [], $link->locale === 'en' ? 'en' : 'ar'),
            // Listen's own line: it pauses nothing, never counts as the agent's reply or the owner's
            // words, and is sent once, never again (WhatsAppReplies::send).
            'sent_by' => WhatsAppReplies::LISTEN,
            'status' => WhatsAppMessage::QUEUED,
        ]);
        $replies = app(WhatsAppReplies::class);
        if ($replies->send($out)) {
            // Kept in the agent's open conversation, if one is open: it knows the plan is on.
            $replies->businessWrote($thread, $out);
        }
    }

    /** The button's words in a language, at most 20 characters (a WhatsApp button's limit). */
    public static function buttonLabel(string $locale): string
    {
        return mb_substr(trim((string) __('pay_link.button', [], $locale === 'en' ? 'en' : 'ar')), 0, 20);
    }

    /**
     * The link for this visitor, plan and billing: the one already sent while it can still be
     * paid (in the latest language asked), else a new one within the limits. An array is the
     * tool's answer when none can be given.
     *
     * @param  array<string, mixed>  $quote
     * @return PayLink|array<string, string>
     */
    private function mint(AgentConversation $conversation, Plan $plan, string $cycle, string $locale, array $quote, string $network): PayLink|array
    {
        try {
            return Cache::lock('pay-link-mint:'.$conversation->id, 10)->block(5, function () use ($conversation, $plan, $cycle, $locale, $quote, $network): PayLink|array {
                $slug = (string) $plan->slug;
                $visitor = (string) ($conversation->visitor_hash ?? '');

                $same = PayLink::query()
                    ->where('plan_slug', $slug)
                    ->where('billing_cycle', $cycle)
                    ->whereIn('status', PayLink::PAYABLE)
                    ->where('expires_at', '>', now())
                    ->when($visitor !== '',
                        fn ($query) => $query->where('visitor_hash', $visitor),
                        fn ($query) => $query->where('agent_conversation_id', $conversation->id))
                    ->latest('id')
                    ->first();
                if ($same !== null && $same->payable()) {
                    if ($same->locale !== $locale) {
                        $same->forceFill(['locale' => $locale])->save();
                    }

                    return $same;
                }

                $website = in_array($conversation->channel, self::WEBSITE_CHANNELS, true);
                $networkKey = 'pay-link-mint-net:'.$network;
                // Never where the buttons sit: a chat may draw them anywhere, and a day's limit can be
                // reached in a chat that has none.
                if (PayLink::query()->where('agent_conversation_id', $conversation->id)->count() >= self::PER_CONVERSATION) {
                    return [
                        'result' => 'enough',
                        'say' => 'The payment buttons for this chat were already sent with your earlier replies. Tell them to use the one for the plan they want, or ask the team for help, without sending another.',
                    ];
                }
                if (($visitor !== '' && PayLink::query()->where('visitor_hash', $visitor)->where('created_at', '>=', today())->count() >= self::PER_VISITOR_DAY)
                    || ($website && $network !== '' && (int) Cache::get($networkKey, 0) >= self::PER_NETWORK_DAY)) {
                    return [
                        'result' => 'enough',
                        'say' => 'No more payment buttons can be sent from here today. Send the pricing page with show_links (page pricing) if you can, or tell them to choose the plan on the pricing page.',
                    ];
                }

                if (PayLink::query()->where('created_at', '>=', today())->count() >= self::PER_SITE_DAY) {
                    if (Cache::add('pay-links-day-limit:'.today()->toDateString(), true, now()->addDay())) {
                        Log::warning('Pay links: the day\'s limit was reached.');
                    }

                    return self::unavailable();
                }

                $token = Str::random(PayLink::TOKEN_LENGTH);
                $link = PayLink::query()->create([
                    'token_hash' => hash('sha256', $token),
                    'token_encrypted' => Crypt::encryptString($token),
                    'plan_id' => $plan->id,
                    'plan_slug' => $slug,
                    'billing_cycle' => $cycle,
                    'locale' => $locale,
                    'channel' => (string) $conversation->channel,
                    'agent_id' => $conversation->agent_id,
                    'agent_conversation_id' => $conversation->id,
                    'whatsapp_thread_id' => ((array) ($conversation->reservation ?? []))['whatsapp_thread'] ?? null,
                    'visitor_hash' => $visitor !== '' ? $visitor : null,
                    'country' => $conversation->country ? strtoupper(substr((string) $conversation->country, 0, 2)) : null,
                    'quoted' => [
                        'amount_formatted' => $quote['amount_formatted'],
                        'currency' => $quote['currency'],
                        'base_usd_cents' => $quote['base_usd_cents'],
                        'coupon_id' => $quote['coupon_id'],
                        'at' => now()->toIso8601String(),
                    ],
                    'status' => PayLink::OPEN,
                    'expires_at' => now()->addDays(self::DAYS),
                ]);

                if ($website && $network !== '') {
                    Cache::add($networkKey, 0, now()->addDay());
                    Cache::increment($networkKey);
                }

                return $link;
            });
        } catch (LockTimeoutException) {
            return self::unavailable();
        }
    }

    /**
     * How the visitor found the site, for an account a WhatsApp link makes: the tap in WhatsApp is
     * the latest touch (Social → WhatsApp, campaign pay_link). A website link keeps the browser's
     * own visits as they are.
     *
     * @param  ?array<string, mixed>  $visits
     * @return ?array<string, mixed>
     */
    private static function visitsWithLink(?array $visits, PayLink $link): ?array
    {
        if ($link->channel !== AgentChats::WHATSAPP) {
            return $visits;
        }

        $touch = Touch::fromPage([
            'p' => '/'.($link->locale === 'en' ? 'en' : 'ar').'/pay',
            'q' => ['utm_source' => 'whatsapp', 'utm_medium' => 'agent', 'utm_campaign' => 'pay_link'],
        ], [])->toArray();

        return ['f' => is_array($visits['f'] ?? null) ? $visits['f'] : $touch, 'l' => $touch];
    }

    /** A links item that is Listen's own "Pay now" button. */
    private static function isPay(mixed $item): bool
    {
        return is_array($item) && ($item['network'] ?? null) === self::NETWORK && (int) ($item['pay_link'] ?? 0) > 0;
    }

    /**
     * The pay link that made this account, once per account in a request, or null. Nothing is
     * asked of a database without the table, or of an account not saved yet.
     *
     * @return array{card: ?string}|null
     */
    private static function madeBy(?User $user): ?array
    {
        $userId = (int) ($user?->id ?? 0);
        if ($userId <= 0 || ! PayLink::ready()) {
            return null;
        }

        return once(function () use ($userId): ?array {
            $row = PayLink::query()
                ->where('user_id', $userId)
                ->where('created_account', true)
                ->first(['id', 'stripe_payment_method_id']);

            return $row !== null ? ['card' => $row->stripe_payment_method_id ?: null] : null;
        });
    }

    /** @return array<string, string> */
    private static function unavailable(): array
    {
        return [
            'result' => 'unavailable',
            'say' => 'Paying from the chat is not available right now. Send the pricing page with show_links (page pricing) if you can, or tell them to choose the plan on the pricing page.',
        ];
    }
}
