<?php

namespace Tests\Feature\Agents;

use App\Models\Agent;
use App\Models\AgentConversation;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Agents\ClaudeChat;
use App\Support\Agents\AgentInstructions;
use App\Support\Agents\ReplyLanguage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ModelRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * An English reply carries no Arabic. On live (17 Dec 2026) Listen's own Arabic agent answered an
 * English WhatsApp message with "Which plan would you like: الأساسية, مبتدئ, مُبدع, احترافي,
 * ستوديو ماكس, or شركات?". Names Listen knows are put in English with no model asked; what is still
 * Arabic is written again once. A reply in Arabic, and a customer who wrote Arabic, are left alone.
 */
class ReplyLanguageTest extends TestCase
{
    use RefreshDatabase;

    private const SITE = 'https://cairosmiles.com';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.gemini_tts.api_key' => 'test-key', 'services.anthropic.api_key' => 'sk-ant-test']);
        Plan::factory()->free()->create(['monthly_chars' => 10000, 'voice_tier' => 'standard']);
        SiteSetting::set('agents_chat_credits_per_reply', '50', 'agents');
        config(['listen.agents.chat_price_per_million' => ['in' => 0.75, 'out' => 3.75, 'cached' => 0.075], 'listen.agents.chat_price_changes' => []]);
    }

    private function agent(array $attributes = []): Agent
    {
        $plan = Plan::factory()->create(['slug' => 'pro-'.uniqid(), 'price_cents' => 4500, 'voice_tier' => 'hd', 'monthly_chars' => 500000, 'allow_overage' => false,
            'agents_enabled' => true, 'agent_concurrent_calls' => 20]);
        $owner = User::factory()->create();
        Subscription::create(['user_id' => $owner->id, 'plan_id' => $plan->id, 'status' => 'active']);

        return Agent::create(array_merge([
            'user_id' => $owner->id, 'name' => 'رائد', 'business_name' => 'عيادة القاهرة', 'business_type' => 'healthcare',
            'jobs' => ['answer'], 'language' => 'ar', 'dialect' => 'ar-EG', 'live_voice' => 'Achernar',
            'status' => Agent::LIVE, 'max_call_seconds' => 600, 'first_message' => 'أهلًا بيك',
        ], $attributes));
    }

    private function house(): Agent
    {
        $agent = $this->agent(['business_name' => 'إسمع']);
        $agent->forceFill(['settings' => array_merge((array) $agent->settings, ['house' => true])])->save();

        return $agent->fresh();
    }

    private function api(string $path, array $body): TestResponse
    {
        return $this->call('POST', '/agent-api'.$path, [], [], [], ['CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'REMOTE_ADDR' => '203.0.113.9', 'HTTP_ORIGIN' => self::SITE], json_encode($body));
    }

    private function chat(Agent $agent, string $text): array
    {
        $start = $this->api('/chats', ['key' => $agent->mainWidget()->public_key, 'page_url' => self::SITE.'/prices', 'visitor' => 'v-1'])->assertOk();
        $reply = $this->api('/chats/'.$start->json('conversation').'/messages', ['chat_key' => $start->json('chat_key'), 'id' => 'm1', 'text' => $text])->assertOk();
        $turn = collect(AgentConversation::query()->where('public_id', $start->json('conversation'))->sole()->transcript)->last(fn ($t) => isset($t['re']));

        return [(string) $reply->json('reply'), $turn];
    }

    private static function geminiSays(string $text, int $in = 1200, int $out = 40): array
    {
        return ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]]]], 'usageMetadata' => ['promptTokenCount' => $in, 'candidatesTokenCount' => $out]];
    }

    private static function claudeSays(string $text): array
    {
        return ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5', 'stop_reason' => 'end_turn',
            'content' => [['type' => 'text', 'text' => $text]],
            'usage' => ['input_tokens' => 300, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0, 'output_tokens' => 50]];
    }

    public function test_which_replies_must_be_english_only(): void
    {
        // An English reply with Arabic in it, to English words.
        $this->assertTrue(ReplyLanguage::needed('monthly standard', 'Which plan would you like: الأساسية, مبتدئ, or شركات?'));
        // A reply in Arabic (the agent chose Arabic), to a short "ok": left as it is.
        $this->assertFalse(ReplyLanguage::needed('ok', 'تمام، تحب تعرف إيه عن الباقات؟'));
        // The customer wrote Arabic themselves: their words may come back.
        $this->assertFalse(ReplyLanguage::needed('How do you say مرحبا in Saudi?', 'In Saudi you say هلا.'));
        // English with no Arabic: nothing to do.
        $this->assertFalse(ReplyLanguage::needed('hi', 'Hello! How can I help?'));
        // A photo the customer sent with no words: Listen's note about it is not their language.
        $this->assertFalse(ReplyLanguage::needed("(Note: the customer sent a photo.)\n(Note: what the photo shows:) A menu with prices.", 'Thanks for the photo, شكرًا!'));
        // A voice message: its words are theirs.
        $this->assertTrue(ReplyLanguage::needed("(Note: the customer sent a voice message. It says:)\nhow much is the pro plan", 'The احترافي plan is 45 dollars a month.'));
    }

    public function test_names_listen_knows_are_put_in_english_with_no_model_asked(): void
    {
        $house = $this->house();
        foreach (['basic', 'starter', 'creator', 'pro', 'studio_max', 'business'] as $slug) {
            Plan::query()->firstWhere('slug', $slug) ?? Plan::factory()->create(['slug' => $slug, 'name' => ucfirst(str_replace('_', ' ', $slug)), 'is_active' => true]);
        }
        $ar = fn (string $slug): string => (string) trans('ui.pricing.plan_name_'.$slug, [], 'ar');
        $en = fn (string $slug): string => (string) trans('ui.pricing.plan_name_'.$slug, [], 'en');
        $reply = 'Of course. Which plan would you like: '.$ar('basic').', '.$ar('starter').', '.$ar('creator').', '.$ar('pro').', '.$ar('studio_max').', or '.$ar('business').'? Monthly or yearly؟';
        $swapped = ReplyLanguage::swapNames($house, $reply);
        $this->assertFalse(ReplyLanguage::hasArabic($swapped), $swapped);
        $this->assertStringContainsString($en('basic').', '.$en('starter'), $swapped);
        $this->assertStringEndsWith('Monthly or yearly?', $swapped);
        // With its diacritics too, as the model wrote «مُبدع».
        $this->assertFalse(ReplyLanguage::hasArabic(ReplyLanguage::swapNames($house, 'The مُبدع plan.')) && $ar('creator') === 'مبدع');
        // The agent's name, Listen's name, a dialect and a voice.
        $this->assertSame("I'm Raed from Listen. Try Sara in Saudi (Najdi).", ReplyLanguage::swapNames($house, "I'm رائد from إسمع. Try سارة in سعودي (نجدي)."));
        // A sentence is not a name: left for the model.
        $this->assertTrue(ReplyLanguage::hasArabic(ReplyLanguage::swapNames($house, 'Say: أهلًا بيك في إسمع، معاك رائد')));
        // A member's agent: only its own name, never Listen's words.
        $member = $this->agent();
        $this->assertSame('Hi, Raed here from إسمع.', ReplyLanguage::swapNames($member, 'Hi, رائد here from إسمع.'));
    }

    public function test_an_english_reply_with_names_only_goes_out_in_english_with_one_model_round(): void
    {
        Http::fake(['*:generateContent' => Http::response(self::geminiSays("Hi! I'm رائد, how can I help?"))]);
        [$reply, $turn] = $this->chat($this->agent(), 'hello, who is this?');

        $this->assertSame("Hi! I'm Raed, how can I help?", $reply);
        $this->assertSame('names', $turn['language']);
        Http::assertSentCount(1);
    }

    public function test_what_is_still_arabic_is_written_again_once_by_the_same_model(): void
    {
        Http::fake(['*:generateContent' => Http::sequence()
            ->push(self::geminiSays('Our cleaning costs 200 pounds. نقدر نحجزلك بكرة؟'))
            ->push(self::geminiSays('Our cleaning costs 200 pounds. Can we book you in for tomorrow?', 300, 30))]);
        [$reply, $turn] = $this->chat($this->agent(), 'how much is a cleaning?');

        $this->assertSame('Our cleaning costs 200 pounds. Can we book you in for tomorrow?', $reply);
        $this->assertSame('rewritten', $turn['language']);
        $this->assertSame(2, $turn['rounds']);
        // Both rounds' tokens are this reply's cost.
        $this->assertSame(1500, $turn['tokens']['in']);
        Http::assertSentCount(2);
        $second = Http::recorded()[1][0];
        $body = json_decode($second->body(), true);
        $this->assertStringContainsString('every word in English', $body['systemInstruction']['parts'][0]['text']);
        $this->assertStringContainsString("The customer wrote:\nhow much is a cleaning?", $body['contents'][0]['parts'][0]['text']);
        $this->assertArrayNotHasKey('tools', $body);
    }

    public function test_claude_writes_it_again_when_claude_answers_the_chat(): void
    {
        SiteSetting::set(ClaudeChat::SETTING, ClaudeChat::EVERYONE, 'agents');
        SiteSetting::flushGroupCache('agents');
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push(self::claudeSays('Sure, the plan is شهري. Shall I send the button?'))
            ->push(self::claudeSays('Sure, the plan is monthly. Shall I send the button?'))]);
        [$reply, $turn] = $this->chat($this->agent(), 'I want to pay monthly');

        $this->assertSame('Sure, the plan is monthly. Shall I send the button?', $reply);
        $this->assertSame('rewritten', $turn['language']);
        $this->assertTrue(collect(Http::recorded())->every(fn ($pair) => str_contains($pair[0]->url(), 'api.anthropic.com')));
        $second = json_decode(Http::recorded()[1][0]->body(), true);
        $this->assertArrayNotHasKey('tools', $second);
    }

    public function test_a_poor_second_answer_is_not_taken_and_a_failed_one_leaves_the_reply(): void
    {
        // Far shorter than the reply: not taken; the reply goes as its names allowed.
        Http::fake(['*:generateContent' => Http::sequence()
            ->push(self::geminiSays('We are open Sunday to Thursday, 9 am to 9 pm. نقدر نحجزلك بكرة الساعة عشرة الصبح؟'))
            ->push(self::geminiSays('Ok.'))]);
        [$reply, $turn] = $this->chat($this->agent(), 'when are you open?');
        $this->assertStringStartsWith('We are open Sunday to Thursday', $reply);
        $this->assertSame('names', $turn['language']);
    }

    public function test_arabic_replies_and_arabic_customers_are_left_alone(): void
    {
        Http::fake(['*:generateContent' => Http::response(self::geminiSays('أهلًا بيك، تحب تعرف إيه؟'))]);
        [$reply, $turn] = $this->chat($this->agent(), 'السلام عليكم');
        $this->assertSame('أهلًا بيك، تحب تعرف إيه؟', $reply);
        $this->assertArrayNotHasKey('language', $turn);
        Http::assertSentCount(1);
    }

    public function test_the_rule_tells_an_arabic_agent_to_write_english_with_no_arabic_letters(): void
    {
        $rule = AgentInstructions::writeIn($this->agent());
        $this->assertStringContainsString('write every word in English, with no Arabic letters at all', $rule);
        $this->assertStringContainsString('only when the customer asks to see something in Arabic', $rule);
        // In Arabic, English only for what must be found or typed as written: the one mix the owner wants.
        $this->assertStringStartsWith("WRITE IN ARABIC, with English words only for what the customer must find or type exactly as it is written (an app's or a button's name, given in brackets as your facts write it, a web address, an email or a code).", $rule);
        $this->assertSame("WRITE IN ENGLISH. Reply in Arabic only when the customer writes to you in Arabic, and then write in Arabic, with English words only for what the customer must find or type exactly as it is written (an app's or a button's name, given in brackets as your facts write it, a web address, an email or a code).", AgentInstructions::writeIn($this->agent(['language' => 'en'])));
    }
}
