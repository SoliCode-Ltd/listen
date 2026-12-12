<?php

namespace Tests\Feature\PayLinks;

use App\Models\Agent;
use App\Models\AgentConversation;
use App\Models\PayLink;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\Agents\AgentChats;
use App\Services\Agents\ClaudeChat;
use App\Services\Agents\LiveSession;
use App\Services\Billing\PayLinks;
use App\Support\Agents\AgentInstructions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ModelRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Stripe\ApiRequestor;
use Tests\Support\AgentChatFakes;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Raed and Sara, Listen's own agents, send a "Pay now" button in a written chat (the pay_link tool,
 * App\Services\Billing\PayLinks): only they, only in a written chat, never in the apps or on a call.
 * The button's address goes to the chat, never to the model and never into the transcript; the
 * same choice gets the same button, and a conversation, a visitor, a network address and the site
 * each make only so many. A member's own agent sees no change at all.
 */
class PayLinkAgentToolTest extends TestCase
{
    use AgentChatFakes;
    use RefreshDatabase;

    private const SITE = 'https://listen.test';

    private FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'https://listenai.studio',
            'services.gemini_tts.api_key' => 'test-key',
            'services.stripe.key' => 'pk_test_fake',
            'services.stripe.secret' => 'sk_test_fake',
            'cashier.key' => 'pk_test_fake',
            'cashier.secret' => 'sk_test_fake',
            'listen.pay_links.enabled' => true,
            'listen.agents.chat_price_per_million' => ['in' => 0.0, 'out' => 0.0],
            'listen.agents.chat_price_changes' => [],
        ]);
        $this->stripe = new FakeStripeHttpClient;
        ApiRequestor::setHttpClient($this->stripe);
        Plan::factory()->free()->create(['slug' => 'free', 'monthly_chars' => 10000, 'voice_tier' => 'standard']);
        Plan::factory()->create(['slug' => 'pro', 'name' => 'Pro', 'price_cents' => 1000, 'monthly_chars' => 500000, 'is_active' => true,
            'stripe_price_monthly' => 'price_pro_m', 'stripe_price_yearly' => 'price_pro_y',
            'discount_percentage' => 30, 'discount_duration' => Plan::DISCOUNT_FOREVER, 'stripe_coupon_id' => 'listen_pro_discount_30_forever']);
        // The checkout's own price read, warm: opening a chat or minting a link asks Stripe nothing.
        Cache::put('stripe_price_meta:price_pro_m', ['amount_cents' => 1000, 'currency' => 'USD', 'interval' => 'month', 'interval_count' => 1], now()->addDay());
        Cache::put('stripe_price_meta:price_pro_y', ['amount_cents' => 9600, 'currency' => 'USD', 'interval' => 'year', 'interval_count' => 1], now()->addDay());
        SiteSetting::set('agents_credits_per_minute', '8100', 'agents');
        SiteSetting::set('agents_chat_credits_per_reply', '50', 'agents');
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);

        parent::tearDown();
    }

    /** Listen's own English agent (Raed), owned by an admin. */
    private function house(string $language = 'en'): Agent
    {
        return $this->agent($this->owner(admin: true), ['name' => 'Raed', 'business_name' => 'Listen', 'language' => $language,
            'dialect' => $language === 'en' ? 'en-US' : 'ar-EG', 'settings' => ['house' => $language]]);
    }

    private function agent(User $owner, array $attributes = []): Agent
    {
        return Agent::create(array_merge([
            'user_id' => $owner->id, 'name' => 'Sara', 'business_name' => 'Cairo Smiles', 'business_type' => 'healthcare',
            'jobs' => ['answer', 'leads'], 'language' => 'en', 'dialect' => 'en-US', 'live_voice' => 'Achernar',
            'status' => Agent::LIVE, 'max_call_seconds' => 600, 'first_message' => 'Hello',
        ], $attributes));
    }

    private function api(string $path, array $body, array $server = []): TestResponse
    {
        return $this->call('POST', '/agent-api'.$path, [], [], [], ['CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'REMOTE_ADDR' => '203.0.113.9', 'HTTP_ORIGIN' => self::SITE] + $server, json_encode($body));
    }

    /** @return array{0: string, 1: string} the conversation's public id and its chat key */
    private function open(Agent $agent, array $server = [], string $visitor = 'v-1'): array
    {
        $start = $this->api('/chats', ['key' => $agent->mainWidget()->public_key, 'page_url' => self::SITE.'/en/pricing', 'visitor' => $visitor], $server)->assertOk();

        return [$start->json('conversation'), $start->json('chat_key')];
    }

    private function send(array $chat, string $id, string $text, array $server = []): TestResponse
    {
        return $this->api('/chats/'.$chat[0].'/messages', ['chat_key' => $chat[1], 'id' => $id, 'text' => $text], $server);
    }

    private function conversation(array $chat): AgentConversation
    {
        return AgentConversation::query()->where('public_id', $chat[0])->sole();
    }

    /** The tools the text model was given in each request, by name. */
    private function toolsAsked(): array
    {
        return Http::recorded(fn (ModelRequest $r): bool => str_contains($r->url(), ':generateContent'))
            ->map(fn (array $pair): array => array_column((array) data_get($pair[0]->data(), 'tools.0.functionDeclarations', []), 'name'))->values()->all();
    }

    /** A written conversation of $agent, started as AgentChats starts one. */
    private function started(Agent $agent, array $context = [], string $channel = 'chat'): AgentConversation
    {
        return app(AgentChats::class)->start($agent, $agent->mainWidget(), $context + ['visitor' => 'v-1'], $channel)['conversation'];
    }

    private static function tokenOf(string $url): string
    {
        return preg_match('#/(?:ar|en)/pay/([A-Za-z0-9]{48})$#', $url, $m) === 1 ? $m[1] : '';
    }

    public function test_only_listen_own_agents_get_the_tool_in_written_chats(): void
    {
        Http::fake(['*:generateContent' => Http::response(self::says('Hello!'))]);
        $house = $this->house();
        $member = $this->agent($this->owner());

        // Listen's own agent, in its website chat.
        $this->send($this->open($house), 'm1', 'Hi')->assertOk();
        // A member's agent, even one whose owner is an admin.
        $this->send($this->open($member), 'm1', 'Hi')->assertOk();
        $adminsOwn = $this->agent($this->owner(admin: true));
        $this->send($this->open($adminsOwn), 'm1', 'Hi')->assertOk();
        // Listen's own agent in the Listen apps: a message written there, and a chat opened there.
        $this->send($this->open($house, [], 'v-2'), 'm1', 'Hi', ['HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone) ListenApp/1.2.0'])->assertOk();
        $inApp = $this->open($house, ['HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone) ListenApp/1.2.0'], 'v-3');
        $this->assertTrue((bool) $this->conversation($inApp)->reservation['app']);
        $this->send($inApp, 'm1', 'Hi')->assertOk();

        $asked = $this->toolsAsked();
        $this->assertCount(5, $asked);
        $this->assertContains('pay_link', $asked[0]);
        foreach ([1, 2, 3, 4] as $i) {
            $this->assertNotContains('pay_link', $asked[$i], 'request '.$i);
        }
        // The rest of the tools are the same for all of them.
        $this->assertSame($asked[1], array_values(array_diff($asked[0], ['pay_link'])));
        // Never on a call: the call's tools (and the live call's setup) never hold it.
        $this->assertNotContains('pay_link', array_column(LiveSession::tools($house), 'name'));
        $this->assertNotContains('pay_link', array_column(LiveSession::tools($member), 'name'));
        $this->assertSame(0, PayLink::query()->count());
    }

    public function test_a_members_agent_never_gets_the_tool_or_the_rule(): void
    {
        $this->freezeTime();
        $member = $this->agent($this->owner(admin: true));
        $conversation = $this->started($member);

        $this->assertFalse(app(PayLinks::class)->offeredIn($member, $conversation, false));
        foreach ([AgentInstructions::SITE, AgentInstructions::WHATSAPP] as $place) {
            // The flag changes nothing at all for a member's agent, wherever it comes from.
            $this->assertSame(AgentInstructions::build($member, true, $place), AgentInstructions::build($member, true, $place, true));
        }
        $this->assertSame(AgentInstructions::chatSafety($member), AgentInstructions::chatSafety($member, true));
        // Nor for Listen's own agent on a call.
        $house = $this->house();
        $this->assertSame(AgentInstructions::build($house), AgentInstructions::build($house, false, AgentInstructions::SITE, true));

        Http::fake(['*:generateContent' => Http::sequence()
            ->push(self::calls('pay_link', ['plan' => 'pro', 'cycle' => 'monthly']))
            ->push(self::says('Sorry, I cannot do that.'))]);
        $chat = $this->open($member);
        $this->send($chat, 'm1', 'I want Pro monthly')->assertOk()->assertJsonPath('links', []);
        // A model that names it anyway hears that there is no such tool, and nothing is made.
        Http::assertSent(fn (ModelRequest $r): bool => data_get($r->data(), 'contents.2.parts.0.functionResponse.response.result') === 'unknown_tool');
        $this->assertSame(0, PayLink::query()->count());
        $system = (string) data_get(Http::recorded()->first()[0]->data(), 'systemInstruction.parts.0.text');
        $this->assertStringNotContainsString('pay_link', $system);
        $this->assertStringNotContainsString('Pay now', $system);
    }

    public function test_the_tool_sends_a_button_the_model_never_hears(): void
    {
        Http::fake(['*:generateContent' => Http::sequence()
            ->push(self::calls('pay_link', ['plan' => 'pro', 'cycle' => 'monthly', 'language' => 'en']))
            ->push(self::says('The Pro plan is $7 a month. I have sent you the Pay now button.'))]);
        $chat = $this->open($this->house());

        $reply = $this->send($chat, 'm1', 'I want Pro, monthly')->assertOk();
        $reply->assertJsonPath('links.0.network', 'pay')->assertJsonPath('links.0.label', 'Pay now');
        $url = (string) $reply->json('links.0.url');
        $this->assertMatchesRegularExpression('#^https://listenai\.studio/en/pay/[A-Za-z0-9]{48}$#', $url);
        $token = self::tokenOf($url);
        $link = PayLink::query()->sole();
        $this->assertSame($link->id, (int) $reply->json('links.0.pay_link'));
        $this->assertSame(['pro', 'monthly', 'en', PayLink::OPEN], [$link->plan_slug, $link->billing_cycle, $link->locale, $link->status]);

        // The model heard what to say, never the address.
        $second = Http::recorded()->values()[1][0];
        $heard = data_get($second->data(), 'contents.2.parts.0.functionResponse');
        $this->assertSame('pay_link', $heard['name']);
        $this->assertSame('sent', $heard['response']['result']);
        $this->assertArrayNotHasKey('links', $heard['response']);
        $this->assertStringNotContainsStringIgnoringCase('http', json_encode($heard));
        $this->assertStringNotContainsString($token, json_encode($second->data()));

        // The transcript keeps the button without its address: its plan and billing instead.
        $conversation = $this->conversation($chat);
        $turn = collect($conversation->transcript)->firstWhere('kind', 'links');
        $this->assertSame('', $turn['links'][0]['url']);
        $this->assertSame('pay', $turn['links'][0]['network']);
        $this->assertSame($link->id, (int) $turn['links'][0]['pay_link']);
        $this->assertStringNotContainsString('http', $turn['text']);
        $this->assertStringNotContainsString($token, json_encode($conversation->transcript));
        $this->assertSame(['pay_link'], collect($conversation->transcript)->last()['tools']);
        $this->assertStringNotContainsString($token, (string) json_encode($conversation->getAttributes()));
    }

    public function test_the_same_choice_gets_the_same_link_and_a_conversation_gets_three(): void
    {
        foreach (['starter' => 500, 'creator' => 2000, 'business' => 9000] as $slug => $cents) {
            Plan::factory()->create(['slug' => $slug, 'name' => ucfirst($slug), 'price_cents' => $cents, 'monthly_chars' => 500000, 'is_active' => true,
                'stripe_price_monthly' => 'price_'.$slug.'_m', 'stripe_price_yearly' => 'price_'.$slug.'_y']);
            Cache::put('stripe_price_meta:price_'.$slug.'_m', ['amount_cents' => $cents, 'currency' => 'USD', 'interval' => 'month', 'interval_count' => 1], now()->addDay());
            Cache::put('stripe_price_meta:price_'.$slug.'_y', ['amount_cents' => $cents * 10, 'currency' => 'USD', 'interval' => 'year', 'interval_count' => 1], now()->addDay());
        }
        $choices = [];
        foreach (['starter', 'creator', 'pro', 'business'] as $slug) {
            foreach (['monthly', 'yearly'] as $cycle) {
                $choices[] = ['plan' => $slug, 'cycle' => $cycle, 'language' => 'en'];
            }
        }
        $house = $this->house();
        $links = app(PayLinks::class);

        // The same choice twice: the same link.
        $one = $this->started($house);
        $first = $links->forAgent($one, $choices[0], hash('sha256', '203.0.113.9'));
        $again = $links->forAgent($one, $choices[0], hash('sha256', '203.0.113.9'));
        $this->assertSame('sent', $first['result']);
        $this->assertSame($first['links'][0]['url'], $again['links'][0]['url']);
        $this->assertSame(1, PayLink::query()->count());

        // Three in one conversation; a fourth choice is "enough".
        $links->forAgent($one, $choices[1], hash('sha256', '203.0.113.9'));
        $links->forAgent($one, $choices[2], hash('sha256', '203.0.113.9'));
        $this->assertSame('enough', $links->forAgent($one, $choices[3], hash('sha256', '203.0.113.9'))['result']);
        $this->assertSame(3, PayLink::query()->count());

        // Six from one visitor in a day, across conversations; the seventh is "enough".
        $two = $this->started($house);
        foreach ([3, 4, 5] as $i) {
            $this->assertSame('sent', $links->forAgent($two, $choices[$i], hash('sha256', '203.0.113.9'))['result']);
        }
        $three = $this->started($house);
        $this->assertSame('enough', $links->forAgent($three, $choices[6], hash('sha256', '203.0.113.9'))['result']);
        $this->assertSame(6, PayLink::query()->count());

        // Twelve from one network address in a day, across visitor strings; the thirteenth is "enough".
        $net = hash('sha256', '198.51.100.7');
        $made = 0;
        foreach (['n-1', 'n-2'] as $visitor) {
            foreach ([[0, 1, 2], [3, 4, 5]] as $set) {
                $c = $this->started($house, ['visitor' => $visitor]);
                foreach ($set as $i) {
                    $this->assertSame('sent', $links->forAgent($c, $choices[$i], $net)['result']);
                    $made++;
                }
            }
        }
        $this->assertSame(12, $made);
        $this->assertSame('enough', $links->forAgent($this->started($house, ['visitor' => 'n-3']), $choices[0], $net)['result']);

        // Over the site's day: unavailable, whoever asks.
        $template = PayLink::query()->first()->only(['plan_id', 'plan_slug', 'billing_cycle', 'locale', 'channel', 'expires_at']);
        $rows = [];
        for ($i = PayLink::query()->count(); $i < PayLinks::PER_SITE_DAY; $i++) {
            $rows[] = $template + ['token_hash' => hash('sha256', 'filler-'.$i), 'token_encrypted' => 'x', 'status' => PayLink::OPEN,
                'expires_at' => now()->addDays(7), 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            PayLink::query()->insert($chunk);
        }
        $this->assertSame('unavailable', $links->forAgent($this->started($house, ['visitor' => 'fresh']), $choices[7], hash('sha256', '192.0.2.1'))['result']);
    }

    public function test_the_quote_is_in_the_customers_language(): void
    {
        $house = $this->house();
        app()->setLocale('en');
        $heard = app(PayLinks::class)->forAgent($this->started($house), ['plan' => 'pro', 'cycle' => 'monthly', 'language' => 'ar']);

        $this->assertSame('sent', $heard['result']);
        $this->assertSame('en', app()->getLocale(), 'the app\'s locale is put back');
        $link = PayLink::query()->sole();
        $this->assertSame('ar', $link->locale);
        $this->assertStringContainsString('/ar/pay/', $heard['links'][0]['url']);
        $this->assertSame('ادفع الآن', $heard['links'][0]['label']);
        // The model is told the button's own Arabic words, so an Arabic reply never calls it "Pay now".
        $this->assertStringContainsString('"ادفع الآن"', (string) $heard['say']);
        $this->assertStringNotContainsString('Pay now', (string) $heard['say']);
        $english = app(PayLinks::class)->forAgent($this->started($house, ['visitor' => 'v-en']), ['plan' => 'pro', 'cycle' => 'monthly', 'language' => 'en']);
        $this->assertStringContainsString('"Pay now"', (string) $english['say']);
        $this->assertStringNotContainsString('ادفع', (string) $english['say']);
        $this->assertSame('en', app()->getLocale());
        // The price and the offer as the Arabic pay page shows them (it reads the same quote).
        $quote = app(PayLinks::class)->quote('pro', 'monthly', app(\App\Services\LocalizedPricingService::class)->contextForCountry($link->country), 'ar');
        $this->assertStringContainsString($quote['amount_formatted'], (string) $heard['price']);
        $this->assertSame($quote['offer'], $heard['offer']);
        $this->assertNotNull($heard['offer']);
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', (string) $heard['offer']);
        $this->assertSame('en', app()->getLocale());
    }

    /** A customer who pays in their own currency hears every price in it, never the facts' dollars. */
    public function test_the_house_chat_gives_prices_in_the_customers_currency(): void
    {
        $links = app(PayLinks::class);
        $house = $this->house('ar');

        // Paying in dollars: nothing is added, the facts' prices stand.
        $us = $this->started($house, ['visitor' => 'v-us']);
        $us->forceFill(['country' => 'US'])->save();
        $this->assertNull($links->localPrices($us, 'ar'));

        // Paying in Egyptian pounds: every plan in pounds, with the rule against dollars.
        SiteSetting::set('pricing_forced_country_code', 'EG', 'billing');
        $eg = $this->started($house, ['visitor' => 'v-eg']);
        $block = (string) $links->localPrices($eg, 'ar');
        $quote = $links->quote('pro', 'monthly', app(\App\Services\LocalizedPricingService::class)->contextForCountry($eg->country), 'ar');
        $this->assertTrue($quote['is_converted']);
        $this->assertStringContainsString('# Prices in this customer\'s currency ('.$quote['currency'].')', $block);
        $this->assertStringContainsString('never in dollars', $block);
        $this->assertStringContainsString($quote['plan_name'].': '.$quote['amount_formatted'].' a month', $block);

        // In the chat's instructions, after today's date and before the language line; a member's agent never.
        Http::fake(['*:generateContent' => Http::response(self::says('أهلًا'))]);
        $this->send($this->open($house, [], 'v-eg2'), 'm1', 'بكم باقة احترافي؟')->assertOk();
        $system = (string) data_get(Http::recorded()->last()[0]->data(), 'systemInstruction.parts.0.text');
        $this->assertStringContainsString($quote['amount_formatted'], $system);
        $this->assertGreaterThan(strpos($system, '# Today'), strpos($system, '# Prices in this customer'));
        $member = $this->agent($this->owner());
        $this->send($this->open($member, [], 'v-eg3'), 'm1', 'Hi')->assertOk();
        $this->assertStringNotContainsString('# Prices in this customer', (string) data_get(Http::recorded()->last()[0]->data(), 'systemInstruction.parts.0.text'));
    }

    public function test_a_signed_in_member_hears_that_the_button_opens_their_checkout(): void
    {
        if (! AgentConversation::keepsCaller()) {
            $this->markTestSkipped('The caller column is not there.');
        }
        $house = $this->house();
        $signedIn = $this->started($house, ['caller' => ['email' => 'member@example.com', 'name' => 'Mona']]);
        $guest = $this->started($house, ['visitor' => 'v-guest']);

        $member = app(PayLinks::class)->forAgent($signedIn, ['plan' => 'pro', 'cycle' => 'monthly', 'language' => 'en']);
        $visitor = app(PayLinks::class)->forAgent($guest, ['plan' => 'pro', 'cycle' => 'monthly', 'language' => 'en']);

        $this->assertSame('sent', $member['result']);
        $this->assertStringContainsString('their own account\'s checkout', $member['say']);
        $this->assertStringNotContainsString('account is made', $member['say']);
        $this->assertStringContainsString('account is made once they pay', $visitor['say']);
        $this->assertStringNotContainsString('member@example.com', json_encode($member));
    }

    public function test_a_message_sent_again_gets_the_same_button(): void
    {
        Http::fake(['*:generateContent' => Http::sequence()
            ->push(self::calls('pay_link', ['plan' => 'pro', 'cycle' => 'yearly', 'language' => 'en']))
            ->push(self::says('Here it is.'))]);
        $chat = $this->open($this->house());

        $first = $this->send($chat, 'm1', 'Pro yearly please')->assertOk();
        // The same message again (a lost connection, a second tap): the same answer, no second model call.
        $again = $this->send($chat, 'm1', 'Pro yearly please')->assertOk()->assertJsonPath('reply', 'Here it is.');
        $this->assertSame($first->json('links'), $again->json('links'));
        $this->assertMatchesRegularExpression('#/en/pay/[A-Za-z0-9]{48}$#', (string) $again->json('links.0.url'));
        Http::assertSentCount(2);
        $this->assertSame(1, PayLink::query()->count());

        // Once the link can no longer be paid, the reply given again leaves its button out.
        PayLink::query()->update(['status' => PayLink::CLAIMED]);
        $this->send($chat, 'm1', 'Pro yearly please')->assertOk()->assertJsonPath('reply', 'Here it is.')->assertJsonPath('links', []);
        Http::assertSentCount(2);
    }

    /** Claude calls a tool (its answer as the Messages API gives it). */
    private static function claudeCalls(string $tool, array $args): array
    {
        return ['id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => ClaudeChat::model(), 'stop_reason' => 'tool_use',
            'content' => [['type' => 'tool_use', 'id' => 'toolu_01', 'name' => $tool, 'input' => $args]],
            'usage' => ['input_tokens' => 200, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0, 'output_tokens' => 30]];
    }

    /** Claude answers in words. */
    private static function claudeSays(string $text): array
    {
        return ['id' => 'msg_3', 'type' => 'message', 'role' => 'assistant', 'model' => ClaudeChat::model(), 'stop_reason' => 'end_turn',
            'content' => [['type' => 'text', 'text' => $text]],
            'usage' => ['input_tokens' => 300, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0, 'output_tokens' => 40]];
    }

    private function claudeForEveryone(): void
    {
        config(['services.anthropic.api_key' => 'sk-ant-test']);
        SiteSetting::set(ClaudeChat::SETTING, ClaudeChat::EVERYONE, 'agents');
        SiteSetting::flushGroupCache('agents');
    }

    public function test_claude_sends_the_button_the_same_way(): void
    {
        $this->claudeForEveryone();
        Http::fake([
            'api.anthropic.com/*' => Http::sequence()
                ->push(self::claudeCalls('pay_link', ['plan' => 'pro', 'cycle' => 'monthly', 'language' => 'en']))
                ->push(self::claudeSays('The Pro plan is $7 a month. I have sent you the Pay now button.')),
            '*:generateContent' => Http::response(self::says('Today\'s model was not needed.')),
        ]);
        $chat = $this->open($this->house());

        $reply = $this->send($chat, 'm1', 'Pro monthly')->assertOk()->assertJsonPath('reply', 'The Pro plan is $7 a month. I have sent you the Pay now button.');
        $reply->assertJsonCount(1, 'links')->assertJsonPath('links.0.network', 'pay')->assertJsonPath('links.0.label', 'Pay now');
        $url = (string) $reply->json('links.0.url');
        $this->assertMatchesRegularExpression('#^https://listenai\.studio/en/pay/[A-Za-z0-9]{48}$#', $url);
        $this->assertSame(1, PayLink::query()->count());
        Http::assertNotSent(fn (ModelRequest $r): bool => str_contains($r->url(), ':generateContent'));

        // Claude was given the tool, and heard what to say, never the address.
        $toClaude = Http::recorded(fn (ModelRequest $r): bool => str_contains($r->url(), 'api.anthropic.com'))->values();
        $this->assertCount(2, $toClaude);
        $this->assertContains('pay_link', array_column((array) data_get($toClaude[0][0]->data(), 'tools'), 'name'));
        $result = collect((array) data_get($toClaude[1][0]->data(), 'messages'))->last();
        $this->assertSame('tool_result', data_get($result, 'content.0.type'));
        $heard = json_decode((string) data_get($result, 'content.0.content'), true);
        $this->assertSame('sent', $heard['result']);
        $this->assertArrayNotHasKey('links', $heard);
        $this->assertStringNotContainsString('/pay/', json_encode($toClaude[1][0]->data()));
        $this->assertStringNotContainsString(self::tokenOf($url), json_encode($toClaude[1][0]->data()));

        // The transcript keeps it without its address, as on today's model.
        $conversation = $this->conversation($chat);
        $turn = collect($conversation->transcript)->firstWhere('kind', 'links');
        // (Equal, not identical: MySQL keeps a JSON object's keys in its own order.)
        $this->assertEquals([['network' => 'pay', 'url' => '', 'label' => 'Pay now', 'pay_link' => PayLink::query()->sole()->id]], $turn['links']);
        $this->assertStringNotContainsString(self::tokenOf($url), json_encode($conversation->transcript));
    }

    public function test_claude_then_fallback_makes_one_link(): void
    {
        $this->claudeForEveryone();
        Http::fake([
            'api.anthropic.com/*' => Http::sequence()
                ->push(self::claudeCalls('pay_link', ['plan' => 'pro', 'cycle' => 'monthly', 'language' => 'en']))
                ->push(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'Internal']], 500),
            // Today's model makes the same choice in its own words.
            '*:generateContent' => Http::sequence()
                ->push(self::calls('pay_link', ['plan' => ' Pro ', 'cycle' => 'MONTHLY', 'language' => 'en']))
                ->push(self::says('Here is your Pay now button.')),
        ]);
        $chat = $this->open($this->house());

        $reply = $this->send($chat, 'm1', 'Pro monthly')->assertOk()->assertJsonPath('reply', 'Here is your Pay now button.');
        $this->assertSame(1, PayLink::query()->count());
        $reply->assertJsonCount(1, 'links')->assertJsonPath('links.0.network', 'pay');
        // Claude heard the result without the address too.
        $toClaude = Http::recorded(fn (ModelRequest $r): bool => str_contains($r->url(), 'api.anthropic.com'))->values();
        $this->assertStringNotContainsString('/pay/', json_encode($toClaude[1][0]->data()));
        $last = collect($this->conversation($chat)->transcript)->last();
        $this->assertSame(['pay_link', 'pay_link'], $last['tools']);
        $this->assertSame('http_500 api_error', $last['fallback']);
    }

    public function test_the_network_address_given_with_a_message_reaches_the_tool(): void
    {
        // The counter of links one network address made today (PayLinks::PER_NETWORK_DAY), for the address the
        // website's chat passes with the message (reply()'s context).
        $net = hash('sha256', '198.51.100.20');
        $house = $this->house();
        $chats = app(AgentChats::class);
        Http::fake(['*:generateContent' => Http::sequence()
            ->push(self::calls('pay_link', ['plan' => 'pro', 'cycle' => 'monthly', 'language' => 'en']))
            ->push(self::says('Here it is.'))]);

        $first = $chats->reply($this->started($house), 'm1', 'Pro monthly', ['network' => $net]);
        $this->assertTrue($first['ok']);
        $this->assertSame('pay', $first['links'][0]['network']);
        $this->assertSame(1, (int) Cache::get('pay-link-mint-net:'.$net));

        // Claude's way passes it too.
        $this->claudeForEveryone();
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push(self::claudeCalls('pay_link', ['plan' => 'pro', 'cycle' => 'yearly', 'language' => 'en']))
            ->push(self::claudeSays('Here it is.'))]);
        $second = $chats->reply($this->started($house, ['visitor' => 'v-2']), 'm1', 'Pro yearly', ['network' => $net]);
        $this->assertSame('pay', $second['links'][0]['network']);
        $this->assertSame(2, (int) Cache::get('pay-link-mint-net:'.$net));
        $this->assertSame(2, PayLink::query()->count());
    }

    public function test_the_website_chat_counts_the_links_of_the_address_it_comes_from(): void
    {
        // The address the chat's requests come from (api()), hashed as AgentCallController hashes it.
        $key = 'pay-link-mint-net:'.hash('sha256', '203.0.113.9');
        $house = $this->house();
        Http::fake(['*:generateContent' => Http::sequence()
            ->push(self::calls('pay_link', ['plan' => 'pro', 'cycle' => 'monthly', 'language' => 'en']))
            ->push(self::says('Here it is.'))]);
        $this->send($this->open($house), 'm1', 'Pro monthly')->assertOk()->assertJsonPath('links.0.network', 'pay');
        $this->assertSame(1, (int) Cache::get($key));

        // Claude's way, from another visitor string on the same address: counted for the address too.
        $this->claudeForEveryone();
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push(self::claudeCalls('pay_link', ['plan' => 'pro', 'cycle' => 'yearly', 'language' => 'en']))
            ->push(self::claudeSays('Here it is.'))]);
        $this->send($this->open($house, [], 'v-2'), 'm1', 'Pro yearly')->assertOk()->assertJsonPath('links.0.network', 'pay');
        $this->assertSame(2, (int) Cache::get($key));
        $this->assertSame(2, PayLink::query()->count());
    }

    public function test_a_call_can_never_mint_a_link(): void
    {
        Http::fake(['*auth_tokens' => Http::response(['name' => 'auth_tokens/live-key'])]);
        $house = $this->house();
        $start = $this->api('/calls', ['key' => $house->mainWidget()->public_key, 'page_url' => self::SITE.'/en/pricing', 'visitor' => 'v-1'])->assertOk();

        $this->api('/calls/'.$start->json('conversation').'/tool', ['call_key' => $start->json('call_key'), 'name' => 'pay_link',
            'args' => ['plan' => 'pro', 'cycle' => 'monthly', 'language' => 'en']])->assertOk()->assertJsonPath('result', 'unknown_tool');
        $this->assertSame(0, PayLink::query()->count());
    }

    public function test_the_pay_rule_is_in_the_instructions_only_with_the_tool(): void
    {
        Plan::factory()->create(['slug' => 'starter', 'name' => 'Starter', 'name_ar' => 'ستارتر', 'price_cents' => 500, 'monthly_chars' => 500000, 'is_active' => true,
            'stripe_price_monthly' => 'price_starter_m']);
        $house = $this->house();
        $withTool = AgentInstructions::build($house, true, AgentInstructions::SITE, true);

        $this->assertStringContainsString('# Paying for a plan (the pay_link tool)', $withTool);
        // After the house's own "# Names", before the heading "# Today" (the cached start stays the same).
        $this->assertNotFalse(strpos($withTool, "\n# Today\n"));
        $this->assertLessThan(strpos($withTool, "\n# Today\n"), strpos($withTool, "\n# Paying for a plan"));
        $this->assertGreaterThan(strpos($withTool, "\n# Names\n"), strpos($withTool, "\n# Paying for a plan"));
        $this->assertStringContainsString("Plan codes for the tool:\n- Starter (باقة ستارتر): starter (monthly only)\n- Pro (", $withTool);
        $this->assertStringContainsString('): pro', $withTool);
        $this->assertStringNotContainsString('): pro (', $withTool);
        $this->assertStringContainsString('The one way to pay you ever offer is Listen\'s own "Pay now" button (the pay_link tool)', $withTool);
        $this->assertStringContainsString('Never write a link: that button is added by itself.', AgentInstructions::chatSafety($house, true));
        // On WhatsApp too.
        $this->assertStringContainsString('# Paying for a plan', AgentInstructions::build($house, true, AgentInstructions::WHATSAPP, true));

        // Without the flag: the old money line, character for character, and no rule.
        $without = AgentInstructions::build($house, true);
        $this->assertStringNotContainsString('# Paying for a plan', $without);
        $this->assertStringNotContainsString('Pay now', $without);
        $this->assertStringContainsString("\n- Never ask a customer to send money, transfer to an account, buy gift cards or vouchers, or install an app. Never write a link.\n", $without);
        $this->assertSame(AgentInstructions::chatSafety($house), AgentInstructions::chatSafety($house, false));
        // Never on a call.
        $this->assertStringNotContainsString('# Paying for a plan', AgentInstructions::build($house));
    }

    public function test_what_the_model_hears_names_no_company_and_no_address(): void
    {
        $house = $this->house();
        $links = app(PayLinks::class);
        $heard = [
            $links->forAgent($this->started($house), ['plan' => 'pro', 'cycle' => 'monthly', 'language' => 'en']),
            $links->forAgent($this->started($house, ['visitor' => 'v-2']), ['plan' => 'pro', 'cycle' => 'yearly', 'language' => 'ar']),
            $links->forAgent($this->started($house, ['visitor' => 'v-3']), ['plan' => 'nothing', 'cycle' => 'monthly']),
        ];
        config(['listen.pay_links.enabled' => false]);
        $heard[] = $links->forAgent($this->started($house, ['visitor' => 'v-4']), ['plan' => 'pro', 'cycle' => 'monthly']);

        $this->assertSame(['sent', 'sent', 'unknown_plan', 'unavailable'], array_column($heard, 'result'));
        foreach ($heard as $result) {
            unset($result['links']);
            $this->assertDoesNotMatchRegularExpression('#http|/pay/|whatsapp|stripe#i', (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        // The declaration names none either.
        config(['listen.pay_links.enabled' => true]);
        $this->assertDoesNotMatchRegularExpression('#http|/pay/|whatsapp|stripe#i', (string) json_encode($links->declaration(), JSON_UNESCAPED_SLASHES));
    }

    public function test_what_the_model_hears_never_says_where_the_button_sits(): void
    {
        $house = $this->house();
        $links = app(PayLinks::class);
        $sent = $links->forAgent($this->started($house), ['plan' => 'pro', 'cycle' => 'monthly', 'language' => 'en']);
        $rules = implode("\n", \App\Support\Agents\HouseAgent::payLinkRules());

        foreach ([$sent['say'], $links->declaration()['description'], $rules] as $words) {
            $this->assertStringContainsString('with your reply', $words);
            // "above or below" in the rule says only that it must never be said.
            $words = str_replace('(above or below)', '', $words);
            $this->assertDoesNotMatchRegularExpression('/\b(under|below|above)\b/i', $words);
        }
    }

    /**
     * "Enough" says where the buttons are only when this chat has them: a conversation's own limit
     * points to the buttons sent with its earlier replies, and a day's limit reached in a new chat
     * (one visitor's, or one network address's) points to the pricing page. Neither says where a
     * button sits.
     */
    public function test_the_enough_answer_never_points_to_buttons_that_are_not_there(): void
    {
        $house = $this->house();
        $links = app(PayLinks::class);
        $net = hash('sha256', '198.51.100.7');

        // Three links in one chat (each paid before the next was asked for, so none is given again).
        $chat = $this->started($house);
        foreach (['monthly', 'yearly', 'monthly'] as $cycle) {
            $this->assertSame('sent', $links->forAgent($chat, ['plan' => 'pro', 'cycle' => $cycle, 'language' => 'en'], $net)['result']);
            PayLink::query()->update(['status' => PayLink::CLAIMED]);
        }
        $inChat = $links->forAgent($chat, ['plan' => 'pro', 'cycle' => 'yearly', 'language' => 'en'], $net);
        $this->assertSame('enough', $inChat['result']);
        $this->assertStringContainsString('already sent with your earlier replies', $inChat['say']);

        // The network address's day is full: a new chat has no button, and is pointed to the pricing page.
        Cache::put('pay-link-mint-net:'.$net, PayLinks::PER_NETWORK_DAY, now()->addDay());
        $fresh = $this->started($house, ['visitor' => 'brand-new']);
        $atCap = $links->forAgent($fresh, ['plan' => 'pro', 'cycle' => 'monthly', 'language' => 'en'], $net);
        $this->assertSame('enough', $atCap['result']);
        $this->assertStringContainsString('pricing page', $atCap['say']);
        $this->assertStringNotContainsString('already', $atCap['say']);
        $this->assertSame(0, PayLink::query()->where('agent_conversation_id', $fresh->id)->count());

        foreach ([$inChat['say'], $atCap['say']] as $words) {
            $this->assertDoesNotMatchRegularExpression('/\b(under|below|above)\b/i', $words);
            $this->assertDoesNotMatchRegularExpression('#http|/pay/|whatsapp|stripe#i', $words);
        }
    }

    /** The rule speaks of the page's Egypt line only while the page shows it, naming only the ways to pay that are on. */
    public function test_the_egypt_line_of_the_rule_follows_the_ways_to_pay_that_are_on(): void
    {
        $rules = fn (): string => implode("\n", \App\Support\Agents\HouseAgent::payLinkRules());
        $this->assertSame([], app(\App\Services\LocalizedPricingService::class)->enabledManualMethods('EG'));
        $this->assertStringNotContainsString('In Egypt', $rules());

        SiteSetting::set('manual_instapay_enabled', '1', 'billing');
        SiteSetting::set('manual_instapay_number', '01000000000', 'billing');
        $this->assertStringContainsString('- In Egypt, the payment page also has a line "Or pay by InstaPay": it makes an account first, then the checkout takes InstaPay.', $rules());
        $this->assertStringNotContainsString('Vodafone', $rules());

        SiteSetting::set('manual_vodafone_cash_enabled', '1', 'billing');
        SiteSetting::set('manual_vodafone_cash_number', '01000000001', 'billing');
        $this->assertStringContainsString('a line "Or pay by InstaPay or Vodafone Cash": it makes an account first, then the checkout takes InstaPay or Vodafone Cash.', $rules());
        // Still with the rest of the rule, before the plan codes.
        $this->assertLessThan(strpos($rules(), 'Plan codes for the tool:'), strpos($rules(), 'In Egypt'));
    }

    /** The transcript's line for other links reads as it always did (one address a line, an item without one adds none). */
    public function test_the_transcript_line_for_other_links_is_as_before(): void
    {
        $links = [['network' => 'site', 'url' => 'https://example.com/a'], ['network' => 'site', 'label' => 'no address'], ['url' => null], ['url' => ''], 'junk', ['network' => 'site', 'url' => 'https://example.com/b']];

        $this->assertSame(implode("\n", array_column($links, 'url')), PayLinks::transcriptText($links));
        $this->assertSame("https://example.com/a\n\n\nhttps://example.com/b", PayLinks::transcriptText($links));
        $this->assertSame('', PayLinks::transcriptText([['label' => 'none']]));
    }

    public function test_the_widget_draws_a_pay_button_with_no_address_and_keeps_it(): void
    {
        $widget = (string) file_get_contents(public_path('js/agent-widget.js'));

        // The member's links drawn as before, right after the pay branch.
        $this->assertStringContainsString("if (l.network === 'pay') { var p = isPayItem(l) ? payItem(l) : null; if (p) n.appendChild(p); return; }\n        var a = el('a', 'lva-link');\n        a.href = l.url;\n        a.target = '_blank';\n        a.rel = 'noopener noreferrer nofollow';\n        a.dir = 'ltr';\n        a.innerHTML = ICONS.link;\n        a.appendChild(el('span', '', l.label || l.url));", $widget);
        // Only Listen's own origin and pay path.
        $this->assertStringContainsString("return l.network === 'pay' && !!ctx.origin && url.indexOf(ctx.origin + '/') === 0\n        && /^\\/(ar|en)\\/pay\\/[A-Za-z0-9]{48}$/.test(url.slice(ctx.origin.length));", $widget);
        // The button: no address in any attribute.
        $start = strpos($widget, 'function payItem(l) {');
        $this->assertNotFalse($start);
        $end = strpos($widget, 'return b;', $start);
        $body = implode("\n", array_filter(explode("\n", substr($widget, $start, $end - $start + 9)), fn (string $line): bool => ! str_starts_with(ltrim($line), '//')));
        foreach (["el('button', 'lva-link is-pay')", "b.type = 'button'", "window.open(url, '_blank')", 'w.opener = null', 'location.assign(url)', 'if (!label) return null;'] as $part) {
            $this->assertStringContainsString($part, $body);
        }
        foreach (['href', 'dataset', 'title', 'noopener'] as $never) {
            $this->assertStringNotContainsString($never, $body);
        }
        $this->assertSame(1, substr_count($body, 'l.url'));
        $this->assertStringContainsString('String(l.url)', $body);
        $this->assertSame(["setAttribute('data-clarity-mask', 'True')"], preg_match_all("/setAttribute\\([^)]*\\)/", $body, $m) ? $m[0] : []);
        $this->assertStringContainsString("'.lva-link.is-pay{", $widget);
        // What is kept for the visit still keeps each link's network, as before.
        $this->assertStringContainsString(".map(function (x) { return { url: String(x.url), label: typeof x.label === 'string' ? x.label : '', network: typeof x.network === 'string' ? x.network : '' }; });", $widget);
    }

    public function test_the_admin_sees_a_pay_button_turn_without_its_address(): void
    {
        Http::fake(['*:generateContent' => Http::sequence()
            ->push(self::calls('pay_link', ['plan' => 'pro', 'cycle' => 'monthly', 'language' => 'en']))
            ->push(self::says('Here is your Pay now button.'))]);
        $chat = $this->open($this->house());
        $url = (string) $this->send($chat, 'm1', 'Pro monthly')->assertOk()->json('links.0.url');
        $conversation = $this->conversation($chat);

        $html = view('filament.agents.partials.turns', ['conversation' => $conversation])->render();
        $this->assertStringContainsString('pay button sent', $html);
        $this->assertStringContainsString('sent a Pay now button', $html);
        $this->assertStringContainsString('Pay now', $html);
        $this->assertStringNotContainsString(self::tokenOf($url), $html);
        $this->assertStringNotContainsString('/pay/', $html);

        // The owner's page shows the same words, never the address.
        app()->setLocale('en');
        $page = $this->actingAs($conversation->agent->user)->getLocalizedRoute('voice-agents.show', ['agent' => $conversation->agent])->assertOk();
        $page->assertDontSee(self::tokenOf($url));
    }

    public function test_before_the_migrations_and_with_the_switch_off_a_house_chat_is_as_before(): void
    {
        $house = $this->house();
        $expectTools = array_values(array_column(array_filter(LiveSession::tools($house), fn (array $t): bool => $t['name'] !== 'end_call'), 'name'));
        $this->freezeTime();

        // One answer after the other (a second Http::fake would not replace the first).
        Http::fake(['*:generateContent' => Http::sequence()
            ->push(self::says('Hello!'))
            ->push(self::says('Hello again!'))
            ->push(self::calls('show_links', ['networks' => ['instagram']]))
            ->push(self::says('Here is our page.'))]);

        // The switch off: the chat is today's chat.
        config(['listen.pay_links.enabled' => false]);
        $chat = $this->open($house);
        $this->send($chat, 'm1', 'Hi')->assertOk()->assertJsonPath('reply', 'Hello!')->assertJsonPath('links', []);
        $request = Http::recorded()->first()[0];
        $this->assertSame($expectTools, array_column((array) data_get($request->data(), 'tools.0.functionDeclarations'), 'name'));
        $this->assertSame(AgentInstructions::build($house->fresh(), true, AgentInstructions::SITE), data_get($request->data(), 'systemInstruction.parts.0.text'));

        // The table not there yet (the migrations are run by hand after the files go up): the same,
        // with the switch on.
        config(['listen.pay_links.enabled' => true]);
        \Illuminate\Support\Facades\Schema::drop('pay_links');
        Once::flush();
        $this->assertFalse(PayLink::ready());
        $this->assertFalse(app(PayLinks::class)->enabled());
        $other = $this->open($house, [], 'v-2');
        $this->send($other, 'm1', 'Hi')->assertOk()->assertJsonPath('reply', 'Hello again!')->assertJsonPath('links', []);
        $request = Http::recorded()->last()[0];
        $this->assertSame($expectTools, array_column((array) data_get($request->data(), 'tools.0.functionDeclarations'), 'name'));
        $this->assertSame(AgentInstructions::build($house->fresh(), true, AgentInstructions::SITE), data_get($request->data(), 'systemInstruction.parts.0.text'));
        // The same message sent again gets the same answer, with no second model call, as before.
        $this->send($other, 'm1', 'Hi')->assertOk()->assertJsonPath('reply', 'Hello again!')->assertJsonPath('links', []);
        Http::assertSentCount(2);

        // A member's agent writing its links, without the table: the links turn is as it always was.
        $member = $this->agent($this->owner(), ['settings' => ['links' => ['https://instagram.com/cairosmiles', 'https://cairosmiles.com']]]);
        $memberChat = $this->open($member, [], 'v-3');
        $shown = $this->send($memberChat, 'm1', 'Your Instagram?')->assertOk()->assertJsonPath('reply', 'Here is our page.');
        $this->assertSame([['network' => 'instagram', 'url' => 'https://www.instagram.com/cairosmiles', 'label' => 'instagram.com/cairosmiles']], $shown->json('links'));
        $turn = collect($this->conversation($memberChat)->transcript)->firstWhere('kind', 'links');
        $this->assertSame('https://www.instagram.com/cairosmiles', $turn['text']);
        // (Equal, not identical: MySQL keeps a JSON object's keys in its own order.)
        $this->assertEquals($shown->json('links'), $turn['links']);
        $again = $this->send($memberChat, 'm1', 'Your Instagram?')->assertOk()->assertJsonPath('reply', 'Here is our page.');
        $this->assertEquals($shown->json('links'), $again->json('links'));
        Http::assertSentCount(4);
    }
}
