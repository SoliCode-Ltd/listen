<?php

namespace Tests\Feature;

use App\Filament\Resources\CancelOfferResource\Pages\ListCancelOffers;
use App\Filament\Widgets\CancelOfferStats;
use App\Models\BillingSubscription;
use App\Models\CancelOffer;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\Subscription;
use App\Models\SubscriptionCancellation;
use App\Models\User;
use App\Services\Billing\UnpaidRenewalOffers;
use App\Services\BillingLifecycleService;
use App\Services\BillingSyncService;
use App\Services\PlanAccessService;
use App\Services\Referral\ReferralQualificationService;
use App\Support\FreeAllowance;
use Filament\Facades\Filament;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

/**
 * The offer a member sees when they press "Cancel subscription" while a renewal is unpaid in
 * its grace days (UnpaidRenewalOffers): 30% off what they owe, paid now, to keep the plan.
 * Who sees it, what taking it does at Stripe, a card declined again, and cancelling anyway.
 */
class UnpaidRenewalOfferTest extends TestCase
{
    use RefreshDatabase;

    private Plan $creator;

    private UnpaidOfferStripeFake $stripe;

    /** @var list<object> the invoices the plan was settled with, as Stripe's "invoice paid" does */
    private array $recovered = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:00', 'UTC'));

        config([
            'services.stripe.key' => 'pk_test_fake',
            'services.stripe.secret' => 'sk_test_fake',
            'cashier.key' => 'pk_test_fake',
            'cashier.secret' => 'sk_test_fake',
        ]);
        SiteSetting::set('pricing_forced_country_code', 'US', 'billing');

        Plan::create([
            'slug' => 'free', 'name' => 'Free', 'price_cents' => 0, 'monthly_chars' => 10000,
            'monthly_minutes' => 10, 'monthly_requests' => 60, 'max_chars_per_request' => 1200, 'is_active' => true,
        ]);
        $this->creator = Plan::create([
            'slug' => 'creator', 'name' => 'Creator', 'name_ar' => 'مُبدع', 'price_cents' => 2200, 'monthly_chars' => 270000,
            'monthly_minutes' => 300, 'monthly_requests' => 3000, 'max_chars_per_request' => 5000, 'is_active' => true,
            'stripe_price_monthly' => 'price_creator_m', 'stripe_price_yearly' => 'price_creator_y',
        ]);

        $referrals = Mockery::mock(ReferralQualificationService::class);
        $referrals->shouldReceive('evaluate')->andReturnNull();
        $referrals->shouldReceive('isFirstPaidPlanTransition')->andReturnFalse();
        $this->app->instance(ReferralQualificationService::class, $referrals);

        // The billing sync and the plan's settling are tested on their own (RenewalGraceTest):
        // here, only that they are asked to, with the invoice Stripe says is paid.
        $this->mock(BillingSyncService::class)->shouldIgnoreMissing();
        $this->partialMock(BillingLifecycleService::class, function ($mock): void {
            $mock->shouldReceive('handlePaymentRecovered')->andReturnUsing(function (object $invoice): void {
                $this->recovered[] = $invoice;
            });
            $mock->shouldReceive('cancelDuringGrace')->andReturnTrue();
        });

        $this->stripe = new UnpaidOfferStripeFake(
            Carbon::parse('2026-11-30 08:00:00', 'UTC')->getTimestamp(),
            Carbon::parse('2026-12-30 08:00:00', 'UTC')->getTimestamp(),
        );
        ApiRequestor::setHttpClient($this->stripe);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        Carbon::setTestNow();
        app()->setLocale('en');
        Mockery::close();

        parent::tearDown();
    }

    // ── Who sees the offer ───────────────────────────────────────────────────

    public function test_a_member_whose_renewal_did_not_go_through_sees_30_percent_off_what_they_owe(): void
    {
        // The free plan is the demo only: what the plan gives goes the day they cancel.
        SiteSetting::set(FreeAllowance::NEW_MEMBERS_KEY, '0', 'billing');
        $member = $this->member();

        $this->page($member)->assertOk()
            ->assertSeeInOrder(['Keep your Creator plan', '<s><bdi>$22.00</bdi></s><strong><bdi>$15.40</bdi></strong>'], false)
            ->assertSee("Your last payment didn't go through. Pay 30% less for this month and keep your plan.")
            ->assertDontSee('from next month')
            // Cancelling ends the plan today, not on a renewal date.
            ->assertSeeInOrder(['Creator', 'If you cancel', 'Voice minutes', '300 min'])
            ->assertSee('Ends today')
            ->assertDontSee('Lost on')
            ->assertSee("Pay \u{2066}\$15.40\u{2069} and keep my plan", false)
            ->assertSee('data-url="'.route('billing.cancel-offer.pay').'"', false)
            ->assertSee('Cancel anyway')
            ->assertSee('id="cancelForm" data-cx-step="reason" hidden', false);

        // Looking changes nothing at Stripe and records nothing.
        $this->assertSame([], $this->stripe->writes());
        $this->assertSame(0, CancelOffer::query()->count());
    }

    public function test_the_offer_reads_right_in_arabic(): void
    {
        app()->setLocale('ar');
        SiteSetting::set(FreeAllowance::NEW_MEMBERS_KEY, '0', 'billing');

        $this->page($this->member())->assertOk()
            ->assertSee('احتفظ بخطة مُبدع')
            ->assertSee('لم تنجح دفعتك الأخيرة. ادفع أقل بـ30% لهذا الشهر واحتفظ بخطتك.')
            ->assertSee('تنتهي اليوم')
            ->assertSee('واحتفظ بخطتي')
            ->assertSee('إلغاء على أي حال');
    }

    #[DataProvider('membersWithoutTheOffer')]
    public function test_other_members_get_the_dialog_as_it_always_was(array $invoice, array $subscription = [], array $plan = []): void
    {
        $member = $this->member($invoice, $subscription, $plan);

        $this->assertNull(app(UnpaidRenewalOffers::class)->termsFor($member));
        $this->pay($member)->assertStatus(409)->assertJson(['ok' => false, 'gone' => true]);
        $this->assertSame([], $this->stripe->writes());
        $this->assertSame(0, CancelOffer::query()->count());
    }

    public static function membersWithoutTheOffer(): array
    {
        return [
            'a first payment, never a renewal' => [['billing_reason' => 'subscription_create']],
            'a plan change, not a renewal' => [['billing_reason' => 'subscription_update']],
            'something already credited on it by hand' => [['credited' => 500]],
            'a discount on the invoice' => [['discounts' => ['di_1']]],
            'a welcome offer on the renewal' => [self::STANDING_RENEWAL, ['unit_amount' => 3143, 'discounts' => [
                self::discount('di_standing', ['id' => 'listen_creator_discount_30_m3', 'duration' => 'repeating', 'duration_in_months' => 3]),
            ]]],
            'a standing offer held, but not on this renewal' => [[], ['discounts' => [self::discount('di_standing')]]],
            'another discount beside the standing offer on the renewal' => [
                ['discounts' => ['di_standing', 'di_other'], 'total_discount_amounts' => [['amount' => 943, 'discount' => 'di_standing'], ['amount' => 100, 'discount' => 'di_other']], 'total' => 2100, 'amount_due' => 2100] + self::STANDING_RENEWAL,
                ['unit_amount' => 3143, 'discounts' => [self::discount('di_standing')]],
            ],
            'the invoice no longer open' => [['status' => 'void']],
            'more than the plan on the invoice' => [['lines' => 2]],
            'tax on the invoice' => [['total' => 2640, 'amount_due' => 2640, 'total_taxes' => [['amount' => 440]]]],
            'an account balance applied to it' => [['starting_balance' => -500, 'amount_due' => 1700]],
            'yearly billing' => [[], ['interval' => 'year', 'unit_amount' => 13200]],
            'already set to end' => [[], ['cancel_at_period_end' => true]],
            'Stripe says it is paid already' => [[], ['status' => 'active']],
            'the grace days are over' => [[], [], ['billing_grace_ends_at' => '2026-12-01 08:00:00']],
            'no grace (a plan paid by hand)' => [[], [], ['billing_payment_state' => 'manual_override']],
        ];
    }

    public function test_once_a_year_with_the_offer_before_a_renewal(): void
    {
        $member = $this->member();
        CancelOffer::query()->create([
            'user_id' => $member->id, 'plan_name' => 'Creator', 'stripe_subscription_id' => 'sub_up', 'percent' => 30,
            'price_cents' => 2200, 'off_cents' => 660, 'currency' => 'usd', 'shown_at' => now()->subMonths(3),
            'accepted_at' => now()->subMonths(3),
        ]);

        $this->assertNull(app(UnpaidRenewalOffers::class)->termsFor($member));
        $this->page($member)->assertOk()->assertDontSee('id="cancelOfferTitle"', false);
    }

    public function test_staging_never_offers_it_or_asks_stripe(): void
    {
        config(['listen.live_actions' => false]);
        $member = $this->member();

        $this->assertNull(app(UnpaidRenewalOffers::class)->termsFor($member));
        $this->shown($member)->assertOk();
        $this->pay($member)->assertStatus(409);
        $this->assertSame([], $this->stripe->writes());
        $this->assertFalse($this->stripe->sent('get', '/v1/subscriptions/sub_up'));
        $this->assertSame(0, CancelOffer::query()->count());
    }

    public function test_before_its_migration_is_run_nothing_changes(): void
    {
        // The day it is deployed: the code is on the server before the new columns are.
        $member = $this->member();
        (require database_path('migrations/2026_12_23_090000_add_unpaid_renewal_offers.php'))->down();
        $this->assertFalse(CancelOffer::kindsReady());

        $this->page($member)->assertOk()
            ->assertDontSee('id="cancelOfferTitle"', false)
            ->assertSee('id="cancelForm" data-cx-step="reason">', false);
        $this->shown($member)->assertOk();
        $this->pay($member)->assertStatus(409);
        $this->cancel($member, ['reason' => 'price'])->assertOk()->assertJsonPath('ended', true);
        $this->assertSame([], $this->stripe->writes());
        $this->assertSame(0, CancelOffer::query()->count());

        // The admin page and its numbers open as before.
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ListCancelOffers::class)->assertOk();
        Livewire::test(CancelOfferStats::class)->assertSee('Saw the offer, last 90 days')->assertDontSee('Renewal unpaid');
    }

    // ── Taking it ────────────────────────────────────────────────────────────

    public function test_paying_lowers_the_renewal_by_30_percent_charges_it_and_keeps_the_plan(): void
    {
        $member = $this->member();
        $this->shown($member)->assertOk();

        $this->pay($member)->assertOk()->assertJson([
            'ok' => true,
            'paid' => true,
            'message' => "We took \u{2066}\$15.40\u{2069} and your Creator plan is on again. Your next payment is \u{2066}\$22.00\u{2069} on 30 Dec 2026.",
        ]);

        // The renewal is lowered by a credit note on its one line, sent to no one, once.
        $note = $this->stripe->last('post', '/v1/credit_notes');
        $this->assertSame('in_up', $note['invoice']);
        $this->assertSame([['type' => 'invoice_line_item', 'invoice_line_item' => 'il_up', 'amount' => 660]], $note['lines']);
        $this->assertSame('none', $note['email_type']);
        $this->assertSame('30% off this renewal, to keep the plan.', $note['memo']);
        $this->assertSame('listen-unpaid-offer-in_up', $this->stripe->idempotencyKeys['/v1/credit_notes'][0] ?? null);

        // Then paid with the card on file: $15.40, not $22.00.
        $this->assertTrue($this->stripe->sent('post', '/v1/invoices/in_up/pay'));
        $this->assertSame(1540, $this->stripe->invoice['amount_paid']);
        $this->assertCount(2, $this->stripe->writes(), 'Nothing else changes at Stripe: no coupon, no cancellation.');

        // The plan is settled as when Stripe says the invoice is paid, before the dialog says so.
        $this->assertCount(1, $this->recovered);
        $this->assertSame('paid', $this->recovered[0]->status);

        $offer = CancelOffer::query()->sole();
        $this->assertSame(CancelOffer::KIND_UNPAID, $offer->kind);
        $this->assertSame([30, 2200, 660, 'usd'], [$offer->percent, $offer->price_cents, $offer->off_cents, $offer->currency]);
        $this->assertSame(['in_up', 'cn_1'], [$offer->stripe_invoice_id, $offer->stripe_credit_note_id]);
        $this->assertNotNull($offer->accepted_at);
        $this->assertNotNull($offer->paid_at);
        $this->assertSame(CancelOffer::OUTCOME_ACCEPTED, $offer->outcome());
        $this->assertSame(0, SubscriptionCancellation::query()->count());

        // A second press, or another tab: nothing more.
        $this->pay($member)->assertStatus(409)->assertJsonPath('gone', true);
        $this->assertCount(2, $this->stripe->writes());
    }

    // ── A member who holds their plan's standing offer ("30% off every month") ──

    public function test_a_member_holding_the_plans_standing_offer_pays_30_percent_less_of_what_they_owe(): void
    {
        SiteSetting::set(FreeAllowance::NEW_MEMBERS_KEY, '0', 'billing');
        // The plan is $31.43 with 30% off for as long as they stay: the renewal asks for $22.00.
        $member = $this->member(self::STANDING_RENEWAL, ['unit_amount' => 3143, 'discounts' => [self::discount('di_standing')]]);

        $this->page($member)->assertOk()
            ->assertSeeInOrder(['Keep your Creator plan', '<s><bdi>$22.00</bdi></s><strong><bdi>$15.40</bdi></strong>'], false)
            ->assertSee("Pay \u{2066}\$15.40\u{2069} and keep my plan", false);

        $this->pay($member)->assertOk()->assertJson([
            'ok' => true,
            'paid' => true,
            // The next month at their own price: the standing offer is still theirs.
            'message' => "We took \u{2066}\$15.40\u{2069} and your Creator plan is on again. Your next payment is \u{2066}\$22.00\u{2069} on 30 Dec 2026.",
        ]);

        // A line of its own on the credit note: taken off the plan's line, Stripe would take
        // the renewal's 30% off the credit too, and the member would pay more than they were told.
        $note = $this->stripe->last('post', '/v1/credit_notes');
        $this->assertSame([['type' => 'custom_line_item', 'description' => '30% off this renewal, to keep the plan.', 'quantity' => 1, 'unit_amount' => 660]], $note['lines']);
        $this->assertSame(1540, $this->stripe->invoice['amount_paid']);
        $this->assertCount(2, $this->stripe->writes(), 'Nothing else changes at Stripe: their standing offer is not touched.');

        $offer = CancelOffer::query()->sole();
        $this->assertSame([30, 2200, 660, 'usd'], [$offer->percent, $offer->price_cents, $offer->off_cents, $offer->currency]);
        $this->assertNotNull($offer->paid_at);
    }

    public function test_a_standing_offer_holder_whose_card_is_declined_again_only_tries_again(): void
    {
        $member = $this->member(self::STANDING_RENEWAL, ['unit_amount' => 3143, 'discounts' => [self::discount('di_standing')]]);
        $this->stripe->card = 'decline';

        $this->pay($member)->assertStatus(402);
        $this->assertSame(1540, $this->stripe->invoice['amount_due']);

        // The renewal is lowered already: a second press makes no second credit note.
        $terms = app(UnpaidRenewalOffers::class)->termsFor($member);
        $this->assertTrue($terms['retry']);
        $this->assertSame([2200, 660, 1540], [$terms['due_cents'], $terms['off_cents'], $terms['pay_cents']]);
        $this->stripe->card = 'ok';
        $this->pay($member)->assertOk()->assertJsonPath('paid', true);
        $this->assertCount(1, $this->stripe->all('post', '/v1/credit_notes'));
        $this->assertSame(1540, $this->stripe->invoice['amount_paid']);
    }

    #[DataProvider('cardsThatDoNotPay')]
    public function test_a_card_declined_again_charges_nothing_and_a_second_press_only_tries_again(string $card): void
    {
        $member = $this->member();
        $this->stripe->card = $card;

        $this->pay($member)->assertStatus(402)->assertJson([
            'ok' => false,
            'declined' => true,
            'message' => 'Your card was declined again, so nothing was charged.',
            'pay_url' => 'https://invoice.stripe.com/i/acct_test/in_up',
        ]);

        // The lower amount stays on the invoice: its payment page and Stripe's retries ask for it.
        $this->assertSame(1540, $this->stripe->invoice['amount_due']);
        $this->assertSame(0, $this->stripe->invoice['amount_paid']);
        $this->assertSame([], $this->recovered);
        $offer = CancelOffer::query()->sole();
        $this->assertNotNull($offer->accepted_at);
        $this->assertNull($offer->paid_at);
        $this->assertSame(CancelOffer::OUTCOME_SEEN, $offer->outcome(), 'Not taken until it is paid.');

        // The page still offers it, at the same price, and the button now only tries the card.
        $terms = app(UnpaidRenewalOffers::class)->termsFor($member);
        $this->assertTrue($terms['retry']);
        $this->assertSame([2200, 660, 1540], [$terms['due_cents'], $terms['off_cents'], $terms['pay_cents']]);
        $this->page($member)->assertOk()->assertSee("Pay \u{2066}\$15.40\u{2069} and keep my plan", false);

        $this->stripe->card = 'ok';
        $this->pay($member)->assertOk()->assertJsonPath('paid', true);

        $this->assertCount(1, $this->stripe->all('post', '/v1/credit_notes'), 'The renewal is never lowered twice.');
        $this->assertSame(1540, $this->stripe->invoice['amount_paid']);
        $this->assertSame(CancelOffer::OUTCOME_ACCEPTED, CancelOffer::query()->sole()->outcome());
        $this->assertCount(1, $this->recovered);
    }

    public static function cardsThatDoNotPay(): array
    {
        return [
            'declined' => ['decline'],
            'the bank asks the member to confirm' => ['action'],
        ];
    }

    public function test_paid_later_on_the_invoice_page_counts_as_taken(): void
    {
        $member = $this->member();
        $this->stripe->card = 'decline';
        $this->pay($member)->assertStatus(402);

        // Stripe's "invoice paid" notice, after the member paid with another card.
        app(UnpaidRenewalOffers::class)->invoicePaid((object) ['id' => 'in_up']);

        $this->assertSame(CancelOffer::OUTCOME_ACCEPTED, CancelOffer::query()->sole()->outcome());
        // Another invoice paid says nothing about this offer.
        app(UnpaidRenewalOffers::class)->invoicePaid((object) ['id' => 'in_other']);
        $this->assertSame(1, CancelOffer::query()->whereNotNull('paid_at')->count());
    }

    public function test_stripe_refusing_the_credit_note_tells_the_member_and_charges_nothing(): void
    {
        $member = $this->member();
        $this->stripe->failCreditNote = true;

        $this->pay($member)->assertStatus(422)->assertJson([
            'ok' => false, 'message' => "We couldn't apply the discount. Please try again, or contact us.",
        ]);

        $this->assertFalse($this->stripe->sent('post', '/v1/invoices/in_up/pay'));
        $this->assertSame(0, CancelOffer::query()->whereNotNull('accepted_at')->count());
        $this->assertNotNull(app(UnpaidRenewalOffers::class)->termsFor($member), 'They can still take it once Stripe answers.');
    }

    public function test_a_credit_note_made_but_its_answer_lost_is_never_made_twice(): void
    {
        $member = $this->member();
        // Stripe lowers the invoice, but its answer never reaches the site.
        $this->stripe->loseCreditNoteAnswer = true;

        $this->pay($member)->assertStatus(422);
        $this->assertSame(1540, $this->stripe->invoice['amount_due']);
        $this->assertFalse($this->stripe->sent('post', '/v1/invoices/in_up/pay'));

        // The next press only charges the lower amount.
        $this->stripe->loseCreditNoteAnswer = false;
        $this->assertTrue(app(UnpaidRenewalOffers::class)->termsFor($member)['retry']);
        $this->pay($member)->assertOk()->assertJsonPath('paid', true);

        $this->assertCount(1, $this->stripe->all('post', '/v1/credit_notes'));
        $this->assertSame(1540, $this->stripe->invoice['amount_paid']);
        $offer = CancelOffer::query()->sole();
        $this->assertNotNull($offer->accepted_at);
        $this->assertSame(CancelOffer::OUTCOME_ACCEPTED, $offer->outcome());
    }

    // ── Cancelling anyway ────────────────────────────────────────────────────

    public function test_seeing_it_is_noted_once_and_cancelling_anyway_marks_it(): void
    {
        $member = $this->member();

        $this->shown($member)->assertOk();
        $this->shown($member)->assertOk();
        $offer = CancelOffer::query()->sole();
        $this->assertSame([CancelOffer::KIND_UNPAID, 'in_up'], [$offer->kind, $offer->stripe_invoice_id]);
        $this->assertSame(CancelOffer::OUTCOME_SEEN, $offer->outcome());
        $this->assertSame([], $this->stripe->writes());

        $this->cancel($member, ['reason' => 'price'])->assertOk()->assertJson(['ok' => true, 'ended' => true]);

        $cancellation = SubscriptionCancellation::query()->sole();
        $offer->refresh();
        $this->assertSame(CancelOffer::OUTCOME_DECLINED, $offer->outcome());
        $this->assertSame($cancellation->id, $offer->subscription_cancellation_id);
        $this->assertSame([], $this->stripe->all('post', '/v1/credit_notes'));
    }

    // ── Outside the site's own pages, and the admin ──────────────────────────

    public function test_the_apps_cannot_take_it(): void
    {
        $member = $this->member();

        $this->actingAs($member)->withHeader('User-Agent', 'Mozilla/5.0 (Linux; Android 14) ListenApp/1.0 (Android)')
            ->withoutMiddleware([ValidateCsrfToken::class])->postJson('/billing/cancel-offer/pay')
            ->assertStatus(403);
        $this->assertSame([], $this->stripe->writes());
    }

    public function test_the_admin_counts_the_unpaid_offers_apart(): void
    {
        $member = $this->member();
        $this->pay($member)->assertOk();
        CancelOffer::query()->create([
            'user_id' => User::factory()->create()->id, 'plan_name' => 'Creator', 'stripe_subscription_id' => 'sub_other',
            'percent' => 30, 'price_cents' => 2200, 'off_cents' => 660, 'currency' => 'usd', 'shown_at' => now()->subDay(),
            'declined_at' => now()->subDay(),
        ]);

        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListCancelOffers::class)->assertOk()
            ->assertCanSeeTableRecords(CancelOffer::query()->get())
            ->assertSee('Renewal unpaid')
            ->assertSee('Before the renewal')
            ->filterTable('outcome', CancelOffer::OUTCOME_ACCEPTED)
            ->assertCanSeeTableRecords(CancelOffer::query()->unpaidOffers()->get())
            ->assertCanNotSeeTableRecords(CancelOffer::query()->renewalOffers()->get());

        // The offer before a renewal: one seen, nobody took it. The unpaid one: seen and paid.
        Livewire::test(CancelOfferStats::class)
            ->assertSeeInOrder(['Saw the offer, last 90 days', '1', 'Took the offer', '0'])
            ->assertSee('Renewal unpaid: saw the offer, last 90 days')
            ->assertSeeInOrder(['Renewal unpaid: paid and kept the plan', '1', '100% of those who saw it']);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * A member paying for Creator by card whose renewal on 30 Nov did not go through: in the
     * grace days, with the plan still on.
     *
     * @param  array<string, mixed>  $invoice  what Stripe says of the renewal's invoice
     * @param  array<string, mixed>  $subscription  what Stripe says of the subscription
     * @param  array<string, mixed>  $plan  our own copy of the plan
     */
    /** The renewal of a $31.43 plan for a member holding its standing 30% offer: $22.00 is owed. */
    private const STANDING_RENEWAL = [
        'line_amount' => 3143, 'total' => 2200, 'amount_due' => 2200, 'discounts' => ['di_standing'],
        'total_discount_amounts' => [['amount' => 943, 'discount' => 'di_standing']],
    ];

    /**
     * A discount on the subscription, as Stripe sends it expanded: by default the plan's standing
     * offer (its own coupon, 30% off for as long as the member stays subscribed).
     */
    private static function discount(string $id, array $coupon = []): array
    {
        return [
            'id' => $id, 'object' => 'discount', 'end' => null,
            'source' => ['type' => 'coupon', 'coupon' => $coupon + [
                'id' => 'listen_creator_discount_30_forever', 'object' => 'coupon', 'percent_off' => 30, 'amount_off' => null,
                'duration' => 'forever', 'metadata' => ['listen_plan_id' => '2', 'listen_plan_slug' => 'creator'],
            ]],
        ];
    }

    private function member(array $invoice = [], array $subscription = [], array $plan = []): User
    {
        $user = User::factory()->create();
        $user->forceFill(['stripe_id' => 'cus_up'])->save();
        app(PlanAccessService::class)->assignPlan($user, $this->creator, 'active',
            Carbon::parse('2026-11-30 08:00:00', 'UTC'), Carbon::parse('2026-10-30 08:00:00', 'UTC'));
        Subscription::query()->where('user_id', $user->id)->update($plan + [
            'billing_payment_state' => 'past_due',
            'billing_grace_ends_at' => Carbon::parse('2026-12-07 08:00:00', 'UTC'),
        ]);

        $this->stripe->invoice = $invoice + $this->stripe->invoice;
        $this->stripe->subscription = $subscription + $this->stripe->subscription;
        $row = BillingSubscription::query()->create([
            'user_id' => $user->id, 'type' => 'default', 'stripe_id' => 'sub_up', 'stripe_status' => 'past_due',
            'stripe_price' => 'price_creator_m', 'quantity' => 1,
        ]);
        $row->items()->create(['stripe_id' => 'si_up', 'stripe_product' => 'prod_creator', 'stripe_price' => 'price_creator_m', 'quantity' => 1]);

        return $user;
    }

    private function without(): array
    {
        return [
            ValidateCsrfToken::class,
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
        ];
    }

    private function page(User $user): TestResponse
    {
        return $this->actingAs($user)->getLocalizedRoute('manage-subscription.page');
    }

    private function pay(User $user): TestResponse
    {
        return $this->actingAs($user)->withoutMiddleware($this->without())->postJson($this->localizedRoute('billing.cancel-offer.pay'));
    }

    private function shown(User $user): TestResponse
    {
        return $this->actingAs($user)->withoutMiddleware($this->without())->postJson($this->localizedRoute('billing.cancel-offer.shown'));
    }

    private function cancel(User $user, array $answer): TestResponse
    {
        return $this->actingAs($user)->withoutMiddleware($this->without())->postJson($this->localizedRoute('billing.cancel'), $answer);
    }
}

/**
 * Stripe as far as the unpaid renewal's offer needs it, with state: a monthly subscription
 * behind on payment, its open renewal invoice, credit notes on it (once per idempotency key, as
 * Stripe keeps them), paying it with a card that pays, is declined, or needs the member to
 * confirm, and every request.
 */
class UnpaidOfferStripeFake implements ClientInterface
{
    /** @var list<array{method:string, path:string, params:array}> */
    public array $requests = [];

    /** @var array<string, list<string>> */
    public array $idempotencyKeys = [];

    public array $subscription = [
        'status' => 'past_due', 'interval' => 'month', 'unit_amount' => 2200, 'cancel_at_period_end' => false,
        'schedule' => null, 'discounts' => [], 'pause_collection' => null,
    ];

    public array $invoice = [
        'status' => 'open', 'billing_reason' => 'subscription_cycle', 'total' => 2200, 'credited' => 0,
        'amount_paid' => 0, 'amount_due' => 2200, 'discounts' => [], 'lines' => 1,
    ];

    /** 'ok', 'decline' or 'action' (the bank asks the member to confirm). */
    public string $card = 'ok';

    public bool $failCreditNote = false;

    /** The credit note is made, and then Stripe's answer is lost. */
    public bool $loseCreditNoteAnswer = false;

    /** @var array<string, array> the credit note made for each idempotency key */
    private array $creditNotes = [];

    public function __construct(private int $periodStart, private int $periodEnd) {}

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $method = strtolower($method);
        $path = (string) parse_url($absUrl, PHP_URL_PATH);
        $params = (array) $params;
        $this->requests[] = ['method' => $method, 'path' => $path, 'params' => $params];
        foreach ((array) $headers as $header) {
            if (stripos((string) $header, 'Idempotency-Key:') === 0) {
                $this->idempotencyKeys[$path][] = trim(substr((string) $header, 16));
            }
        }

        if ($path === '/v1/subscriptions/sub_up') {
            return $this->json($this->subscriptionObject());
        }
        if ($path === '/v1/subscriptions' && $method === 'get') {
            return $this->json(['object' => 'list', 'data' => [$this->subscriptionObject()], 'has_more' => false, 'url' => $path]);
        }
        if ($path === '/v1/credit_notes' && $method === 'post') {
            if ($this->failCreditNote) {
                return [json_encode(['error' => ['type' => 'api_error', 'message' => 'Try again later.']]), 500, []];
            }
            $key = end($this->idempotencyKeys[$path]) ?: uniqid();
            if (! isset($this->creditNotes[$key])) {
                $line = (array) ($params['lines'][0] ?? []);
                if (($line['type'] ?? '') === 'custom_line_item') {
                    $amount = (int) ($line['unit_amount'] ?? 0) * (int) ($line['quantity'] ?? 1);
                } else {
                    // As Stripe: a discount on the invoice comes off what is credited on its line too.
                    $gross = (int) ($this->invoice['line_amount'] ?? 2200);
                    $amount = (int) round((int) ($line['amount'] ?? 0) * (int) $this->invoice['total'] / max(1, $gross));
                }
                $this->invoice['credited'] += $amount;
                $this->invoice['amount_due'] -= $amount;
                $this->creditNotes[$key] = ['id' => 'cn_'.(count($this->creditNotes) + 1), 'object' => 'credit_note', 'amount' => $amount, 'invoice' => 'in_up'];
            }

            if ($this->loseCreditNoteAnswer) {
                return [json_encode(['error' => ['type' => 'api_error', 'message' => 'Connection lost.']]), 500, []];
            }

            return $this->json($this->creditNotes[$key]);
        }
        if ($path === '/v1/invoices/in_up/pay' && $method === 'post') {
            if ($this->card === 'decline') {
                return [json_encode(['error' => ['type' => 'card_error', 'code' => 'card_declined', 'message' => 'Your card was declined.']]), 402, []];
            }
            if ($this->card === 'action') {
                return [json_encode(['error' => ['type' => 'card_error', 'code' => 'invoice_payment_intent_requires_action',
                    'message' => 'This payment requires additional user action before it can be completed successfully.']]), 402, []];
            }
            $this->invoice['amount_paid'] = $this->invoice['amount_due'];
            $this->invoice['status'] = 'paid';

            return $this->json($this->invoiceObject());
        }
        if ($path === '/v1/invoices/in_up') {
            return $this->json($this->invoiceObject());
        }
        if ($path === '/v1/invoices/create_preview') {
            return $this->json(['object' => 'invoice', 'currency' => 'usd', 'subtotal' => 2200, 'total' => 2200, 'amount_due' => 2200,
                'period_end' => $this->periodEnd, 'total_discount_amounts' => [], 'lines' => ['object' => 'list', 'data' => []]]);
        }
        if (in_array($path, ['/v1/invoices', '/v1/customers/cus_up/payment_methods'], true) && $method === 'get') {
            return $this->json(['object' => 'list', 'data' => [], 'has_more' => false, 'url' => $path]);
        }
        if ($path === '/v1/customers/cus_up') {
            return $this->json(['id' => 'cus_up', 'object' => 'customer', 'invoice_settings' => ['default_payment_method' => null]]);
        }

        return $this->json(['id' => 'obj_fake', 'object' => 'unknown']);
    }

    /** The requests that would have changed something at Stripe. */
    public function writes(): array
    {
        return array_values(array_filter($this->requests, fn (array $request): bool => $request['method'] !== 'get'
            && $request['path'] !== '/v1/invoices/create_preview'));
    }

    public function sent(string $method, string $path): bool
    {
        return array_filter($this->requests, fn ($r) => $r['method'] === $method && $r['path'] === $path) !== [];
    }

    /** @return list<array> */
    public function all(string $method, string $path): array
    {
        return array_values(array_map(fn ($r) => $r['params'], array_filter($this->requests, fn ($r) => $r['method'] === $method && $r['path'] === $path)));
    }

    public function last(string $method, string $path): ?array
    {
        $all = $this->all($method, $path);

        return $all === [] ? null : end($all);
    }

    private function invoiceObject(): array
    {
        $i = $this->invoice;
        $lines = [];
        for ($n = 1; $n <= (int) $i['lines']; $n++) {
            $lines[] = ['id' => $n === 1 ? 'il_up' : 'il_up_'.$n, 'object' => 'line_item', 'amount' => (int) ($i['line_amount'] ?? 2200)];
        }

        return [
            'id' => 'in_up', 'object' => 'invoice', 'customer' => 'cus_up', 'subscription' => 'sub_up', 'currency' => 'usd',
            'status' => $i['status'], 'billing_reason' => $i['billing_reason'], 'collection_method' => 'charge_automatically',
            'total' => $i['total'], 'amount_due' => $i['amount_due'], 'amount_paid' => $i['amount_paid'],
            'pre_payment_credit_notes_amount' => $i['credited'], 'discounts' => $i['discounts'], 'total_discount_amounts' => $i['total_discount_amounts'] ?? [],
            'total_taxes' => $i['total_taxes'] ?? [], 'starting_balance' => $i['starting_balance'] ?? 0,
            'hosted_invoice_url' => 'https://invoice.stripe.com/i/acct_test/in_up',
            'lines' => ['object' => 'list', 'data' => $lines, 'has_more' => false],
        ];
    }

    private function subscriptionObject(): array
    {
        $s = $this->subscription;
        $ending = (bool) $s['cancel_at_period_end'];

        return [
            'id' => 'sub_up', 'object' => 'subscription', 'customer' => 'cus_up', 'status' => (string) $s['status'], 'currency' => 'usd',
            'cancel_at_period_end' => $ending, 'cancel_at' => $ending ? $this->periodEnd : null, 'ended_at' => null,
            'trial_end' => null, 'trial_start' => null,
            'schedule' => $s['schedule'], 'pause_collection' => $s['pause_collection'], 'discounts' => $s['discounts'],
            'default_payment_method' => null, 'latest_invoice' => $this->invoiceObject(), 'metadata' => [],
            'current_period_start' => $this->periodStart, 'current_period_end' => $this->periodEnd,
            'items' => ['object' => 'list', 'data' => [[
                'id' => 'si_up', 'object' => 'subscription_item', 'quantity' => 1,
                'current_period_start' => $this->periodStart, 'current_period_end' => $this->periodEnd,
                'price' => [
                    'id' => 'price_creator_m', 'object' => 'price', 'product' => 'prod_creator', 'currency' => 'usd',
                    'unit_amount' => (int) $s['unit_amount'],
                    'recurring' => ['interval' => (string) $s['interval'], 'interval_count' => 1],
                ],
            ]], 'has_more' => false],
        ];
    }

    private function json(array $body): array
    {
        return [json_encode($body), 200, []];
    }
}
