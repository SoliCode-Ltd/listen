<?php

namespace Tests\Feature\WhatsApp;

use App\Models\Agent;
use App\Models\AgentContact;
use App\Models\AgentConversation;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\Subscription;
use App\Models\UsageCounter;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppNumber;
use App\Models\WhatsAppThread;
use App\Services\Agents\AgentChats;
use App\Services\WhatsApp\WhatsAppReplies;
use App\Support\Agents\AgentInstructions;
use App\Support\WhatsApp\WhatsAppAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * An agent answering on WhatsApp: Meta's webhook (checked by its signature), the customer's
 * messages kept once and answered together by the number's agent through its written chat
 * (the same credits and records), the reply sent, and every switch that holds it back. Until
 * Meta approves Listen for other businesses, only an admin's number and agent are ever answered.
 */
class WhatsAppAgentTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-app-secret';

    private const PNID = '106540352242922';

    private const PHONE = '966501234567';

    private const BSUID = 'SA.13491208655302741918';

    private const RATE = 50;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.gemini_tts.api_key' => 'test-key',
            'services.whatsapp.app_secret' => self::SECRET,
            'services.whatsapp.verify_token' => 'verify-me',
            'services.whatsapp.token' => 'site-token',
            'services.whatsapp.gather_seconds' => 0,
            'listen.agents.chat_price_per_million' => ['in' => 0.0, 'out' => 0.0],
            'listen.agents.chat_price_changes' => [],
        ]);
        Plan::factory()->free()->create(['monthly_chars' => 10000, 'voice_tier' => 'standard']);
        SiteSetting::set('agents_credits_per_minute', '8100', 'agents');
        SiteSetting::set('agents_chat_credits_per_reply', (string) self::RATE, 'agents');
    }

    // ---- The webhook -------------------------------------------------------------------------

    public function test_meta_checks_the_address_with_the_verify_token_and_nothing_else_answers(): void
    {
        $this->get('/api/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=1158201444')
            ->assertOk()->assertSeeText('1158201444');
        $this->get('/api/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=1158201444')->assertForbidden();
        $this->get('/api/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=<script>')->assertForbidden();

        config(['services.whatsapp.verify_token' => '']);
        $this->get('/api/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=&hub.challenge=1158201444')->assertForbidden();
    }

    public function test_a_delivery_without_metas_signature_is_refused_before_it_is_read(): void
    {
        Http::fake();
        $this->number();
        $json = $this->payload($this->text('hello', 'wamid.A1'));

        $this->call('POST', '/api/whatsapp/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json'], $json)->assertForbidden();
        $this->call('POST', '/api/whatsapp/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $json, 'another-secret')], $json)->assertForbidden();
        config(['services.whatsapp.app_secret' => '']);
        $this->call('POST', '/api/whatsapp/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $json, '')], $json)->assertForbidden();

        $this->assertSame(0, WhatsAppMessage::query()->count());
        Http::assertNothingSent();
    }

    public function test_before_the_migration_a_delivery_is_taken_and_nothing_happens(): void
    {
        Http::fake();
        foreach (['whatsapp_messages', 'whatsapp_threads', 'whatsapp_numbers'] as $table) {
            Schema::dropIfExists($table);
        }

        $this->assertFalse(WhatsAppAccess::ready());
        $this->deliver($this->text('hello', 'wamid.A1'))->assertOk();
        $this->artisan('agents:whatsapp')->assertSuccessful();
        Http::assertNothingSent();
    }

    // ---- Answering ---------------------------------------------------------------------------

    public function test_a_customers_message_is_answered_by_the_agent_and_sent_to_them(): void
    {
        $this->fake([self::says('أهلًا! التبييض بـ 900 ريال.')]);
        $number = $this->number();

        $this->deliver($this->text('بكم التبييض؟', 'wamid.IN1'))->assertOk();

        $in = WhatsAppMessage::query()->where('wamid', 'wamid.IN1')->sole();
        $this->assertSame(WhatsAppMessage::ANSWERED, $in->status);
        $out = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole();
        $this->assertSame(WhatsAppMessage::SENT, $out->status);
        $this->assertSame('wamid.OUT1', $out->wamid);
        $this->assertSame(WhatsAppReplies::AGENT, $out->sent_by);
        $this->assertSame('أهلًا! التبييض بـ 900 ريال.', $out->body);

        // Read with the typing dots first, then the reply, to the customer's number.
        $graph = $this->graphRequests();
        $this->assertSame(['status' => 'read', 'message_id' => 'wamid.IN1', 'typing_indicator' => ['type' => 'text']], array_intersect_key($graph[0]->data(), array_flip(['status', 'message_id', 'typing_indicator'])));
        $this->assertSame('https://graph.facebook.com/v27.0/'.self::PNID.'/messages', $graph[1]->url());
        $this->assertSame(['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => self::PHONE, 'type' => 'text', 'text' => ['preview_url' => false, 'body' => 'أهلًا! التبييض بـ 900 ريال.']], $graph[1]->data());
        $this->assertTrue($graph[1]->hasHeader('Authorization', 'Bearer site-token'));

        // The agent's written chat on its WhatsApp channel: the same records and credits.
        $conversation = AgentConversation::query()->sole();
        $this->assertSame(AgentChats::WHATSAPP, $conversation->channel);
        $this->assertSame(AgentChats::OPEN, $conversation->status);
        $this->assertSame('SA', $conversation->country);
        $this->assertSame(self::RATE, $conversation->credits);
        $this->assertSame(['caller', 'agent'], array_column($conversation->transcript, 'role'));
        $this->assertSame($conversation->id, $in->agent_conversation_id);
        $this->assertSame(self::RATE, (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars'));
        Http::assertSent(fn (HttpRequest $r): bool => str_contains($r->url(), ':generateContent')
            && str_contains((string) data_get($r->data(), 'systemInstruction.parts.0.text'), 'who write to its WhatsApp number')
            && data_get($r->data(), 'contents.0.parts.0.text') === 'بكم التبييض؟');
    }

    public function test_the_same_message_delivered_twice_is_kept_and_answered_once(): void
    {
        $this->fake([self::says('Hello!')]);
        $this->number();

        $this->deliver($this->text('hi', 'wamid.IN1'))->assertOk();
        $this->deliver($this->text('hi', 'wamid.IN1'))->assertOk();

        $this->assertSame(1, WhatsAppMessage::query()->where('direction', WhatsAppMessage::IN)->count());
        $this->assertSame(1, WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->count());
        $this->assertSame(1, $this->modelCalls());
    }

    public function test_messages_written_in_a_row_are_answered_together_in_one_reply(): void
    {
        $this->fake([self::says('Our whitening is 900 SAR.')]);
        $number = $this->number();
        $thread = WhatsAppThread::query()->create(['whatsapp_number_id' => $number->id, 'wa_id' => self::PHONE, 'last_in_at' => now()]);
        foreach (['hi', 'I have a question', 'how much is whitening?'] as $i => $words) {
            WhatsAppMessage::query()->create(['whatsapp_thread_id' => $thread->id, 'direction' => WhatsAppMessage::IN, 'wamid' => 'wamid.B'.$i,
                'type' => 'text', 'body' => $words, 'status' => WhatsAppMessage::PENDING, 'sent_at' => now()->subSeconds(10 - $i)]);
        }

        app(WhatsAppReplies::class)->answer($thread->id);

        $this->assertSame(1, $this->modelCalls());
        Http::assertSent(fn (HttpRequest $r): bool => str_contains($r->url(), ':generateContent')
            && data_get($r->data(), 'contents.0.parts.0.text') === "hi\nI have a question\nhow much is whitening?");
        $this->assertSame(3, WhatsAppMessage::query()->where('status', WhatsAppMessage::ANSWERED)->count());
        $this->assertSame(1, WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->count());
    }

    public function test_a_customer_known_only_by_metas_id_for_them_is_answered_by_that_id(): void
    {
        $this->fake([self::says('Hello!')]);
        $this->number();

        $this->deliver([
            'contacts' => [['profile' => ['name' => 'Mona', 'username' => 'mona.k'], 'user_id' => self::BSUID]],
            'messages' => [['from_user_id' => self::BSUID, 'id' => 'wamid.U1', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => 'hello']]],
        ])->assertOk();

        $thread = WhatsAppThread::query()->sole();
        $this->assertSame(self::BSUID, $thread->bsuid);
        $this->assertNull($thread->wa_id);
        $this->assertSame('mona.k', $thread->username);
        $send = collect($this->graphRequests())->first(fn (HttpRequest $r): bool => ($r->data()['type'] ?? null) === 'text');
        $this->assertSame(self::BSUID, $send->data()['recipient']);
        $this->assertArrayNotHasKey('to', $send->data());
    }

    public function test_a_photo_is_described_to_the_agent_and_a_reaction_or_sticker_is_never_answered(): void
    {
        $this->fake([self::says('Thanks for the photo! Could you write what you need?')]);
        $this->number();

        $this->deliver(['contacts' => [['wa_id' => self::PHONE]], 'messages' => [
            ['from' => self::PHONE, 'id' => 'wamid.R1', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'reaction', 'reaction' => ['message_id' => 'wamid.X', 'emoji' => '👍']],
            ['from' => self::PHONE, 'id' => 'wamid.S1', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'sticker', 'sticker' => ['id' => '123']],
        ]])->assertOk();
        $this->assertSame(0, $this->modelCalls());
        $this->assertSame(2, WhatsAppMessage::query()->where('status', WhatsAppMessage::SKIPPED)->count());

        $this->deliver(['contacts' => [['wa_id' => self::PHONE]], 'messages' => [
            ['from' => self::PHONE, 'id' => 'wamid.P1', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'image', 'image' => ['id' => '456', 'caption' => 'is this tooth ok?']],
        ]])->assertOk();
        Http::assertSent(fn (HttpRequest $r): bool => str_contains($r->url(), ':generateContent')
            && data_get($r->data(), 'contents.0.parts.0.text') === '(Note: the customer sent a photo, which you cannot see, with these words:) is this tooth ok?');
    }

    public function test_a_message_older_than_whatsapps_24_hours_is_kept_and_not_answered(): void
    {
        $this->fake([]);
        $this->number();

        $this->deliver($this->text('hello?', 'wamid.L1', now()->subHours(25)->getTimestamp()))->assertOk();

        $this->assertSame('late', WhatsAppMessage::query()->sole()->reason);
        $this->assertSame(0, $this->modelCalls());
    }

    public function test_links_the_customer_asked_for_are_written_under_the_reply(): void
    {
        $this->fake([
            self::calls('show_links', ['networks' => ['instagram']]),
            self::says('Here is our Instagram, below.'),
        ]);
        $number = $this->number();
        $number->agent->forceFill(['settings' => array_merge((array) $number->agent->settings, ['links' => ['https://instagram.com/cairosmiles']])])->save();

        $this->deliver($this->text('your instagram?', 'wamid.IN1'))->assertOk();

        $out = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole();
        $this->assertSame("Here is our Instagram, below.\n\nhttps://www.instagram.com/cairosmiles", $out->body);
        $send = collect($this->graphRequests())->first(fn (HttpRequest $r): bool => ($r->data()['type'] ?? null) === 'text');
        $this->assertTrue($send->data()['text']['preview_url']);
    }

    public function test_details_the_customer_leaves_keep_their_whatsapp_number(): void
    {
        $this->fake([
            self::calls('save_contact', ['name' => 'Ahmed', 'note' => 'Wants a whitening appointment on Sunday']),
            self::says('The team will call you to confirm Sunday.'),
        ]);
        $number = $this->number();

        $this->deliver($this->text('book me whitening on sunday', 'wamid.IN1'))->assertOk();

        $conversation = AgentConversation::query()->sole();
        $this->assertSame('+'.self::PHONE, $conversation->lead['phone']);
        $this->assertSame('Ahmed', $conversation->lead['name']);
        $contact = AgentContact::query()->sole();
        $this->assertSame('+'.self::PHONE, $contact->phone);
        $this->assertSame($number->user_id, $contact->user_id);
    }

    // ---- Who is answered: admins only, every switch ------------------------------------------

    public function test_a_number_whose_owner_is_not_an_admin_is_never_answered(): void
    {
        $this->fake([self::says('Hello!')]);
        $member = $this->owner(admin: false);
        $this->number($member);

        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();

        $this->assertSame('access', WhatsAppMessage::query()->sole()->reason);
        $this->assertSame(0, $this->modelCalls());
        $this->assertSame([], $this->graphRequests());
    }

    public function test_an_admins_number_never_answers_with_a_members_agent(): void
    {
        $this->fake([self::says('Hello!')]);
        $number = $this->number();
        $member = $this->owner(admin: false);
        $number->forceFill(['agent_id' => $this->liveAgent($member)->id])->save();

        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();

        $this->assertSame('access', WhatsAppMessage::query()->sole()->reason);
        $this->assertSame(0, $this->modelCalls());
        $this->assertSame(0, (int) UsageCounter::query()->where('user_id', $member->id)->sum('total_chars'), 'a member\'s credits are never touched');
    }

    public function test_the_stop_switch_the_numbers_own_switch_and_a_paused_agent_hold_every_reply(): void
    {
        $this->fake([self::says('Hello!')]);
        $number = $this->number();

        SiteSetting::set('whatsapp_stopped', '1', WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
        $this->deliver($this->text('one', 'wamid.IN1'))->assertOk();
        SiteSetting::set('whatsapp_stopped', '0', WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);

        $number->forceFill(['status' => WhatsAppNumber::OFF])->save();
        $this->deliver($this->text('two', 'wamid.IN2'))->assertOk();
        $number->forceFill(['status' => WhatsAppNumber::ON])->save();

        $number->agent->forceFill(['status' => Agent::PAUSED])->save();
        $this->deliver($this->text('three', 'wamid.IN3'))->assertOk();

        $this->assertSame(['stopped', 'off', 'agent_off'], WhatsAppMessage::query()->orderBy('id')->pluck('reason')->all());
        $this->assertSame(0, $this->modelCalls());
    }

    public function test_replies_stop_at_the_ceilings_for_one_customer_and_for_all_numbers(): void
    {
        $this->fake([self::says('One.'), self::says('Two.'), self::says('Three.')]);
        SiteSetting::set('whatsapp_customer_hourly_replies', '2', WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
        $this->number();

        $this->deliver($this->text('a', 'wamid.IN1'))->assertOk();
        $this->deliver($this->text('b', 'wamid.IN2'))->assertOk();
        $this->deliver($this->text('c', 'wamid.IN3'))->assertOk();

        $this->assertSame(2, WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->count());
        $this->assertSame('customer_hourly', WhatsAppMessage::query()->where('wamid', 'wamid.IN3')->value('reason'));

        // All numbers together: another customer is held too once the day's replies are given.
        SiteSetting::set('whatsapp_daily_replies', '2', WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
        $this->deliver($this->text('d', 'wamid.IN4', null, '201001234567', 'EG.1234'))->assertOk();
        $this->assertSame('daily', WhatsAppMessage::query()->where('wamid', 'wamid.IN4')->value('reason'));
    }

    // ---- The business answers itself ---------------------------------------------------------

    public function test_the_agent_stays_quiet_while_the_business_answers_and_knows_what_was_said_after(): void
    {
        $this->fake([self::says('Hello! How can I help?'), self::says('Sure, Sunday at 10 is booked for you.')]);
        $this->number();
        $replies = app(WhatsAppReplies::class);

        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();
        $thread = WhatsAppThread::query()->sole();

        // The owner writes from the admin: sent at once, and the agent steps back.
        $this->assertSame(['ok' => true], $replies->ownerReply($thread, 'This is Dr. Hany, I can see you on Sunday at 10.'));
        $this->assertTrue($thread->fresh()->isPaused());
        $owner = WhatsAppMessage::query()->where('sent_by', WhatsAppReplies::OWNER)->sole();
        $this->assertSame(WhatsAppMessage::SENT, $owner->status);

        $this->deliver($this->text('great, thanks', 'wamid.IN2'))->assertOk();
        $this->assertSame('paused', WhatsAppMessage::query()->where('wamid', 'wamid.IN2')->value('reason'));
        $this->assertSame(1, $this->modelCalls());

        // Let back in: the agent answers, and reads what the business and the customer wrote.
        $replies->resume($thread->fresh());
        $this->deliver($this->text('so sunday at 10 is confirmed?', 'wamid.IN3'))->assertOk();
        $this->assertSame(2, $this->modelCalls());
        Http::assertSent(function (HttpRequest $r): bool {
            $said = json_encode(data_get($r->data(), 'contents'), JSON_UNESCAPED_UNICODE);

            return str_contains($r->url(), ':generateContent')
                && str_contains($said, 'someone from the team wrote to the customer themselves')
                && str_contains($said, 'Dr. Hany, I can see you on Sunday at 10.')
                && str_contains($said, 'great, thanks')
                && str_contains($said, 'so sunday at 10 is confirmed?');
        });
        $transcript = AgentConversation::query()->sole()->transcript;
        $this->assertSame('owner', $transcript[2]['by']);
        $this->assertTrue($transcript[3]['noted']);
        $this->assertSame(2, AgentChats::repliesIn(AgentConversation::query()->sole()), 'what the business wrote is not a reply, and is never charged');
    }

    // ---- Where a reply stands, and when Meta cannot take it ----------------------------------

    public function test_a_replys_status_only_moves_forward_and_a_failure_keeps_metas_code(): void
    {
        $this->fake([self::says('Hello!')]);
        $this->number();
        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();

        $status = fn (string $state, array $extra = []): array => ['statuses' => [['id' => 'wamid.OUT1', 'status' => $state, 'timestamp' => (string) now()->getTimestamp(), 'recipient_id' => self::PHONE] + $extra]];
        $this->deliver($status('read'))->assertOk();
        $this->deliver($status('delivered'))->assertOk();
        $this->assertSame(WhatsAppMessage::READ, WhatsAppMessage::query()->where('wamid', 'wamid.OUT1')->value('status'));

        $this->deliver($status('failed', ['errors' => [['code' => 131026, 'title' => 'Message undeliverable', 'message' => 'some words']]]))->assertOk();
        $out = WhatsAppMessage::query()->where('wamid', 'wamid.OUT1')->sole();
        $this->assertSame(WhatsAppMessage::FAILED, $out->status);
        $this->assertSame('131026', $out->reason);
    }

    public function test_a_reply_meta_refuses_for_good_is_not_sent_again_and_one_it_could_not_take_is(): void
    {
        $sends = 0;
        $this->fake([self::says('First.'), self::says('Second.')], function (HttpRequest $r) use (&$sends) {
            if (($r->data()['status'] ?? null) === 'read') {
                return Http::response(['success' => true]);
            }
            $sends++;

            return match ($sends) {
                1 => Http::response(['error' => ['code' => 131047, 'message' => 'Re-engagement message']], 400),
                2 => Http::response(['error' => ['code' => 131016, 'message' => 'Service unavailable']], 503),
                default => Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.LATER']]]),
            };
        });
        $this->number();

        $this->deliver($this->text('one', 'wamid.IN1'))->assertOk();
        $first = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole();
        $this->assertSame([WhatsAppMessage::FAILED, '131047'], [$first->status, $first->reason]);

        $this->deliver($this->text('two', 'wamid.IN2'))->assertOk();
        $second = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->where('id', '>', $first->id)->sole();
        $this->assertSame(WhatsAppMessage::QUEUED, $second->status);

        // Sent again by the sweep a little later, once.
        $this->travel(30)->seconds();
        $this->artisan('agents:whatsapp')->assertSuccessful();
        $this->artisan('agents:whatsapp')->assertSuccessful();
        $second->refresh();
        $this->assertSame([WhatsAppMessage::SENT, 'wamid.LATER', 2], [$second->status, $second->wamid, $second->attempts]);
        $this->assertSame(3, $sends);
    }

    public function test_a_reply_cut_off_while_it_was_sent_is_never_sent_twice(): void
    {
        $this->fake([]);
        $number = $this->number();
        $thread = WhatsAppThread::query()->create(['whatsapp_number_id' => $number->id, 'wa_id' => self::PHONE, 'last_in_at' => now()]);
        $out = WhatsAppMessage::query()->create(['whatsapp_thread_id' => $thread->id, 'direction' => WhatsAppMessage::OUT, 'type' => 'text',
            'body' => 'Hello', 'sent_by' => WhatsAppReplies::AGENT, 'status' => WhatsAppMessage::QUEUED, 'claimed_at' => now()->subMinutes(5), 'attempts' => 1]);

        $this->artisan('agents:whatsapp')->assertSuccessful();

        $this->assertSame([WhatsAppMessage::FAILED, 'interrupted'], [$out->fresh()->status, $out->fresh()->reason]);
        $this->assertSame([], $this->graphRequests());
    }

    public function test_no_words_from_the_model_leave_the_messages_waiting_then_failed_after_three_tries(): void
    {
        Http::fake(['*:generateContent' => Http::response(['error' => ['code' => 500]], 500), 'graph.facebook.com/*' => Http::response(['success' => true])]);
        $number = $this->number();

        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();
        $in = WhatsAppMessage::query()->where('wamid', 'wamid.IN1')->sole();
        $this->assertSame([WhatsAppMessage::PENDING, 1], [$in->status, $in->attempts]);

        foreach ([2, 3] as $try) {
            $this->travel(30)->seconds();
            $this->artisan('agents:whatsapp')->assertSuccessful();
        }
        $this->assertSame([WhatsAppMessage::FAILED, 'no_answer', 3], [$in->fresh()->status, $in->fresh()->reason, $in->fresh()->attempts]);
        $this->assertSame(0, WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->count());
        $this->assertSame(0, (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars'), 'no answer, no credits');
    }

    public function test_an_answer_cut_off_by_a_stopped_server_waits_again_and_is_answered(): void
    {
        $this->fake([self::says('Hello!')]);
        $number = $this->number();
        $thread = WhatsAppThread::query()->create(['whatsapp_number_id' => $number->id, 'wa_id' => self::PHONE, 'last_in_at' => now()]);
        WhatsAppMessage::query()->create(['whatsapp_thread_id' => $thread->id, 'direction' => WhatsAppMessage::IN, 'wamid' => 'wamid.C1',
            'type' => 'text', 'body' => 'hello', 'status' => WhatsAppMessage::ANSWERING, 'claimed_at' => now(), 'attempts' => 1, 'sent_at' => now()]);
        $thread->forceFill(['last_in_at' => now()])->save();

        // Its server stopped mid-answer; four minutes later the sweep finds it.
        $this->travel(4)->minutes();
        $this->artisan('agents:whatsapp')->assertSuccessful();

        $this->assertSame(WhatsAppMessage::ANSWERED, WhatsAppMessage::query()->where('wamid', 'wamid.C1')->value('status'));
        $this->assertSame(WhatsAppMessage::SENT, WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->value('status'));
    }

    // ---- Conversations ------------------------------------------------------------------------

    public function test_a_quiet_conversation_is_closed_and_the_next_one_reads_the_earlier_messages(): void
    {
        $this->fake([self::says('Whitening is 900 SAR.'), self::says('Yes, still 900 SAR.')]);
        $this->number();

        $this->deliver($this->text('how much is whitening?', 'wamid.IN1'))->assertOk();
        $first = AgentConversation::query()->sole();

        $this->travel(AgentChats::idleMinutes() + 1)->minutes();
        app(AgentChats::class)->closeQuiet();
        $this->assertSame(AgentConversation::ENDED, $first->fresh()->status, 'closed like a website chat');

        $this->deliver($this->text('is it still that price?', 'wamid.IN2'))->assertOk();
        $this->assertSame(2, AgentConversation::query()->count());
        Http::assertSent(function (HttpRequest $r): bool {
            $first = (string) data_get($r->data(), 'contents.0.parts.0.text');

            return str_contains($r->url(), ':generateContent')
                && str_contains($first, 'A record of earlier WhatsApp messages')
                && str_contains($first, 'Customer: "how much is whitening?"')
                && str_contains($first, 'You: "Whitening is 900 SAR."')
                && data_get($r->data(), 'contents.2.parts.0.text') === 'is it still that price?';
        });
    }

    public function test_the_whatsapp_instructions_fit_whatsapp(): void
    {
        $agent = $this->liveAgent($this->owner());

        $told = AgentInstructions::build($agent, true, AgentInstructions::WHATSAPP);

        $this->assertStringContainsString('who write to its WhatsApp number', $told);
        $this->assertStringContainsString('you cannot see photos', $told);
        $this->assertStringContainsString('Their WhatsApp number is added by itself', $told);
        $this->assertStringContainsString('The customer writes first.', $told);
        $this->assertStringNotContainsString('has already read this greeting', $told);
        $this->assertStringNotContainsString('call button', $told);
        // The website's chat is told as before.
        $this->assertStringContainsString('in a written chat on its website', AgentInstructions::build($agent, true));
    }

    public function test_nothing_a_customer_wrote_and_no_number_reach_the_logs(): void
    {
        $lines = [];
        Log::listen(function ($event) use (&$lines): void {
            $lines[] = $event->message.' '.json_encode($event->context, JSON_UNESCAPED_UNICODE);
        });
        $this->fake([self::says('Hello!')], fn () => Http::response(['error' => ['code' => 131000, 'message' => 'Something went wrong with "secret words"']], 500));
        $this->number();

        $this->deliver($this->text('my secret question', 'wamid.IN1'))->assertOk();

        $this->assertNotSame([], $lines, 'the refusal is logged');
        foreach ($lines as $line) {
            $this->assertStringNotContainsString('secret', $line);
            $this->assertStringNotContainsString(self::PHONE, $line);
            $this->assertStringNotContainsString('Hello!', $line);
        }
    }

    // ---- Helpers -----------------------------------------------------------------------------

    public function test_a_customer_who_changes_their_number_or_id_keeps_their_chat(): void
    {
        $this->number();
        $this->fake([self::says('أهلًا بيك!'), self::says('تمام')]);
        $this->deliver($this->text('hi', 'wamid.A1'))->assertOk();
        $thread = WhatsAppThread::query()->sole();
        $newPhone = '966509999999';
        $newId = 'SA.99999999999999999999';

        // A new number: sent from the old one, with the new number and id, and the id they had.
        $this->deliver(['messages' => [[
            'from' => self::PHONE, 'id' => 'wamid.SYS1', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'system',
            'system' => ['body' => 'User Ahmed changed from '.self::PHONE.' to '.$newPhone, 'wa_id' => $newPhone, 'type' => 'user_changed_number',
                'user_id' => $newId, 'previous_user_id' => self::BSUID],
        ]]])->assertOk();
        $thread->refresh();
        $this->assertSame($newPhone, $thread->wa_id);
        $this->assertSame($newId, $thread->bsuid);

        // A new id alone: no number in it at all.
        $this->deliver(['messages' => [[
            'id' => 'wamid.SYS2', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'system',
            'system' => ['body' => 'User changed from '.$newId.' to SA.88888888888888888888', 'type' => 'user_changed_user_id',
                'user_id' => 'SA.88888888888888888888', 'previous_user_id' => $newId],
        ]]])->assertOk();
        $thread->refresh();
        $this->assertSame('SA.88888888888888888888', $thread->bsuid);
        $this->assertSame($newPhone, $thread->wa_id);

        // Their next message is the same chat, and neither notice was kept or answered as a message.
        $this->deliver($this->text('still there?', 'wamid.A2', null, $newPhone, 'SA.88888888888888888888'))->assertOk();
        $this->assertSame(1, WhatsAppThread::query()->count());
        $this->assertSame(['wamid.A1', 'wamid.A2'], WhatsAppMessage::query()->where('direction', WhatsAppMessage::IN)->orderBy('id')->pluck('wamid')->all());
        $this->assertSame(2, $this->modelCalls());
    }

    private function owner(bool $admin = true): User
    {
        $plan = Plan::factory()->create(['slug' => 'pro-'.uniqid(), 'price_cents' => 4500, 'voice_tier' => 'hd', 'monthly_chars' => 500000, 'allow_overage' => false,
            'agents_enabled' => true, 'agent_concurrent_calls' => 20]);
        $user = User::factory()->create();
        $user->forceFill(['is_admin' => $admin])->save();
        Subscription::create(['user_id' => $user->id, 'plan_id' => $plan->id, 'status' => 'active']);

        return $user;
    }

    private function liveAgent(User $owner): Agent
    {
        return Agent::create([
            'user_id' => $owner->id, 'name' => 'Sara', 'business_name' => 'Cairo Smiles', 'business_type' => 'healthcare',
            'jobs' => ['answer', 'leads'], 'language' => 'ar', 'dialect' => 'ar-EG', 'live_voice' => 'Achernar',
            'status' => Agent::LIVE, 'max_call_seconds' => 600, 'first_message' => 'أهلًا بيك',
        ]);
    }

    private function number(?User $owner = null): WhatsAppNumber
    {
        $owner ??= $this->owner();

        return WhatsAppNumber::query()->create([
            'user_id' => $owner->id, 'agent_id' => $this->liveAgent($owner)->id, 'phone_number_id' => self::PNID,
            'waba_id' => '102290129340398', 'display_phone_number' => '+1 555 000 1111', 'status' => WhatsAppNumber::ON,
        ])->load('agent');
    }

    /** A text message from the customer, as Meta sends it. */
    private function text(string $body, string $wamid, ?int $at = null, string $from = self::PHONE, ?string $bsuid = self::BSUID): array
    {
        return [
            'contacts' => [array_filter(['profile' => ['name' => 'Ahmed'], 'wa_id' => $from, 'user_id' => $bsuid])],
            'messages' => [array_filter(['from' => $from, 'from_user_id' => $bsuid, 'id' => $wamid, 'timestamp' => (string) ($at ?? now()->getTimestamp()), 'type' => 'text', 'text' => ['body' => $body]])],
        ];
    }

    private function payload(array $value, string $field = 'messages'): string
    {
        return (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '102290129340398', 'changes' => [[
            'field' => $field,
            'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '15550001111', 'phone_number_id' => self::PNID]] + $value,
        ]]]]]);
    }

    /** One delivery from Meta, signed as Meta signs it; its messages are answered once it has its reply. */
    private function deliver(array $value, string $field = 'messages'): TestResponse
    {
        $json = $this->payload($value, $field);

        return $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $json, self::SECRET),
        ], $json);
    }

    /**
     * The text model answers these, in order; Meta takes every reply (or answers as $graph says).
     *
     * @param  list<array<string, mixed>>  $answers
     */
    private function fake(array $answers, ?\Closure $graph = null): void
    {
        $sequence = new ResponseSequence([]);
        foreach ($answers as $answer) {
            $sequence->push($answer);
        }
        $sequence->dontFailWhenEmpty();
        $sent = 0;
        Http::fake([
            '*:generateContent' => $sequence,
            'graph.facebook.com/*' => $graph ?? function (HttpRequest $r) use (&$sent) {
                if (($r->data()['status'] ?? null) === 'read') {
                    return Http::response(['success' => true]);
                }
                $sent++;

                return Http::response(['messaging_product' => 'whatsapp', 'contacts' => [['input' => self::PHONE, 'wa_id' => self::PHONE]], 'messages' => [['id' => 'wamid.OUT'.$sent]]]);
            },
        ]);
    }

    /** @return list<HttpRequest> */
    private function graphRequests(): array
    {
        return Http::recorded(fn (HttpRequest $r): bool => str_contains($r->url(), 'graph.facebook.com'))->map(fn (array $pair) => $pair[0])->values()->all();
    }

    private function modelCalls(): int
    {
        return Http::recorded(fn (HttpRequest $r): bool => str_contains($r->url(), ':generateContent'))->count();
    }

    private static function says(string $text): array
    {
        return ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]]]], 'usageMetadata' => ['promptTokenCount' => 1200, 'candidatesTokenCount' => 30, 'thoughtsTokenCount' => 10]];
    }

    private static function calls(string $tool, array $args): array
    {
        return ['candidates' => [['content' => ['role' => 'model', 'parts' => [['functionCall' => ['name' => $tool, 'args' => $args]]]]]], 'usageMetadata' => ['promptTokenCount' => 1100, 'candidatesTokenCount' => 15]];
    }
}
