<?php

namespace Tests\Support;

use App\Models\PayLink;
use App\Models\Plan;
use App\Services\Billing\PayLinkCheckout;
use App\Services\Billing\PayLinks;
use App\Services\LocalizedPricingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Stripe\ApiRequestor;

/**
 * Pay links in tests: the plans they sell, a link with a known token, the paying visitor's
 * request, Stripe's objects, and each scenario's answers, the calls PayLinkCheckout makes in it
 * in the order its steps make them. Stripe is FakeStripeHttpClient: nothing leaves the machine.
 *
 * One list answers both readers of GET /v1/subscriptions: the link's own look (filtered by the
 * link's metadata) and the billing sync's (by customer). So the subscriptions carry the link's
 * id, the plan's price, their period and their latest invoice with its payment.
 */
trait PayLinkFixtures
{
    protected FakeStripeHttpClient $stripe;

    protected Plan $pro;

    /** The paying visitor's address in these tests (a public one: a private address is priced as the site's own country). */
    protected string $visitorIp = '203.0.113.5';

    protected function setUpPayLinks(): void
    {
        config([
            'services.stripe.key' => 'pk_test_fake',
            'services.stripe.secret' => 'sk_test_fake',
            'cashier.key' => 'pk_test_fake',
            'cashier.secret' => 'sk_test_fake',
            'listen.pay_links.enabled' => true,
        ]);

        $this->stripe = new FakeStripeHttpClient;
        ApiRequestor::setHttpClient($this->stripe);

        Plan::create([
            'slug' => 'free', 'name' => 'Free', 'price_cents' => 0, 'monthly_chars' => 10000,
            'monthly_minutes' => 10, 'monthly_requests' => 60, 'max_chars_per_request' => 1200, 'is_active' => true,
        ]);
        $this->pro = Plan::create([
            'slug' => 'pro', 'name' => 'Pro', 'price_cents' => 1000, 'monthly_chars' => 500000,
            'monthly_minutes' => 120, 'monthly_requests' => 1000, 'max_chars_per_request' => 5000, 'is_active' => true,
            'stripe_price_monthly' => 'price_pro_m', 'stripe_price_yearly' => 'price_pro_y',
            'discount_percentage' => 30, 'discount_duration' => 'forever', 'stripe_coupon_id' => 'listen_pro_discount_30_forever',
        ]);

        $this->warmPrices();
    }

    protected function tearDownPayLinks(): void
    {
        ApiRequestor::setHttpClient(null);
    }

    /** The checkout's price read, kept as the checkout keeps it: opening a page asks Stripe nothing. */
    protected function warmPrices(): void
    {
        Cache::put('stripe_price_meta:price_pro_m', ['amount_cents' => 1000, 'currency' => 'USD', 'interval' => 'month', 'interval_count' => 1], now()->addHours(12));
        Cache::put('stripe_price_meta:price_pro_y', ['amount_cents' => 9600, 'currency' => 'USD', 'interval' => 'year', 'interval_count' => 1], now()->addHours(12));
    }

    /**
     * A link with a known token.
     *
     * @param  array<string, mixed>  $attrs
     * @return array{0: PayLink, 1: string}
     */
    protected function payLink(array $attrs = []): array
    {
        $token = Str::random(PayLink::TOKEN_LENGTH);
        $link = PayLink::query()->create(array_merge([
            'token_hash' => hash('sha256', $token),
            'token_encrypted' => Crypt::encryptString($token),
            'plan_id' => $this->pro->id,
            'plan_slug' => 'pro',
            'billing_cycle' => 'monthly',
            'locale' => 'en',
            'channel' => 'chat',
            'status' => PayLink::OPEN,
            'expires_at' => now()->addDays(PayLinks::DAYS),
        ], $attrs));

        return [$link->fresh(), $token];
    }

    protected function checkout(): PayLinkCheckout
    {
        return app(PayLinkCheckout::class);
    }

    /**
     * The paying visitor's POST, from a known country (no address lookup), with their cookies.
     *
     * @param  array<string, string>  $cookies
     * @param  array<string, string>  $headers
     */
    protected function visitor(?string $ip = null, array $cookies = [], array $headers = []): Request
    {
        $server = [
            'REMOTE_ADDR' => $ip ?? $this->visitorIp,
            'HTTP_CF_IPCOUNTRY' => 'US',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (pay link test)',
        ];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return Request::create('https://listen.example/en/pay', 'POST', [], $cookies, [], $server);
    }

    /** @return array<string, mixed> */
    protected function quoteFor(PayLink $link, Request $request): array
    {
        return app(PayLinks::class)->quote(
            (string) $link->plan_slug,
            (string) $link->billing_cycle,
            app(LocalizedPricingService::class)->resolveCountryContext($request),
            (string) $link->locale,
        );
    }

    /**
     * What the page sends on Pay: the email, the card and the price it showed.
     *
     * @param  array<string, mixed>  $over
     * @return array<string, mixed>
     */
    protected function payInput(PayLink $link, Request $request, array $over = []): array
    {
        $quote = $this->quoteFor($link, $request);

        return array_merge([
            'email' => 'ali@example.com',
            'payment_method' => 'pm_card_x',
            'quote' => $quote['fingerprint'],
            'amount' => $quote['base_usd_cents'],
            'name' => null,
            'wallet' => false,
        ], $over);
    }

    /** A browser's session value, as the page's controller keeps its hash on the row. */
    protected function browser(string $name = 'a'): string
    {
        return hash('sha256', 'nonce-'.$name);
    }

    // ---------------------------------------------------------------------------------------------
    // Stripe's objects

    /** @param  array<int, mixed>  $data */
    protected function stripeList(array $data, string $url = '/v1/list'): array
    {
        return ['object' => 'list', 'has_more' => false, 'url' => $url, 'data' => array_values($data)];
    }

    protected function stripeCard(string $id = 'pm_card_x', ?string $customer = null): array
    {
        return [
            'id' => $id, 'object' => 'payment_method', 'type' => 'card', 'customer' => $customer,
            'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030, 'fingerprint' => 'fp_'.$id, 'funding' => 'credit', 'country' => 'US'],
        ];
    }

    protected function stripeIntent(string $id, string $status, ?string $declineCode = null, string $pm = 'pm_card_x', int $amount = 700): array
    {
        return [
            'id' => $id, 'object' => 'payment_intent', 'status' => $status, 'amount' => $amount, 'currency' => 'usd',
            'client_secret' => $id.'_secret_test', 'payment_method' => $pm,
            'last_payment_error' => $declineCode !== null
                ? ['type' => 'card_error', 'code' => 'card_declined', 'decline_code' => $declineCode, 'message' => 'Your card was declined.']
                : null,
        ];
    }

    protected function stripeInvoice(string $id, string $subscription, string $status, string $pi, string $customer = 'cus_pl', int $amountDue = 700, string $reason = 'subscription_create'): array
    {
        $paid = $status === 'paid';

        return [
            'id' => $id, 'object' => 'invoice', 'customer' => $customer, 'status' => $status,
            'amount_due' => $amountDue, 'amount_paid' => $paid ? $amountDue : 0, 'currency' => 'usd',
            'billing_reason' => $reason,
            'status_transitions' => ['paid_at' => $paid ? now()->getTimestamp() : null],
            'parent' => ['type' => 'subscription_details', 'subscription_details' => ['subscription' => $subscription]],
            'payments' => $this->stripeList([[
                'id' => 'inpay_'.$id, 'object' => 'invoice_payment', 'status' => $paid ? 'paid' : 'open',
                'payment' => ['type' => 'payment_intent', 'payment_intent' => $pi],
            ]], '/v1/invoice_payments'),
        ];
    }

    /**
     * A subscription as Stripe lists it with its latest invoice and payments expanded; the
     * payment's intent is its id (read with GET /v1/payment_intents/{pi}).
     */
    protected function stripeSub(
        string $id,
        string $status,
        int $linkId,
        string $pi = 'pi_pl',
        string $price = 'price_pro_m',
        ?string $invoiceStatus = null,
        string $customer = 'cus_pl',
        ?int $created = null,
        int $amountDue = 700,
        ?string $invoice = null,
    ): array {
        $invoiceStatus ??= in_array($status, ['active', 'trialing'], true) ? 'paid' : 'open';

        return [
            'id' => $id, 'object' => 'subscription', 'customer' => $customer, 'status' => $status,
            'created' => $created ?? now()->getTimestamp(),
            'cancel_at_period_end' => false, 'cancel_at' => null, 'ended_at' => null, 'trial_end' => null,
            'metadata' => [
                'listen_purpose' => 'pay_link', 'listen_pay_link_id' => (string) $linkId,
                'listen_plan_slug' => 'pro', 'listen_billing_cycle' => $price === 'price_pro_y' ? 'yearly' : 'monthly',
            ],
            'items' => ['object' => 'list', 'data' => [[
                'id' => 'si_'.$id, 'object' => 'subscription_item', 'quantity' => 1,
                'current_period_start' => now()->getTimestamp(),
                'current_period_end' => now()->addMonth()->getTimestamp(),
                'price' => ['id' => $price, 'object' => 'price', 'product' => 'prod_pro', 'recurring' => ['interval' => $price === 'price_pro_y' ? 'year' : 'month']],
            ]]],
            'latest_invoice' => $this->stripeInvoice($invoice ?? 'in_'.$id, $id, $invoiceStatus, $pi, $customer, $amountDue),
        ];
    }

    // ---------------------------------------------------------------------------------------------
    // Scenarios

    /**
     * A first Pay press (no customer yet, so no earlier attempt is read): the card, the customer,
     * the subscription, its payment read, then the server's confirm answering $confirm.
     */
    protected function stripeFirstPay(PayLink $link, string $confirm, string $cus = 'cus_pl', string $sub = 'sub_pl', string $pi = 'pi_pl', ?int $amountDue = null): void
    {
        $amountDue ??= $this->expectedCents($link);
        $price = $link->billing_cycle === 'yearly' ? 'price_pro_y' : 'price_pro_m';

        // No customer's card when Pay reads it; the customer's once made (stripeLive answers that read).
        $this->stripe->queue('get', '/v1/payment_methods/pm_card_x', $this->stripeCard('pm_card_x'));
        $this->stripe->answer('post', '/v1/customers', ['id' => $cus, 'object' => 'customer', 'email' => 'ali@example.com']);
        $this->stripe->answer('post', '/v1/subscriptions', $this->stripeSub($sub, 'incomplete', $link->id, $pi, $price, 'open', $cus, null, $amountDue));
        $this->stripe->queue('get', '/v1/payment_intents/'.$pi, $this->stripeIntent($pi, 'requires_confirmation', null, 'pm_card_x', $amountDue));
        $this->stripe->answer('post', '/v1/payment_intents/'.$pi.'/confirm', $this->stripeIntent($pi, $confirm, null, 'pm_card_x', $amountDue));
        $this->stripe->answer('get', '/v1/payment_intents/'.$pi, $this->stripeIntent($pi, $confirm, null, 'pm_card_x', $amountDue));
    }

    /**
     * What finish() and the billing sync read once the link's subscription is live: the
     * customer's subscriptions, the customer, its charges and its cards.
     */
    protected function stripeLive(PayLink $link, string $cus = 'cus_pl', string $sub = 'sub_pl', string $pi = 'pi_pl', string $price = 'price_pro_m', int $amount = 700): void
    {
        $this->stripe->answer('get', '/v1/subscriptions', $this->stripeList([
            $this->stripeSub($sub, 'active', $link->id, $pi, $price, 'paid', $cus, null, $amount),
        ], '/v1/subscriptions'));
        $this->stripe->answer('get', '/v1/subscriptions/'.$sub, $this->stripeSub($sub, 'active', $link->id, $pi, $price, 'paid', $cus, null, $amount));
        $this->stripe->answer('get', '/v1/customers/'.$cus, [
            'id' => $cus, 'object' => 'customer', 'email' => 'ali@example.com',
            'invoice_settings' => ['default_payment_method' => 'pm_card_x'],
        ]);
        $this->stripe->answer('get', '/v1/charges', $this->stripeList([[
            'id' => 'ch_'.$sub, 'object' => 'charge', 'status' => 'succeeded', 'paid' => true, 'amount' => $amount,
            'amount_refunded' => 0, 'currency' => 'usd', 'customer' => $cus, 'payment_method' => 'pm_card_x',
            'created' => now()->getTimestamp(), 'description' => 'Subscription creation',
            'payment_method_details' => ['type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242', 'country' => 'US']],
        ]], '/v1/charges'));
        $this->stripe->answer('get', '/v1/payment_methods', $this->stripeList([$this->stripeCard('pm_card_x', $cus)], '/v1/payment_methods'));
        $this->stripe->answer('get', '/v1/payment_methods/pm_card_x', $this->stripeCard('pm_card_x', $cus));
    }

    /** A first Pay press that Stripe takes at once (no bank check), and what finish() reads after it. */
    protected function stripeFirstPayPaid(PayLink $link, string $cus = 'cus_pl', string $sub = 'sub_pl', string $pi = 'pi_pl'): void
    {
        $this->stripeFirstPay($link, 'succeeded', $cus, $sub, $pi);
        $this->stripeLive($link, $cus, $sub, $pi, $link->billing_cycle === 'yearly' ? 'price_pro_y' : 'price_pro_m', $this->expectedCents($link));
    }

    /** A first Pay press whose bank asks to check it (3-D Secure). */
    protected function stripeNeedsAction(PayLink $link, string $cus = 'cus_pl', string $sub = 'sub_pl', string $pi = 'pi_pl'): void
    {
        $this->stripeFirstPay($link, 'requires_action', $cus, $sub, $pi);
    }

    /**
     * A first Pay press the bank refuses: the confirm answers a card error, the payment then reads
     * requires_payment_method, and its attempt is let go (void, re-read, cancel, the card detached).
     */
    protected function stripeDeclined(PayLink $link, string $declineCode = 'insufficient_funds', string $cus = 'cus_pl', string $sub = 'sub_pl', string $pi = 'pi_pl'): void
    {
        $amount = $this->expectedCents($link);
        $this->stripeFirstPay($link, 'requires_payment_method', $cus, $sub, $pi);
        $this->stripe->answer('post', '/v1/payment_intents/'.$pi.'/confirm', ['error' => [
            'type' => 'card_error', 'code' => 'card_declined', 'decline_code' => $declineCode,
            'message' => 'Your card was declined.', 'payment_intent' => $this->stripeIntent($pi, 'requires_payment_method', $declineCode, 'pm_card_x', $amount),
        ]], 402);
        $this->stripe->answer('get', '/v1/payment_intents/'.$pi, $this->stripeIntent($pi, 'requires_payment_method', $declineCode, 'pm_card_x', $amount));
        $this->stripeRetire($link, $sub, $pi, $cus);
    }

    /** What retire() reads and does for an unpaid attempt: its open invoice voided, then it is cancelled and its card detached. */
    protected function stripeRetire(PayLink $link, string $sub, string $pi, string $cus = 'cus_pl', string $pm = 'pm_card_x'): void
    {
        $invoice = 'in_'.$sub;
        $this->stripe->answer('get', '/v1/subscriptions/'.$sub, $this->stripeSub($sub, 'incomplete', $link->id, $pi, 'price_pro_m', 'open', $cus));
        $this->stripe->answer('get', '/v1/invoices', $this->stripeList([['id' => $invoice, 'object' => 'invoice', 'status' => 'open', 'customer' => $cus]], '/v1/invoices'));
        $this->stripe->answer('post', '/v1/invoices/'.$invoice.'/void', ['id' => $invoice, 'object' => 'invoice', 'status' => 'void']);
        $this->stripe->answer('delete', '/v1/subscriptions/'.$sub, $this->stripeSub($sub, 'canceled', $link->id, $pi, 'price_pro_m', 'void', $cus));
        $this->stripe->answer('post', '/v1/payment_methods/'.$pm.'/detach', ['id' => $pm, 'object' => 'payment_method', 'type' => 'card', 'customer' => null]);
    }

    /**
     * A second Pay press on a link that has its customer: the earlier attempt ($old, incomplete) is
     * read first (queued: finish() and the sync read the live one after), let go, then the customer
     * is updated, the new card attached, and the new subscription paid.
     */
    protected function stripeRetryPaid(PayLink $link, string $old = 'sub_old', string $oldPi = 'pi_old', string $sub = 'sub_pl', string $pi = 'pi_pl', string $pm = 'pm2', string $cus = 'cus_pl'): void
    {
        $amount = $this->expectedCents($link);
        $this->stripe->queue('get', '/v1/subscriptions', $this->stripeList([
            $this->stripeSub($old, 'incomplete', $link->id, $oldPi, 'price_pro_m', 'open', $cus, now()->subMinutes(10)->getTimestamp(), $amount),
        ], '/v1/subscriptions'));
        $this->stripe->answer('get', '/v1/payment_intents/'.$oldPi, $this->stripeIntent($oldPi, 'requires_payment_method', 'insufficient_funds', 'pm_card_x', $amount));
        $this->stripeRetire($link, $old, $oldPi, $cus);

        // The new card is no customer's when Pay reads it; once attached, the saved-card step reads it as the customer's.
        $this->stripe->queue('get', '/v1/payment_methods/'.$pm, $this->stripeCard($pm));
        $this->stripe->answer('post', '/v1/customers/'.$cus, ['id' => $cus, 'object' => 'customer']);
        $this->stripe->answer('post', '/v1/payment_methods/'.$pm.'/attach', $this->stripeCard($pm, $cus));
        $this->stripe->answer('post', '/v1/subscriptions', $this->stripeSub($sub, 'incomplete', $link->id, $pi, 'price_pro_m', 'open', $cus, null, $amount));
        $this->stripe->queue('get', '/v1/payment_intents/'.$pi, $this->stripeIntent($pi, 'requires_confirmation', null, $pm, $amount));
        $this->stripe->answer('post', '/v1/payment_intents/'.$pi.'/confirm', $this->stripeIntent($pi, 'succeeded', null, $pm, $amount));
        $this->stripe->answer('get', '/v1/payment_intents/'.$pi, $this->stripeIntent($pi, 'succeeded', null, $pm, $amount));

        $this->stripeLive($link, $cus, $sub, $pi, 'price_pro_m', $amount);
        $this->stripe->answer('get', '/v1/payment_methods', $this->stripeList([$this->stripeCard($pm, $cus)], '/v1/payment_methods'));
        $this->stripe->answer('get', '/v1/payment_methods/'.$pm, $this->stripeCard($pm, $cus));
    }

    /** The cents the link is charged today, as the page shows them (the offer's price, monthly). */
    protected function expectedCents(PayLink $link): int
    {
        return (int) $this->quoteFor($link, $this->visitor())['base_usd_cents'];
    }
}
