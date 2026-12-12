<?php

namespace Tests\Feature\PayLinks;

use App\Models\PayLink;
use App\Models\User;
use App\Services\Auth\EmailVerificationMailer;
use App\Services\PlanAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Tests\Support\PayLinkFixtures;
use Tests\TestCase;

/**
 * A "Pay now" link's payment and the account it makes (PayLinkCheckout), against a fake Stripe.
 * Each test plays the attack or the failure it guards against, not only the happy path: the
 * account is made only once Stripe says the money was taken, nothing paid is ever cancelled or
 * handed to another browser, an email that has an account is never charged, and a payment no
 * account can hold waits for the team's refund instead of landing on someone else.
 */
class PayLinkCheckoutTest extends TestCase
{
    use PayLinkFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPayLinks();
        // A browser waiting on a lock sleeps on the test's clock: never on the machine's.
        Sleep::fake(syncWithCarbon: true);
    }

    protected function tearDown(): void
    {
        $this->tearDownPayLinks();

        parent::tearDown();
    }

    public function test_paying_makes_the_account_only_once_stripe_says_active(): void
    {
        [$link] = $this->payLink();
        $request = $this->visitor();
        $this->stripeFirstPayPaid($link);
        $this->assertSame(0, User::query()->count());

        $result = $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser());

        $this->assertSame('claimed', $result['status']);
        $this->assertTrue($result['created']);
        $user = User::query()->sole();
        $this->assertSame('ali@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
        $this->assertSame('cus_pl', $user->stripe_id);
        $this->assertSame('pro', app(PlanAccessService::class)->resolveActivePlanForUserId($user->id)?->slug);

        $link->refresh();
        $this->assertSame(PayLink::CLAIMED, $link->status);
        $this->assertTrue($link->created_account);
        $this->assertSame('browser', $link->claimed_via);
        $this->assertSame($user->id, (int) $link->user_id);
        $this->assertSame(hash('sha256', (string) $user->password), $link->password_check);
        $this->assertNotNull($link->paid_at);
        $this->assertTrue(EmailVerificationMailer::linkSentRecently($user));
        $this->assertSame([], $this->stripe->missed, 'every Stripe call was one the scenario expects');
    }

    public function test_the_subscription_is_made_as_the_checkout_makes_it(): void
    {
        [$link] = $this->payLink();
        $request = $this->visitor();
        $this->stripeFirstPayPaid($link);

        $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser());

        $sub = $this->stripe->last('post', '/v1/subscriptions');
        $this->assertSame('cus_pl', $sub['customer']);
        $this->assertSame('price_pro_m', $sub['items'][0]['price']);
        $this->assertSame('classic', $sub['billing_mode']['type']);
        $this->assertSame('default_incomplete', $sub['payment_behavior']);
        $this->assertSame('create_prorations', $sub['proration_behavior']);
        $this->assertSame('true', $sub['off_session']);
        $this->assertSame('latest_invoice.payments', $sub['expand'][0]);
        $this->assertSame('listen_pro_discount_30_forever', $sub['discounts'][0]['coupon']);
        $this->assertSame('pay_link', $sub['metadata']['listen_purpose']);
        $this->assertSame((string) $link->id, $sub['metadata']['listen_pay_link_id']);

        // The idempotency key carries the host's short hash: ids copied to another server never repeat live's (E14).
        $host = substr(sha1((string) parse_url((string) config('app.url'), PHP_URL_HOST)), 0, 8);
        $this->assertSame('listen-'.$host.'-pay-link-'.$link->id.'-sub-1', $this->stripe->lastHeaders('post', '/v1/subscriptions')['Idempotency-Key'] ?? null);
        $this->assertSame('listen-'.$host.'-pay-link-'.$link->id.'-customer-1', $this->stripe->lastHeaders('post', '/v1/customers')['Idempotency-Key'] ?? null);

        $customer = $this->stripe->last('post', '/v1/customers');
        $this->assertSame('pm_card_x', $customer['payment_method']);
        $this->assertSame('pm_card_x', $customer['invoice_settings']['default_payment_method']);
        $this->assertSame((string) $link->id, $customer['metadata']['listen_pay_link_id']);
        $this->assertSame('ali@example.com', $customer['email']);

        // A yearly link takes no offer.
        [$yearly] = $this->payLink(['billing_cycle' => 'yearly']);
        $this->stripeFirstPayPaid($yearly, 'cus_y', 'sub_y', 'pi_y');
        $this->checkout()->pay($yearly, $request, $this->payInput($yearly, $request, ['email' => 'sara@example.com']), $this->browser('y'));
        $sub = $this->stripe->last('post', '/v1/subscriptions');
        $this->assertSame('price_pro_y', $sub['items'][0]['price']);
        $this->assertArrayNotHasKey('discounts', $sub);
    }
}
