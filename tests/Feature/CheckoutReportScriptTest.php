<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The workflow's checkout-report mode (scripts/support/checkout_report.php) adds up
 * what happens between opening the checkout and paying. The owner decides from its
 * numbers, so each member must be counted once, by the furthest they got, the team's
 * own accounts must stay out, and nothing that names a member may be printed.
 */
class CheckoutReportScriptTest extends TestCase
{
    use RefreshDatabase;

    private Plan $plan;

    private int $members = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-08 12:00:00');
        $this->plan = Plan::factory()->create(['slug' => 'starter', 'price_cents' => 900]);
    }

    public function test_each_member_is_counted_once_by_the_furthest_they_got(): void
    {
        // Paid ten minutes after opening the checkout.
        $paid = $this->opened('4 days ago');
        $this->payment($paid, '4 days ago +10 minutes', 'apple_pay');

        // Declined, then paid the next day: counted as paid, and as declined first.
        $retried = $this->opened('5 days ago');
        $this->declined($retried, '5 days ago +2 minutes', 'insufficient_funds');
        $this->payment($retried, '4 days ago', 'card');

        // Declined and never paid.
        $declined = $this->opened('3 days ago');
        $this->declined($declined, '3 days ago +3 minutes', 'do_not_honor');

        // Pressed pay and did not finish the bank's step.
        $unfinished = $this->opened('3 days ago');
        DB::table('billing_subscriptions')->insert([
            'user_id' => $unfinished->id, 'type' => 'default', 'stripe_id' => 'sub_unfinished', 'stripe_status' => 'incomplete_expired',
            'created_at' => Carbon::parse('3 days ago +4 minutes'), 'updated_at' => now(),
        ]);

        // On a free trial.
        $trial = $this->opened('2 days ago -1 hour');
        DB::table('billing_trials')->insert([
            'user_id' => $trial->id, 'plan_id' => $this->plan->id, 'status' => 'trialing',
            'created_at' => Carbon::parse('2 days ago'), 'updated_at' => now(),
        ]);

        // Sent a transfer the team has not looked at yet.
        $transfer = $this->opened('3 days ago');
        DB::table('manual_payment_requests')->insert([
            'user_id' => $transfer->id, 'plan_id' => $this->plan->id, 'billing_cycle' => 'monthly', 'payment_method' => 'instapay',
            'expected_amount_minor' => 45000, 'currency' => 'EGP', 'status' => 'pending',
            'created_at' => Carbon::parse('3 days ago +20 minutes'), 'updated_at' => now(),
        ]);

        // Left without trying: one days ago, one two hours ago (too soon to judge).
        $this->opened('6 days ago', ['opens' => 3, 'billing_cycle' => 'yearly']);
        $this->opened('2 hours ago');

        // The team's own accounts, and a note whose member is gone: never counted.
        $this->opened('3 days ago', [], $this->member(['is_admin' => true]));
        $this->opened('3 days ago', [], User::factory()->create(['email' => 'someone@example.com']));
        $this->note(null, 'checkout_left', '3 days ago');

        // Paid for the first time without ever being noted at the checkout.
        $this->payment($this->member(['created_at' => Carbon::parse('3 days ago')]), '2 days ago', 'vodafone_cash');

        $report = $this->report();

        $this->assertLine('Members who opened the checkout', 8, $report);
        $this->assertLine('Paid', 2, $report);
        $this->assertLine('On a free trial now, not charged yet', 1, $report);
        $this->assertLine('Sent a bank or wallet transfer, waiting for the team', 1, $report);
        $this->assertLine('Tried to pay, the bank declined, never paid', 1, $report);
        $this->assertLine('Pressed pay and did not finish (bank confirmation?)', 1, $report);
        $this->assertLine('Left without trying, in the last 48 hours (too soon)', 1, $report);
        $this->assertLine('Left without trying to pay', 1, $report);
        $this->assertMatchesRegularExpression('/Sum of the lines above\s+8\s+matches/', $report);
        $this->assertMatchesRegularExpression('/Paid, of those who first opened it over 48 hours ago\s+2\s+of 7 \(29%\)/', $report);
        $this->assertMatchesRegularExpression("/the team's own accounts\s+2\s+members/", $report);
        $this->assertMatchesRegularExpression("/account was deleted\s+1\s+notes/", $report);

        $this->assertLine('within 10 minutes', 1, $report);
        $this->assertLine('Paid after a bank had declined them first', 1, $report);
        $this->assertLine('apple_pay', 1, $report);
        $this->assertLine('Members declined at least once', 2, $report);
        $this->assertMatchesRegularExpression('/insufficient_funds\s+1\s+paid in the end: 1/', $report);
        $this->assertMatchesRegularExpression('/do_not_honor\s+1\s+paid in the end: 0/', $report);
        $this->assertLine('three times or more', 1, $report);

        // Opened and paid side by side: all eight opened Starter, two of them paid.
        $this->assertMatchesRegularExpression('/starter\s+opened\s+8\s+paid\s+2\s+\(25%\)/', $report);

        // The check on the notes: three first-time payers, one of them never seen at the checkout.
        $this->assertLine('Members whose first payment ever is in this time', 3, $report);
        $this->assertLine('of whom have no checkout note', 1, $report);
        $this->assertLine('vodafone_cash', 1, $report);

        $this->assertStringNotContainsString('@', $report, 'no email is printed');
        $this->assertStringEndsWith("DONE\n", $report);
    }

    public function test_a_number_of_days_shortens_the_time_looked_at(): void
    {
        $this->opened('9 days ago');
        $this->opened('3 days ago');

        $this->assertLine('Members who opened the checkout', 2, $this->report());
        $this->assertLine('Members who opened the checkout', 1, $this->report('5'));
    }

    public function test_a_payment_before_the_checkout_visit_is_not_this_visit_s_payment(): void
    {
        // Paid months ago, the plan ended, and they opened the checkout again without paying.
        $back = $this->opened('5 days ago', [], $this->member(['created_at' => Carbon::parse('5 months ago')]));
        $this->payment($back, '4 months ago', 'card');

        $report = $this->report();

        $this->assertLine('Paid', 0, $report);
        $this->assertLine('Left without trying to pay', 1, $report);
        $this->assertLine('had paid before', 1, $report);
    }

    public function test_a_voice_made_after_paying_is_not_trying_the_product_first(): void
    {
        // Paid without having made a voice, and made the first one after.
        $after = $this->opened('5 days ago');
        $this->payment($after, '5 days ago +5 minutes', 'card');
        $this->demoVoice($after, '5 days ago +30 minutes');

        // Made a voice, then opened the checkout and left.
        $before = $this->opened('4 days ago');
        $this->demoVoice($before, '4 days ago -20 minutes');

        $report = $this->report();

        $this->assertMatchesRegularExpression('/made their first voice only after opening it\s+opened\s+1\s+paid\s+1\b/', $report);
        $this->assertMatchesRegularExpression('/had made a voice before opening the checkout\s+opened\s+1\s+paid\s+0\b/', $report);
    }

    public function test_it_says_so_when_nothing_has_been_noted(): void
    {
        $this->assertStringContainsString('No checkout visit has been noted yet.', $this->report());
    }

    public function test_it_only_reads(): void
    {
        $script = (string) file_get_contents(base_path('scripts/support/checkout_report.php'));

        $this->assertStringContainsString('SET SESSION TRANSACTION READ ONLY', $script);
        $this->assertDoesNotMatchRegularExpression('/->(insert|update|delete|save|create|upsert|truncate|increment|decrement)\(/', $script);
    }

    /** The script's output, run inside this test's app and database. */
    private function report(string $days = ''): string
    {
        defined('LISTEN_SUPPORT_SCRIPT_IN_APP') || define('LISTEN_SUPPORT_SCRIPT_IN_APP', true);
        putenv('DAYS='.$days);

        ob_start();
        try {
            require base_path('scripts/support/checkout_report.php');
        } finally {
            $report = (string) ob_get_clean();
            putenv('DAYS');
        }

        return $report;
    }

    /** The count printed on the line with this label. */
    private function assertLine(string $label, int $count, string $report): void
    {
        $this->assertMatchesRegularExpression('/^\s+'.preg_quote($label, '/').'\s+'.$count.'\b/m', $report, "{$label}: {$count}");
    }

    /** @param  array<string, mixed>  $values */
    private function opened(string $when, array $values = [], ?User $user = null): User
    {
        $user ??= $this->member(['created_at' => Carbon::parse($when)->subHour()]);
        $this->note($user, 'checkout_left', $when, $values);

        return $user;
    }

    /**
     * A member whose address is not one of the team's test addresses (the factory's are, at times).
     *
     * @param  array<string, mixed>  $values
     */
    private function member(array $values = []): User
    {
        return User::factory()->create($values + ['email' => 'member'.(++$this->members).'@mail.test']);
    }

    private function declined(User $user, string $when, string $reason): void
    {
        $this->note($user, 'payment_failed', $when, ['reason' => $reason]);
    }

    /** @param  array<string, mixed>  $values */
    private function note(?User $user, string $kind, string $when, array $values = []): void
    {
        DB::table('purchase_follow_ups')->insert($values + [
            'user_id' => $user?->id, 'kind' => $kind, 'plan_slug' => 'starter', 'billing_cycle' => 'monthly', 'locale' => 'ar',
            'opens' => 1, 'email_status' => 'waiting', 'happened_at' => Carbon::parse($when),
            'created_at' => Carbon::parse($when), 'updated_at' => Carbon::parse($when),
        ]);
    }

    private function demoVoice(User $user, string $when): void
    {
        DB::table('demo_voice_generations')->insert([
            'user_id' => $user->id, 'primary_identity_hash' => 'test-'.$user->id, 'input_text' => 'A line.', 'target_language' => 'ar',
            'created_at' => Carbon::parse($when), 'updated_at' => Carbon::parse($when),
        ]);
    }

    private function payment(User $user, string $when, string $method): void
    {
        DB::table('payments')->insert([
            'user_id' => $user->id, 'reference' => 'test:'.$user->id.':'.$when, 'method' => $method, 'amount_minor' => 900, 'currency' => 'USD',
            'paid_at' => Carbon::parse($when), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
