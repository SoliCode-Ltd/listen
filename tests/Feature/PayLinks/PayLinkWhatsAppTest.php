<?php

namespace Tests\Feature\PayLinks;

use App\Models\Agent;
use App\Models\PayLink;
use App\Models\SiteSetting;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppNumber;
use App\Models\WhatsAppThread;
use App\Services\Billing\PayLinks;
use App\Services\WhatsApp\WhatsAppReplies;
use App\Support\WhatsApp\AgentWhatsApp;
use App\Support\WhatsApp\WhatsAppAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Once;
use Illuminate\Support\Sleep;
use Tests\Support\PayLinkFixtures;
use Tests\Support\WhatsAppFakes;
use Tests\TestCase;

/**
 * Listen's own agent on WhatsApp sends its "Pay now" as one message: its words with a button that
 * opens the pay page (Meta's cta_url), never the address in the words. A long reply is cut without
 * cutting an address, a refused button goes out once as text, a link that can no longer be paid
 * sends the words alone, and the button follows the customer's language. Once a link is paid, the
 * thread gets one short line from Listen inside WhatsApp's 24 hours, labelled as Listen's own.
 * Before the migrations, and with the switch off, every reply goes out as it always did.
 */
class PayLinkWhatsAppTest extends TestCase
{
    use PayLinkFixtures;
    use RefreshDatabase;
    use WhatsAppFakes;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'https://listenai.studio',
            'services.gemini_tts.api_key' => 'test-key',
            'services.whatsapp.app_secret' => self::SECRET,
            'services.whatsapp.verify_token' => 'verify-me',
            'services.whatsapp.token' => 'site-token',
            'services.whatsapp.gather_seconds' => 0,
            'listen.agents.chat_price_per_million' => ['in' => 0.0, 'out' => 0.0],
            'listen.agents.chat_price_changes' => [],
        ]);
        // Stripe faked, the switch on, and the plans Free and Pro (monthly and yearly) on sale.
        $this->setUpPayLinks();
        // A finish waiting on a lock sleeps on the test's clock, never on the machine's.
        Sleep::fake(syncWithCarbon: true);
        // The customer writes from Saudi Arabia (their id starts "SA."): the rate is the admin's, never fetched.
        SiteSetting::set('pricing_exchange_rate_SAR', '3.75', 'billing');
        SiteSetting::set('agents_credits_per_minute', '8100', 'agents');
        SiteSetting::set('agents_chat_credits_per_reply', '50', 'agents');
    }

    protected function tearDown(): void
    {
        $this->tearDownPayLinks();

        parent::tearDown();
    }

    /** An admin's number that answers as Listen's own Arabic agent (Sara). */
    private function houseNumber(array $settings = []): WhatsAppNumber
    {
        $owner = $this->owner();
        $agent = Agent::create([
            'user_id' => $owner->id, 'name' => 'Sara', 'business_name' => 'Listen', 'business_type' => 'software',
            'jobs' => ['answer', 'leads'], 'language' => 'ar', 'dialect' => 'ar-EG', 'live_voice' => 'Achernar',
            'status' => Agent::LIVE, 'max_call_seconds' => 600, 'first_message' => 'أهلًا', 'settings' => ['house' => 'ar'] + $settings,
        ]);

        return $this->number($owner, $agent);
    }

    /** The Graph requests that sent a message (not the "read" marks). @return list<HttpRequest> */
    private function sent(): array
    {
        return array_values(array_filter($this->graphRequests(), fn (HttpRequest $r): bool => $r->method() === 'POST' && ($r->data()['status'] ?? null) !== 'read'));
    }

    private static function payCall(string $language = 'en', string $cycle = 'monthly'): array
    {
        return self::calls('pay_link', ['plan' => 'pro', 'cycle' => $cycle, 'language' => $language]);
    }

    public function test_a_pay_link_goes_out_as_one_button_message(): void
    {
        $this->houseNumber();
        $this->fake([self::payCall(), self::says('The Pro plan is $7 a month. Tap Pay now to pay.')]);

        $this->deliver($this->text('I want Pro monthly', 'wamid.IN1'))->assertOk();

        $link = PayLink::query()->sole();
        $this->assertSame(['whatsapp', 'en'], [$link->channel, $link->locale]);
        [$request] = $this->sent();
        $this->assertSame([
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => '+'.self::PHONE,
            'type' => 'interactive',
            'interactive' => [
                'type' => 'cta_url',
                'body' => ['text' => 'The Pro plan is $7 a month. Tap Pay now to pay.'],
                'action' => ['name' => 'cta_url', 'parameters' => ['display_text' => 'Pay now', 'url' => $link->url()]],
            ],
        ], $request->data());
        $this->assertMatchesRegularExpression('#^https://listenai\.studio/en/pay/[A-Za-z0-9]{48}$#', (string) $link->url());

        $out = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole();
        $this->assertSame(['interactive', $link->id, WhatsAppMessage::SENT, 'wamid.OUT1'], [$out->type, (int) $out->pay_link_id, $out->status, $out->wamid]);
        $this->assertStringNotContainsString('http', (string) $out->body);
        $this->assertSame('[Pay now button] The Pro plan is $7 a month. Tap Pay now to pay.', $out->preview());
        $this->assertStringNotContainsString((string) $link->token(), (string) json_encode(WhatsAppMessage::query()->get()->toArray()));

        // A later conversation's agent reads that a button went out, never its address.
        $later = (new \App\Models\AgentConversation)->forceFill(['id' => 999999, 'started_at' => now()->addMinute()]);
        $earlier = (new \ReflectionMethod(WhatsAppReplies::class, 'earlier'))->invoke(app(WhatsAppReplies::class), $out->thread, $later);
        // (The record of earlier messages turns double quotes into single ones, AgentChats::record.)
        $this->assertMatchesRegularExpression('/The Pro plan is \$7 a month\. Tap Pay now to pay\. \(sent with a .Pay now. button\)/', $earlier);
        $this->assertStringNotContainsString('/pay/', $earlier);
    }

    public function test_a_long_reply_is_cut_to_the_buttons_limit(): void
    {
        $this->houseNumber(['links' => ['https://instagram.com/listenai']]);
        $words = trim(str_repeat('Listen turns your words into natural speech. ', 45));
        $this->assertGreaterThan(1900, mb_strlen($words));
        $this->fake([self::calls('show_links', ['networks' => ['instagram']]), self::payCall(), self::says($words)]);

        $this->deliver($this->text('Pro monthly, and your Instagram', 'wamid.IN1'))->assertOk();

        [$request] = $this->sent();
        $body = (string) data_get($request->data(), 'interactive.body.text');
        $this->assertLessThanOrEqual(1024, mb_strlen($body));
        [$said, $urls] = explode("\n\n", $body, 2);
        $this->assertStringEndsWith('…', $said);
        // Cut at a space, never inside a word.
        $kept = mb_substr($said, 0, -1);
        $this->assertStringStartsWith($kept, $words);
        $this->assertSame(' ', mb_substr($words, mb_strlen($kept), 1));
        $this->assertSame('https://www.instagram.com/listenai', $urls, 'the address is whole, on its own last line');
        $this->assertSame($body, (string) WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole()->body);
        $this->assertStringNotContainsString('/pay/', $body);
    }

    public function test_a_customer_known_only_by_bsuid_gets_the_button(): void
    {
        $this->houseNumber();
        $this->fake([self::payCall(), self::says('Here is your button.')]);

        $this->deliver($this->text('Pro monthly', 'wamid.IN1', null, ''))->assertOk();

        [$request] = $this->sent();
        $this->assertSame(self::BSUID, $request->data()['recipient']);
        $this->assertArrayNotHasKey('to', $request->data());
        $this->assertSame('cta_url', data_get($request->data(), 'interactive.type'));
    }

    public function test_a_button_meta_could_not_take_is_sent_again_the_same(): void
    {
        $this->houseNumber();
        $tries = 0;
        $this->fake([self::payCall(), self::says('Here is your button.')], function (HttpRequest $r) use (&$tries) {
            if (($r->data()['status'] ?? null) === 'read') {
                return Http::response(['success' => true]);
            }
            $tries++;

            return $tries === 1
                ? Http::response(['error' => ['code' => 131000, 'message' => 'Something went wrong']], 500)
                : Http::response(['messages' => [['id' => 'wamid.OUT2']]]);
        });

        $this->deliver($this->text('Pro monthly', 'wamid.IN1'))->assertOk();
        $out = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole();
        $this->assertSame(WhatsAppMessage::QUEUED, $out->status);

        $this->travel(30)->seconds();
        app(WhatsAppReplies::class)->sweep(5);

        [$first, $again] = $this->sent();
        $this->assertSame($first->data(), $again->data());
        $this->assertSame('interactive', $again->data()['type']);
        $this->assertSame([WhatsAppMessage::SENT, 'wamid.OUT2'], [$out->fresh()->status, $out->fresh()->wamid]);
    }

    public function test_after_payment_the_thread_gets_one_line_inside_the_window(): void
    {
        Mail::fake();
        $this->houseNumber();
        $this->fake([self::payCall('ar'), self::says('هذا زر الدفع.'), self::says('أهلًا بك في برو!')]);
        $this->deliver($this->text('عايز برو شهري', 'wamid.IN1'))->assertOk();
        $link = PayLink::query()->sole();
        $thread = WhatsAppThread::query()->sole();
        $this->assertSame($thread->id, (int) $link->whatsapp_thread_id);
        $before = count($this->sent());

        // Paid on the page, which was closed after the bank's check: the sweep makes the account
        // (PayLinkCheckout::finish) and, inline, sends the thread its line.
        $request = $this->visitor();
        $this->stripeNeedsAction($link);
        $this->assertSame('requires_action', $this->checkout()->pay($link, $request, $this->payInput($link, $request), $this->browser())['status']);
        $this->stripeLive($link, amount: $this->expectedCents($link));
        $this->travel(6)->minutes();
        $this->checkout()->sweep();
        $link->refresh();
        $this->assertSame([PayLink::CLAIMED, 'sweep'], [$link->status, $link->claimed_via]);

        $sent = $this->sent();
        $this->assertCount($before + 1, $sent);
        $this->assertSame(['type' => 'text', 'text' => ['preview_url' => false, 'body' => __('pay_link.whatsapp_paid', [], 'ar')]],
            array_intersect_key(end($sent)->data(), ['type' => 1, 'text' => 1]));
        $line = WhatsAppMessage::query()->where('sent_by', WhatsAppReplies::LISTEN)->sole();
        $this->assertSame([WhatsAppMessage::OUT, 'text', WhatsAppMessage::SENT], [$line->direction, $line->type, $line->status]);
        $this->assertFalse($thread->fresh()->isPaused(), 'Listen\'s line pauses nothing');
        // It names no email and no price.
        $this->assertDoesNotMatchRegularExpression('/@|\$|\d/u', (string) $line->body);

        // The agent still answers the customer's next message, as after any reply of its own.
        $this->deliver($this->text('شكرًا!', 'wamid.IN2'))->assertOk();
        $sent = $this->sent();
        $this->assertCount($before + 2, $sent);
        $this->assertSame('أهلًا بك في برو!', data_get(end($sent)->data(), 'text.body'));
        $this->assertSame(2, WhatsAppMessage::query()->where('sent_by', WhatsAppReplies::AGENT)->where('status', WhatsAppMessage::SENT)->count());
        $before++;

        // Outside WhatsApp's 24 hours: nothing.
        $thread->forceFill(['last_in_at' => now()->subHours(25)])->save();
        app(PayLinks::class)->afterClaim($link->fresh());
        $this->assertCount($before + 1, $this->sent());
        $this->assertSame(1, WhatsAppMessage::query()->where('sent_by', WhatsAppReplies::LISTEN)->count());
    }

    public function test_the_link_and_button_follow_the_customers_language(): void
    {
        $this->houseNumber();
        $this->fake([self::payCall('ar'), self::says('هذا زر الدفع.'), self::payCall('en'), self::says('Here it is in English.')]);

        $this->deliver($this->text('عايز برو شهري', 'wamid.IN1'))->assertOk();
        [$arabic] = $this->sent();
        $url = (string) data_get($arabic->data(), 'interactive.action.parameters.url');
        $this->assertStringContainsString('/ar/pay/', $url);
        $this->assertSame('ادفع الآن', data_get($arabic->data(), 'interactive.action.parameters.display_text'));

        $this->deliver($this->text('In English please, Pro monthly', 'wamid.IN2'))->assertOk();
        $english = $this->sent()[1];
        $again = (string) data_get($english->data(), 'interactive.action.parameters.url');
        $this->assertStringContainsString('/en/pay/', $again);
        $this->assertSame('Pay now', data_get($english->data(), 'interactive.action.parameters.display_text'));
        $this->assertSame(substr($url, -48), substr($again, -48), 'the same link, in the new language');
        $this->assertSame(1, PayLink::query()->count());
        $this->assertSame('en', PayLink::query()->sole()->locale);
    }

    public function test_a_refused_button_goes_out_as_text_once(): void
    {
        Log::spy();
        $this->houseNumber();
        $this->fake([self::payCall(), self::says('Here is your button.')], function (HttpRequest $r) {
            if (($r->data()['status'] ?? null) === 'read') {
                return Http::response(['success' => true]);
            }

            return ($r->data()['type'] ?? '') === 'interactive'
                ? Http::response(['error' => ['code' => 131009, 'message' => 'Parameter value is not valid']], 400)
                : Http::response(['messages' => [['id' => 'wamid.TEXT1']]]);
        });

        $this->deliver($this->text('Pro monthly', 'wamid.IN1'))->assertOk();

        $link = PayLink::query()->sole();
        [$button, $text] = $this->sent();
        $this->assertCount(2, $this->sent());
        $this->assertSame('interactive', $button->data()['type']);
        $this->assertSame(['preview_url' => false, 'body' => "Here is your button.\n\n".$link->url()], $text->data()['text']);
        $out = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole();
        $this->assertSame([WhatsAppMessage::SENT, 'wamid.TEXT1', 'Here is your button.'], [$out->status, $out->wamid, $out->body]);
        Log::shouldHaveReceived('warning')->with('WhatsApp: the Pay now button was refused; sent as text.', ['message' => $out->id, 'error' => '131009'])->once();
    }

    public function test_a_button_refused_because_the_window_closed_is_not_sent_again_as_text(): void
    {
        $this->houseNumber();
        $this->fake([self::payCall(), self::says('Here is your button.')], function (HttpRequest $r) {
            if (($r->data()['status'] ?? null) === 'read') {
                return Http::response(['success' => true]);
            }

            return Http::response(['error' => ['code' => 131047, 'message' => 'Re-engagement message']], 400);
        });

        $this->deliver($this->text('Pro monthly', 'wamid.IN1'))->assertOk();

        $this->assertCount(1, $this->sent());
        $out = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole();
        $this->assertSame([WhatsAppMessage::FAILED, '131047'], [$out->status, $out->reason]);
    }

    /**
     * Meta took the button and reported later that it could not be delivered (an old WhatsApp, say):
     * the same reply goes out once as text, the address on its own line, and stays charged. If that
     * fails in its turn, nothing more is sent and its credits go back.
     */
    public function test_a_button_that_fails_later_goes_out_once_as_text(): void
    {
        Log::spy();
        $this->houseNumber();
        $this->fake([self::payCall(), self::says('Here is your button.')]);
        $failed = fn (string $wamid, int $code): array => ['statuses' => [['id' => $wamid, 'status' => 'failed', 'timestamp' => (string) now()->getTimestamp(),
            'recipient_id' => self::PHONE, 'errors' => [['code' => $code, 'title' => 'Message undeliverable']]]]];

        $this->deliver($this->text('Pro monthly', 'wamid.IN1'))->assertOk();
        $link = PayLink::query()->sole();
        $out = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole();
        $this->assertSame([WhatsAppMessage::SENT, 'wamid.OUT1', 'interactive'], [$out->status, $out->wamid, $out->type]);
        $charged = (int) \App\Models\AgentConversation::query()->sole()->credits;
        $this->assertGreaterThan(0, $charged);

        $this->deliver($failed('wamid.OUT1', 131026))->assertOk();

        $sent = $this->sent();
        $this->assertCount(2, $sent);
        $this->assertSame(['type' => 'text', 'text' => ['preview_url' => false, 'body' => "Here is your button.\n\n".$link->url()]],
            array_intersect_key($sent[1]->data(), ['type' => 1, 'text' => 1]));
        $out->refresh();
        $this->assertSame([WhatsAppMessage::SENT, 'wamid.OUT2', null, 'Here is your button.'], [$out->status, $out->wamid, $out->reason, $out->body]);
        $this->assertSame($charged, (int) \App\Models\AgentConversation::query()->sole()->credits);
        Log::shouldHaveReceived('warning')->with('WhatsApp: the Pay now button could not be delivered; sent as text.', ['message' => $out->id, 'error' => '131026'])->once();

        // The text fails too: never a third time, and the reply is not charged.
        $this->deliver($failed('wamid.OUT2', 131026))->assertOk();
        $this->assertCount(2, $this->sent());
        $this->assertSame([WhatsAppMessage::FAILED, '131026'], [$out->fresh()->status, $out->fresh()->reason]);
        $this->assertLessThan($charged, (int) \App\Models\AgentConversation::query()->sole()->credits);
    }

    /** A button that fails later after a newer reply went out is not sent again: never after that one. */
    public function test_a_button_that_fails_later_after_a_newer_reply_is_not_sent_again(): void
    {
        $this->houseNumber();
        $this->fake([self::payCall(), self::says('Here is your button.'), self::says('Anything else?')]);

        $this->deliver($this->text('Pro monthly', 'wamid.IN1'))->assertOk();
        $this->deliver($this->text('Thanks', 'wamid.IN2'))->assertOk();
        $this->assertCount(2, $this->sent());

        $this->deliver(self::failedLater('wamid.OUT1'))->assertOk();
        $this->assertCount(2, $this->sent());
        $first = WhatsAppMessage::query()->where('wamid', 'wamid.OUT1')->sole();
        $this->assertSame([WhatsAppMessage::FAILED, '131026'], [$first->status, $first->reason]);
    }

    /** A button that fails later once the customer's 24 hours are over is not sent again, and is not charged. */
    public function test_a_button_that_fails_later_outside_the_window_is_not_sent_again(): void
    {
        $this->houseNumber();
        $this->fake([self::payCall(), self::says('Here is your button.')]);
        $this->deliver($this->text('Pro monthly', 'wamid.IN1'))->assertOk();
        $this->assertCount(1, $this->sent());
        $charged = (int) \App\Models\AgentConversation::query()->sole()->credits;
        $this->assertGreaterThan(0, $charged);

        WhatsAppThread::query()->update(['last_in_at' => now()->subHours(25)]);
        $this->deliver(self::failedLater('wamid.OUT1'))->assertOk();

        $this->assertCount(1, $this->sent());
        $out = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole();
        $this->assertSame([WhatsAppMessage::FAILED, '131026', 'wamid.OUT1'], [$out->status, $out->reason, $out->wamid]);
        $this->assertLessThan($charged, (int) \App\Models\AgentConversation::query()->sole()->credits);
    }

    /** Meta's later status for a message it took and could not deliver (the customer's WhatsApp could not take it). */
    private static function failedLater(string $wamid, int $code = 131026): array
    {
        return ['statuses' => [['id' => $wamid, 'status' => 'failed', 'timestamp' => (string) now()->getTimestamp(),
            'recipient_id' => self::PHONE, 'errors' => [['code' => $code, 'title' => 'Message undeliverable']]]]];
    }

    public function test_a_link_that_can_no_longer_be_paid_sends_the_words_only(): void
    {
        $this->houseNumber();
        $tries = 0;
        $this->fake([self::payCall(), self::says('Here is your button.')], function (HttpRequest $r) use (&$tries) {
            if (($r->data()['status'] ?? null) === 'read') {
                return Http::response(['success' => true]);
            }
            $tries++;

            return $tries === 1
                ? Http::response(['error' => ['code' => 131000, 'message' => 'Something went wrong']], 500)
                : Http::response(['messages' => [['id' => 'wamid.OUT2']]]);
        });
        $this->deliver($this->text('Pro monthly', 'wamid.IN1'))->assertOk();
        $this->assertSame(WhatsAppMessage::QUEUED, WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole()->status);

        // Paid from the page meanwhile: the reply waiting goes out with its words alone.
        PayLink::query()->update(['status' => PayLink::CLAIMED]);
        $this->travel(30)->seconds();
        app(WhatsAppReplies::class)->sweep(5);

        $last = $this->sent()[1];
        $this->assertSame(['type' => 'text', 'text' => ['preview_url' => false, 'body' => 'Here is your button.']], array_intersect_key($last->data(), ['type' => 1, 'text' => 1]));
        $this->assertStringNotContainsString('/pay/', json_encode($last->data()));

        // Recorded as it went out: words alone, never "a button" to the admin or the agent's next conversation.
        $out = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole();
        $this->assertSame([WhatsAppMessage::SENT, 'text', PayLink::query()->sole()->id], [$out->status, $out->type, (int) $out->pay_link_id]);
        $this->assertSame('Here is your button.', $out->preview());
        $later = (new \App\Models\AgentConversation)->forceFill(['id' => 999999, 'started_at' => now()->addMinute()]);
        $earlier = (new \ReflectionMethod(WhatsAppReplies::class, 'earlier'))->invoke(app(WhatsAppReplies::class), $out->thread, $later);
        $this->assertStringContainsString('Here is your button.', $earlier);
        $this->assertStringNotContainsString('(sent with', $earlier);
    }

    public function test_the_line_after_payment_respects_the_stop_switches(): void
    {
        $this->houseNumber();
        $this->fake([self::payCall(), self::says('Here is your button.')]);
        $this->deliver($this->text('Pro monthly', 'wamid.IN1'))->assertOk();
        $link = PayLink::query()->sole();
        $link->forceFill(['status' => PayLink::CLAIMED])->save();
        $before = count($this->sent());

        // "Stop all WhatsApp replies now".
        SiteSetting::set('whatsapp_stopped', '1', WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
        app(PayLinks::class)->afterClaim($link);
        SiteSetting::set('whatsapp_stopped', '0', WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
        // Every agent stopped.
        SiteSetting::set('agents_calls_stopped', '1', 'agents');
        SiteSetting::flushGroupCache('agents');
        app(PayLinks::class)->afterClaim($link);
        SiteSetting::set('agents_calls_stopped', '0', 'agents');
        SiteSetting::flushGroupCache('agents');
        // A server that may not act on customers (staging).
        config(['listen.live_actions' => false]);
        app(PayLinks::class)->afterClaim($link);
        // A link from the website chat never writes on WhatsApp.
        config(['listen.live_actions' => true]);
        app(PayLinks::class)->afterClaim((clone $link)->forceFill(['channel' => 'chat']));

        $this->assertCount($before, $this->sent());
        $this->assertSame(0, WhatsAppMessage::query()->where('sent_by', WhatsAppReplies::LISTEN)->count());

        // Every switch back as it was: the one line goes out.
        app(PayLinks::class)->afterClaim($link);
        $this->assertCount($before + 1, $this->sent());
        $this->assertSame(1, WhatsAppMessage::query()->where('sent_by', WhatsAppReplies::LISTEN)->count());
    }

    public function test_the_owner_sees_listens_line_as_listens(): void
    {
        $number = $this->houseNumber();
        $this->fake([self::says('أهلًا')]);
        $this->deliver($this->text('السلام عليكم', 'wamid.IN1'))->assertOk();
        $thread = WhatsAppThread::query()->sole();
        $line = WhatsAppMessage::query()->create(['whatsapp_thread_id' => $thread->id, 'direction' => WhatsAppMessage::OUT, 'type' => 'text',
            'body' => __('pay_link.whatsapp_paid', [], 'en'), 'sent_by' => WhatsAppReplies::LISTEN, 'status' => WhatsAppMessage::SENT]);

        app()->setLocale('en');
        $this->assertSame('Listen, after a payment', AgentWhatsApp::line($line, $number->agent, null)['label']);
        app()->setLocale('ar');
        $this->assertSame('إسمع، بعد الدفع', AgentWhatsApp::line($line, $number->agent, null)['label']);
        $this->assertSame('Listen, after a payment', \App\Filament\Resources\WhatsAppThreadResource::who($line));

        // The agent's page: the line kept in its open conversation is Listen's, not the owner's "You".
        app(WhatsAppReplies::class)->businessWrote($thread, $line);
        app()->setLocale('en');
        $page = $this->actingAs($number->user)->getLocalizedRoute('voice-agents.show', ['agent' => $number->agent])->assertOk();
        $page->assertSee('Listen, after a payment');
        $html = view('filament.agents.partials.turns', ['conversation' => \App\Models\AgentConversation::query()->sole()])->render();
        $this->assertStringContainsString('after a payment', $html);
        $this->assertStringNotContainsString('from the admin', $html);
    }

    public function test_with_the_switch_off_a_reply_goes_out_as_before(): void
    {
        $this->houseNumber(['links' => ['https://instagram.com/listenai']]);
        config(['listen.pay_links.enabled' => false]);
        $this->fake([self::calls('show_links', ['networks' => ['instagram']]), self::says('Our page is below.')]);

        $this->deliver($this->text('Your Instagram?', 'wamid.IN1'))->assertOk();

        $model = Http::recorded(fn (HttpRequest $r): bool => str_contains($r->url(), ':generateContent'))->first()[0];
        $this->assertNotContains('pay_link', array_column((array) data_get($model->data(), 'tools.0.functionDeclarations'), 'name'));
        $this->assertStringNotContainsString('Pay now', (string) data_get($model->data(), 'systemInstruction.parts.0.text'));
        [$text] = $this->sent();
        $this->assertSame(['type' => 'text', 'text' => ['preview_url' => true, 'body' => "Our page is below.\n\nhttps://www.instagram.com/listenai"]], array_intersect_key($text->data(), ['type' => 1, 'text' => 1]));
        $out = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole();
        $this->assertSame(['text', null], [$out->type, $out->pay_link_id]);
    }

    public function test_before_the_migrations_a_reply_goes_out_as_before(): void
    {
        // The column and the table not there yet (the migrations are run by hand), the switch on.
        Schema::table('whatsapp_messages', fn ($t) => $t->dropIndex(['pay_link_id']));
        Schema::table('whatsapp_messages', fn ($t) => $t->dropColumn('pay_link_id'));
        Schema::drop('pay_links');
        Once::flush();
        $this->assertFalse(WhatsAppMessage::keepsPayLink());
        $this->assertFalse(PayLink::ready());
        $this->houseNumber(['links' => ['https://instagram.com/listenai']]);
        $this->fake([self::calls('show_links', ['networks' => ['instagram']]), self::says('Our page is below.'),
            self::calls('pay_link', ['plan' => 'pro', 'cycle' => 'monthly']), self::says('Sorry, not from here.')]);

        $this->deliver($this->text('Your Instagram?', 'wamid.IN1'))->assertOk();
        $this->deliver($this->text('Pro monthly', 'wamid.IN2'))->assertOk();

        foreach (Http::recorded(fn (HttpRequest $r): bool => str_contains($r->url(), ':generateContent')) as [$model]) {
            $this->assertNotContains('pay_link', array_column((array) data_get($model->data(), 'tools.0.functionDeclarations'), 'name'));
            $this->assertStringNotContainsString('Pay now', (string) data_get($model->data(), 'systemInstruction.parts.0.text'));
        }
        // A model that names it anyway hears there is no such tool.
        Http::assertSent(fn (HttpRequest $r): bool => data_get($r->data(), 'contents.'.(count((array) data_get($r->data(), 'contents', [])) - 1).'.parts.0.functionResponse.response.result') === 'unknown_tool');
        [$links, $reply] = $this->sent();
        $this->assertSame(['type' => 'text', 'text' => ['preview_url' => true, 'body' => "Our page is below.\n\nhttps://www.instagram.com/listenai"]], array_intersect_key($links->data(), ['type' => 1, 'text' => 1]));
        $this->assertSame(['type' => 'text', 'text' => ['preview_url' => false, 'body' => 'Sorry, not from here.']], array_intersect_key($reply->data(), ['type' => 1, 'text' => 1]));
        $outs = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->orderBy('id')->get();
        $this->assertSame([['text', WhatsAppMessage::SENT], ['text', WhatsAppMessage::SENT]], $outs->map(fn ($m) => [$m->type, $m->status])->all());
        $this->assertSame('Sorry, not from here.', $outs[1]->preview());
        // The agent's next conversation reads them as before.
        $later = (new \App\Models\AgentConversation)->forceFill(['id' => 999999, 'started_at' => now()->addMinute()]);
        $earlier = (new \ReflectionMethod(WhatsAppReplies::class, 'earlier'))->invoke(app(WhatsAppReplies::class), $outs[1]->thread, $later);
        $this->assertStringNotContainsString('Pay now', $earlier);
    }

    public function test_a_members_number_never_offers_the_button(): void
    {
        $this->openToMembers();
        $member = $this->owner(admin: false);
        $number = $this->number($member);
        $this->fake([self::payCall(), self::says('Sorry.')]);

        $this->deliver($this->text('Pro monthly', 'wamid.IN1'))->assertOk();

        $model = Http::recorded(fn (HttpRequest $r): bool => str_contains($r->url(), ':generateContent'))->first()[0];
        $this->assertNotContains('pay_link', array_column((array) data_get($model->data(), 'tools.0.functionDeclarations'), 'name'));
        $this->assertSame(0, PayLink::query()->count());
        $this->assertSame('text', WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole()->type);
        $this->assertFalse(app(PayLinks::class)->offeredIn($number->agent, \App\Models\AgentConversation::query()->sole(), false));
    }

    /** Settings → Who can use it: all members. */
    private function openToMembers(): void
    {
        SiteSetting::set('whatsapp_audience', WhatsAppAccess::MEMBERS, WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
    }
}
