<?php

namespace Tests\Feature;

use App\Filament\Resources\NewsletterResource\Pages\EditNewsletter;
use App\Models\Newsletter;
use App\Models\NewsletterSuppression;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Newsletter\NewsletterAudience;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * "Former paid members": people who paid for a plan before and are not on a paid plan now.
 */
class NewsletterFormerPaidAudienceTest extends TestCase
{
    use RefreshDatabase;

    private Plan $free;

    private Plan $paid;

    private int $payments = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->paid = Plan::factory()->paid()->create(['slug' => 'starter', 'name' => 'Starter', 'price_cents' => 900]);
        $this->free = Plan::factory()->free()->create(['slug' => 'free', 'name' => 'Free', 'price_cents' => 0]);
    }

    /** A member with one subscription row, as on the live site. */
    private function member(string $email, Plan $plan, string $status = 'active', ?string $periodEnd = '+20 days'): User
    {
        $user = User::factory()->create(['email' => $email]);
        Subscription::query()->where('user_id', $user->id)->delete();
        Subscription::query()->create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'status' => $status,
            'current_period_start' => now()->subMonth(),
            'current_period_end' => $periodEnd === null ? null : now()->modify($periodEnd),
        ]);

        return $user;
    }

    private function paidOnce(User $user, int $amount = 900, int $refunded = 0, string $method = Payment::METHOD_CARD): void
    {
        Payment::query()->create([
            'user_id' => $user->id,
            'reference' => 'charge:ch_test_'.(++$this->payments),
            'method' => $method,
            'amount_minor' => $amount,
            'refunded_minor' => $refunded,
            'currency' => 'usd',
            'description' => 'Subscription creation',
            'paid_at' => now()->subMonths(2),
        ]);
    }

    /** @return list<string> */
    private function audience(array $attributes = []): array
    {
        $newsletter = Newsletter::query()->create(array_merge(Newsletter::defaultAttributes(), [
            'audience' => Newsletter::AUDIENCE_FORMER_PAID,
        ], $attributes));
        $emails = [];
        app(NewsletterAudience::class)->each($newsletter, function (array $r) use (&$emails): void {
            $emails[] = $r['email'];
        });
        sort($emails);

        return $emails;
    }

    public function test_it_reaches_people_who_paid_and_whose_paid_time_is_over_and_no_one_else(): void
    {
        // In: moved back to the free plan after paying.
        $this->paidOnce($this->member('back-to-free@example.com', $this->free, 'active', null));
        // In: a paid plan whose period has ended (cancelled, not yet moved to free).
        $this->paidOnce($this->member('ended@example.com', $this->paid, 'active', '-3 days'));
        // In: a manual payment that ran out.
        $this->paidOnce($this->member('instapay-ran-out@example.com', $this->free, 'active', null), 25000, 0, Payment::METHOD_INSTAPAY);

        // Out: paying now.
        $this->paidOnce($this->member('paying@example.com', $this->paid));
        // Out: cancelled, but paid time left (the plan stays on to the end of the period).
        $this->paidOnce($this->member('cancelled-time-left@example.com', $this->paid, 'active', '+5 days'));
        // Out: left, then came back and pays again.
        $back = $this->member('came-back@example.com', $this->paid);
        $this->paidOnce($back);
        $this->paidOnce($back);
        // Out: never paid.
        $this->member('never-paid@example.com', $this->free, 'active', null);
        // Out: a trial that ended, with no payment.
        $this->member('trial-only@example.com', $this->paid, 'trialing', '-2 days');
        // Out: a plan the team assigned that ended, with no payment.
        $this->member('team-assigned@example.com', $this->paid, 'active', '-10 days');
        // Out: paid, then refunded in full.
        $this->paidOnce($this->member('refunded@example.com', $this->free, 'active', null), 900, 900);
        // In: refunded only in part.
        $this->paidOnce($this->member('part-refund@example.com', $this->free, 'active', null), 900, 300);

        $this->assertSame([
            'back-to-free@example.com',
            'ended@example.com',
            'instapay-ran-out@example.com',
            'part-refund@example.com',
        ], $this->audience());
    }

    public function test_the_usual_skips_still_apply(): void
    {
        $this->paidOnce($this->member('former@example.com', $this->free, 'active', null));
        $this->paidOnce($this->member('unsubscribed@example.com', $this->free, 'active', null));
        NewsletterSuppression::query()->create(['email' => 'unsubscribed@example.com']);
        $blocked = $this->member('blocked@example.com', $this->free, 'active', null);
        $blocked->forceFill(['is_blocked' => true])->save();
        $this->paidOnce($blocked);
        $admin = $this->member('admin@example.com', $this->free, 'active', null);
        $admin->forceFill(['is_admin' => true])->save();
        $this->paidOnce($admin);
        $this->paidOnce($this->member('left-out@example.com', $this->free, 'active', null));

        $this->assertSame(['former@example.com'], $this->audience(['excluded_emails' => 'left-out@example.com']));
    }

    public function test_the_admin_offers_it_and_saves_it(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $newsletter = Newsletter::query()->create(Newsletter::defaultAttributes());

        Livewire::actingAs($admin)
            ->test(EditNewsletter::class, ['record' => $newsletter->getKey()])
            ->assertSee('Former paid members')
            ->fillForm(['audience' => Newsletter::AUDIENCE_FORMER_PAID])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(Newsletter::AUDIENCE_FORMER_PAID, $newsletter->refresh()->audience);
    }
}
