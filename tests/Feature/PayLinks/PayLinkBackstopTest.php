<?php

namespace Tests\Feature\PayLinks;

use App\Models\Agent;
use App\Models\AgentConversation;
use App\Models\AdsPurchase;
use App\Models\PayLink;
use App\Models\PurchaseFollowUp;
use App\Models\SubscriptionCancellation;
use App\Models\User;
use App\Services\Auth\EmailVerificationMailer;
use App\Services\Billing\AdsPurchases;
use App\Services\Billing\CancellationLog;
use App\Services\Billing\PayLinkCheckout;
use App\Services\Billing\PayLinks;
use App\Services\Billing\PurchaseFollowUps;
use App\Services\PlanAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Tests\Support\PayLinkFixtures;
use Tests\TestCase;

/**
 * The backstop for a pay link whose page was closed after paying: Stripe's webhook and the
 * minute sweep (PayLinkCheckout::fromWebhook, ::sweep, `pay-links:sweep`). The paying browser
 * has the first minutes to itself; after them the backstop makes the account, and the webhook's
 * own handlers then find the member as for any purchase. Unpaid attempts are let go (never a
 * paid one), expired links close, and a server that may not act on customers touches nothing.
 */
class PayLinkBackstopTest extends TestCase
{
    use PayLinkFixtures;
    use RefreshDatabase;

    /** Webhook events delivered in this test, for their ids. */
    private int $events = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPayLinks();
        config(['services.stripe.webhook_secret' => '']);
        Sleep::fake(syncWithCarbon: true);
    }

    protected function tearDown(): void
    {
        $this->tearDownPayLinks();

        parent::tearDown();
    }

    public function test_the_webhook_marks_the_link_paid_and_leaves_the_account_to_the_browser(): void
    {
        // The payer is at their bank's check; Stripe says the invoice is paid first.
        [$link] = $this->paying();
        $this->stripeLive($link);

        $this->deliver('invoice.paid', $this->stripeInvoice('in_sub_pl', 'sub_pl', 'paid', 'pi_pl'))->assertOk();

        $link->refresh();
        $this->assertSame(PayLink::PAID, $link->status);
        $this->assertNotNull($link->paid_at);
        $this->assertSame(0, User::query()->count(), 'the browser makes the account: it signs the payer in');

        // The browser comes back and finishes it.
        $this->assertSame('claimed', $this->checkout()->finishFromBrowser($link, $this->browser(), $this->visitorIp)['status']);
        $this->assertSame('browser', $link->fresh()->claimed_via);
    }

    public function test_after_the_grace_the_sweep_makes_the_account_and_signs_nobody_in(): void
    {
        [$link] = $this->paying(['status' => PayLink::PAID, 'paid_at' => now()]);
        $this->stripeLive($link);

        // Within the grace the sweep leaves it to the browser.
        $this->artisan('pay-links:sweep')->assertSuccessful();
        $this->assertSame(PayLink::PAID, $link->fresh()->status);
        $this->assertSame(0, User::query()->count());

        $this->travel(PayLinkCheckout::GRACE_MINUTES + 1)->minutes();
        $this->artisan('pay-links:sweep')->assertSuccessful();

        $link->refresh();
        $this->assertSame(PayLink::CLAIMED, $link->status);
        $this->assertSame('sweep', $link->claimed_via);
        $user = User::query()->sole();
        $this->assertSame('ali@example.com', $user->email);
        $this->assertSame('pro', app(PlanAccessService::class)->resolveActivePlanForUserId($user->id)?->slug);
        $this->assertGuest();
    }

    public function test_a_webhook_after_the_grace_finishes_it_and_the_later_handlers_find_the_member(): void
    {
        // The payer clicked an ad; the page was closed after paying.
        [$link] = $this->paying(['capture' => ['ip' => $this->visitorIp, 'gclid' => 'gclid_from_ad', 'gclid_at' => now()->toIso8601String()]]);
        $this->stripeLive($link);
        $this->travel(PayLinkCheckout::GRACE_MINUTES + 1)->minutes();

        // The ads handler the webhook runs after the pay link's step: does it find the member?
        $found = null;
        $this->partialMock(AdsPurchases::class, function ($mock) use (&$found): void {
            $mock->shouldReceive('handleStripeEvent')->once()->andReturnUsing(function (object $event) use (&$found): void {
                $found = User::query()->where('stripe_id', (string) $event->data->object->customer)->exists();
            });
        });

        $this->deliver('invoice.paid', $this->stripeInvoice('in_sub_pl', 'sub_pl', 'paid', 'pi_pl'))->assertOk();

        $link->refresh();
        $this->assertSame(PayLink::CLAIMED, $link->status);
        $this->assertSame('webhook', $link->claimed_via);
        $this->assertTrue($found, 'the webhook\'s own handlers find the member by the Stripe customer');
        $user = User::query()->sole();
        $this->assertSame('cus_pl', $user->stripe_id);
        $this->assertTrue(AdsPurchase::query()->where('user_id', $user->id)->where('reference', 'invoice:in_sub_pl')->exists());
        $this->assertGuest();
    }

    public function test_the_webhook_leaves_customers_and_subscriptions_no_link_holds_alone(): void
    {
        [$open] = $this->payLink();
        [$paying] = $this->paying(['touched_at' => now()->subHour()]);

        // Another customer's invoice: no link holds it.
        $this->deliver('invoice.paid', $this->stripeInvoice('in_other', 'sub_other', 'paid', 'pi_other', 'cus_other'))->assertOk();
        // A subscription event without a customer at all.
        $this->deliver('customer.subscription.updated', ['id' => 'sub_x', 'object' => 'subscription', 'status' => 'active'])->assertOk();
        // An event pay links do not read, for the link's own customer.
        $this->deliver('payment_intent.payment_failed', $this->stripeIntent('pi_pl', 'requires_payment_method', 'card_declined') + ['customer' => 'cus_pl'])->assertOk();
        // A failed payment for another customer's invoice, and one for a subscription the link no longer names.
        $this->deliver('invoice.payment_failed', $this->stripeInvoice('in_other', 'sub_other', 'open', 'pi_other', 'cus_other'))->assertOk();
        $this->deliver('invoice.payment_failed', $this->stripeInvoice('in_sub_old', 'sub_old', 'open', 'pi_old'))->assertOk();

        $this->assertSame([], $this->stripe->requests, 'nothing was asked of Stripe');
        $this->assertSame(PayLink::OPEN, $open->fresh()->status);
        $this->assertSame(PayLink::PAYING, $paying->fresh()->status);
        $this->assertNull($paying->fresh()->paid_at);
        $this->assertSame(0, User::query()->count());
    }

    public function test_the_sweep_lets_abandoned_payments_go_and_closes_expired_links(): void
    {
        // A bank check left open a day ago. Voiding its first invoice ends the subscription by
        // itself (incomplete_expired): nothing more to cancel.
        [$gone] = $this->paying(['stripe_customer_id' => 'cus_a', 'stripe_subscription_id' => 'sub_a', 'touched_at' => now()->subHours(25)]);
        $this->stripe->answer('get', '/v1/subscriptions', $this->stripeList([$this->stripeSub('sub_a', 'incomplete', $gone->id, 'pi_a', 'price_pro_m', 'open', 'cus_a')]));
        $this->stripe->answer('get', '/v1/payment_intents/pi_a', $this->stripeIntent('pi_a', 'requires_action'));
        $this->stripeRetire($gone, 'sub_a', 'pi_a', 'cus_a');
        $this->stripe->queue('get', '/v1/subscriptions/sub_a', $this->stripeSub('sub_a', 'incomplete', $gone->id, 'pi_a', 'price_pro_m', 'open', 'cus_a'));
        $this->stripe->answer('get', '/v1/subscriptions/sub_a', $this->stripeSub('sub_a', 'incomplete_expired', $gone->id, 'pi_a', 'price_pro_m', 'void', 'cus_a'));

        $counts = $this->checkout()->sweep();

        $this->assertSame(1, $counts['retired']);
        $this->assertTrue($this->stripe->sent('post', '/v1/invoices/in_sub_a/void'));
        $this->assertFalse($this->stripe->sent('delete', '/v1/subscriptions/sub_a'), 'already ended by the void');
        $this->assertTrue($this->stripe->sent('post', '/v1/payment_methods/pm_card_x/detach'));
        $this->assertTrue(CancellationLog::siteEnded('sub_a'));
        $gone->refresh();
        $this->assertNull($gone->stripe_subscription_id);
        $this->assertSame(PayLink::PAYING, $gone->status);

        // Another, still incomplete after the void: cancelled.
        [$held] = $this->paying(['stripe_customer_id' => 'cus_b', 'stripe_subscription_id' => 'sub_b', 'touched_at' => now()->subHours(25)]);
        $this->stripe->answer('get', '/v1/subscriptions', $this->stripeList([$this->stripeSub('sub_b', 'incomplete', $held->id, 'pi_b', 'price_pro_m', 'open', 'cus_b')]));
        $this->stripe->answer('get', '/v1/payment_intents/pi_b', $this->stripeIntent('pi_b', 'requires_action'));
        $this->stripeRetire($held, 'sub_b', 'pi_b', 'cus_b');

        $this->assertSame(1, $this->checkout()->sweep()['retired']);
        $this->assertTrue($this->stripe->sent('delete', '/v1/subscriptions/sub_b'));
        $this->assertNull($held->fresh()->stripe_subscription_id);

        // A void Stripe cannot take now: nothing counted, the id kept, tried again next time.
        [$stuck] = $this->paying(['stripe_customer_id' => 'cus_c', 'stripe_subscription_id' => 'sub_c', 'touched_at' => now()->subHours(25)]);
        $this->stripe->answer('get', '/v1/subscriptions', $this->stripeList([$this->stripeSub('sub_c', 'incomplete', $stuck->id, 'pi_c', 'price_pro_m', 'open', 'cus_c')]));
        $this->stripe->answer('get', '/v1/payment_intents/pi_c', $this->stripeIntent('pi_c', 'requires_action'));
        $this->stripeRetire($stuck, 'sub_c', 'pi_c', 'cus_c');
        $this->stripe->answer('post', '/v1/invoices/in_sub_c/void', ['error' => ['type' => 'api_error', 'message' => 'Stripe is down (test).']], 500);
        $this->stripe->answer('get', '/v1/invoices/in_sub_c', ['id' => 'in_sub_c', 'object' => 'invoice', 'status' => 'open']);

        $this->assertSame(0, $this->checkout()->sweep()['retired']);
        $this->assertFalse($this->stripe->sent('delete', '/v1/subscriptions/sub_c'));
        $this->assertSame('sub_c', $stuck->fresh()->stripe_subscription_id);

        $this->stripe->answer('post', '/v1/invoices/in_sub_c/void', ['id' => 'in_sub_c', 'object' => 'invoice', 'status' => 'void']);
        $this->travel(1)->minutes();
        $this->assertSame(1, $this->checkout()->sweep()['retired']);
        $this->assertNull($stuck->fresh()->stripe_subscription_id);

        // Expiry: an untouched link past its 7 days closes; a payer in the middle of paying is left alone.
        [$old] = $this->payLink(['expires_at' => now()->subDay()]);
        [$mid] = $this->paying(['stripe_customer_id' => 'cus_d', 'touched_at' => now()->subMinutes(10), 'expires_at' => now()->subHour()]);
        $this->stripe->answer('get', '/v1/payment_methods', $this->stripeList([]));
        $this->travel(11)->minutes();

        $this->assertSame(1, $this->checkout()->sweep()['expired']);

        $old->refresh();
        $this->assertSame(PayLink::EXPIRED, $old->status);
        $this->assertSame('expired', $old->reason);
        $this->assertSame(PayLink::PAYING, $mid->fresh()->status, 'touched ten minutes ago: not expired under the payer');
        $this->assertSame(0, User::query()->count());
    }

    public function test_an_expired_link_with_no_money_loses_its_cards(): void
    {
        [$link] = $this->paying([
            'touched_at' => now()->subHours(2), 'expires_at' => now()->subHour(), 'stripe_subscription_id' => null,
        ]);
        $this->stripe->answer('get', '/v1/subscriptions', $this->stripeList([], '/v1/subscriptions'));
        $this->stripe->answer('get', '/v1/payment_methods', $this->stripeList([$this->stripeCard('pm_card_x', 'cus_pl'), $this->stripeCard('pm_other', 'cus_pl')], '/v1/payment_methods'));
        $this->stripe->answer('post', '/v1/payment_methods/pm_card_x/detach', $this->stripeCard('pm_card_x'));
        $this->stripe->answer('post', '/v1/payment_methods/pm_other/detach', $this->stripeCard('pm_other'));

        $this->assertSame(1, $this->checkout()->sweep()['expired']);

        $link->refresh();
        $this->assertSame(PayLink::EXPIRED, $link->status);
        $this->assertSame('expired', $link->reason);
        $this->assertTrue($this->stripe->sent('post', '/v1/payment_methods/pm_card_x/detach'));
        $this->assertTrue($this->stripe->sent('post', '/v1/payment_methods/pm_other/detach'));
        $this->assertSame(0, User::query()->count());
    }

    public function test_late_events_of_an_earlier_attempt_send_the_member_nothing(): void
    {
        app(PurchaseFollowUps::class)->save(['failed_enabled' => true, 'left_enabled' => true]);
        // A declined attempt, then a paid one on the same link: the account exists.
        [$link] = $this->paying([
            'stripe_customer_id' => 'cus_pl', 'stripe_subscription_id' => 'sub_old', 'attempts' => 1, 'declines' => 1,
            'touched_at' => now()->subMinutes(3), 'bound_at' => now()->subMinutes(3),
        ]);
        $request = $this->visitor();
        $this->stripeRetryPaid($link);
        $this->assertSame('claimed', $this->checkout()->pay($link, $request, $this->payInput($link, $request, ['payment_method' => 'pm2']), $this->browser())['status']);
        $user = User::query()->sole();
        $this->assertTrue(CancellationLog::siteEnded('sub_old'));
        $this->sentSubjects();

        // Stripe tells of the attempt the site let go, as a cancellation asked for.
        $retired = $this->stripeSub('sub_old', 'canceled', $link->id, 'pi_old', 'price_pro_m', 'void');
        $retired['cancellation_details'] = ['reason' => 'cancellation_requested'];
        $retired['canceled_at'] = now()->getTimestamp();
        $this->deliver('customer.subscription.deleted', $retired)->assertOk();

        $this->assertSame(0, SubscriptionCancellation::query()->count(), 'not a cancellation');
        $this->assertNotContains('Subscription canceled', $this->sentSubjects());
        $this->assertSame('pro', app(PlanAccessService::class)->resolveActivePlanForUserId($user->id)?->slug);

        // Its first payment's failure arrives late too: the follow-up sees the member has paid.
        $this->deliver('invoice.payment_failed', $this->stripeInvoice('in_sub_old', 'sub_old', 'open', 'pi_old'))->assertOk();
        $this->travel(2)->hours();
        $done = app(PurchaseFollowUps::class)->run();

        $this->assertSame(0, $done['sent']);
        $case = PurchaseFollowUp::query()->where('user_id', $user->id)->where('kind', PurchaseFollowUp::KIND_PAYMENT_FAILED)->sole();
        $this->assertNotNull($case->paid_at, 'the case is marked paid');
        $this->assertSame([], $this->sentSubjects());
    }

    public function test_the_sweep_takes_paid_rows_before_abandoned_ones(): void
    {
        // Sixty abandoned bank checks, made before the one paid link.
        for ($i = 0; $i < 60; $i++) {
            $this->paying(['stripe_customer_id' => 'cus_ab'.$i, 'touched_at' => now()->subMinutes(10), 'email' => 'ab'.$i.'@example.com']);
        }
        [$paid] = $this->paying(['status' => PayLink::PAID, 'paid_at' => now()->subMinutes(10), 'touched_at' => now()->subMinutes(10)]);
        $this->stripeLive($paid);

        $counts = $this->checkout()->sweep(50);

        $this->assertSame(1, $counts['finished']);
        $this->assertSame(PayLink::CLAIMED, $paid->fresh()->status);
        $this->assertSame('ali@example.com', User::query()->sole()->email);
    }

    public function test_the_sweep_does_nothing_off_the_live_server(): void
    {
        config(['listen.live_actions' => false]);
        [$paid] = $this->paying(['status' => PayLink::PAID, 'paid_at' => now()->subHour(), 'touched_at' => now()->subHour()]);
        [$expired] = $this->payLink(['expires_at' => now()->subDay()]);
        [$abandoned] = $this->paying(['stripe_customer_id' => 'cus_ab', 'stripe_subscription_id' => 'sub_ab', 'touched_at' => now()->subDays(1)->subHour()]);
        $this->stripeLive($paid);

        $this->artisan('pay-links:sweep')->assertSuccessful();
        $this->assertSame(['finished' => 0, 'expired' => 0, 'retired' => 0], $this->checkout()->sweep());

        $this->assertSame([], $this->stripe->requests);
        $this->assertSame(PayLink::PAID, $paid->fresh()->status);
        $this->assertSame(PayLink::OPEN, $expired->fresh()->status);
        $this->assertSame('sub_ab', $abandoned->fresh()->stripe_subscription_id);
        $this->assertSame(0, User::query()->count());
    }

    public function test_staging_never_offers_takes_or_finishes_a_pay_link(): void
    {
        // Staging: the kill switch on, but not a server that may act on customers (E14).
        config(['listen.live_actions' => false, 'listen.pay_links.enabled' => true]);
        Http::fake();
        $links = app(PayLinks::class);

        $this->assertFalse($links->enabled());
        $agent = new Agent;
        $conversation = new AgentConversation(['channel' => 'chat']);
        $this->assertFalse($links->offeredIn($agent, $conversation, false));
        $this->assertSame('unavailable', $links->forAgent($conversation, ['plan' => 'pro', 'cycle' => 'monthly'])['result']);

        // Pay and the email step answer "unavailable" (the page's 410).
        [$open] = $this->payLink();
        $request = $this->visitor();
        $this->assertSame(['status' => 'unavailable'], $this->checkout()->pay($open, $request, $this->payInput($open, $request), $this->browser()));
        $this->assertSame(['status' => 'unavailable'], $this->checkout()->checkEmail($open, 'ali@example.com'));

        // A paid event for a copied row's customer changes nothing and asks Stripe nothing.
        [$paying] = $this->paying(['touched_at' => now()->subHour()]);
        $this->deliver('invoice.paid', $this->stripeInvoice('in_sub_pl', 'sub_pl', 'paid', 'pi_pl'))->assertOk();

        $this->assertSame([], $this->stripe->requests);
        $this->assertSame(PayLink::PAYING, $paying->fresh()->status);
        $this->assertSame(PayLink::OPEN, $open->fresh()->status);

        // The copied row's own browser comes back to staging: its finish makes no account, sends
        // no mail and asks Stripe nothing, though Stripe would say the link is paid.
        $this->stripeLive($paying);
        $this->assertSame(['status' => 'unavailable'], $this->checkout()->finishFromBrowser($paying, $this->browser(), $this->visitorIp));
        $this->assertSame(['status' => 'unavailable'], $this->checkout()->finish($paying, 'browser', $this->visitorIp));
        $this->assertSame(PayLink::PAYING, $paying->fresh()->status);

        // Change on a copied claimed row: nothing moves, at Stripe or in the mail.
        $member = User::factory()->create(['email' => 'payer@example.com', 'stripe_id' => 'cus_claimed', 'email_verified_at' => null]);
        [$claimed] = $this->paying([
            'status' => PayLink::CLAIMED, 'email' => 'payer@example.com', 'user_id' => $member->id, 'created_account' => true,
            'stripe_customer_id' => 'cus_claimed', 'paid_at' => now(), 'claimed_at' => now(), 'claimed_via' => 'browser',
            'password_check' => hash('sha256', (string) $member->password),
        ]);
        $this->stripe->answer('post', '/v1/customers/cus_claimed', ['id' => 'cus_claimed', 'object' => 'customer']);
        $this->actingAs($member);
        $change = $this->visitor();
        $change->setLaravelSession(app('session')->driver());
        $this->assertSame(['status' => 'closed'], $this->checkout()->changeEmail($claimed, $member, 'new@example.com', $change));
        $this->assertSame('payer@example.com', $member->fresh()->email);
        $this->assertSame('payer@example.com', $claimed->fresh()->email);
        $this->assertSame(0, (int) $claimed->fresh()->email_changes);
        $this->assertFalse(EmailVerificationMailer::linkSentRecently($member), 'no confirmation link');
        $this->assertSame([], $this->stripe->requests);

        // Nothing goes to WhatsApp after a payment either.
        $links->afterClaim($paying);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'graph.facebook.com'));
        $this->assertSame(1, User::query()->count(), 'only the claimed row\'s own member');
    }

    public function test_a_run_of_declines_pauses_every_pay_link(): void
    {
        Log::spy();
        $addresses = ['203.0.113.5', '198.51.100.7'];

        // Ten declines in an hour, one on each of ten links, from two addresses.
        for ($i = 0; $i < PayLinkCheckout::SITE_DECLINES_HOUR; $i++) {
            [$link] = $this->payLink();
            $request = $this->visitor($addresses[$i % 2]);
            $this->stripeDeclined($link, 'insufficient_funds', 'cus_'.$i, 'sub_'.$i, 'pi_'.$i);
            $result = $this->checkout()->pay($link, $request, $this->payInput($link, $request, ['email' => 'p'.$i.'@example.com']), $this->browser('p'.$i));
            $this->assertSame('declined', $result['status'], 'decline '.$i);
        }

        // Every link is paused: Pay, and the agent's tool.
        [$next] = $this->payLink();
        $request = $this->visitor('192.0.2.44');
        $asked = count($this->stripe->requests);
        $this->assertSame(['status' => 'unavailable'], $this->checkout()->pay($next, $request, $this->payInput($next, $request, ['email' => 'next@example.com']), $this->browser('n')));
        $this->assertCount($asked, $this->stripe->requests, 'Stripe is asked nothing');
        $this->assertFalse(app(PayLinks::class)->enabled());
        $this->assertFalse(app(PayLinks::class)->offeredIn(new Agent, new AgentConversation(['channel' => 'chat']), false));
        Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => $message === 'Pay links paused for an hour: too many declined cards.')->once();

        // An hour later, open again.
        $this->travel(61)->minutes();
        $this->assertTrue(app(PayLinks::class)->enabled());
    }

    public function test_a_decline_confirmed_in_the_browser_is_counted_and_ends_the_attempt(): void
    {
        // The bank asked to check the card: the page was given the payment's secret.
        [$link] = $this->payLink();
        $request = $this->visitor();
        $this->stripeNeedsAction($link);
        $this->assertSame('requires_action', $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser())['status']);

        // A failure reported while the bank's check is still open changes nothing.
        $this->stripe->answer('get', '/v1/subscriptions', $this->stripeList([$this->stripeSub('sub_pl', 'incomplete', $link->id, 'pi_pl')]));
        $this->stripe->answer('get', '/v1/payment_intents/pi_pl', $this->stripeIntent('pi_pl', 'requires_action'));
        $this->deliver('invoice.payment_failed', $this->stripeInvoice('in_sub_pl', 'sub_pl', 'open', 'pi_pl'))->assertOk();
        $this->assertSame(0, (int) $link->fresh()->declines);
        $this->assertFalse($this->stripe->sent('post', '/v1/invoices/in_sub_pl/void'));

        // A script confirms that payment with another card, straight at Stripe with the secret,
        // and never asks the page to finish. Stripe tells the webhook.
        $this->stripe->answer('get', '/v1/payment_intents/pi_pl', $this->stripeIntent('pi_pl', 'requires_payment_method', 'card_declined', 'pm_tried'));
        $this->stripeRetire($link, 'sub_pl', 'pi_pl', 'cus_pl', 'pm_tried');
        $this->deliver('invoice.payment_failed', $this->stripeInvoice('in_sub_pl', 'sub_pl', 'open', 'pi_pl'))->assertOk();

        // Counted on the link, the address that paid and the site, and the attempt let go: its
        // secret confirms nothing any more.
        $link->refresh();
        $this->assertSame(1, (int) $link->declines);
        $this->assertSame(PayLink::PAYING, $link->status);
        $this->assertNull($link->stripe_subscription_id);
        $this->assertSame(1, (int) Cache::get('pay-link-declines-site'));
        $this->assertSame(1, (int) Cache::get('pay-link-declines-ip:'.hash('sha256', $this->visitorIp)));
        $this->assertTrue($this->stripe->sent('post', '/v1/invoices/in_sub_pl/void'));
        $this->assertTrue($this->stripe->sent('delete', '/v1/subscriptions/sub_pl'));
        $this->assertTrue($this->stripe->sent('post', '/v1/payment_methods/pm_tried/detach'));

        // The same event again (Stripe retries): nothing more.
        $this->deliver('invoice.payment_failed', $this->stripeInvoice('in_sub_pl', 'sub_pl', 'open', 'pi_pl'))->assertOk();
        $this->assertSame(1, (int) $link->fresh()->declines);
        $this->assertSame(1, (int) Cache::get('pay-link-declines-site'));

        // The page comes back to finish after all: told of the decline once, never counted again.
        $this->stripe->answer('get', '/v1/subscriptions', $this->stripeList([$this->stripeSub('sub_pl', 'canceled', $link->id, 'pi_pl', 'price_pro_m', 'void')]));
        $result = $this->checkout()->finishFromBrowser($link->fresh(), $this->browser(), $this->visitorIp);
        $this->assertSame(['status' => 'declined', 'decline' => 'refused', 'locked' => false], $result);
        $this->assertSame(['status' => 'not_paid'], $this->checkout()->finishFromBrowser($link->fresh(), $this->browser(), $this->visitorIp));
        $this->assertSame(1, (int) $link->fresh()->declines);

        // Two more such rounds, each after a Pay press, lock the link.
        foreach (['sub_2' => 'pi_2', 'sub_3' => 'pi_3'] as $sub => $pi) {
            $this->pressNeedsActionAgain($link->fresh(), $sub, $pi);
            $this->assertSame('requires_action', $this->checkout()->pay($link->fresh(), $request, $this->payInput($link, $request), $this->browser())['status']);
            $this->stripe->answer('get', '/v1/subscriptions', $this->stripeList([$this->stripeSub($sub, 'incomplete', $link->id, $pi)]));
            $this->stripe->answer('get', '/v1/payment_intents/'.$pi, $this->stripeIntent($pi, 'requires_payment_method', 'card_declined'));
            $this->stripeRetire($link, $sub, $pi);
            $this->stripe->answer('get', '/v1/payment_methods', $this->stripeList([], '/v1/payment_methods'));
            $this->deliver('invoice.payment_failed', $this->stripeInvoice('in_'.$sub, $sub, 'open', $pi))->assertOk();
        }

        $link->refresh();
        $this->assertSame(PayLinkCheckout::MAX_DECLINES, (int) $link->declines);
        $this->assertSame(PayLink::LOCKED, $link->status);
        $this->assertSame('declines', $link->reason);
        $this->assertSame(3, (int) Cache::get('pay-link-declines-ip:'.hash('sha256', $this->visitorIp)));
        $this->assertSame(0, User::query()->count());
    }

    public function test_a_failure_counted_by_the_page_and_the_webhook_is_counted_once(): void
    {
        [$link] = $this->payLink();
        $request = $this->visitor();
        $this->stripeNeedsAction($link);
        $this->assertSame('requires_action', $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser())['status']);

        // The bank's check failed in the page; Stripe cannot take the void just now, so the attempt
        // stays named on the row for the sweep.
        $this->stripe->answer('get', '/v1/subscriptions', $this->stripeList([$this->stripeSub('sub_pl', 'incomplete', $link->id, 'pi_pl')]));
        $this->stripe->answer('get', '/v1/payment_intents/pi_pl', $this->stripeIntent('pi_pl', 'requires_payment_method', 'card_declined'));
        $this->stripeRetire($link, 'sub_pl', 'pi_pl');
        $this->stripe->answer('post', '/v1/invoices/in_sub_pl/void', ['error' => ['type' => 'api_error', 'message' => 'Stripe is down (test).']], 500);
        $this->stripe->answer('get', '/v1/invoices/in_sub_pl', ['id' => 'in_sub_pl', 'object' => 'invoice', 'status' => 'open']);

        $this->assertSame('declined', $this->checkout()->finishFromBrowser($link, $this->browser(), $this->visitorIp)['status']);
        $this->assertSame('sub_pl', $link->fresh()->stripe_subscription_id);
        // Stripe's report of the same failure, and the page asking again: still one.
        $this->deliver('invoice.payment_failed', $this->stripeInvoice('in_sub_pl', 'sub_pl', 'open', 'pi_pl'))->assertOk();
        $this->assertSame('declined', $this->checkout()->finishFromBrowser($link, $this->browser(), $this->visitorIp)['status']);

        $this->assertSame(1, (int) $link->fresh()->declines);
        $this->assertSame(1, (int) Cache::get('pay-link-declines-site'));
        $this->assertSame(1, (int) Cache::get('pay-link-declines-ip:'.hash('sha256', $this->visitorIp)));
    }

    public function test_a_paid_row_stripe_no_longer_shows_as_paid_goes_to_the_team_and_is_read_seldom(): void
    {
        Log::spy();
        // Money was seen on this link; then its subscription was ended in Stripe with an invoice
        // that is not paid (made by hand: no paid subscription left to find).
        [$link] = $this->paying(['status' => PayLink::PAID, 'touched_at' => now()->subMinutes(10), 'paid_at' => now()->subMinutes(10)]);
        $this->stripe->answer('get', '/v1/subscriptions', $this->stripeList([$this->stripeSub('sub_pl', 'canceled', $link->id, 'pi_pl', 'price_pro_m', 'void')]));

        for ($minute = 0; $minute < 10; $minute++) {
            $this->travel(1)->minutes();
            $this->checkout()->sweep();
        }

        $link->refresh();
        $this->assertSame(PayLink::PAID, $link->status, 'never a final state from what Stripe shows now');
        $this->assertSame('paid_not_found', $link->reason);
        $this->assertLessThanOrEqual(2, $this->stripe->count('get', '/v1/subscriptions'), 'read again at most once in ten minutes');
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => $message === 'Pay link was paid but Stripe no longer shows a paid subscription.'
            && $context === ['pay_link' => $link->id])->once();
        $this->assertSame(0, User::query()->count());

        // Stripe shows it paid again: it finishes, and leaves the team's list.
        $this->stripeLive($link);
        $this->travel(11)->minutes();
        $this->checkout()->sweep();
        $link->refresh();
        $this->assertSame(PayLink::CLAIMED, $link->status);
        $this->assertNull($link->reason);
    }

    public function test_an_unclaimed_payment_that_renews_is_logged(): void
    {
        Log::spy();
        [$link] = $this->paying(['status' => PayLink::UNCLAIMED, 'reason' => 'email_taken', 'paid_at' => now()->subMonth()]);
        $renewal = $this->stripeInvoice('in_renew', 'sub_pl', 'paid', 'pi_renew', 'cus_pl', 700, 'subscription_cycle');

        $this->deliver('invoice.paid', $renewal)->assertOk();
        // Stripe's second event for the same renewal is not counted again.
        $this->deliver('invoice.payment_succeeded', $renewal)->assertOk();

        $link->refresh();
        $this->assertSame(1, (int) $link->renewals);
        $this->assertSame(PayLink::UNCLAIMED, $link->status);
        $this->assertSame(0, User::query()->count());
        $this->assertFalse($this->stripe->sent('delete', '/v1/subscriptions/sub_pl'), 'the refund stays the team\'s');
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => $message === 'Pay link renewed while no account holds it.'
            && $context === ['pay_link' => $link->id])->once();
    }

    public function test_a_second_paid_link_subscription_on_a_claimed_row_is_flagged(): void
    {
        Log::spy();
        $member = User::factory()->create(['email' => 'ali@example.com', 'stripe_id' => 'cus_pl']);
        [$link] = $this->paying([
            'status' => PayLink::CLAIMED, 'user_id' => $member->id, 'created_account' => true,
            'paid_at' => now()->subDay(), 'claimed_at' => now()->subDay(), 'claimed_via' => 'browser',
        ]);
        $this->stripeLive($link);

        // The member's own later checkout on the same customer (no link metadata): not this link's.
        $own = $this->stripeSub('sub_own', 'active', $link->id);
        $own['metadata'] = [];
        $this->deliver('customer.subscription.created', $own)->assertOk();
        $this->assertNull($link->fresh()->reason);

        // A second live subscription carrying this link's id.
        $this->deliver('customer.subscription.created', $this->stripeSub('sub_second', 'active', $link->id))->assertOk();

        $this->assertSame('two_subscriptions', $link->fresh()->reason);
        $this->assertSame(PayLink::CLAIMED, $link->fresh()->status);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => $message === 'Pay link has two paid subscriptions.'
            && $context === ['pay_link' => $link->id])->once();
    }

    public function test_the_price_check_asks_stripe_itself_and_changes_nothing(): void
    {
        [$monthly] = $this->payLink();
        [$yearly] = $this->payLink(['billing_cycle' => 'yearly']);
        $yearlyCents = $this->expectedCents($yearly);
        $this->assertSame(700, $this->expectedCents($monthly), 'the offer\'s 30% off the 10 dollars');
        $price = fn (string $id, int $cents, string $interval): array => [
            'id' => $id, 'object' => 'price', 'active' => true, 'currency' => 'usd', 'unit_amount' => $cents,
            'recurring' => ['interval' => $interval, 'interval_count' => 1],
        ];
        $this->stripe->answer('get', '/v1/prices/price_pro_m', $price('price_pro_m', 1000, 'month'));
        $this->stripe->answer('get', '/v1/prices/price_pro_y', $price('price_pro_y', $yearlyCents, 'year'));
        $this->stripe->answer('get', '/v1/coupons/listen_pro_discount_30_forever', ['id' => 'listen_pro_discount_30_forever', 'object' => 'coupon', 'valid' => true, 'percent_off' => 30]);

        $this->artisan('pay-links:check-prices')
            ->expectsOutputToContain('Every plan and billing matches.')
            ->assertSuccessful();
        // Read from Stripe, though the checkout's copy of the prices is warm.
        $this->assertTrue($this->stripe->sent('get', '/v1/prices/price_pro_m'));
        $this->assertTrue($this->stripe->sent('get', '/v1/prices/price_pro_y'));

        // Stripe's monthly price drifted from the plan's: found before any customer meets it.
        $this->stripe->answer('get', '/v1/prices/price_pro_m', $price('price_pro_m', 1200, 'month'));
        $this->artisan('pay-links:check-prices')
            ->expectsOutputToContain('DIFFERENT')
            ->assertFailed();

        foreach ($this->stripe->requests as $request) {
            $this->assertSame('get', $request['method'], 'only reads: '.$request['path']);
        }
        $this->assertSame(PayLink::OPEN, $monthly->fresh()->status);
    }

    // ---------------------------------------------------------------------------------------------

    /**
     * A link being paid by the browser 'a': its customer and subscription made, Pay pressed.
     *
     * @param  array<string, mixed>  $attrs
     * @return array{0: PayLink, 1: string}
     */
    private function paying(array $attrs = []): array
    {
        return $this->payLink(array_merge([
            'status' => PayLink::PAYING, 'email' => 'ali@example.com', 'session_hash' => $this->browser(),
            'bound_at' => now(), 'touched_at' => now(), 'attempts' => 1,
            'stripe_customer_id' => 'cus_pl', 'stripe_subscription_id' => 'sub_pl', 'stripe_payment_method_id' => 'pm_card_x',
            'amount_cents' => 700, 'currency' => 'USD',
            'capture' => ['ip' => $this->visitorIp],
        ], $attrs));
    }

    /**
     * Another Pay press on a link whose earlier attempt was let go: its customer is read, the card
     * attached again, and the new subscription's payment asks for the bank's check.
     */
    private function pressNeedsActionAgain(PayLink $link, string $sub, string $pi): void
    {
        $this->stripe->queue('get', '/v1/subscriptions', $this->stripeList([]));
        $this->stripe->answer('get', '/v1/payment_methods/pm_card_x', $this->stripeCard('pm_card_x'));
        $this->stripe->answer('post', '/v1/customers/cus_pl', ['id' => 'cus_pl', 'object' => 'customer']);
        $this->stripe->answer('post', '/v1/payment_methods/pm_card_x/attach', $this->stripeCard('pm_card_x', 'cus_pl'));
        $this->stripe->answer('post', '/v1/subscriptions', $this->stripeSub($sub, 'incomplete', $link->id, $pi));
        $this->stripe->queue('get', '/v1/payment_intents/'.$pi, $this->stripeIntent($pi, 'requires_confirmation'));
        $this->stripe->answer('post', '/v1/payment_intents/'.$pi.'/confirm', $this->stripeIntent($pi, 'requires_action'));
    }

    /** @param  array<string, mixed>  $object */
    private function deliver(string $type, array $object): TestResponse
    {
        $this->events++;

        return $this->postJson('/api/stripe/webhook', ['id' => 'evt_backstop_'.$this->events, 'type' => $type, 'data' => ['object' => $object]]);
    }

    /** @return list<string> the subjects of the emails sent since the last look */
    private function sentSubjects(): array
    {
        $transport = app('mailer')->getSymfonyTransport();
        $subjects = $transport->messages()->map(fn ($sent): string => (string) $sent->getOriginalMessage()->getSubject())->values()->all();
        $transport->flush();

        return $subjects;
    }
}
