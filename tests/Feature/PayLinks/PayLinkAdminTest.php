<?php

namespace Tests\Feature\PayLinks;

use App\Filament\Resources\PayLinkResource\Pages\ListPayLinks;
use App\Models\PayLink;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\PayLinkFixtures;
use Tests\TestCase;

/**
 * Billing → Pay links (App\Filament\Resources\PayLinkResource): read only, the payments no
 * account could be made for under "Needs the team" with what the team needs for the refund,
 * and never the link's token, the payer's capture or the password check.
 */
class PayLinkAdminTest extends TestCase
{
    use PayLinkFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPayLinks();
    }

    protected function tearDown(): void
    {
        $this->tearDownPayLinks();

        parent::tearDown();
    }

    public function test_the_pay_links_list_opens_and_shows_payments_without_an_account(): void
    {
        $member = User::factory()->create(['email' => 'owner@example.com']);
        [$unclaimed, $token] = $this->payLink([
            'status' => PayLink::UNCLAIMED, 'reason' => 'email_taken', 'renewals' => 3, 'email' => 'taken@example.com',
            'stripe_customer_id' => 'cus_unclaimed', 'stripe_subscription_id' => 'sub_unclaimed', 'stripe_payment_method_id' => 'pm_unclaimed',
            'amount_cents' => 700, 'currency' => 'USD', 'attempts' => 1, 'paid_at' => now()->subDays(2),
            'capture' => ['ip' => '198.51.100.99', 'user_agent' => 'Captured-Agent/1.0'],
            'session_hash' => str_repeat('a', 64), 'password_check' => str_repeat('b', 64),
        ]);
        [$mismatch] = $this->payLink([
            'status' => PayLink::CLAIMED, 'reason' => 'mismatch', 'user_id' => $member->id, 'created_account' => true,
            'email' => 'owner@example.com', 'stripe_customer_id' => 'cus_mismatch', 'stripe_subscription_id' => 'sub_mismatch',
            'paid_at' => now()->subDay(), 'claimed_at' => now()->subDay(), 'claimed_via' => 'sweep',
        ]);
        [$claimed] = $this->payLink([
            'status' => PayLink::CLAIMED, 'user_id' => $member->id, 'created_account' => true, 'email' => 'owner@example.com',
            'stripe_customer_id' => 'cus_fine', 'stripe_subscription_id' => 'sub_fine', 'claimed_via' => 'browser',
            'paid_at' => now()->subHour(), 'claimed_at' => now()->subHour(),
        ]);
        [$open] = $this->payLink();
        // Paid, and Stripe no longer shows a paid subscription for it.
        [$notFound] = $this->payLink([
            'status' => PayLink::PAID, 'reason' => 'paid_not_found', 'email' => 'lost@example.com',
            'stripe_customer_id' => 'cus_lost', 'stripe_subscription_id' => 'sub_lost', 'paid_at' => now()->subDay(),
        ]);
        $this->stripe->answer('get', '/v1/subscriptions/sub_lost', $this->stripeSub('sub_lost', 'canceled', $notFound->id, 'pi_lost', 'price_pro_m', 'void', 'cus_lost'));
        $this->stripe->answer('get', '/v1/subscriptions/sub_unclaimed', $this->stripeSub('sub_unclaimed', 'active', $unclaimed->id));
        $this->stripe->answer('get', '/v1/subscriptions/sub_mismatch', $this->stripeSub('sub_mismatch', 'active', $mismatch->id));

        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $list = Livewire::test(ListPayLinks::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$unclaimed, $mismatch, $claimed, $open, $notFound])
            ->filterTable('needs_team')
            ->assertCanSeeTableRecords([$unclaimed, $mismatch, $notFound])
            ->assertTableColumnStateSet('stripe_status', 'canceled', $notFound)
            ->assertCanNotSeeTableRecords([$claimed, $open])
            ->assertSee('Refund the payment and cancel the subscription in Stripe by hand')
            ->assertTableColumnFormattedStateSet('status', 'Paid, no account', $unclaimed)
            ->assertTableColumnStateSet('reason', 'email_taken', $unclaimed)
            ->assertTableColumnStateSet('renewals', 3, $unclaimed)
            ->assertTableColumnStateSet('stripe_status', 'active', $unclaimed)
            ->assertTableColumnStateSet('reason', 'mismatch', $mismatch)
            ->assertTableColumnFormattedStateSet('amount_cents', '$7.00', $unclaimed)
            ->assertSee('taken@example.com');

        $html = $list->html();
        $this->assertStringNotContainsString($token, $html, 'never the token');
        $this->assertStringNotContainsString((string) DB::table('pay_links')->where('id', $unclaimed->id)->value('token_encrypted'), $html);
        $this->assertStringNotContainsString('198.51.100.99', $html, 'never the capture');
        $this->assertStringNotContainsString('Captured-Agent', $html);
        $this->assertStringNotContainsString(str_repeat('a', 64), $html, 'never the session hash');
        $this->assertStringNotContainsString(str_repeat('b', 64), $html, 'never the password check');

        // Stripe is asked only about the rows the team must act on, and only once in 10 minutes.
        $this->assertEqualsCanonicalizing(['get /v1/subscriptions/sub_unclaimed', 'get /v1/subscriptions/sub_mismatch', 'get /v1/subscriptions/sub_lost'], array_values(array_unique($this->stripe->paths())));
        $asked = count($this->stripe->requests);
        Livewire::test(ListPayLinks::class)->assertOk()->filterTable('needs_team')->assertTableColumnStateSet('stripe_status', 'active', $unclaimed);
        $this->assertCount($asked, $this->stripe->requests);

        // Nothing can be made or changed here.
        $this->assertFalse(\App\Filament\Resources\PayLinkResource::canCreate());
        $this->assertFalse(\App\Filament\Resources\PayLinkResource::canEdit($unclaimed));
        $this->assertFalse(\App\Filament\Resources\PayLinkResource::canDelete($unclaimed));
    }

    public function test_stripe_not_answering_shows_a_dash(): void
    {
        [$unclaimed] = $this->payLink(['status' => PayLink::UNCLAIMED, 'reason' => 'create_failed', 'stripe_subscription_id' => 'sub_gone', 'paid_at' => now()]);
        $this->stripe->unreachable = true;

        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListPayLinks::class)
            ->assertOk()
            ->assertTableColumnStateSet('stripe_status', '—', $unclaimed);
    }

    public function test_only_admins_open_it(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]))->get('/admin/pay-links')->assertOk()->assertSee('Pay links');
        $this->actingAs(User::factory()->create(['is_admin' => false]))->get('/admin/pay-links')->assertForbidden();
    }
}
