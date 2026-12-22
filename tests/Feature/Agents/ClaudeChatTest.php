<?php

namespace Tests\Feature\Agents;

use App\Models\Agent;
use App\Models\AgentContact;
use App\Models\AgentConversation;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\Subscription;
use App\Models\UsageCounter;
use App\Models\User;
use App\Services\Agents\ClaudeChat;
use App\Support\ProviderSpendLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ModelRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Claude writes the chat replies where Agents → Settings says so, in front of today's text model,
 * which writes every reply Claude does not give: off by default, never without the server's key,
 * never in the Listen apps, never while paused. A reply is charged once whichever model wrote it,
 * each model's tokens at its own prices; a contact Claude saved is not saved again when today's
 * model takes over; a refused key or a spending limit pauses Claude, busy answers too.
 */
class ClaudeChatTest extends TestCase
{
    use RefreshDatabase;

    private const SITE = 'https://cairosmiles.com';

    private const RATE = 50;

    private const CLAUDE = 'api.anthropic.com/*';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.gemini_tts.api_key' => 'test-key', 'services.anthropic.api_key' => 'sk-ant-test']);
        Plan::factory()->free()->create(['monthly_chars' => 10000, 'voice_tier' => 'standard']);
        SiteSetting::set('agents_credits_per_minute', '8100', 'agents');
        SiteSetting::set('agents_chat_credits_per_reply', (string) self::RATE, 'agents');
        // Today's model at its published prices, Claude at its own (config/listen.php).
        config(['listen.agents.chat_price_per_million' => ['in' => 0.75, 'out' => 3.75, 'cached' => 0.075], 'listen.agents.chat_price_changes' => []]);
    }

    private function everyone(): void
    {
        SiteSetting::set(ClaudeChat::SETTING, ClaudeChat::EVERYONE, 'agents');
        SiteSetting::flushGroupCache('agents');
    }

    private function owner(): User
    {
        $plan = Plan::factory()->create(['slug' => 'pro-'.uniqid(), 'price_cents' => 4500, 'voice_tier' => 'hd', 'monthly_chars' => 500000, 'allow_overage' => false,
            'agents_enabled' => true, 'agent_concurrent_calls' => 20]);
        $user = User::factory()->create();
        Subscription::create(['user_id' => $user->id, 'plan_id' => $plan->id, 'status' => 'active']);

        return $user;
    }

    private function liveAgent(User $owner, array $attributes = []): Agent
    {
        return Agent::create(array_merge([
            'user_id' => $owner->id, 'name' => 'Sara', 'business_name' => 'Cairo Smiles', 'business_type' => 'healthcare',
            'jobs' => ['answer', 'leads'], 'language' => 'ar', 'dialect' => 'ar-EG', 'live_voice' => 'Achernar',
            'status' => Agent::LIVE, 'max_call_seconds' => 600, 'first_message' => 'أهلًا بيك',
        ], $attributes));
    }

    private function api(string $path, array $body, array $server = []): TestResponse
    {
        return $this->call('POST', '/agent-api'.$path, [], [], [], ['CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'REMOTE_ADDR' => '203.0.113.9', 'HTTP_ORIGIN' => self::SITE] + $server, json_encode($body));
    }

    /** @return array{0: string, 1: string} the conversation's public id and its chat key */
    private function open(Agent $agent, array $server = []): array
    {
        $start = $this->api('/chats', ['key' => $agent->mainWidget()->public_key, 'page_url' => self::SITE.'/prices', 'visitor' => 'v-1'], $server)->assertOk();

        return [$start->json('conversation'), $start->json('chat_key')];
    }

    private function send(array $chat, string $id, string $text, array $server = []): TestResponse
    {
        return $this->api('/chats/'.$chat[0].'/messages', ['chat_key' => $chat[1], 'id' => $id, 'text' => $text], $server);
    }

    /** A reply's credits in this chat: fixed when it opened, whichever model writes the reply. */
    private function rateOf(array $chat): int
    {
        return (int) AgentConversation::query()->where('public_id', $chat[0])->sole()->reservation['rate'];
    }

    private function creditsUsed(User $user): int
    {
        return (int) UsageCounter::query()->where('user_id', $user->id)->sum('total_chars');
    }

    /** Claude's words, with the tokens it counted. */
    private static function claudeSays(string $text, int $in = 300, int $read = 4000, int $written = 0, int $out = 50, string $stop = 'end_turn'): array
    {
        return ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5', 'stop_reason' => $stop,
            'content' => $text === '' ? [] : [['type' => 'text', 'text' => $text]],
            'usage' => ['input_tokens' => $in, 'cache_read_input_tokens' => $read, 'cache_creation_input_tokens' => $written, 'output_tokens' => $out]];
    }

    private static function claudeCalls(string $id, string $tool, array $args): array
    {
        return ['id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5', 'stop_reason' => 'tool_use',
            'content' => [['type' => 'text', 'text' => 'لحظة.'], ['type' => 'tool_use', 'id' => $id, 'name' => $tool, 'input' => $args]],
            'usage' => ['input_tokens' => 200, 'cache_read_input_tokens' => 4000, 'cache_creation_input_tokens' => 0, 'output_tokens' => 30]];
    }

    private static function geminiSays(string $text, int $in = 1200, int $out = 40): array
    {
        return ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]]]], 'usageMetadata' => ['promptTokenCount' => $in, 'candidatesTokenCount' => $out]];
    }

    private static function geminiCalls(string $tool, array $args): array
    {
        return ['candidates' => [['content' => ['role' => 'model', 'parts' => [['functionCall' => ['name' => $tool, 'args' => $args]]]]]], 'usageMetadata' => ['promptTokenCount' => 1100, 'candidatesTokenCount' => 15]];
    }

    private static function toClaude(ModelRequest $r): bool
    {
        return str_contains($r->url(), 'api.anthropic.com');
    }

    private function lastReply(array $chat): array
    {
        return collect(AgentConversation::query()->where('public_id', $chat[0])->sole()->transcript)->last(fn ($t) => isset($t['re']));
    }

    public function test_by_default_and_without_the_key_or_in_the_apps_today_s_model_writes_every_reply(): void
    {
        Http::fake(['*:generateContent' => Http::response(self::geminiSays('أهلاً بيك'))]);
        $agent = $this->liveAgent($this->owner());

        // Off by default, even with the key.
        $this->assertSame(ClaudeChat::OFF, ClaudeChat::mode());
        $chat = $this->open($agent);
        $this->send($chat, 'm1', 'السلام عليكم')->assertOk()->assertJsonPath('reply', 'أهلاً بيك');
        $reply = $this->lastReply($chat);
        $this->assertSame('gemini-3.8-flash', $reply['model']);
        $this->assertArrayNotHasKey('fallback', $reply);
        $this->assertArrayNotHasKey('written', $reply['tokens']);
        // Today's prices, as before: 1200 read, 40 written.
        $this->assertEqualsWithDelta((1200 * 0.75 + 40 * 3.75) / 1e6, $reply['cost'], 1e-9);

        // Every agent, but this server has no key.
        $this->everyone();
        config(['services.anthropic.api_key' => '']);
        $this->send($chat, 'm2', 'مواعيدكم؟')->assertOk();

        // The key back: a chat opened in the Listen apps stays on today's model, for every message after.
        config(['services.anthropic.api_key' => 'sk-ant-test']);
        $inApp = $this->open($agent, ['HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone) ListenApp/1.2.0']);
        $this->send($inApp, 'm1', 'السلام عليكم')->assertOk();
        $this->assertTrue((bool) AgentConversation::query()->where('public_id', $inApp[0])->sole()->reservation['app']);
        // A message written in the app in a chat opened elsewhere too.
        $this->send($chat, 'm3', 'شكراً', ['HTTP_USER_AGENT' => 'Mozilla/5.0 ListenApp/1.2.0'])->assertOk();

        Http::assertNotSent(fn (ModelRequest $r): bool => self::toClaude($r));
        Http::assertSentCount(4);
    }

    public function test_claude_writes_the_reply_charged_once_at_its_own_prices_with_its_instructions_cached(): void
    {
        $this->everyone();
        Http::fake([self::CLAUDE => Http::response(self::claudeSays('التبييض بـ 900 جنيه.', 300, 4000, 0, 50))]);
        $owner = $this->owner();
        $agent = $this->liveAgent($owner);
        $chat = $this->open($agent);

        $this->send($chat, 'm1', 'بكام التبييض؟')->assertOk()->assertJsonPath('reply', 'التبييض بـ 900 جنيه.');
        $this->assertSame($this->rateOf($chat), $this->creditsUsed($owner), 'one reply, the same credits as ever');
        $reply = $this->lastReply($chat);
        $this->assertSame('claude-haiku-5-5', $reply['model']);
        $this->assertSame(['in' => 4300, 'out' => 50, 'thoughts' => 0, 'cached' => 4000], $reply['tokens']);
        // 300 read at $0.10, 4000 from the cache at a tenth of it, 50 written at $0.50 a million.
        $this->assertEqualsWithDelta((300 * 0.10 + 4000 * 0.01 + 50 * 0.50) / 1e6, $reply['cost'], 1e-9);
        $this->assertEqualsWithDelta($reply['cost'], (float) AgentConversation::query()->where('public_id', $chat[0])->sole()->cost_usd, 1e-5);

        Http::assertSentCount(1);
        [$r] = Http::recorded()->first();
        $body = self::bodyOf($r);
        $this->assertTrue(self::toClaude($r));
        $this->assertTrue($r->hasHeader('x-api-key', 'sk-ant-test') && $r->hasHeader('anthropic-version'));
        $this->assertSame('claude-haiku-5-5', $body['model']);
        $this->assertSame(2000, $body['max_tokens']);
        // The long, unchanging part of the instructions in the cache; the time of day after it.
        $this->assertSame(['type' => 'ephemeral'], $body['system'][0]['cache_control'] ?? null);
        $this->assertStringStartsWith('# Today', $body['system'][1]['text']);
        $this->assertStringNotContainsString('Today is', $body['system'][0]['text']);
        $this->assertArrayNotHasKey('cache_control', $body['system'][1]);
        // Quick and short: no thinking, low effort, no sampling settings (refused by the API).
        $this->assertSame(['type' => 'disabled'], $body['thinking']);
        $this->assertSame(['effort' => 'low'], $body['output_config']);
        $this->assertArrayNotHasKey('temperature', $body);
        // The customer's words, and the agent's tools in Claude's form.
        $this->assertSame([['role' => 'user', 'content' => 'بكام التبييض؟']], $body['messages']);
        $this->assertSame(['type' => 'auto'], $body['tool_choice']);
        $save = collect($body['tools'])->firstWhere('name', 'save_contact');
        $this->assertSame('object', $save['input_schema']['type']);
        $this->assertSame('string', $save['input_schema']['properties']['phone']['type']);
        $this->assertFalse(collect($body['tools'])->contains('name', 'end_call'));
    }

    /** The JSON a request really sent (its data() keeps the objects it was built from). */
    private static function bodyOf(ModelRequest $r): array
    {
        return (array) json_decode($r->body(), true);
    }

    public function test_listens_own_agents_only_leaves_the_members_agents_on_today_s_model(): void
    {
        SiteSetting::set(ClaudeChat::SETTING, ClaudeChat::HOUSE, 'agents');
        SiteSetting::flushGroupCache('agents');
        $owner = $this->owner();
        $member = $this->liveAgent($owner);
        $house = $this->liveAgent($owner, ['settings' => ['house' => true]]);

        $this->assertFalse(ClaudeChat::answers($member, false));
        $this->assertTrue(ClaudeChat::answers($house, false));
        $this->assertFalse(ClaudeChat::answers($house, true), 'never in the apps');

        $this->everyone();
        $this->assertTrue(ClaudeChat::answers($member, false));
        $this->assertTrue(ClaudeChat::answers($house, false));
    }

    public function test_when_claude_is_busy_today_s_model_answers_and_the_customer_is_charged_once(): void
    {
        $this->everyone();
        Http::fake([
            self::CLAUDE => Http::response(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], 529),
            '*:generateContent' => Http::response(self::geminiSays('نفتح من 9 إلى 5.', 1200, 40)),
        ]);
        $owner = $this->owner();
        $chat = $this->open($this->liveAgent($owner));

        $this->send($chat, 'm1', 'مواعيدكم؟')->assertOk()->assertJsonPath('reply', 'نفتح من 9 إلى 5.');
        $this->assertSame($this->rateOf($chat), $this->creditsUsed($owner));
        $reply = $this->lastReply($chat);
        $this->assertSame('gemini-3.8-flash', $reply['model']);
        $this->assertSame('http_529 overloaded_error', $reply['fallback']);
        $this->assertEqualsWithDelta((1200 * 0.75 + 40 * 3.75) / 1e6, $reply['cost'], 1e-9);
        $this->assertNull(ClaudeChat::paused(), 'one busy answer pauses nothing');

        // Three in two minutes: Claude rests a few minutes, and today's model answers at once meanwhile.
        $this->send($chat, 'm2', 'والسبت؟')->assertOk();
        $this->send($chat, 'm3', 'تمام')->assertOk();
        $this->assertStringStartsWith('http_529', ClaudeChat::paused()['why']);
        $this->send($chat, 'm4', 'شكراً')->assertOk();
        Http::assertSentCount(3 + 4);
        $this->assertSame(4 * $this->rateOf($chat), $this->creditsUsed($owner));
    }

    public function test_a_refused_key_or_a_spending_limit_pauses_claude_until_it_is_tried_again(): void
    {
        $this->everyone();
        Http::fake([
            self::CLAUDE => Http::sequence()
                ->push(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']], 401)
                ->push(['type' => 'error', 'error' => ['type' => 'rate_limit_error', 'message' => 'limit', 'details' => ['error_code' => 'enforced_spend_limit_reached']]], 429)
                ->push(self::claudeSays('أهلاً بيك')),
            '*:generateContent' => Http::response(self::geminiSays('أهلاً')),
        ]);
        $chat = $this->open($this->liveAgent($this->owner()));

        $this->send($chat, 'm1', 'السلام عليكم')->assertOk()->assertJsonPath('reply', 'أهلاً');
        $pause = ClaudeChat::paused();
        $this->assertSame('http_401 authentication_error', $pause['why']);
        $this->assertTrue(now()->addMinutes(59)->lt($pause['until']), 'an hour');
        // Paused: the next replies never wait for Claude.
        $this->send($chat, 'm2', 'مواعيدكم؟')->assertOk();
        $this->assertSame(1, Http::recorded(fn (ModelRequest $r): bool => self::toClaude($r))->count());

        // "Try Claude again now": a spending limit reached pauses it again.
        ClaudeChat::resume();
        $this->send($chat, 'm3', 'تمام')->assertOk()->assertJsonPath('reply', 'أهلاً');
        $this->assertSame('http_429 rate_limit_error enforced_spend_limit_reached', ClaudeChat::paused()['why']);

        // After the pause, Claude is tried again by itself.
        $this->travel(61)->minutes();
        $this->assertNull(ClaudeChat::paused());
        $this->send($chat, 'm4', 'شكراً')->assertOk()->assertJsonPath('reply', 'أهلاً بيك');
        $this->assertNotNull(ClaudeChat::last()['ok']);
        $this->assertSame('http_429 rate_limit_error enforced_spend_limit_reached', ClaudeChat::last()['failed']['why']);
    }

    public function test_a_refusal_or_cut_words_go_to_today_s_model_and_claude_s_tokens_are_still_paid(): void
    {
        $this->everyone();
        Http::fake([
            self::CLAUDE => Http::sequence()
                ->push(self::claudeSays('', 2000, 0, 3000, 5, 'refusal'))
                ->push(self::claudeSays('نص مقطوع', 300, 4000, 0, 2000, 'max_tokens')),
            '*:generateContent' => Http::response(self::geminiSays('أهلاً', 1000, 20)),
        ]);
        $owner = $this->owner();
        $chat = $this->open($this->liveAgent($owner));

        $this->send($chat, 'm1', 'سؤال')->assertOk()->assertJsonPath('reply', 'أهلاً');
        $reply = $this->lastReply($chat);
        $this->assertSame('refusal', $reply['fallback']);
        $this->assertSame(3000, $reply['tokens']['written']);
        // Claude's 2000 read and 3000 written to its cache (a quarter more), 5 written; then today's model's.
        $this->assertEqualsWithDelta((2000 * 0.10 + 3000 * 0.125 + 5 * 0.50) / 1e6 + (1000 * 0.75 + 20 * 3.75) / 1e6, $reply['cost'], 1e-6);
        $this->assertSame(2000 + 3000 + 1000, $reply['tokens']['in']);

        $this->send($chat, 'm2', 'سؤال تاني')->assertOk()->assertJsonPath('reply', 'أهلاً');
        $this->assertSame('max_tokens', $this->lastReply($chat)['fallback']);
        $this->assertNull(ClaudeChat::paused(), 'a refusal or a long answer is about one message, not Claude');
        $this->assertSame(2 * $this->rateOf($chat), $this->creditsUsed($owner));
    }

    public function test_claude_uses_the_agent_s_tools_and_hears_each_result(): void
    {
        $this->everyone();
        Http::fake([self::CLAUDE => Http::sequence()
            ->push(self::claudeCalls('toolu_01', 'save_contact', ['name' => 'Mona', 'phone' => '+201001234567', 'note' => 'تبييض يوم السبت']))
            ->push(self::claudeSays('تمام يا منى، هيكلمك الفريق النهارده.'))]);
        $owner = $this->owner();
        $chat = $this->open($this->liveAgent($owner));

        $this->send($chat, 'm1', 'اسمي منى ورقمي 01001234567 عايزة تبييض السبت')->assertOk()
            ->assertJsonPath('reply', 'تمام يا منى، هيكلمك الفريق النهارده.');
        $conversation = AgentConversation::query()->where('public_id', $chat[0])->sole();
        $this->assertSame('+201001234567', $conversation->lead['phone']);
        $this->assertSame(1, AgentContact::query()->where('user_id', $owner->id)->count());
        $reply = $this->lastReply($chat);
        $this->assertSame(['save_contact'], $reply['tools']);
        $this->assertSame(2, $reply['rounds']);
        $this->assertSame($this->rateOf($chat), $this->creditsUsed($owner));

        // The second round: Claude's own turn as it came (its tool's input still an object), then the tool's result for that call.
        Http::assertSent(function (ModelRequest $r): bool {
            $messages = self::bodyOf($r)['messages'] ?? [];

            return count($messages) === 3
                && $messages[1]['role'] === 'assistant' && $messages[1]['content'][1]['id'] === 'toolu_01'
                && str_contains($r->body(), '"input":{"name":"Mona"')
                && $messages[2]['content'][0]['type'] === 'tool_result' && $messages[2]['content'][0]['tool_use_id'] === 'toolu_01'
                && json_decode($messages[2]['content'][0]['content'], true)['result'] === 'saved';
        });
    }

    public function test_a_contact_claude_saved_is_not_saved_again_when_today_s_model_takes_over(): void
    {
        $this->everyone();
        $args = ['name' => 'Mona', 'phone' => '+201001234567'];
        Http::fake([
            self::CLAUDE => Http::sequence()
                ->push(self::claudeCalls('toolu_01', 'save_contact', $args))
                ->push(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'Internal']], 500),
            '*:generateContent' => Http::sequence()
                ->push(self::geminiCalls('save_contact', ['phone' => '+201001234567', 'name' => 'Mona']))
                ->push(self::geminiSays('تمام، هيكلمك الفريق.')),
        ]);
        $owner = $this->owner();
        $chat = $this->open($this->liveAgent($owner));

        $this->send($chat, 'm1', 'اسمي منى ورقمي 01001234567')->assertOk()->assertJsonPath('reply', 'تمام، هيكلمك الفريق.');
        $conversation = AgentConversation::query()->where('public_id', $chat[0])->sole();
        // Saved once (the tool's own count of saves in this conversation), heard as saved by both models.
        $this->assertSame(1, (int) Cache::get('agent-saves:'.$conversation->id));
        $this->assertSame(1, AgentContact::query()->where('user_id', $owner->id)->count());
        Http::assertSent(fn (ModelRequest $r): bool => data_get($r->data(), 'contents.2.parts.0.functionResponse.response.result') === 'saved');
        $reply = $this->lastReply($chat);
        $this->assertSame('http_500 api_error', $reply['fallback']);
        $this->assertSame(['save_contact', 'save_contact'], $reply['tools']);
        $this->assertSame($this->rateOf($chat), $this->creditsUsed($owner));
    }

    public function test_tools_with_nothing_to_fill_stay_objects_and_the_conversation_keeps_its_order(): void
    {
        $tools = ClaudeChat::toolsFrom([['name' => 'look_up', 'description' => 'Look it up', 'parameters' => ['type' => 'OBJECT', 'properties' => []]],
            ['name' => 'show_links', 'description' => 'Links', 'parameters' => ['type' => 'OBJECT', 'properties' => [
                'type' => ['type' => 'STRING', 'enum' => ['A', 'B']], 'networks' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']]]]]]);
        $this->assertStringContainsString('"input_schema":{"type":"object","properties":{}}', json_encode($tools));
        // A property named "type" is a property, and an enum keeps its own words.
        $this->assertSame(['type' => 'string', 'enum' => ['A', 'B']], $tools[1]['input_schema']['properties']['type']);
        $this->assertSame(['type' => 'array', 'items' => ['type' => 'string']], $tools[1]['input_schema']['properties']['networks']);

        $this->assertSame([
            ['role' => 'user', 'content' => "(A record)\nأهلاً"],
            ['role' => 'assistant', 'content' => '(Noted.)'],
            ['role' => 'user', 'content' => 'سؤال'],
        ], ClaudeChat::messagesFrom([
            ['role' => 'model', 'parts' => [['text' => 'never first']]],
            ['role' => 'user', 'parts' => [['text' => '(A record)']]],
            ['role' => 'user', 'parts' => [['text' => 'أهلاً']]],
            ['role' => 'model', 'parts' => [['text' => '(Noted.)']]],
            ['role' => 'user', 'parts' => [['text' => 'سؤال']]],
        ]));

        $system = ClaudeChat::systemFrom("You are Sara.\n\n# Today\nThursday.\n\n# Updated during this conversation\nNew prices.");
        $this->assertSame('You are Sara.', $system[0]['text']);
        $this->assertSame("# Today\nThursday.\n\n# Updated during this conversation\nNew prices.", $system[1]['text']);
    }

    public function test_every_round_claude_answered_is_in_the_site_s_record_of_provider_costs(): void
    {
        ProviderSpendLedger::forgetTable();
        $this->everyone();
        Http::fake([
            self::CLAUDE => Http::sequence()
                ->push(self::claudeSays('', 2000, 0, 3000, 5, 'refusal'))
                ->push(self::claudeSays('أهلاً بيك', 300, 4000, 0, 50)),
            '*:generateContent' => Http::response(self::geminiSays('أهلاً', 1000, 20)),
        ]);
        $chat = $this->open($this->liveAgent($this->owner()));

        $this->send($chat, 'm1', 'سؤال')->assertOk()->assertJsonPath('reply', 'أهلاً');
        $this->send($chat, 'm2', 'سؤال تاني')->assertOk()->assertJsonPath('reply', 'أهلاً بيك');

        $claude = DB::table(ProviderSpendLedger::TABLE)->where('provider', ProviderSpendLedger::ANTHROPIC)->get();
        $this->assertCount(1, $claude, 'one hour, one model, one place in the site');
        $row = $claude->first();
        $this->assertSame('claude-haiku-5-5', $row->model);
        // The refused round is paid for too: two rounds, each at its own cost.
        $this->assertSame(2, (int) $row->calls);
        $this->assertSame(2000 + 3000 + 300 + 4000, (int) $row->input_tokens);
        $this->assertSame(4000, (int) $row->cached_tokens);
        $this->assertSame(55, (int) $row->output_tokens);
        $this->assertSame(0, (int) $row->fallback_priced_calls);
        $this->assertEqualsWithDelta((2000 * 0.10 + 3000 * 0.125 + 5 * 0.50) / 1e6 + (300 * 0.10 + 4000 * 0.01 + 50 * 0.50) / 1e6, (float) $row->cost_usd, 1e-6, 'each round rounded to a millionth of a dollar');
        // Today's model's round is recorded as before, once.
        $this->assertSame(1, (int) DB::table(ProviderSpendLedger::TABLE)->where('provider', ProviderSpendLedger::GEMINI)->sum('calls'));
    }

    public function test_a_request_claude_would_not_take_never_pauses_it_alone(): void
    {
        $this->everyone();
        Http::fake([
            self::CLAUDE => Http::response(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'bad request']], 400),
            '*:generateContent' => Http::response(self::geminiSays('أهلاً')),
        ]);
        $chat = $this->open($this->liveAgent($this->owner()));

        $this->send($chat, 'm1', 'السلام عليكم')->assertOk()->assertJsonPath('reply', 'أهلاً');
        $this->assertSame('http_400 invalid_request_error', $this->lastReply($chat)['fallback']);
        $this->assertNull(ClaudeChat::paused(), 'one visitor\'s words do not switch Claude off for every agent');

        // Refused three times in two minutes: then it rests, a few minutes only.
        $this->send($chat, 'm2', 'مواعيدكم؟')->assertOk();
        $this->send($chat, 'm3', 'تمام')->assertOk();
        $pause = ClaudeChat::paused();
        $this->assertSame('http_400 invalid_request_error', $pause['why']);
        $this->assertTrue(now()->addMinutes(6)->gt($pause['until']));
    }

    public function test_a_message_of_spaces_alone_is_empty_and_no_model_is_asked(): void
    {
        $this->everyone();
        Http::fake();
        $chat = $this->open($this->liveAgent($this->owner()));

        // No-break, ideographic and thin spaces, a zero-width one.
        $this->send($chat, 'm1', "\u{00A0}\u{3000} \u{2009}\u{200B}\u{00A0}")->assertStatus(422);
        Http::assertNothingSent();
        $this->assertSame('', ClaudeChat::trimmed("\u{00A0}\u{3000}\u{202F}"));
        $this->assertSame('أهلاً', ClaudeChat::trimmed("\u{00A0} أهلاً\u{3000}"));

        // An old turn of spaces alone is left out; the customer's turn always comes last, or Claude is not asked.
        $this->assertSame([['role' => 'user', 'content' => "أهلاً\nسؤال"]], ClaudeChat::messagesFrom([
            ['role' => 'user', 'parts' => [['text' => 'أهلاً']]],
            ['role' => 'model', 'parts' => [['text' => "\u{00A0}\u{3000}"]]],
            ['role' => 'user', 'parts' => [['text' => 'سؤال']]],
        ]));
        $this->assertSame([], ClaudeChat::messagesFrom([
            ['role' => 'user', 'parts' => [['text' => 'أهلاً']]],
            ['role' => 'model', 'parts' => [['text' => 'أهلاً بيك']]],
        ]));
    }

    public function test_a_model_with_no_prices_is_never_asked_and_each_model_s_cache_is_priced_as_its_own(): void
    {
        $this->everyone();
        $agent = $this->liveAgent($this->owner());
        $this->assertTrue(ClaudeChat::answers($agent, false));

        config(['listen.agents.claude_chat.model' => 'claude-fable-5-2']);
        $this->assertFalse(ClaudeChat::priced('claude-fable-5-2'));
        $this->assertFalse(ClaudeChat::answers($agent, false), 'what it costs could not be counted');

        // Sonnet 5.5 and Opus 5.5 read from their cache at 0.05 of their input price; Haiku 5.5 at 0.1.
        $usage = ['in' => 4300, 'out' => 50, 'cached' => 4000, 'written' => 0];
        $this->assertEqualsWithDelta((300 * 2.00 + 4000 * 0.10 + 50 * 10.00) / 1e6, ClaudeChat::cost($usage, 'claude-sonnet-5-5'), 1e-9);
        $this->assertEqualsWithDelta((300 * 4.00 + 4000 * 0.20 + 50 * 20.00) / 1e6, ClaudeChat::cost($usage, 'claude-opus-5-5'), 1e-9);
        $this->assertEqualsWithDelta((300 * 0.10 + 4000 * 0.01 + 50 * 0.50) / 1e6, ClaudeChat::cost($usage, 'claude-haiku-5-5'), 1e-9);
    }

    public function test_the_same_contact_with_other_words_is_saved_once_and_claude_s_last_reply_is_only_one_it_wrote(): void
    {
        $this->everyone();
        Http::fake([
            self::CLAUDE => Http::sequence()
                ->push(self::claudeCalls('toolu_01', 'save_contact', ['name' => 'Mona', 'phone' => '+20 100 123 4567', 'note' => 'تبييض السبت']))
                ->push(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'Internal']], 500),
            '*:generateContent' => Http::sequence()
                ->push(self::geminiCalls('save_contact', ['name' => 'منى', 'phone' => '+201001234567', 'note' => 'عايزة تبييض يوم السبت']))
                ->push(self::geminiSays('تمام، هيكلمك الفريق.')),
        ]);
        $owner = $this->owner();
        $chat = $this->open($this->liveAgent($owner));

        $this->send($chat, 'm1', 'اسمي منى ورقمي 01001234567')->assertOk()->assertJsonPath('reply', 'تمام، هيكلمك الفريق.');
        $conversation = AgentConversation::query()->where('public_id', $chat[0])->sole();
        $this->assertSame(1, (int) Cache::get('agent-saves:'.$conversation->id), 'the same phone: one save, whatever name or note each model wrote');
        $this->assertSame('تبييض السبت', $conversation->lead['note'] ?? null);
        // Claude answered a round (a tool call) but wrote no reply: today's model did.
        $this->assertNull(ClaudeChat::last()['ok']);
        $this->assertSame('http_500 api_error', ClaudeChat::last()['failed']['why']);
    }

    public function test_a_fault_on_our_side_counts_as_busy_and_the_key_is_sent_without_spaces(): void
    {
        $this->everyone();
        config(['services.anthropic.api_key' => "  sk-ant-test\n"]);
        $calls = 0;
        Http::fake(function (ModelRequest $r) use (&$calls) {
            if (self::toClaude($r)) {
                $calls++;
                $this->assertTrue($r->hasHeader('x-api-key', 'sk-ant-test'));

                throw new \RuntimeException('cURL error 43: something on our side');
            }

            return Http::response(self::geminiSays('أهلاً'));
        });
        $chat = $this->open($this->liveAgent($this->owner()));

        $this->send($chat, 'm1', 'السلام عليكم')->assertOk()->assertJsonPath('reply', 'أهلاً');
        $this->assertSame('error', $this->lastReply($chat)['fallback']);
        $this->assertNull(ClaudeChat::paused());
        $this->send($chat, 'm2', 'مواعيدكم؟')->assertOk();
        $this->send($chat, 'm3', 'تمام')->assertOk();
        // The same fault every time: it rests a few minutes instead of being tried on every reply.
        $this->assertSame('error', ClaudeChat::paused()['why']);
        $this->send($chat, 'm4', 'شكراً')->assertOk();
        $this->assertSame(3, $calls);
    }
}
