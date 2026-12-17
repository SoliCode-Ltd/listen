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
 * ستوديو ماكس, or شركات?". The customer's language is told from their own words in the chat;
 * names Listen knows are put in English with no model asked; what is still Arabic is written again
 * once. An Arabic chat keeps its Arabic replies, with the English names and links the connect steps
 * need (the one mix the owner wants), whatever short word the customer sent last.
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

    private function api(string $path, array $body, bool $app = false): TestResponse
    {
        return $this->call('POST', '/agent-api'.$path, [], [], [], ['CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'REMOTE_ADDR' => '203.0.113.9', 'HTTP_ORIGIN' => self::SITE]
            + ($app ? ['HTTP_USER_AGENT' => 'Mozilla/5.0 (Linux; Android 14) ListenApp/1.0.0'] : []), json_encode($body));
    }

    /** One chat with these messages, one after the other: the last reply and its turn. */
    private function talk(Agent $agent, array $messages, bool $app = false): array
    {
        $start = $this->api('/chats', ['key' => $agent->mainWidget()->public_key, 'page_url' => self::SITE.'/prices', 'visitor' => 'v-1'], $app)->assertOk();
        $reply = null;
        foreach (array_values($messages) as $i => $text) {
            $reply = $this->api('/chats/'.$start->json('conversation').'/messages', ['chat_key' => $start->json('chat_key'), 'id' => 'm'.($i + 1), 'text' => $text], $app)->assertOk();
        }
        $turn = collect(AgentConversation::query()->where('public_id', $start->json('conversation'))->sole()->transcript)->last(fn ($t) => isset($t['re']));

        return [(string) $reply->json('reply'), $turn];
    }

    private function chat(Agent $agent, string $text, bool $app = false): array
    {
        return $this->talk($agent, [$text], $app);
    }

    private static function geminiSays(string $text, int $in = 1200, int $out = 40, int $thoughts = 0): array
    {
        return ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]]]],
            'usageMetadata' => ['promptTokenCount' => $in, 'candidatesTokenCount' => $out] + ($thoughts > 0 ? ['thoughtsTokenCount' => $thoughts] : [])];
    }

    private static function claudeSays(string $text, string $stop = 'end_turn'): array
    {
        return ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5', 'stop_reason' => $stop,
            'content' => $text === '' ? [] : [['type' => 'text', 'text' => $text]],
            'usage' => ['input_tokens' => 300, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0, 'output_tokens' => 50]];
    }

    /** Listen's six plans, as the site names them. */
    private function plans(): void
    {
        foreach (['basic', 'starter', 'creator', 'pro', 'studio_max', 'business'] as $slug) {
            Plan::query()->firstWhere('slug', $slug) ?? Plan::factory()->create(['slug' => $slug, 'name' => ucfirst(str_replace('_', ' ', $slug)), 'is_active' => true]);
        }
    }

    /** What the agent answered on live (17 Dec 2026), and what an Arabic chat's connect steps look like. */
    private const SIX = 'Which plan would you like: الأساسية, مبتدئ, مُبدع, احترافي, ستوديو ماكس, or شركات?';

    private const STEPS = 'في ChatGPT على الويب افتح الإعدادات (Settings) ثم التطبيقات (Apps & Connectors)، وشغّل وضع المطوّر (Developer mode)، بعدين اضغط Create والصق https://listenai.studio/mcp واختر OAuth.';

    public function test_the_customer_language_is_told_from_their_own_words_in_the_conversation(): void
    {
        foreach (['I want to subscribe', 'which plan for a podcast?', 'how much', 'can I download mp3?', 'price of the pro plan؟',
            "(Note: the customer sent a voice message. It says:)\nhow much is the pro plan"] as $words) {
            $this->assertSame('en', ReplyLanguage::tongueOf($words), $words);
        }
        foreach (['ok', 'ok thank you', 'yes please', 'thanks!', 'done', 'ChatGPT', 'Claude', 'https://chatgpt.com', 'price?', "(Note: the customer sent a photo.)\n(Note: what the photo shows:) A menu with prices."] as $words) {
            $this->assertSame('unclear', ReplyLanguage::tongueOf($words), $words);
        }
        foreach (['ezay a3mel connect l Listen m3 ChatGPT?', 'tayeb w ba3d keda?', 'ana 3ayez a3raf el as3ar'] as $words) {
            $this->assertSame('arabizi', ReplyLanguage::tongueOf($words), $words);
        }
        $this->assertSame('ar', ReplyLanguage::tongueOf('السلام عليكم'));
        // Arabic with names in Latin letters is Arabic: words count, not letters.
        foreach (['ازاي اربط Listen مع ChatGPT؟', 'مش لاقي Add custom connector', 'عايز Studio Max', 'عملت كده وطلعلي Error creating connector'] as $words) {
            $this->assertSame('ar', ReplyLanguage::tongueOf($words), $words);
        }
        // A word or two of Arabic beside Latin ones, with no Arabic small word: it tells nothing.
        $this->assertSame('unclear', ReplyLanguage::tongueOf('اسمي Ahmed Hassan'));
        $this->assertSame('ar', ReplyLanguage::tongueOf('عندكم iPhone 15 Pro Max؟'));
        foreach (['What does مرحبا mean?', "What's the difference between مبتدئ and مُبدع?", 'Is مبتدئ cheaper than مُبدع?'] as $words) {
            $this->assertSame('en', ReplyLanguage::tongueOf($words), $words);
        }
        // English shorthand Arabizi shares is not Arabizi on its own.
        foreach (['Pro w/ yearly billing?', 'ok ya', 'Salam bro', 'Eh, ok'] as $words) {
            $this->assertSame('unclear', ReplyLanguage::tongueOf($words), $words);
        }
        // A photo described in Arabic (on one line, as WhatsAppReplies writes it) is not the customer's;
        // what they wrote after it is.
        $this->assertSame('en', ReplyLanguage::tongueOf("(Note: the customer sent a photo, with these words:) which plan is this?\n(Note: what the photo shows:) لقطة شاشة لصفحة الأسعار. تظهر فيها باقة مبدع."));
        $batch = "(Note: the customer sent a photo.)\n(Note: what the photo shows:) A coffee shop menu.\nCan you write a short ad for it in Arabic?";
        $this->assertSame('Can you write a short ad for it in Arabic?', ReplyLanguage::customerOwn($batch));
        $this->assertTrue(ReplyLanguage::asksForArabic($batch));
        // Too short to tell: the latest message that told.
        $this->assertSame('ar', ReplyLanguage::tongue('ok', ['hello there, how are you', 'عايز أوصل إسمع بالذكاء الاصطناعي']));
        $this->assertSame('en', ReplyLanguage::tongue('ChatGPT', ['عايز أوصل إسمع', 'I want to connect it to my AI app']));
        $this->assertSame('unclear', ReplyLanguage::tongue('hi', ['ok']));
        // A short English line in an Arabic chat: not sure, so nothing Arabic is changed and the agent is not told.
        $arabicChat = ['عايز أوصل إسمع بالذكاء الاصطناعي'];
        foreach ([[$arabicChat, 'send me the link'], [$arabicChat, 'law samaht send me the link'], [$arabicChat, 'tayeb how do I connect it'],
            [$arabicChat, 'I use Claude desktop'], [$arabicChat, "it's not working"], [[$arabicChat[0], 'I use Claude desktop'], 'send me the link'],
            [[$arabicChat[0], 'Claude', 'ok', 'Settings', 'done', 'ok'], 'where is it?'], [['عندكم iPhone 15 Pro Max؟'], 'send me the link'],
            [['السلام عليكم، عندي سؤال عن الربط', 'I want to connect it with ChatGPT'], 'طيب الخطوات؟']] as [$before, $words]) {
            $this->assertSame('unclear', ReplyLanguage::tongue($words, $before), $words);
            $this->assertSame('leave', ReplyLanguage::decide($words, $before, self::STEPS), $words);
        }
        $this->assertSame('en', ReplyLanguage::tongue('could you please help me to do this ?', $arabicChat));
        $this->assertSame('en', ReplyLanguage::tongue('Pro w/ yearly billing?', ['I want to subscribe']));
        $this->assertSame('en', ReplyLanguage::tongue('send me the link', []));
        // A name, a greeting, a time or a number tells nothing: an English chat stays English.
        $this->assertSame('en', ReplyLanguage::tongue('send me the link', ['Hi, I want to book a cleaning please', 'أحمد محمد']));
        $this->assertSame('en', ReplyLanguage::tongue('أحمد محمد', ['Hi, I want to book a cleaning please']));
        $this->assertSame('en', ReplyLanguage::tongue('حي النرجس', ['Hi, I want to book a cleaning please', 'أحمد محمد']));
        $this->assertSame('en', ReplyLanguage::tongue('ok', ['Hello, I would like to book a teeth cleaning for next week', 'Tuesday', '4pm', 'أحمد محمد', '0551234567', 'cash']));
        // Thanks in any letters tells nothing either.
        $this->assertSame('en', ReplyLanguage::tongue('ok tamam', ['Can I book a cleaning for tomorrow at 5?']));
        $this->assertSame('en', ReplyLanguage::tongue('shukran habibi', ['How much is the Pro plan per month?']));
        $this->assertSame('en', ReplyLanguage::tongue('شكرا', ['how much is pro?']));
        // With no plain message, the short lines that lean are counted.
        foreach ([[['السلام عليكم'], 'I use Claude desktop'], [['مرحبا'], 'send me the link'],
            [['Hi, book a cleaning', 'أحمد محمد'], 'can I come tomorrow?'], [['hi', 'plans?', 'مبتدئ'], 'how much?'],
            [['Can I cancel anytime?', 'شكرا'], 'Does it support Egyptian dialect?'], [['Hi, book a cleaning'], 'Booking for أحمد محمد'],
            [['السلام عليكم', 'Can I cancel anytime?', 'Does it support Egyptian dialect?'], 'what about Saudi?'],
            [['السلام عليكم'], "What's the difference between مبتدئ and مبدع?"], [['السلام عليكم'], 'Hello, what does the مبدع plan include exactly?']] as [$before, $words]) {
            $this->assertSame('en', ReplyLanguage::tongue($words, $before), $words);
        }
        foreach ([[['ابي اسوي فويس اوفر لاعلان', 'Discover the new collection at our store this weekend, with offers you will not want to miss.'], 'بكم؟'],
            [['how much', 'السلام عليكم'], 'الاسعار؟'],
            // Asked in Arabic to go on in Arabic, after English: Arabic.
            [['Hi, I want to make a voiceover for my ad', 'Do you have Saudi voices?', 'How much is the Pro plan?', 'Can I pay with Apple Pay?'], 'ممكن نكمل بالعربي؟ انا افهم عربي اكثر']] as [$before, $words]) {
            $this->assertSame('ar', ReplyLanguage::tongue($words, $before), $words);
        }
        // An Arabic customer pasting an English error or text is still Arabic; Arabic opening an English
        // line is the customer's own words, not a name.
        foreach ([[['عايز أوصل إسمع بـ Claude'], 'جربت وطلعلي There was an error connecting to the MCP server. Please check your server URL and make sure your server handles auth correctly.'],
            [[], 'عايز اعمل فويس اوفر للنص ده: Discover the new collection at our store this weekend, with offers you will not want to miss.'],
            [['السلام عليكم'], 'ممكن تبعتلي the link to connect with ChatGPT']] as [$before, $words]) {
            $this->assertNotSame('en', ReplyLanguage::tongue($words, $before), $words);
            $this->assertSame('leave', ReplyLanguage::decide($words, $before, self::STEPS), $words);
        }
        // A flat, a phone or a code is not Arabic in Latin letters; a full name in Arabic tells nothing.
        foreach ([[['Hi, I want to book a home cleaning for tomorrow morning please', 'What is the price for a two bedroom flat?'], 'Flat 3B'],
            [['Hi, the app keeps crashing when I open it on my phone, can you help me please?'], 'Samsung S23 Ultra'],
            [['I want to subscribe to the yearly plan, do you have any discount for me?'], 'code SAVE25'],
            [['Hello, I would like to book a teeth cleaning for next week', 'Tuesday at 4pm please'], 'محمد عبدالله الشهري'],
            [['Hello, I would like to book a teeth cleaning for next week', 'Tuesday at 4pm please'], 'محمد بن عبدالله الشهري']] as [$before, $words]) {
            $this->assertSame('en', ReplyLanguage::tongue($words, $before), $words);
        }
        foreach (['3ayez Pro', '7aga tanya', 'ana 3ayez a3raf el as3ar', 'ezay a3mel connect?'] as $words) {
            $this->assertSame('arabizi', ReplyLanguage::tongueOf($words), $words);
        }
        // Short Arabic sentences stay Arabic even after an English chat.
        foreach (['عملت الخطوات كلها', 'جربت ومشتغلش معايا', 'حابب اشترك بباقة مبدع', 'نبي نجرب الخدمة', 'طيب ارسل الرابط'] as $words) {
            $this->assertSame('ar', ReplyLanguage::tongue($words, ['Hello, I would like to book a teeth cleaning for next week']), $words);
        }
        // An English question opening in English, naming the plans as the agent wrote them.
        foreach (['Does مبدع include commercial rights?', 'Compare مبتدئ vs مبدع please', 'Difference مبتدئ vs مبدع vs احترافي?'] as $words) {
            $this->assertSame('en', ReplyLanguage::tongue($words), $words);
        }
        // A first message in Arabic with names or a greeting in Latin letters is never English.
        foreach (['سعر Studio Max plan', 'اشتراك Listen Pro plan', 'ربط Listen with ChatGPT', 'Hi Listen team, محتاج تعليق صوتي لإعلان',
            'Hi, good evening, عندكم صوت سعودي؟', 'Studio Max plan سعره كام؟', 'Listen Pro plan بكم؟'] as $words) {
            $this->assertNotSame('en', ReplyLanguage::tongue($words), $words);
            $this->assertSame('leave', ReplyLanguage::decide($words, [], 'باقة ستوديو ماكس سعرها 99 دولار في الشهر.'), $words);
        }
    }

    public function test_what_is_done_with_a_reply(): void
    {
        $arabicChat = ['عايز أوصل إسمع بالذكاء الاصطناعي'];
        // An Arabic chat: the connect steps keep their English names and link, whatever short word came last.
        foreach (['ChatGPT', 'ok', 'thanks', 'done', 'https://chatgpt.com', 'ezay a3mel connect?', 'tayeb w ba3d keda?',
            'ازاي اربط Listen مع ChatGPT؟', 'مش لاقي Add custom connector', 'send me the link'] as $last) {
            $this->assertSame('leave', ReplyLanguage::decide($last, $arabicChat, self::STEPS), $last);
        }
        // Short Arabic replies in an Arabic chat stay Arabic, names and all.
        foreach ([['انهي باقة تنفعني للبودكاست؟', ['عايز اشترك في إسمع'], 'باقة مُبدع 👌'], ['ايه الباقات اللي عندكم؟', [], 'الأساسية، مبتدئ، مُبدع، احترافي، ستوديو ماكس، شركات'],
            ['عندكم لهجات سعودية؟', [], 'سعودي (نجدي)، سعودي (حجازي)'], ['السلام عليكم، مين معايا؟', [], 'رائد 😊']] as [$words, $before, $reply]) {
            $this->assertSame('leave', ReplyLanguage::decide($words, $before, $reply), $words);
        }
        // In an Arabic chat, an English sentence gets its names in English, no model round.
        $this->assertSame('names', ReplyLanguage::decide('ok', $arabicChat, self::SIX));
        // With no earlier words at all, an Arabic sentence is not an English reply: its names at most.
        $this->assertSame('names', ReplyLanguage::decide('ChatGPT', [], self::STEPS));
        $this->assertSame('names', ReplyLanguage::decide('Saudi dialect?', [], 'Sure: سعودي (نجدي).'));
        // English words: the live sentence is put in English, even with "Arabic" in them.
        $this->assertSame('swap', ReplyLanguage::decide('I want to subscribe', [], self::SIX));
        $this->assertSame('swap', ReplyLanguage::decide('I need an Arabic voiceover for an ad, which plans do you have?', [], self::SIX));
        $this->assertSame('swap', ReplyLanguage::decide('ok', ['I want to subscribe'], self::SIX));
        // A first "hi" tells nothing; an English sentence with a name in Arabic still is English.
        $this->assertSame('swap', ReplyLanguage::decide('hi', [], "Hi! I'm رائد from إسمع. How can I help you?"));
        $this->assertSame('swap', ReplyLanguage::decide('I need a voiceover in Arabic for my ad, which plans do you have?', [], self::SIX));
        $this->assertSame('swap', ReplyLanguage::decide('Can it read my script in Arabic? Which plans?', [], self::SIX));
        // The customer asks about Arabic itself, now or lately: only the model can tell what to keep.
        foreach (['What is the Arabic for Starter and Pro?', 'Arabic plan names?', 'What are the plans called on the Arabic page?', 'Show me the Arabic'] as $asked) {
            $this->assertSame('model', ReplyLanguage::decide($asked, [], 'The Arabic for Starter is مبتدئ.'), $asked);
        }
        $this->assertSame('model', ReplyLanguage::decide('How is Listen written in Arabic?', [], 'Listen is written إسمع in Arabic.'));
        $this->assertSame('model', ReplyLanguage::decide('for a coffee shop', ['Can you write me a sample ad in Arabic?'], 'Here it is: قهوتك الصبح عندنا.'));
        $this->assertSame('model', ReplyLanguage::decide('What does مرحبا mean?', [], 'مرحبا means hello.'));
        // Nothing Arabic: nothing to do.
        $this->assertSame('leave', ReplyLanguage::decide('hello there', [], 'Hello! How can I help?'));
        $this->assertSame('leave', ReplyLanguage::decide('السلام عليكم', [], 'أهلًا بيك، تحب تعرف إيه؟'));
    }

    public function test_names_listen_knows_are_put_in_english_with_no_model_asked(): void
    {
        $house = $this->house();
        $this->plans();
        $this->assertSame('Which plan would you like: Basic, Starter, Creator, Pro, Studio Max, or Business?', ReplyLanguage::swapNames($house, self::SIX));
        $this->assertSame('Monthly or yearly؟', ReplyLanguage::swapNames($house, 'Monthly or yearly؟'));
        $this->assertSame('Monthly or yearly?', ReplyLanguage::englishMarks('Monthly or yearly؟'));
        // With and without diacritics, and as names are often typed (ى for ي).
        $this->assertSame('The Creator plan.', ReplyLanguage::swapNames($house, 'The مُبدع plan.'));
        $this->assertSame('The Creator plan.', ReplyLanguage::swapNames($house, 'The مبدع plan.'));
        $this->assertSame('Choose Pro.', ReplyLanguage::swapNames($house, 'Choose احترافى.'));
        // "باقة X" as "the X plan", with no word twice and a capital where a sentence starts.
        $this->assertSame('Take the Starter plan.', ReplyLanguage::swapNames($house, 'Take the باقة مبتدئ plan.'));
        $this->assertSame('Take the Basic plan today.', ReplyLanguage::swapNames($house, 'Take الباقة الأساسية today.'));
        $this->assertSame('The Creator plan is great.', ReplyLanguage::swapNames($house, 'باقة مبدع is great.'));
        // The agent's name, Listen's name, dialects (one with a comma in its brackets).
        $this->assertSame("I'm Raed from Listen. Try Saudi (Najdi) or Omani (Shihhi, Musandam).", ReplyLanguage::swapNames($house, "I'm رائد from إسمع. Try سعودي (نجدي) or عُماني (شحّي، مسندم)."));
        // Never a speaker's name or a word that is also everyday Arabic, and never a name inside Arabic text.
        foreach (['Try سارة now.', 'Type اسمع in the text box.', 'Write the name as نور so it is read right.', 'Example greeting: سارة: أهلًا بيك',
            'Example: عمر 30 سنة', 'Try this sample text: اسمع، الموضوع بسيط جدًا.', 'Say: أهلًا بيك في إسمع، معاك رائد'] as $kept) {
            $this->assertSame($kept, ReplyLanguage::swapNames($house, $kept), $kept);
        }
        // No "the" after a word that already says which, and a capital where a list line starts;
        // the rest of the reply keeps every word.
        $this->assertSame('This Creator plan includes 100 minutes.', ReplyLanguage::swapNames($house, 'This باقة مبدع includes 100 minutes.'));
        $this->assertSame('Which Creator plan?', ReplyLanguage::swapNames($house, 'Which باقة مبدع?'));
        $this->assertSame('The Creator plan is a good fit. Please note that the price is per month, so tell her the time that suits you.',
            ReplyLanguage::swapNames($house, 'باقة مبدع is a good fit. Please note that the price is per month, so tell her the time that suits you.'));
        $this->assertSame('Your Pro plan renews monthly.', ReplyLanguage::swapNames($house, 'Your باقة احترافي renews monthly.'));
        $this->assertSame("Plans:\n- The Creator plan: 15 dollars", ReplyLanguage::swapNames($house, "Plans:\n- باقة مبدع: 15 dollars"));
        // A sentence about the Arabic itself keeps it.
        foreach (['The Arabic for Starter is مبتدئ, and for Pro it is احترافي.', 'In Arabic the plans are called الأساسية, مبتدئ and مُبدع.',
            'The Arabic name of Listen is إسمع.', 'Starter is مبتدئ on the Arabic page.'] as $kept) {
            $this->assertSame($kept, ReplyLanguage::swapNames($house, $kept), $kept);
        }
        // A part of a dialect's label that means one thing in one label and another elsewhere is left for the model.
        $this->assertSame('Egyptian (شرقاوي)', ReplyLanguage::swapNames($house, 'Egyptian (شرقاوي)'));
        // A member's agent: only its own name, never Listen's words.
        $this->assertSame('Hi, Raed here from إسمع.', ReplyLanguage::swapNames($this->agent(), 'Hi, رائد here from إسمع.'));
    }

    public function test_what_is_only_politeness_and_what_a_record_says(): void
    {
        foreach (['thanks', 'ok great, thank you!', '👍', 'Thanks a lot!!', 'شكرا', 'تمام شكرا جزيلا', 'الله يعطيك العافية', 'ok 👌', 'Thanks again',
            'ok and thanks', 'thanks for all', 'طيب', 'thank u', 'شكرا لك'] as $words) {
            $this->assertTrue(ReplyLanguage::onlyCourtesy($words), $words);
        }
        // An answer is never only politeness: yes or no, a number, a question, a link, another script.
        foreach (['one more question: can I cancel anytime?', 'thanks, how much is the pro plan?', 'ممكن سؤال؟', 'ok send the link', 'yes please', 'no',
            'ايوه', 'اكيد', '300', '?', '??', 'https://listenai.studio', 'me@example.com', '10:30', 'ok, 2 please', 'yes, for 3', 'Готово, сколько стоит?'] as $words) {
            $this->assertFalse(ReplyLanguage::onlyCourtesy($words), $words);
        }
        $record = "Customer: \"how much is whitening?\"\nYou: \"Whitening is 900 SAR.\"\nTeam: \"Hi, Ahmed here.\"\nCustomer: \"(Note: the customer sent a photo.) (Note: what the photo shows:) صورة ابتسامة.\"";
        $this->assertSame(['how much is whitening?', '(Note: the customer sent a photo.) (Note: what the photo shows:) صورة ابتسامة.'], ReplyLanguage::recordCustomers($record));
        // The photo's description, to the end of its line, is not the customer's.
        $this->assertSame('', ReplyLanguage::customerOwn('(Note: the customer sent a photo.) (Note: what the photo shows:) صورة ابتسامة.'));
        $this->assertSame('en', ReplyLanguage::tongue('ok', ReplyLanguage::recordCustomers($record)));
    }

    public function test_the_list_of_names_for_the_model_does_not_take_a_word_for_a_name(): void
    {
        $this->plans();
        $names = ReplyLanguage::glossary($this->house(), 'Click على Settings, then choose باقة مُبدع.');
        $this->assertArrayNotHasKey('علي', $names);
        $this->assertContains('Creator', $names);
    }

    public function test_a_reply_written_again_must_keep_every_link_and_number(): void
    {
        $before = 'The احترافي plan is 45 dollars a month: https://listenai.studio/pricing';
        $this->assertTrue(ReplyLanguage::acceptable($before, 'The Pro plan is 45 dollars a month: https://listenai.studio/pricing'));
        $this->assertFalse(ReplyLanguage::acceptable($before, 'The Pro plan is 54 dollars a month: https://listenai.studio/pricing'));
        $this->assertFalse(ReplyLanguage::acceptable($before, 'The Pro plan is 45 dollars a month: https://listenai.studio/prices'));
        $this->assertFalse(ReplyLanguage::acceptable($before, 'Ok.'));
        $this->assertFalse(ReplyLanguage::acceptable('Hi رائد', 'Hi رائد إسمع'));
        // Arabic digits are the same numbers; Arabic the customer asked for may stay.
        $this->assertTrue(ReplyLanguage::acceptable('٣ أشهر for ٤٥ dollars', '3 months for 45 dollars'));
        $this->assertTrue(ReplyLanguage::acceptable('Sure: مرحبًا، كيف حالك؟', 'Sure: مرحبًا، كيف حالك؟'));
        // 2,500 and 2500 are one number; words about the correction are not the reply.
        $this->assertTrue(ReplyLanguage::acceptable('باقة مبدع فيها 2,500 دقيقة', 'The Creator plan has 2500 minutes'));
        $this->assertFalse(ReplyLanguage::acceptable('The احترافي plan is 45 dollars a month.', 'Here is the corrected reply: The Pro plan is 45 dollars a month.'));
        $this->assertTrue(ReplyLanguage::acceptable('تفضل الرابط: https://listenai.studio/pricing', 'Here is the link: https://listenai.studio/pricing'));
        // An everyday word that is also a plan's name may be translated: «احترافي» is also "professional".
        $this->assertTrue(ReplyLanguage::acceptable('كل صوت يقرأ أي لهجة بشكل احترافي. تقدر تبدأ بباقة مبتدئ.', 'Every voice reads any dialect professionally. You can start with the Starter plan.'));
    }

    public function test_an_english_reply_with_names_only_goes_out_in_english_with_one_model_round(): void
    {
        Http::fake(['*:generateContent' => Http::response(self::geminiSays("Hi! I'm رائد, how can I help؟"))]);
        [$reply, $turn] = $this->chat($this->agent(), 'hello, who is this?');

        $this->assertSame("Hi! I'm Raed, how can I help?", $reply);
        $this->assertSame('names', $turn['language']);
        Http::assertSentCount(1);
    }

    public function test_the_live_sentence_with_six_plan_names_goes_out_in_english(): void
    {
        $this->plans();
        Http::fake(['*:generateContent' => Http::response(self::geminiSays(self::SIX))]);
        [$reply, $turn] = $this->chat($this->house(), 'I need an Arabic voiceover for an ad, which plans do you have?');

        $this->assertSame('Which plan would you like: Basic, Starter, Creator, Pro, Studio Max, or Business?', $reply);
        $this->assertSame('names', $turn['language']);
        Http::assertSentCount(1);
    }

    public function test_what_is_still_arabic_is_written_again_once_by_the_same_model(): void
    {
        Http::fake(['*:generateContent' => Http::sequence()
            ->push(self::geminiSays('Our cleaning costs 200 pounds. نقدر نحجزلك بكرة؟'))
            ->push(self::geminiSays('Our cleaning costs 200 pounds. Can we book you in for tomorrow?', 300, 30, 20))]);
        [$reply, $turn] = $this->chat($this->agent(), 'how much is a cleaning?');

        $this->assertSame('Our cleaning costs 200 pounds. Can we book you in for tomorrow?', $reply);
        $this->assertSame('rewritten', $turn['language']);
        $this->assertSame(2, $turn['rounds']);
        // Both rounds' tokens are this reply's cost, its thinking too.
        $this->assertSame(1500, $turn['tokens']['in']);
        $this->assertSame(90, $turn['tokens']['out']);
        $this->assertSame(20, $turn['tokens']['thoughts']);
        Http::assertSentCount(2);
        $body = json_decode(Http::recorded()[1][0]->body(), true);
        $this->assertStringContainsString('every word in English', $body['systemInstruction']['parts'][0]['text']);
        $this->assertStringContainsString('The conversation so far (the latest last):', $body['contents'][0]['parts'][0]['text']);
        $this->assertStringContainsString("Customer: how much is a cleaning?\n\nThe reply to correct:", $body['contents'][0]['parts'][0]['text']);
        $this->assertStringContainsString("The reply to correct:\nOur cleaning costs 200 pounds. نقدر نحجزلك بكرة؟", $body['contents'][0]['parts'][0]['text']);
        $this->assertArrayNotHasKey('tools', $body);
    }

    public function test_the_model_is_given_listens_english_names_and_the_conversation(): void
    {
        $this->plans();
        // The first reply has the Arabic asked for: written again as it is.
        Http::fake(['*:generateContent' => Http::sequence()
            ->push(self::geminiSays('Sure! Here is a sample: أهلًا بيك'))
            ->push(self::geminiSays('Sure! Here is a sample: أهلًا بيك'))
            ->push(self::geminiSays('For a podcast, باقة مُبدع with سارة in سعودي (نجدي) works well.'))
            ->push(self::geminiSays('For a podcast, the Creator plan with Sara in Saudi (Najdi) works well.'))]);
        [$reply, $turn] = $this->talk($this->house(), ['Can you show me a sample greeting in Arabic?', 'which plan for a podcast?']);

        $this->assertSame('For a podcast, the Creator plan with Sara in Saudi (Najdi) works well.', $reply);
        $this->assertSame('rewritten', $turn['language']);
        $user = json_decode(Http::recorded()[3][0]->body(), true)['contents'][0]['parts'][0]['text'];
        $this->assertStringContainsString("Customer: Can you show me a sample greeting in Arabic?\nAssistant: Sure! Here is a sample: أهلًا بيك\nCustomer: which plan for a podcast?", $user);
        $this->assertStringContainsString("- سارة: Sara", $user);
        $this->assertStringContainsString('the Creator plan', $user);
        $this->assertStringContainsString('Saudi (Najdi)', $user);
    }

    public function test_arabic_the_customer_asked_for_is_kept(): void
    {
        Http::fake(['*:generateContent' => Http::sequence()
            ->push(self::geminiSays('Sure, here is a short greeting for your clinic: مرحبًا، كيف حالك؟'))
            ->push(self::geminiSays('Sure, here is a short greeting for your clinic: مرحبًا، كيف حالك؟'))]);
        [$reply, $turn] = $this->chat($this->agent(), 'Can you write a short greeting in Arabic for my clinic?');

        $this->assertSame('Sure, here is a short greeting for your clinic: مرحبًا، كيف حالك؟', $reply);
        $this->assertSame('rewritten', $turn['language']);
    }

    public function test_claude_writes_it_again_when_claude_wrote_the_reply(): void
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
        $this->assertArrayNotHasKey('tools', json_decode(Http::recorded()[1][0]->body(), true));
    }

    public function test_a_reply_claude_did_not_write_is_written_again_by_todays_model(): void
    {
        SiteSetting::set(ClaudeChat::SETTING, ClaudeChat::EVERYONE, 'agents');
        SiteSetting::flushGroupCache('agents');
        // Claude refuses the reply: today's model answers it, and writes it again too.
        Http::fake([
            'api.anthropic.com/*' => Http::response(self::claudeSays('', 'refusal')),
            '*:generateContent' => Http::sequence()
                ->push(self::geminiSays('We open at nine. نقدر نحجزلك بكرة؟'))
                ->push(self::geminiSays('We open at nine. Can we book you in for tomorrow?')),
        ]);
        [$reply, $turn] = $this->chat($this->agent(), 'when do you open tomorrow?');

        $this->assertSame('We open at nine. Can we book you in for tomorrow?', $reply);
        $this->assertSame('rewritten', $turn['language']);
        $this->assertSame(1, collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'api.anthropic.com'))->count());
    }

    public function test_in_the_listen_apps_claude_never_writes_a_reply_again(): void
    {
        SiteSetting::set(ClaudeChat::SETTING, ClaudeChat::EVERYONE, 'agents');
        SiteSetting::flushGroupCache('agents');
        Http::fake([
            'api.anthropic.com/*' => Http::response(self::claudeSays('Never.')),
            '*:generateContent' => Http::sequence()
                ->push(self::geminiSays('We open at nine. نقدر نحجزلك بكرة؟'))
                ->push(self::geminiSays('We open at nine. Can we book you in for tomorrow?')),
        ]);
        [$reply, $turn] = $this->chat($this->agent(), 'when do you open tomorrow?', true);
        $this->assertSame('We open at nine. Can we book you in for tomorrow?', $reply);
        $this->assertSame('rewritten', $turn['language']);
        $this->assertSame(0, collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'api.anthropic.com'))->count());
    }

    public function test_a_poor_second_answer_is_not_taken(): void
    {
        // Far shorter than the reply: not taken.
        Http::fake(['*:generateContent' => Http::sequence()
            ->push(self::geminiSays('We are open Sunday to Thursday, 9 am to 9 pm. نقدر نحجزلك بكرة الساعة عشرة الصبح؟'))
            ->push(self::geminiSays('Ok.'))]);
        [$reply, $turn] = $this->chat($this->agent(), 'when are you open?');
        $this->assertSame('We are open Sunday to Thursday, 9 am to 9 pm. نقدر نحجزلك بكرة الساعة عشرة الصبح؟', $reply);
        $this->assertSame('unfixed', $turn['language']);
        $this->assertSame(2, $turn['rounds']);
    }

    public function test_when_todays_model_fails_the_reply_goes_with_its_names_in_english(): void
    {
        Http::fake(['*:generateContent' => Http::sequence()
            ->push(self::geminiSays('Hi, رائد here. We are open from 9. نقدر نحجزلك؟'))
            ->whenEmpty(Http::response(['error' => ['message' => 'busy']], 500))]);
        [$reply, $turn] = $this->chat($this->agent(), 'when are you open?');
        $this->assertSame('Hi, Raed here. We are open from 9. نقدر نحجزلك؟', $reply);
        $this->assertSame('unfixed', $turn['language']);
    }

    public function test_when_claude_refuses_to_write_it_again_what_it_counted_is_still_paid(): void
    {
        SiteSetting::set(ClaudeChat::SETTING, ClaudeChat::EVERYONE, 'agents');
        SiteSetting::flushGroupCache('agents');
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push(self::claudeSays('Sure, the plan is شهري. Shall I send the button?'))
            ->push(self::claudeSays('', 'refusal'))]);
        [$reply, $turn] = $this->chat($this->agent(), 'I want to pay monthly');
        $this->assertSame('Sure, the plan is شهري. Shall I send the button?', $reply);
        $this->assertSame('unfixed', $turn['language']);
        $this->assertSame(2, $turn['rounds']);
        $this->assertSame(600, $turn['tokens']['in']);
    }

    public function test_an_arabic_question_naming_an_app_in_latin_letters_gets_no_note_and_keeps_its_arabic_reply(): void
    {
        Http::fake(['*:generateContent' => Http::sequence()
            ->push(self::geminiSays('أكيد! تحب توصله بأنهي تطبيق؟'))
            ->push(self::geminiSays(self::STEPS))]);
        [$reply, $turn] = $this->talk($this->house(), ['عايز أوصل إسمع بالذكاء الاصطناعي', 'ازاي اربط Listen مع ChatGPT؟']);
        $this->assertSame(self::STEPS, $reply);
        $this->assertArrayNotHasKey('language', $turn);
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $this->assertStringNotContainsString("not the customer's words: the customer writes in English", json_encode($request->data(), JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_a_chat_whose_language_never_showed_gets_its_names_in_english_with_no_second_round(): void
    {
        $this->plans();
        Http::fake(['*:generateContent' => Http::response(self::geminiSays('Sure: سعودي (نجدي) or باقة مبدع.'))]);
        [$reply, $turn] = $this->chat($this->house(), 'Saudi dialect?');
        $this->assertSame('Sure: Saudi (Najdi) or the Creator plan.', $reply);
        $this->assertSame('names', $turn['language']);
        Http::assertSentCount(1);
    }

    public function test_an_arabic_chat_keeps_its_arabic_replies(): void
    {
        Http::fake(['*:generateContent' => Http::response(self::geminiSays('أهلًا بيك، تحب تعرف إيه؟'))]);
        [$reply, $turn] = $this->chat($this->agent(), 'السلام عليكم');
        $this->assertSame('أهلًا بيك، تحب تعرف إيه؟', $reply);
        $this->assertArrayNotHasKey('language', $turn);
        Http::assertSentCount(1);
    }

    public function test_the_arabic_connect_steps_keep_their_english_names_after_a_one_word_answer(): void
    {
        // After the customer answered "ChatGPT": one model round for each message, nothing changed.
        Http::fake(['*:generateContent' => Http::sequence()
            ->push(self::geminiSays('أكيد! تحب توصله بأنهي تطبيق؟'))
            ->push(self::geminiSays(self::STEPS))]);
        [$reply, $turn] = $this->talk($this->agent(), ['عايز أوصل إسمع بالذكاء الاصطناعي', 'ChatGPT']);
        $this->assertSame(self::STEPS, $reply);
        $this->assertArrayNotHasKey('language', $turn);
        Http::assertSentCount(2);
    }

    public function test_an_arabic_agent_is_told_on_the_turn_itself_that_the_customer_writes_in_english(): void
    {
        $this->plans();
        Http::fake(['*:generateContent' => Http::response(self::geminiSays('Sure! We have Saudi (Najdi) and Saudi (Hijazi).'))]);
        $this->talk($this->house(), ['hello', 'Which Saudi dialects do you have?']);
        // The last turn's parts: the customer's words, then the note as a part of its own.
        $last = function (int $i): array {
            $contents = (array) data_get(json_decode(Http::recorded()[$i][0]->body(), true), 'contents');

            return array_column((array) end($contents)['parts'], 'text');
        };
        // "hello" tells nothing; the question does.
        $this->assertSame(['hello'], $last(0));
        $this->assertSame('Which Saudi dialects do you have?', $last(1)[0]);
        $this->assertStringStartsWith("(Note, not the customer's words: the customer writes in English, so write your whole reply in English", $last(1)[1]);
        $this->assertStringContainsString("Listen's plans in English: ", $last(1)[1]);
        $this->assertStringContainsString('مُبدع = Creator', $last(1)[1]);
        // Asked about dialects: the site's English names for them.
        $this->assertStringContainsString("Listen's dialects and accents in English, as the site writes them: ", $last(1)[1]);
        $this->assertStringContainsString('سعودي (نجدي) = Saudi (Najdi)', $last(1)[1]);
        $this->assertStringNotContainsString('dialects and accents', ReplyLanguage::englishNote($this->house(), 'how much is the pro plan?'));
        // A country named without asking about dialects is no reason for the list; asked, only the places named.
        $this->assertStringNotContainsString('dialects and accents', ReplyLanguage::englishNote($this->house(), 'Can I pay with American Express from Dubai?'));
        $gulf = ReplyLanguage::englishNote($this->house(), 'Do you have Egyptian and Gulf accents?');
        $this->assertStringContainsString('سعودي (نجدي) = Saudi (Najdi)', $gulf);
        $this->assertStringNotContainsString('Moroccan', $gulf);
        $this->assertStringNotContainsString('British', $gulf);
        $this->assertStringContainsString('British', ReplyLanguage::englishNote($this->house(), 'Which English accents do you have?'));
        // The note is the model's to read, never kept as the customer's words.
        $this->assertSame('Which Saudi dialects do you have?', collect(AgentConversation::query()->sole()->transcript)->where('role', 'caller')->last()['text']);
    }

    public function test_no_note_for_an_arabic_customer_or_an_english_agent(): void
    {
        Http::fake(['*:generateContent' => Http::response(self::geminiSays('أهلًا بيك'))]);
        $this->chat($this->agent(), 'عايز أعرف الأسعار');
        $this->chat($this->agent(['language' => 'en', 'name' => 'Sara', 'first_message' => 'Hi!']), 'what are your prices?');
        foreach (Http::recorded() as [$request]) {
            $this->assertStringNotContainsString("not the customer's words: the customer writes in English", json_encode($request->data(), JSON_UNESCAPED_UNICODE));
        }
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
