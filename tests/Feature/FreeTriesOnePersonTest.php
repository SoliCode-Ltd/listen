<?php

namespace Tests\Feature;

use App\Models\AgentConversation;
use App\Models\DemoVoiceGeneration;
use App\Models\MemberDevice;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\DemoLinkedAccounts;
use App\Services\PlanAccessService;
use App\Support\Agents\DemoAgent;
use App\Support\Auth\DeviceCookie;
use App\Support\DemoAllowance;
use App\Support\FreeAllowance;
use App\Support\VoiceDesign;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The free tries in the dashboard are one person's, not one account's: the free characters, the one
 * Voice Design take and the seconds of a call with a sample agent. Opening the dashboard is all it
 * takes for the browser to be noted; neither account here ever opened the old demo page, signed up
 * in the browser they share, or shares an address or a network with the other.
 */
class FreeTriesOnePersonTest extends TestCase
{
    use RefreshDatabase;

    private const BROWSER = 'browser_shared_by_two_accounts_0123456789abcdef';

    private const OTHER = 'browser_of_somebody_else_0123456789abcdefghijkl';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.gemini_tts.api_key' => 'test-key']);
        Http::fake(['*auth_tokens' => Http::response(['name' => 'auth_tokens/live-key'])]);
        Plan::factory()->create(['slug' => 'free', 'name' => 'Free', 'price_cents' => 0]);
        Plan::factory()->create(['slug' => 'starter', 'name' => 'Starter', 'price_cents' => 900, 'monthly_chars' => 500000, 'voice_tier' => 'hd', 'voice_design_enabled' => true]);
        SiteSetting::set(FreeAllowance::NEW_MEMBERS_KEY, '0');
        SiteSetting::set(DemoAllowance::SETTING_KEY, '300');
        SiteSetting::set('agents_free_test_seconds', '120', 'agents');
        SiteSetting::set('agents_audience', 'everyone', 'agents');
        SiteSetting::set('voice_design_audience', VoiceDesign::AUDIENCE_EVERYONE, VoiceDesign::GROUP);
    }

    public function test_opening_the_dashboard_notes_the_browser_of_a_free_member(): void
    {
        $member = $this->member('one@example.com', '198.51.100.10');

        $this->dashboard($member, self::BROWSER);

        $this->assertSame(self::BROWSER, $member->fresh()->last_seen_device_id);
        $this->assertSame(self::BROWSER, $member->fresh()->registration_device_id);
        $this->assertTrue(MemberDevice::query()->where('user_id', $member->id)->where('kind', MemberDevice::BROWSER)->exists());
    }

    public function test_it_notes_nothing_of_a_member_with_a_plan(): void
    {
        $member = $this->member('payer@example.com', '198.51.100.11');
        app(PlanAccessService::class)->assignPlan($member, Plan::query()->where('slug', 'starter')->firstOrFail());

        $this->dashboard($member, self::BROWSER);

        $this->assertNull($member->fresh()->registration_device_id);
        $this->assertFalse(MemberDevice::query()->where('user_id', $member->id)->exists());
    }

    public function test_a_second_account_in_the_browser_finds_what_the_first_one_left(): void
    {
        $first = $this->member('one@example.com', '198.51.100.10');
        $this->dashboard($first, self::BROWSER)->assertViewHas('demoInvite', fn (?array $invite): bool => ($invite['left'] ?? null) === 300);

        // Two hundred and eighty characters, the design take and the whole free call, all by the first account.
        $this->voice($first, 280);
        $this->voice($first, 0, design: true);
        $this->talked($first, 120);

        $this->travel(5)->weeks();
        $second = $this->member('someone.else@example.org', '203.0.113.77');
        $page = $this->dashboard($second, self::BROWSER);

        // As the page opens: what is left, not a new start.
        $page->assertViewHas('demoInvite', fn (?array $invite): bool => ($invite['left'] ?? null) === 20)
            ->assertViewHas('voiceDesign', fn (?array $studio): bool => ($studio['demo'] ?? null) === true && $studio['demo_used'] === true && $studio['free_left'] === 20)
            ->assertViewHas('demoAgent', fn (?array $call): bool => ($call['free_left'] ?? null) === 0);

        // And where each is used, whatever the page said.
        $this->ask($second, 'demo.quota')->assertOk()->assertJsonPath('quota.total_remaining_chars', 20);
        $this->ask($second, 'demo.voice-design', [
            'description' => 'A gruff old sea captain in his sixties, his voice worn rough by salt and shouting.', 'language' => 'en', 'auto_line' => true,
        ])->assertStatus(422)->assertJsonPath('demo_used', true);
        $this->ask($second, 'demo.agent-call', ['preset' => DemoAgent::PRESETS[0]])
            ->assertStatus(422)->assertJsonPath('reason', 'free_used');
    }

    public function test_it_counts_both_ways(): void
    {
        $first = $this->member('one@example.com', '198.51.100.10');
        $this->dashboard($first, self::BROWSER);
        $this->travel(5)->weeks();
        $second = $this->member('someone.else@example.org', '203.0.113.77');
        $this->dashboard($second, self::BROWSER);
        $this->voice($second, 300);

        $this->dashboard($first, self::BROWSER)->assertViewHas('demoInvite', null);
        $this->ask($first, 'demo.quota')->assertOk()->assertJsonPath('quota.total_remaining_chars', 0);
    }

    public function test_somebody_elses_browser_keeps_its_own(): void
    {
        $first = $this->member('one@example.com', '198.51.100.10');
        $this->dashboard($first, self::BROWSER);
        $this->voice($first, 300);
        $this->voice($first, 0, design: true);
        $this->talked($first, 120);

        $this->travel(5)->weeks();
        $stranger = $this->member('stranger@example.net', '192.0.2.44');

        $this->dashboard($stranger, self::OTHER)
            ->assertViewHas('demoInvite', fn (?array $invite): bool => ($invite['left'] ?? null) === 300)
            ->assertViewHas('voiceDesign', fn (?array $studio): bool => ($studio['demo_used'] ?? null) === false && $studio['free_left'] === 300)
            ->assertViewHas('demoAgent', fn (?array $call): bool => ($call['free_left'] ?? null) === 120);
    }

    public function test_the_device_is_noted_even_when_nothing_is_left_so_a_private_window_starts_nothing_again(): void
    {
        $first = $this->member('one@example.com', '198.51.100.10');
        $this->voice($first, 300);

        // Nothing is left to offer, and the page still sends the device it is opened on.
        $page = $this->dashboard($first, self::BROWSER)->assertViewHas('demoInvite', null)->assertSee('js/demo-device.js', false);
        $this->assertStringContainsString('askFreeVoice('.json_encode(route('demo.quota')).', new FormData())', (string) $page->getContent());
        $device = [DemoLinkedAccounts::DEVICE_HEADER => hash('sha256', 'one laptop'), DemoLinkedAccounts::TOUCH_HEADER => '0'];
        $this->withHeaders($device)->ask($first, 'demo.quota')->assertOk();

        // The same laptop, in a private window: another browser id, another inbox, another network.
        $this->app->forgetInstance(DemoLinkedAccounts::class);
        $second = $this->member('someone.else@example.org', '203.0.113.77');
        $this->defaultCookies = [];
        $this->withCredentials()->withCookie(DeviceCookie::NAME, self::OTHER)->withHeaders($device)->actingAs($second->fresh())
            ->postJsonLocalizedRoute('demo.quota', [])->assertOk()->assertJsonPath('quota.total_remaining_chars', 0);
    }

    // An account made with an outside sign-in or in the app: nothing about its browser is known yet.
    private function member(string $email, string $ip): User
    {
        return User::factory()->create(['email' => $email, 'registration_ip' => $ip, 'last_login_ip' => $ip,
            'registration_device_id' => null, 'last_seen_device_id' => null, 'subscription_status_checked_at' => now()]);
    }

    private function dashboard(User $member, string $browser): TestResponse
    {
        $this->app->forgetInstance(DemoLinkedAccounts::class);
        $this->defaultCookies = [];

        return $this->withCredentials()->withCookie(DeviceCookie::NAME, $browser)->actingAs($member->fresh())->getLocalizedRoute('dashboard')->assertOk();
    }

    /** What the page's own script asks for, from the shared browser. */
    private function ask(User $member, string $route, array $body = []): TestResponse
    {
        $this->defaultCookies = [];

        return $this->withCredentials()->withCookie(DeviceCookie::NAME, self::BROWSER)->actingAs($member->fresh())->postJsonLocalizedRoute($route, $body);
    }

    private function voice(User $member, int $chars, bool $design = false): void
    {
        DemoVoiceGeneration::query()->create([
            'user_id' => $member->id, 'primary_identity_hash' => 'u:'.$member->id, 'input_text' => str_repeat('x', $chars),
            'target_language' => 'en', 'billable_chars' => $chars,
            'metadata' => ['total_chars' => $chars, 'reward_chars_consumed' => 0] + ($design ? ['voice_design' => ['description' => 'x']] : []),
        ]);
    }

    /** A finished call with a sample business's agent. */
    private function talked(User $member, int $seconds): void
    {
        $this->ask($member, 'demo.agent-call', ['preset' => DemoAgent::PRESETS[0]])->assertOk();
        AgentConversation::query()->update(['settled_at' => now(), 'billed_seconds' => $seconds, 'status' => 'ended']);
    }
}
