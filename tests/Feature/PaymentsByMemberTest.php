<?php

namespace Tests\Feature;

use App\Filament\Resources\PaymentResource;
use App\Filament\Resources\PaymentResource\Pages\ListPayments;
use App\Filament\Resources\PaymentResource\Pages\MemberPayments;
use App\Filament\Resources\PaymentResource\Pages\ViewPayment;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Services\PlanAccessService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Admin → Billing → Payments: one row per member (how many times they paid and how much),
 * then every payment of the member, then a payment's own page.
 */
class PaymentsByMemberTest extends TestCase
{
    use RefreshDatabase;

    private Plan $starter;

    private int $references = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Plan::factory()->create(['slug' => 'free', 'name' => 'Free', 'price_cents' => 0, 'monthly_chars' => 10000]);
        $this->starter = Plan::factory()->create(['slug' => 'starter', 'name' => 'Starter', 'price_cents' => 900, 'monthly_chars' => 500000, 'monthly_requests' => 0]);

        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_each_member_has_one_row_with_how_many_times_they_paid_and_how_much(): void
    {
        $sara = User::factory()->create(['name' => 'Sara Repeat', 'email' => 'sara@example.test', 'country_code' => 'SA']);
        app(PlanAccessService::class)->assignPlan($sara, $this->starter);
        $this->pay($sara, 900, ['paid_at' => now()->subMonths(2), 'method' => Payment::METHOD_APPLE_PAY]);
        $this->pay($sara, 900, ['paid_at' => now()->subMonth()]);
        $last = $this->pay($sara, 2200, ['paid_at' => now()->subDay(), 'refunded_minor' => 500]);
        $omar = User::factory()->create(['name' => 'Omar Once', 'email' => 'omar@example.test']);
        $this->pay($omar, 99500, ['currency' => 'EGP', 'method' => Payment::METHOD_INSTAPAY, 'paid_at' => now()->subDays(3)]);
        $never = User::factory()->create(['name' => 'Never Paid']);

        Livewire::test(ListPayments::class)
            ->assertOk()
            // Newest payer first; who never paid has no row.
            ->assertCanSeeTableRecords([$sara, $omar], inOrder: true)
            ->assertCanNotSeeTableRecords([$never])
            ->assertCountTableRecords(2)
            ->assertSee('2 members have made 4 payments so far.')
            ->assertSee('Sara Repeat')
            ->assertSee('sara@example.test')
            ->assertSee('Starter')
            ->assertTableColumnStateSet('payments_count', 3, $sara)
            ->assertTableColumnStateSet('total_paid', '40.00 USD', $sara)
            ->assertSee('5.00 USD refunded')
            ->assertTableColumnStateSet('methods', [Payment::METHOD_CARD, Payment::METHOD_APPLE_PAY], $sara)
            ->assertSee($last->paid_at->format('j M Y'))
            ->assertTableColumnStateSet('payments_count', 1, $omar)
            ->assertTableColumnStateSet('total_paid', '995.00 EGP', $omar)
            ->assertSee('InstaPay')
            ->assertActionHidden('deletedAccounts')
            // Every sortable column sorts.
            ->sortTable('payments_count', 'desc')
            ->assertCanSeeTableRecords([$sara, $omar], inOrder: true)
            ->sortTable('payments_count', 'asc')
            ->assertCanSeeTableRecords([$omar, $sara], inOrder: true)
            ->sortTable('first_paid_at', 'asc')
            ->assertCanSeeTableRecords([$sara, $omar], inOrder: true)
            ->sortTable('last_paid_at', 'asc')
            ->assertCanSeeTableRecords([$omar, $sara], inOrder: true);
    }

    public function test_members_can_be_found_and_filtered(): void
    {
        $sara = User::factory()->create(['name' => 'Sara Repeat', 'email' => 'sara@example.test']);
        $this->pay($sara, 900, ['paid_at' => now()->subMonths(2), 'method' => Payment::METHOD_APPLE_PAY]);
        $this->pay($sara, 900, ['paid_at' => now()->subDay(), 'refunded_minor' => 900]);
        $omar = User::factory()->create(['name' => 'Omar Once', 'email' => 'omar@example.test']);
        $this->pay($omar, 99500, ['currency' => 'EGP', 'method' => Payment::METHOD_INSTAPAY, 'paid_at' => now()->subDays(10)]);

        Livewire::test(ListPayments::class)
            ->searchTable('omar@')
            ->assertCanSeeTableRecords([$omar])->assertCanNotSeeTableRecords([$sara])
            ->searchTable('Sara Rep')
            ->assertCanSeeTableRecords([$sara])->assertCanNotSeeTableRecords([$omar])
            ->searchTable(null)
            ->filterTable('method', Payment::METHOD_INSTAPAY)
            ->assertCanSeeTableRecords([$omar])->assertCanNotSeeTableRecords([$sara])
            ->filterTable('method', Payment::METHOD_APPLE_PAY)
            ->assertCanSeeTableRecords([$sara])->assertCanNotSeeTableRecords([$omar])
            // Still all of the member's payments, not only the ones paid that way.
            ->assertTableColumnStateSet('payments_count', 2, $sara)
            ->removeTableFilter('method')
            ->filterTable('times', 'once')
            ->assertCanSeeTableRecords([$omar])->assertCanNotSeeTableRecords([$sara])
            ->filterTable('times', 'repeat')
            ->assertCanSeeTableRecords([$sara])->assertCanNotSeeTableRecords([$omar])
            ->removeTableFilter('times')
            ->filterTable('refunded', true)
            ->assertCanSeeTableRecords([$sara])->assertCanNotSeeTableRecords([$omar])
            ->filterTable('refunded', false)
            ->assertCanSeeTableRecords([$omar])->assertCanNotSeeTableRecords([$sara])
            ->removeTableFilter('refunded')
            ->filterTable('paid_at', ['from' => now()->subDays(5)->toDateString()])
            ->assertCanSeeTableRecords([$sara])->assertCanNotSeeTableRecords([$omar])
            ->filterTable('paid_at', ['from' => now()->subDays(20)->toDateString(), 'until' => now()->subDays(5)->toDateString()])
            ->assertCanSeeTableRecords([$omar])->assertCanNotSeeTableRecords([$sara]);
    }

    public function test_a_member_page_lists_every_payment_and_adds_up_to_their_row(): void
    {
        $sara = User::factory()->create(['name' => 'Sara Repeat', 'email' => 'sara@example.test', 'country_code' => 'SA']);
        app(PlanAccessService::class)->assignPlan($sara, $this->starter);
        $first = $this->pay($sara, 900, ['paid_at' => now()->subMonths(2), 'method' => Payment::METHOD_APPLE_PAY, 'card_brand' => 'visa', 'card_last4' => '6753', 'card_country' => 'SA']);
        $second = $this->pay($sara, 2200, ['paid_at' => now()->subMonth(), 'refunded_minor' => 500, 'card_brand' => 'mastercard', 'card_last4' => '1996', 'description' => 'Creator, monthly']);
        // A payment by hand in another currency: added up apart.
        $third = $this->pay($sara, 99500, ['currency' => 'EGP', 'method' => Payment::METHOD_VODAFONE_CASH, 'paid_at' => now()->subDay()]);
        $other = $this->pay(User::factory()->create(), 7777, []);

        Livewire::test(MemberPayments::class, ['user' => $sara->id])
            ->assertOk()
            ->assertSee('Sara Repeat')
            ->assertSee('sara@example.test')
            ->assertSee('Saudi Arabia')
            ->assertSee('Starter')
            ->assertCanSeeTableRecords([$third, $second, $first], inOrder: true)
            ->assertCanNotSeeTableRecords([$other])
            ->assertCountTableRecords(3)
            // Times paid, and each currency apart: paid, refunded and what was kept.
            ->assertSeeInOrder(['Times paid', '3', 'Total paid', '31.00 USD + 995.00 EGP', 'Refunded', '5.00 USD', 'Kept after refunds', '26.00 USD + 995.00 EGP'])
            ->assertSee($first->paid_at->format('j M Y, H:i'))
            ->assertSee($third->paid_at->format('j M Y, H:i'))
            ->assertSee('Apple Pay')->assertSee('Vodafone Cash')
            ->assertSee('Visa •••• 6753 · SA')->assertSee('Mastercard •••• 1996')
            ->assertSee('22.00 USD')->assertSee('5.00 refunded')->assertSee('Creator, monthly')
            ->assertSee('Their usage')
            ->filterTable('method', Payment::METHOD_VODAFONE_CASH)
            ->assertCanSeeTableRecords([$third])->assertCanNotSeeTableRecords([$first, $second]);

        // The row outside says the same as the payments inside.
        $row = PaymentResource::members()->where('users.id', $sara->id)->firstOrFail();
        $inside = Payment::query()->where('user_id', $sara->id)->get();
        $this->assertSame(3, (int) $row->payments_count);
        $this->assertSame($inside->count(), (int) $row->payments_count);
        $this->assertSame('31.00 USD + 995.00 EGP', Payment::totalsLabel($row->payments));
        $this->assertSame(Payment::totalsLabel($inside), Payment::totalsLabel($row->payments));
        $this->assertSame(Payment::totalsLabel($inside, 'refunded'), Payment::totalsLabel($row->payments, 'refunded'));
        $this->assertSame(['USD' => ['count' => 2, 'paid' => 3100, 'refunded' => 500], 'EGP' => ['count' => 1, 'paid' => 99500, 'refunded' => 0]], Payment::totalsByCurrency($inside));
        $this->assertSame($inside->min('paid_at')->toDateTimeString(), (string) $row->first_paid_at);
        $this->assertSame($inside->max('paid_at')->toDateTimeString(), (string) $row->last_paid_at);

        // The row leads to the member's page, a payment to its own page and back.
        $this->get('/admin/payments')->assertOk()->assertSee(PaymentResource::getUrl('member', ['user' => $sara->id]));
        $this->get(PaymentResource::getUrl('member', ['user' => $sara->id]))->assertOk()->assertSee('Every payment')
            ->assertSee(PaymentResource::getUrl('view', ['record' => $second]));
        $this->get(PaymentResource::getUrl('view', ['record' => $second]))->assertOk()->assertSee('All their payments');
        Livewire::test(ViewPayment::class, ['record' => $second->getKey()])->assertOk()->assertSee('22.00 USD')->assertSee('1996');
        $this->get('/admin/payments/member/0')->assertNotFound();
        $this->get('/admin/payments/member/abc')->assertNotFound();
    }

    public function test_payments_of_deleted_accounts_keep_a_page_of_their_own(): void
    {
        $member = User::factory()->create();
        $kept = $this->pay($member, 900, []);
        $orphanA = $this->pay(null, 2200, ['paid_at' => now()->subDays(2)]);
        $orphanB = $this->pay(null, 99500, ['currency' => 'EGP', 'method' => Payment::METHOD_INSTAPAY, 'paid_at' => now()->subDay()]);

        Livewire::test(ListPayments::class)
            ->assertCanSeeTableRecords([$member])
            ->assertCountTableRecords(1)
            ->assertSee('1 member has made 3 payments so far.')
            ->assertActionVisible('deletedAccounts')
            ->assertActionHasLabel('deletedAccounts', 'Deleted accounts (2)')
            ->assertActionHasUrl('deletedAccounts', PaymentResource::getUrl('member', ['user' => MemberPayments::DELETED]));

        Livewire::test(MemberPayments::class, ['user' => MemberPayments::DELETED])
            ->assertOk()
            ->assertSee('Deleted accounts')
            ->assertCanSeeTableRecords([$orphanB, $orphanA], inOrder: true)
            ->assertCanNotSeeTableRecords([$kept])
            ->assertSee('995.00 EGP + 22.00 USD')
            ->assertDontSee('Their usage');

        $this->get(PaymentResource::getUrl('member', ['user' => MemberPayments::DELETED]))->assertOk();
        $this->get(PaymentResource::getUrl('view', ['record' => $orphanA]))->assertOk()->assertSee('All payments of deleted accounts');
    }

    public function test_many_members_and_payments_fill_the_pages(): void
    {
        $members = User::factory()->count(30)->create();
        foreach ($members as $i => $member) {
            foreach (range(1, ($i % 4) + 1) as $n) {
                $this->pay($member, 900 + $n, ['paid_at' => now()->subDays($i)->subHours($n)]);
            }
        }

        $payments = Payment::query()->count();
        $this->assertSame(73, $payments);

        $list = Livewire::test(ListPayments::class)->assertOk()->assertCountTableRecords(30)
            ->assertSee('30 members have made 73 payments so far.');
        foreach ($members as $i => $member) {
            $this->assertSame(($i % 4) + 1, (int) PaymentResource::members()->where('users.id', $member->id)->value('payments_count'));
        }
        $list->set('tableRecordsPerPage', 50)->assertCanSeeTableRecords($members);
        $this->assertSame($payments, (int) PaymentResource::members()->get()->sum('payments_count'));
    }

    /** @param  array<string, mixed>  $overrides */
    private function pay(?User $user, int $minor, array $overrides): Payment
    {
        return Payment::query()->create(array_merge([
            'user_id' => $user?->id,
            'reference' => 'charge:ch_test_'.(++$this->references),
            'method' => Payment::METHOD_CARD,
            'amount_minor' => $minor,
            'refunded_minor' => 0,
            'currency' => 'USD',
            'paid_at' => now(),
        ], $overrides));
    }
}
