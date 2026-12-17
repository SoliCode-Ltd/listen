<?php

namespace Tests\Feature\Agents;

use App\Models\Agent;
use App\Models\AgentConversation;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\Subscription;
use App\Models\UsageCounter;
use App\Models\User;
use App\Models\Voice;
use App\Services\Agents\AgentCalls;
use App\Services\Agents\AgentChats;
use App\Services\BlockedUserService;
use App\Support\Agents\HouseAgent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ModelRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A blocked member's agents answer no one: their link page and call button show the agent as
 * paused, and new calls, chats, chat replies and "leave your number" are refused with the words
 * an agent that is paused or out of credits already gets. A call already going on may finish.
 * Unblocking brings everything back with nothing else changed, and Listen's own agents always
 * answer, whoever owns them.
 */
class BlockedOwnerAgentTest extends TestCase
{
    use RefreshDatabase;

    private const SITE = 'https://cairosmiles.com';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.gemini_tts.api_key' => 'test-key']);
        Plan::factory()->free()->create(['monthly_chars' => 10000, 'voice_tier' => 'standard']);
        SiteSetting::set('agents_credits_per_minute', '8100', 'agents');
        SiteSetting::set('agents_chat_credits_per_reply', '50', 'agents');
        config(['listen.agents.chat_price_per_million' => ['in' => 0.0, 'out' => 0.0], 'listen.agents.chat_price_changes' => []]);
    }

    private function owner(array $plan = []): User
    {
        $plan = Plan::factory()->create(array_merge(['slug' => 'pro-'.uniqid(), 'price_cents' => 4500, 'voice_tier' => 'hd', 'monthly_chars' => 500000, 'allow_overage' => false,
            'agents_enabled' => true, 'agent_concurrent_calls' => 20], $plan));
        $user = User::factory()->create();
        Subscription::create(['user_id' => $user->id, 'plan_id' => $plan->id, 'status' => 'active']);

        return $user;
    }

    private function liveAgent(User $owner): Agent
    {
        $agent = Agent::create([
            'user_id' => $owner->id, 'name' => 'Sara', 'business_name' => 'Cairo Smiles', 'business_type' => 'healthcare',
            'jobs' => ['answer', 'leads'], 'language' => 'ar', 'dialect' => 'ar-EG', 'live_voice' => 'Achernar',
            'status' => Agent::LIVE, 'max_call_seconds' => 600, 'first_message' => 'أهلًا بيك',
        ]);
        $agent->mainWidget()->forceFill(['allowed_origins' => [self::SITE]])->save();

        return $agent;
    }

    private function api(string $path, array $body, ?string $origin = self::SITE): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'REMOTE_ADDR' => '203.0.113.9'];
        if ($origin) {
            $server['HTTP_ORIGIN'] = $origin;
        }

        return $this->call('POST', '/agent-api'.$path, [], [], [], $server, json_encode($body));
    }

    private function creditsUsed(User $user): int
    {
        return (int) UsageCounter::query()->where('user_id', $user->id)->sum('total_chars');
    }

    private function block(User $user): void
    {
        app(BlockedUserService::class)->block($user, 'test');
    }

    private function unblock(User $user): void
    {
        app(BlockedUserService::class)->unblock($user->fresh());
    }

    private static function says(string $text): array
    {
        return ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]]]], 'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 20]];
    }

    public function test_the_link_page_and_call_button_show_a_blocked_owners_agent_as_paused_until_unblocked(): void
    {
        $owner = $this->owner();
        $agent = $this->liveAgent($owner);
        $widget = $agent->mainWidget();
        $button = fn (): TestResponse => $this->withHeaders(['Origin' => self::SITE])->getJson('/agent-api/widgets/'.$widget->public_key);

        $before = $button()->assertOk()->assertJsonPath('available', true)->assertJsonPath('channels.chat', true)->assertJsonPath('channels.call', true)->json();

        $this->block($owner);

        // The call button: drawn unavailable, with no chat (as for an agent out of credits); its
        // call answers "paused", the words a paused agent's call gets.
        $button()->assertOk()->assertJsonPath('available', false)->assertJsonPath('channels.chat', false)
            ->assertJsonPath('text.paused', trans('agents.error_paused', [], 'ar'));
        $this->getJson('/agent-api/links/'.$widget->slug)->assertOk()->assertJsonPath('available', false);
        // The link page: the card drawn unavailable, and never kept by a page cache.
        $page = $this->get('/talk/'.$widget->slug)->assertOk();
        $this->assertFalse($page->viewData('card')['available']);
        $this->assertNotSame('public', $page->headers->get('X-Page-Cache'));
        $this->assertNull($page->headers->get('X-Page-Copy'));

        $this->unblock($owner);

        $after = $button()->assertOk()->json();
        $this->assertSame($before, $after, 'unblocked, the card is exactly as it was');
        $this->assertTrue($this->get('/talk/'.$widget->slug)->assertOk()->viewData('card')['available']);
    }

    public function test_a_blocked_owners_agent_starts_no_call_and_unblocking_lets_calls_through(): void
    {
        Http::fake(['*auth_tokens' => Http::response(['name' => 'auth_tokens/live-key'])]);
        $owner = $this->owner();
        $agent = $this->liveAgent($owner);
        $widget = $agent->mainWidget();
        $this->block($owner);

        // From the website's button and from the link page, as for a paused agent.
        for ($i = 0; $i < 8; $i++) {
            $this->api('/calls', ['key' => $widget->public_key, 'visitor' => 'same'])->assertStatus(409)
                ->assertJsonPath('error', 'paused')->assertJsonPath('message', __('agents.error_paused'));
        }
        $this->api('/calls', ['slug' => $widget->slug, 'visitor' => 'other'], null)->assertStatus(409)->assertJsonPath('error', 'paused');
        $this->assertSame(0, AgentConversation::count());
        Http::assertNothingSent();
        $this->assertSame(0, $this->creditsUsed($owner));
        // Never shown to the owner as callers they missed (it would outlast the block).
        $this->assertNull(AgentCalls::missedToday($agent));

        // The service refuses too (a test call or any other way in).
        $this->assertSame(['ok' => false, 'error' => 'suspended'], app(AgentCalls::class)->start($agent->fresh(), 'widget', $widget));

        $this->unblock($owner);

        // The refusals used none of the caller's calls an hour.
        $this->api('/calls', ['key' => $widget->public_key, 'visitor' => 'same'])->assertOk()->assertJsonStructure(['token', 'call_key']);
    }

    public function test_a_call_already_going_on_when_the_owner_is_blocked_may_finish(): void
    {
        Http::fake(['*auth_tokens' => Http::response(['name' => 'auth_tokens/live-key'])]);
        $this->freezeTime();
        $owner = $this->owner();
        $agent = $this->liveAgent($owner);
        $start = $this->api('/calls', ['key' => $agent->mainWidget()->public_key, 'visitor' => 'v-1'])->assertOk();
        $base = '/calls/'.$start->json('conversation');

        $this->block($owner);
        $this->travel(30)->seconds();

        $this->api($base.'/ping', ['call_key' => $start->json('call_key')])->assertOk();
        $this->api($base.'/end', ['call_key' => $start->json('call_key'), 'reason' => 'done'])->assertOk()->assertJsonPath('seconds', 30);
        $this->assertSame(AgentCalls::creditsFor(30), $this->creditsUsed($owner));
    }

    public function test_a_blocked_owners_agent_opens_no_chat_and_answers_no_open_one(): void
    {
        Http::fake(['*:generateContent' => Http::sequence()->push(self::says('نفتح من 9 إلى 5.'))->push(self::says('أهلًا.'))]);
        $owner = $this->owner();
        $agent = $this->liveAgent($owner);
        $key = $agent->mainWidget()->public_key;

        // A chat opened before the block.
        $open = $this->api('/chats', ['key' => $key, 'visitor' => 'v-open'])->assertOk();
        $this->block($owner);

        $away = trans('agents.chat.away', [], 'ar');
        $this->api('/chats', ['key' => $key, 'visitor' => 'v-new'])->assertStatus(409)->assertJsonPath('error', 'paused')->assertJsonPath('message', $away);
        $this->api('/chats', ['slug' => $agent->mainWidget()->slug, 'visitor' => 'v-link'], null)->assertStatus(409)->assertJsonPath('message', $away);
        $this->api('/chats/'.$open->json('conversation').'/messages', ['chat_key' => $open->json('chat_key'), 'id' => 'm1', 'text' => 'مواعيدكم؟'])
            ->assertStatus(409)->assertJsonPath('error', 'off')->assertJsonPath('message', $away);
        Http::assertNothingSent();
        $this->assertSame(0, $this->creditsUsed($owner));
        $this->assertSame(1, AgentConversation::count());
        // The chat service refuses too, whichever way it is reached.
        $chats = app(AgentChats::class);
        $this->assertSame(['ok' => false, 'error' => 'suspended'], $chats->start($agent->fresh(), $agent->mainWidget()));
        $this->assertFalse($chats->canAnswer(AgentConversation::where('public_id', $open->json('conversation'))->sole()));

        $this->unblock($owner);

        $this->api('/chats/'.$open->json('conversation').'/messages', ['chat_key' => $open->json('chat_key'), 'id' => 'm1', 'text' => 'مواعيدكم؟'])
            ->assertOk()->assertJsonPath('reply', 'نفتح من 9 إلى 5.');
        $this->api('/chats', ['key' => $key, 'visitor' => 'v-new'])->assertOk();
        Http::assertSent(fn (ModelRequest $request): bool => str_contains($request->url(), ':generateContent'));
    }

    public function test_a_caller_waiting_for_a_blocked_owners_agent_cannot_leave_a_number(): void
    {
        Http::fake(['*auth_tokens' => Http::response(['name' => 'auth_tokens/live-key'])]);
        $owner = $this->owner(['agent_concurrent_calls' => 1]);
        $agent = $this->liveAgent($owner);
        $key = $agent->mainWidget()->public_key;
        $this->api('/calls', ['key' => $key, 'visitor' => 'ali'])->assertOk();
        $this->api('/calls', ['key' => $key, 'visitor' => 'mona'])->assertStatus(202);

        $this->block($owner);
        $this->api('/callbacks', ['key' => $key, 'visitor' => 'mona', 'phone' => '01001234567'])->assertStatus(429)
            ->assertJsonPath('message', trans('agents.callback.not_now', [], 'ar'));
        $this->assertSame(0, $agent->contacts()->count());

        $this->unblock($owner);
        $this->api('/callbacks', ['key' => $key, 'visitor' => 'mona', 'phone' => '01001234567'])->assertOk()->assertJsonPath('phone', '01001234567');
    }

    public function test_listens_own_agents_answer_even_when_the_account_that_owns_them_is_blocked(): void
    {
        Http::fake(['*auth_tokens' => Http::response(['name' => 'auth_tokens/house-key'])]);
        Plan::factory()->create(['slug' => 'creator', 'name' => 'Creator', 'price_cents' => 2200, 'monthly_chars' => 180000, 'is_active' => true]);
        Voice::query()->create(['language' => 'ar', 'gender' => 'female', 'tier' => 'hd', 'display_name' => 'Sumaya', 'dialect' => 'ar-EG',
            'internal_voice_id' => 'ar-Gemini-HD-Achernar', 'provider' => 'gemini', 'provider_voice_id' => 'Achernar', 'is_active' => true]);
        $admin = User::factory()->create(['is_admin' => true]);
        $this->artisan('agents:house')->assertSuccessful();
        $this->block($admin);

        $house = Agent::where('public_id', HouseAgent::for('ar')['agent'])->sole();
        $this->assertFalse($house->ownerBlocked());
        $key = HouseAgent::for('ar')['key'];
        $this->withHeaders(['Origin' => rtrim(url('/'), '/')])->getJson('/agent-api/widgets/'.$key)->assertOk()->assertJsonPath('available', true);
        $this->api('/calls', ['key' => $key, 'visitor' => 'v-house'], rtrim(url('/'), '/'))->assertOk()->assertJsonStructure(['token', 'call_key']);
    }
}
