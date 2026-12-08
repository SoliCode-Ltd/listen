<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The workflow's who-pays mode (scripts/support/who_pays_report.php) says where the new
 * accounts of each country came from and how the paying members make their voices. The
 * owner decides where to spend from it: each account must land under its own country and
 * source, a payer under how they really use Listen, and nothing may name a member.
 */
class WhoPaysReportScriptTest extends TestCase
{
    use RefreshDatabase;

    private int $members = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-08 12:00:00');
    }

    public function test_accounts_are_counted_under_their_country_and_where_they_came_from(): void
    {
        // Two accounts from an ad in Algeria, neither paid; one from a search in Kuwait, who paid.
        $this->member('DZ', 'google_ads', 'arabic-voices');
        $leaver = $this->member('DZ', 'google_ads', 'arabic-voices');
        DB::table('purchase_follow_ups')->insert([
            'user_id' => $leaver->id, 'kind' => 'checkout_left', 'plan_slug' => 'basic', 'email_status' => 'waiting',
            'created_at' => now()->subDays(2), 'updated_at' => now(),
        ]);
        $this->payment($this->member('KW', 'search'), 900);

        // An older account, an admin and a test member: never counted.
        $this->member('DZ', 'google_ads', 'arabic-voices', ['created_at' => now()->subDays(40)]);
        $this->member('DZ', 'google_ads', 'arabic-voices', ['is_admin' => true]);
        $this->member('DZ', 'google_ads', 'arabic-voices', ['email' => 'tester@example.com']);

        $report = $this->report();

        $this->assertMatchesRegularExpression('/All new accounts\s+accounts\s+3\s+checkout\s+1\s+paid\s+1\b/', $report);
        $this->assertMatchesRegularExpression('/^\s+google_ads\s+accounts\s+2\s+checkout\s+1\s+paid\s+0\b/m', $report);
        $this->assertMatchesRegularExpression('/^\s+search\s+accounts\s+1\s+checkout\s+0\s+paid\s+1\b/m', $report);
        $this->assertMatchesRegularExpression('/^\s+DZ\s+accounts\s+2\s+checkout\s+1\s+paid\s+0\b.*\n\s+from: google_ads 2 \(paid 0\)/m', $report);
        $this->assertMatchesRegularExpression('/All accounts from an ad\s+accounts\s+2\s+checkout\s+1\s+paid\s+0\b/', $report);
        $this->assertMatchesRegularExpression('/google_ads \/ arabic-voices\n\s+accounts\s+2\b.*\n\s+in: DZ 2\n\s+accounts made from 2026-12-05 to 2026-12-05/', $report);
        $this->assertStringNotContainsString('@', $report, 'no email is printed');
        $this->assertStringEndsWith("DONE\n", $report);
    }

    public function test_a_payer_is_grouped_by_how_their_voices_are_made(): void
    {
        $starter = Plan::factory()->create(['slug' => 'starter', 'price_cents' => 900]);
        $creator = Plan::factory()->create(['slug' => 'creator', 'price_cents' => 2200]);

        // Three voices of four through the API, on Creator.
        $api = $this->member('LB', 'direct');
        $this->payment($api, 2200);
        $this->plan($api, $creator);
        $this->voices($api, 3, 600, apiKey: 7);
        $this->voices($api, 1, 60);

        // Studio only, on Starter.
        $studio = $this->member('SA', 'search');
        $this->payment($studio, 900);
        $this->plan($studio, $starter);
        $this->voices($studio, 2, 30);

        // A payment before this time is not this time's.
        $old = $this->member('SA', 'search');
        $this->payment($old, 900, now()->subDays(45));

        $report = $this->report();

        $this->assertStringContainsString('Paying members: 2.', $report);
        $this->assertMatchesRegularExpression('/mostly through the API \(over half\):\n\s+members 1 \(50%\), payments 1,.*\n\s+their plans at the dollar price for a month: \$22\.00 \(71%\)/', $report);
        $this->assertMatchesRegularExpression('/the studio and apps only:\n\s+members 1 \(50%\).*\n.*\$9\.00 \(29%\)/', $report);
        $this->assertMatchesRegularExpression('/audio made: 0\.5 hours \(97%\), voices 4,/', $report);
        $this->assertMatchesRegularExpression('/1\.\s+31 min\s+voices\s+4\s+by API\s+3\s+creator\s+LB\n/', $report);
        $this->assertStringContainsString('Of these 2, mostly through the API: 1.', $report);
    }

    public function test_it_only_reads(): void
    {
        $script = (string) file_get_contents(base_path('scripts/support/who_pays_report.php'));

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
            require base_path('scripts/support/who_pays_report.php');
        } finally {
            $report = (string) ob_get_clean();
            putenv('DAYS');
        }

        return $report;
    }

    /** @param  array<string, mixed>  $values */
    private function member(string $country, string $channel, ?string $campaign = null, array $values = []): User
    {
        $user = User::factory()->create($values + [
            'email' => 'member'.(++$this->members).'@mail.test', 'country_code' => $country, 'created_at' => now()->subDays(3),
        ]);
        DB::table('member_sources')->insert([
            'user_id' => $user->id, 'channel' => $channel, 'campaign' => $campaign, 'created_at' => $user->created_at, 'updated_at' => now(),
        ]);

        return $user;
    }

    private function payment(User $user, int $cents, ?Carbon $when = null): void
    {
        DB::table('payments')->insert([
            'user_id' => $user->id, 'reference' => 'test:'.$user->id.':'.$cents, 'method' => 'card', 'amount_minor' => $cents, 'currency' => 'USD',
            'paid_at' => $when ?? now()->subDay(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function plan(User $user, Plan $plan): void
    {
        Subscription::query()->create(['user_id' => $user->id, 'plan_id' => $plan->id, 'status' => 'active']);
    }

    private function voices(User $user, int $count, int $seconds, ?int $apiKey = null): void
    {
        for ($i = 0; $i < $count; $i++) {
            DB::table('audio_generations')->insert([
                'user_id' => $user->id, 'api_key_id' => $apiKey, 'duration_seconds' => $seconds, 'input_text' => 'A line.', 'target_language' => 'ar',
                'status' => 'done', 'created_at' => now()->subDay(), 'updated_at' => now(),
            ]);
        }
    }
}
