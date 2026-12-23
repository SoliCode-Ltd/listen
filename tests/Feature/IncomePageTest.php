<?php

namespace Tests\Feature;

use App\Filament\Pages\Income;
use App\Filament\Resources\PaymentResource\Pages\ListPayments;
use App\Models\Payment;
use App\Models\SiteSetting;
use App\Models\User;
use App\Support\Billing\MonthlyIncome;
use App\Support\Billing\StripeFeesByMonth;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/** Billing → Income: what members paid each month of a year, after refunds and Stripe's fees. */
class IncomePageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow('2026-12-10 12:00:00');
        // The rate the site uses for pound prices: 50 pounds to the dollar.
        SiteSetting::set('pricing_exchange_rate_EGP', '50', 'billing');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pay(?User $user, string $method, int $minor, string $currency, string $when, int $refunded = 0, ?string $reference = null): void
    {
        Payment::query()->create([
            'user_id' => $user?->id, 'reference' => $reference ?? 'ref_'.uniqid('', true), 'method' => $method,
            'amount_minor' => $minor, 'refunded_minor' => $refunded, 'currency' => $currency, 'paid_at' => $when,
        ]);
    }

    public function test_each_month_adds_card_and_hand_payments_after_refunds_in_dollars(): void
    {
        $member = User::factory()->create();
        $admin = User::factory()->create(['is_admin' => true]);
        $this->pay($member, Payment::METHOD_CARD, 900, 'usd', '2026-09-03 10:00:00');
        $this->pay($member, Payment::METHOD_CARD, 2200, 'usd', '2026-11-02 10:00:00');
        $this->pay($member, Payment::METHOD_APPLE_PAY, 900, 'usd', '2026-11-20 10:00:00', 300);
        $this->pay($member, Payment::METHOD_INSTAPAY, 50000, 'EGP', '2026-11-25 10:00:00');
        $this->pay($member, Payment::METHOD_VODAFONE_CASH, 25000, 'EGP', '2026-11-30 23:59:00');
        $this->pay($member, Payment::METHOD_GOOGLE_PAY, 400, 'usd', '2026-12-01 00:01:00');
        // An admin's own test payment is never counted.
        $this->pay($admin, Payment::METHOD_CARD, 99900, 'usd', '2026-11-10 10:00:00');

        $sheet = MonthlyIncome::sheet();
        $months = collect($sheet['months'])->keyBy('month');

        // Every month from the first payment to this one, newest first, the empty one included.
        $this->assertSame(['2026-12', '2026-11', '2026-10', '2026-09'], array_column($sheet['months'], 'month'));
        $this->assertTrue($months['2026-12']['current']);
        $this->assertSame(0, $months['2026-10']['payments']);

        $november = $months['2026-11'];
        $this->assertSame(4, $november['payments']);
        $this->assertSame(2, $november['card_count']);
        $this->assertSame(2, $november['by_hand_count']);
        $this->assertSame(['USD' => 2800], $november['card'], '22.00 + 9.00 less 3.00 refunded');
        $this->assertSame(['EGP' => 75000], $november['by_hand']);
        $this->assertSame(['USD' => 300], $november['refunded']);
        // $28.00 + EGP 750 at 50 to the dollar ($15.00).
        $this->assertSame(4300, $november['total_usd_minor']);
        $this->assertNull($november['change'], 'October had nothing, so there is no change to show');
        $this->assertNull($months['2026-12']['change'], 'December is not over: no comparison yet');
        $this->assertSame(-1.0, $months['2026-10']['change'], 'a whole month with nothing is compared');

        $this->assertSame(6, $sheet['totals']['payments']);
        $this->assertSame(900 + 4300 + 400, $sheet['totals']['total_usd_minor']);
        $this->assertSame(['EGP' => 50.0], $sheet['rates']);
        $this->assertSame([], $sheet['unconverted']);
        $this->assertSame('$28.00', MonthlyIncome::money($november['card']));
        $this->assertSame('EGP 750.00 + $1.00', MonthlyIncome::money(['USD' => 100, 'EGP' => 75000]));
        $this->assertSame('—', MonthlyIncome::money([]));
    }

    public function test_the_income_page_shows_the_year_and_downloads_it(): void
    {
        $member = User::factory()->create();
        $this->pay($member, Payment::METHOD_CARD, 101560, 'usd', '2026-11-15 10:00:00');
        $this->pay($member, Payment::METHOD_INSTAPAY, 176700, 'EGP', '2026-11-16 10:00:00');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->get('/admin/income')->assertOk()->assertSee('Income');
        Livewire::test(Income::class)->assertOk()
            ->assertSet('year', 2026)
            ->assertSee('2026 by month')
            ->assertSee('November')
            ->assertSee('$1,015.60')
            ->assertSee('EGP 1,767.00')
            // $1,015.60 + 1,767 / 50 = $35.34
            ->assertSee('$1,050.94')
            ->assertSee('EGP at 50 per dollar')
            ->assertSee('December')
            ->assertSee('so far')
            ->assertSee('Total 2026')
            ->assertSee('Best month: November');

        // The Payments page no longer carries the table or its download.
        Livewire::test(ListPayments::class)->assertOk()->assertDontSee('2026 by month')->assertActionDoesNotExist('downloadMonths');

        $csv = MonthlyIncome::csv();
        $lines = array_map('str_getcsv', array_filter(explode("\n", trim($csv))));
        $this->assertSame(['Month', 'Payments', 'Card and wallet payments', 'InstaPay and Vodafone Cash payments',
            'Card and wallets (EGP)', 'InstaPay and Vodafone Cash (EGP)', 'Refunded (EGP)', 'Stripe card fees (EGP)', "Stripe's own fees (EGP)",
            'Card and wallets (USD)', 'InstaPay and Vodafone Cash (USD)', 'Refunded (USD)', 'Stripe card fees (USD)', "Stripe's own fees (USD)",
            'Paid after refunds (USD)', 'Stripe fees (USD)', 'Net (USD)', 'Net change on the month before (%)'], $lines[0]);
        // Without Stripe set up here, no fee is known: the net is what was paid.
        $this->assertSame(['November 2026', '2', '1', '1', '0.00', '1767.00', '0.00', '0.00', '0.00', '1015.60', '0.00', '0.00', '0.00', '0.00', '1050.94', '0.00', '1050.94', ''], $lines[2]);
        $this->assertSame('December 2026 (so far)', $lines[1][0]);
        $this->assertSame('Total', $lines[3][0]);
        $this->assertSame('Total 2026', array_map('str_getcsv', explode("\n", trim(MonthlyIncome::csv(2026))))[3][0]);

        Livewire::test(Income::class)->callAction('downloadYear')->assertFileDownloaded('listen-income-2026.csv');
        Livewire::test(Income::class)->callAction('downloadAll')->assertFileDownloaded('listen-income-all-2026-12-10.csv');
    }

    /** A fake Stripe whose balance transactions list answers each month's window (created gte / lt) only. */
    private function stripeWithTransactions(array $transactions): FakeStripeHttpClient
    {
        $stripe = new class extends FakeStripeHttpClient
        {
            public array $transactions = [];

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                if (! $this->unreachable && str_ends_with((string) parse_url($absUrl, PHP_URL_PATH), '/v1/balance_transactions')) {
                    $created = (array) ($params['created'] ?? []);
                    $this->answer('get', '/v1/balance_transactions', ['object' => 'list', 'has_more' => false, 'url' => '/v1/balance_transactions',
                        'data' => array_values(array_filter($this->transactions, fn (array $t): bool => $t['created'] >= (int) ($created['gte'] ?? 0)
                            && $t['created'] < (int) ($created['lt'] ?? PHP_INT_MAX)))]);
                }

                return parent::request($method, $absUrl, $headers, $params, $hasFile, $apiMode, $maxNetworkRetries);
            }
        };
        $stripe->transactions = $transactions;
        ApiRequestor::setHttpClient($stripe);
        config(['cashier.secret' => 'sk_test_fake', 'cashier.key' => 'pk_test_fake']);

        return $stripe;
    }

    public function test_the_net_takes_off_stripes_fees_on_our_payments_and_its_own_fees_only(): void
    {
        $member = User::factory()->create();
        $admin = User::factory()->create(['is_admin' => true]);
        $this->pay($member, Payment::METHOD_CARD, 101560, 'usd', '2026-11-15 10:00:00', 0, 'charge:ch_ours');
        $this->pay($member, Payment::METHOD_APPLE_PAY, 900, 'usd', '2026-10-20 10:00:00', 300, 'charge:ch_refunded');
        $this->pay($member, Payment::METHOD_INSTAPAY, 176700, 'EGP', '2026-11-16 10:00:00');
        $this->pay($admin, Payment::METHOD_CARD, 5000, 'usd', '2026-11-17 10:00:00', 0, 'charge:ch_admin_test');
        $at = fn (string $when): int => Carbon::parse($when)->getTimestamp();
        $stripe = $this->stripeWithTransactions([
            ['id' => 'txn_1', 'object' => 'balance_transaction', 'type' => 'charge', 'currency' => 'usd', 'amount' => 101560, 'fee' => 6537, 'net' => 95023,
                'created' => $at('2026-11-15 10:00:00'), 'source' => 'ch_ours'],
            // Another business's charge on a shared account, and an admin's own test payment: neither fee is counted.
            ['id' => 'txn_2', 'object' => 'balance_transaction', 'type' => 'charge', 'currency' => 'usd', 'amount' => 50000, 'fee' => 1480, 'net' => 48520,
                'created' => $at('2026-11-18 10:00:00'), 'source' => 'ch_someone_else'],
            ['id' => 'txn_6', 'object' => 'balance_transaction', 'type' => 'charge', 'currency' => 'usd', 'amount' => 5000, 'fee' => 190, 'net' => 4810,
                'created' => $at('2026-11-17 10:00:00'), 'source' => 'ch_admin_test'],
            ['id' => 'txn_3', 'object' => 'balance_transaction', 'type' => 'stripe_fee', 'currency' => 'usd', 'amount' => -1593, 'fee' => 0, 'net' => -1593,
                'created' => $at('2026-11-30 10:00:00'), 'source' => null],
            ['id' => 'txn_4', 'object' => 'balance_transaction', 'type' => 'charge', 'currency' => 'usd', 'amount' => 900, 'fee' => 56, 'net' => 844,
                'created' => $at('2026-10-20 10:00:00'), 'source' => 'ch_refunded'],
            ['id' => 'txn_5', 'object' => 'balance_transaction', 'type' => 'refund', 'currency' => 'usd', 'amount' => -300, 'fee' => 0, 'net' => -300,
                'created' => $at('2026-10-21 10:00:00'), 'source' => 're_1'],
            // Stripe's own fee for 30 November, recorded on 1 December: December's.
            ['id' => 'txn_7', 'object' => 'balance_transaction', 'type' => 'stripe_fee', 'currency' => 'usd', 'amount' => -12, 'fee' => 0, 'net' => -12,
                'created' => $at('2026-12-01 01:00:00'), 'source' => null],
        ]);

        $sheet = MonthlyIncome::sheet();
        $months = collect($sheet['months'])->keyBy('month');
        $this->assertTrue($sheet['fees_known']);

        $november = $months['2026-11'];
        $this->assertSame(['USD' => 6537], $november['card_fees']);
        $this->assertSame(['USD' => 1593], $november['stripe_fees']);
        // $1,015.60 + EGP 1,767 at 50 ($35.34) = $1,050.94 paid; less $65.37 and $15.93 in fees.
        $this->assertSame(105094, $november['total_usd_minor']);
        $this->assertSame(8130, $november['fees_usd_minor']);
        $this->assertSame(96964, $november['net_usd_minor']);
        $this->assertSame(['USD' => 12], $months['2026-12']['stripe_fees']);

        $october = $months['2026-10'];
        $this->assertSame(['USD' => 56], $october['card_fees']);
        $this->assertSame(600 - 56, $october['net_usd_minor'], '$9.00 less $3.00 refunded less the $0.56 fee');
        $this->assertEqualsWithDelta(96964 / 544 - 1, $november['change'], 0.0001, 'the change is on the net');

        // Read one month at a time, without asking Stripe to expand anything.
        $reads = collect($stripe->requests)->where('path', '/v1/balance_transactions');
        $this->assertCount(3, $reads, 'October, November and December');
        $this->assertTrue($reads->every(fn (array $r): bool => ! isset($r['params']['expand']) && isset($r['params']['created']['gte'], $r['params']['created']['lt'])));

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $asked = count($stripe->requests);
        Livewire::test(Income::class)->assertOk()
            ->assertSee('$969.64')
            ->assertSee('−$81.30')
            ->assertSee("Card fees \$65.37 · Stripe's own \$15.93")
            ->assertSee('$1,050.94 paid');
        $this->assertSame($asked, count($stripe->requests), 'opening the page asks Stripe nothing while the fees are fresh');

        // Later, only the month still running is read again: ended months are kept for good.
        Carbon::setTestNow('2026-12-10 13:00:00');
        StripeFeesByMonth::refresh();
        $again = collect($stripe->requests)->where('path', '/v1/balance_transactions')->slice(3)->values();
        $this->assertCount(1, $again);
        $this->assertSame(Carbon::parse('2026-12-01 00:00:00')->getTimestamp(), (int) $again[0]['params']['created']['gte']);

        // Stripe unreachable: the last fees stay, and the page says so.
        Carbon::setTestNow('2026-12-10 14:00:00');
        $stripe->unreachable = true;
        $sheet = MonthlyIncome::sheet();
        $this->assertTrue($sheet['fees_known']);
        $this->assertSame(96964, collect($sheet['months'])->keyBy('month')['2026-11']['net_usd_minor']);
        Livewire::test(Income::class)->assertOk()->assertSee('Stripe could not be read just now');

        // Never read at all: the fees are unknown, the net is before them, and the page says so.
        StripeFeesByMonth::forget();
        $sheet = MonthlyIncome::sheet();
        $this->assertFalse($sheet['fees_known']);
        $this->assertSame(105094, collect($sheet['months'])->keyBy('month')['2026-11']['net_usd_minor']);
        Livewire::test(Income::class)->assertOk()->assertSee("Stripe's fees are missing for some months", false);
    }

    public function test_each_year_has_its_own_months_and_totals(): void
    {
        $member = User::factory()->create();
        foreach (['2025-11', '2025-12', '2026-01', '2026-03', '2026-11'] as $month) {
            $this->pay($member, Payment::METHOD_CARD, 900, 'usd', $month.'-10 10:00:00');
        }
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $sheet = MonthlyIncome::sheet();
        $this->assertSame([2026, 2025], MonthlyIncome::years($sheet));
        $year = MonthlyIncome::year($sheet, 2025);
        $this->assertSame(['2025-11', '2025-12'], array_column($year['months'], 'month'), 'January first, only that year');
        $this->assertSame(1800, $year['totals']['net_usd_minor']);
        $this->assertCount(12, MonthlyIncome::year($sheet, 2026)['months'], 'January to December 2026 (so far)');
        // January compares with December of the year before.
        $this->assertSame(0.0, MonthlyIncome::year($sheet, 2026)['months'][0]['change']);

        Livewire::test(Income::class)->assertOk()
            ->assertSet('year', 2026)
            ->assertSee('Total 2026')
            ->assertDontSee('Total 2025')
            ->assertSee('$27.00')
            ->set('year', 2025)
            ->assertSee('2025 by month')
            ->assertSee('Total 2025')
            ->assertSee('$18.00')
            ->assertDontSee('so far')
            // A year with no payments falls back to the newest one.
            ->set('year', 2019)
            ->assertSet('year', 2026);
    }

    public function test_with_no_payments_the_table_says_so(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->assertSame([], MonthlyIncome::sheet()['months']);
        Livewire::test(Income::class)->assertOk()->assertSee('No payments in 2026.');
    }
}
