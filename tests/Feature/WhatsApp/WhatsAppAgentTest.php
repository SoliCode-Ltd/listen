<?php

namespace Tests\Feature\WhatsApp;

use App\Filament\Resources\AgentConversationResource;
use App\Filament\Resources\WhatsAppNumberResource;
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
use App\Services\WhatsApp\WhatsAppInbox;
use App\Services\WhatsApp\WhatsAppReplies;
use App\Support\Agents\AgentCost;
use App\Support\Agents\AgentInstructions;
use App\Support\Agents\AgentPurge;
use App\Support\CreditUsage;
use App\Support\WhatsApp\WhatsAppAccess;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An agent answering on WhatsApp: Meta's webhook (checked by its signature), the customer's
 * messages kept once and answered together by the number's agent through its written chat
 * (the same credits and records), the reply sent, and every switch that holds it back. Only an
 * admin's number and agent are answered until "Who can use it" says all members; even then a
 * number answers only with its owner's own agent (or, an admin's, one of Listen's).
 */
class WhatsAppAgentTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-app-secret';

    private const PNID = '106540352242922';

    private const PHONE = '966501234567';

    private const BSUID = 'SA.13491208655302741918';

    private const RATE = 50;

    /** Whether Meta takes messages again (queuedReply()). */
    private bool $metaUp = false;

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
        // A list where Meta sends text is refused like a wrong token, never an error.
        $this->get('/api/whatsapp/webhook?hub.mode[]=subscribe&hub.verify_token=verify-me&hub.challenge=1158201444')->assertForbidden();
        $this->get('/api/whatsapp/webhook?hub.mode=subscribe&hub.verify_token[]=verify-me&hub.challenge=1158201444')->assertForbidden();
        $this->get('/api/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge[]=1158201444')->assertForbidden();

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
        // With its + (Meta's advice), so Meta never puts the business number's country code in front.
        $this->assertSame(['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => '+'.self::PHONE, 'type' => 'text', 'text' => ['preview_url' => false, 'body' => 'أهلًا! التبييض بـ 900 ريال.']], $graph[1]->data());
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

    public function test_a_photo_meta_does_not_give_is_named_to_the_agent_and_a_reaction_or_sticker_is_never_answered(): void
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
        // Meta gave no file for it (WhatsAppMediaTest reads one): the agent is told so.
        Http::assertSent(fn (HttpRequest $r): bool => str_contains($r->url(), ':generateContent')
            && data_get($r->data(), 'contents.0.parts.0.text') === '(Note: the customer sent a photo, which could not be opened, with these words:) is this tooth ok?');
        $this->assertSame('failed', WhatsAppMessage::query()->where('wamid', 'wamid.P1')->sole()->media['read']);
        // Kept with what the customer sent, as the pages show it.
        $said = collect(AgentConversation::query()->sole()->transcript)->firstWhere('role', 'caller');
        $this->assertSame('[Photo] is this tooth ok?', $said['shown']);
        $this->assertStringStartsWith('(Note: the customer sent a photo', $said['text']);
    }

    public function test_a_long_message_is_cut_the_same_way_for_the_agent_and_the_pages(): void
    {
        $this->fake([self::says('Thanks! Could you write what you need?')]);
        $this->number();
        $caption = 'START '.str_repeat('the tooth hurts when I drink something cold ', 60).'THE END';

        $this->deliver(['contacts' => [['wa_id' => self::PHONE]], 'messages' => [
            ['from' => self::PHONE, 'id' => 'wamid.P1', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'image', 'image' => ['id' => '456', 'caption' => $caption]],
        ]])->assertOk();

        // Its start and its end, within what one message may hold, in both.
        $said = collect(AgentConversation::query()->sole()->transcript)->firstWhere('role', 'caller');
        foreach (['text' => '(Note: the customer sent a photo', 'shown' => '[Photo] START'] as $key => $start) {
            $this->assertStringStartsWith($start, $said[$key]);
            $this->assertStringContainsString(' … ', $said[$key]);
            $this->assertStringEndsWith('THE END', $said[$key]);
            $this->assertLessThanOrEqual(AgentChats::maxChars(), mb_strlen($said[$key]));
        }
    }

    public function test_a_message_that_cannot_be_shown_is_named_without_another_company(): void
    {
        $this->fake([self::says('Sorry, I could not open that. Could you write it?')]);
        $this->number();

        $this->deliver(['contacts' => [['wa_id' => self::PHONE]], 'messages' => [
            ['from' => self::PHONE, 'id' => 'wamid.U1', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'unsupported',
                'errors' => [['code' => 131051, 'title' => 'Message type unknown']]],
        ]])->assertOk();

        // The owner's agent page shows it too: it never names another company.
        $said = collect(AgentConversation::query()->sole()->transcript)->firstWhere('role', 'caller');
        $this->assertSame('[A message that cannot be shown]', $said['shown']);
        $this->assertStringNotContainsStringIgnoringCase('whatsapp', $said['shown']);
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

    // ---- Who is answered: only admins (or all members), every switch -------------------------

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

    public function test_only_the_word_members_opens_it_to_members_and_never_to_a_blocked_account(): void
    {
        $member = $this->owner(admin: false);
        $this->assertSame(WhatsAppAccess::ADMINS, WhatsAppAccess::audience(), 'only admins until it is changed');
        foreach (['', 'Members', 'all', '1'] as $value) {
            SiteSetting::set('whatsapp_audience', $value, WhatsAppAccess::GROUP);
            SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
            $this->assertSame(WhatsAppAccess::ADMINS, WhatsAppAccess::audience(), 'a setting of "'.$value.'" keeps it to admins');
            $this->assertFalse(WhatsAppAccess::allows($member));
        }

        $this->openToMembers();
        $this->assertTrue(WhatsAppAccess::allows($member));
        $member->forceFill(['is_blocked' => true])->save();
        $this->assertFalse(WhatsAppAccess::allows($member->fresh()));
    }

    public function test_with_all_members_a_members_own_number_answers_with_their_own_agent_on_their_credits(): void
    {
        $this->fake([self::says('Hello!')]);
        $this->openToMembers();
        $member = $this->owner(admin: false);
        $this->number($member);

        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();

        $this->assertSame(WhatsAppMessage::ANSWERED, WhatsAppMessage::query()->where('wamid', 'wamid.IN1')->value('status'));
        $this->assertSame(1, WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->count());
        $this->assertSame(self::RATE, (int) UsageCounter::query()->where('user_id', $member->id)->sum('total_chars'));
    }

    public function test_with_all_members_a_number_still_never_answers_with_another_accounts_agent(): void
    {
        $this->fake([self::says('Hello!')]);
        $this->openToMembers();
        $member = $this->owner(admin: false);
        $house = $this->liveAgent($this->owner());
        $house->forceFill(['settings' => ['house' => true]])->save();
        $number = $this->number($member);

        // Another member's agent on a member's number, and Listen's own on it: never.
        $number->forceFill(['agent_id' => $this->liveAgent($this->owner(admin: false))->id])->save();
        $this->deliver($this->text('one', 'wamid.IN1'))->assertOk();
        $number->forceFill(['agent_id' => $house->id])->save();
        $this->deliver($this->text('two', 'wamid.IN2'))->assertOk();
        // A member's agent on an admin's number: never.
        $number->forceFill(['user_id' => $this->owner()->id, 'agent_id' => $this->liveAgent($member)->id])->save();
        $this->deliver($this->text('three', 'wamid.IN3'))->assertOk();

        $this->assertSame(['access', 'access', 'access'], WhatsAppMessage::query()->orderBy('id')->pluck('reason')->all());
        $this->assertSame(0, $this->modelCalls());
        $this->assertSame(0, (int) UsageCounter::query()->sum('total_chars'), 'nobody\'s credits are touched');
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

    /** @return array<string, array{0: string, 1: string}> */
    public static function stopsMeanwhile(): array
    {
        return [
            'Stop all calls now' => ['calls_stopped', 'stopped'],
            'the agent paused by its owner' => ['paused', 'agent_off'],
            'the agent suspended by the team' => ['suspended', 'agent_off'],
            'the agent marked suspended, even while live' => ['suspended_live', 'agent_off'],
            'the agent deleted' => ['deleted', 'agent_off'],
        ];
    }

    #[DataProvider('stopsMeanwhile')]
    public function test_a_reply_that_waits_to_go_out_is_held_by_a_stop_switched_on_meanwhile(string $stop, string $reason): void
    {
        [$number, $out, $sends] = $this->queuedReply();
        $agent = $number->agent;
        $settings = (array) $agent->settings;
        match ($stop) {
            'calls_stopped' => SiteSetting::set('agents_calls_stopped', '1', 'agents'),
            'paused' => $agent->forceFill(['status' => Agent::PAUSED])->save(),
            // As the team's "Suspend" does (ViewAgent): paused, and marked suspended.
            'suspended' => $agent->forceFill(['status' => Agent::PAUSED, 'settings' => ['suspended' => ['reason' => 'test']] + $settings])->save(),
            'suspended_live' => $agent->forceFill(['settings' => ['suspended' => ['reason' => 'test']] + $settings])->save(),
            'deleted' => $agent->delete(),
        };
        SiteSetting::flushGroupCache('agents');
        $this->metaUp = true;

        $this->travel(30)->seconds();
        $this->artisan('agents:whatsapp')->assertSuccessful();

        $this->assertSame([WhatsAppMessage::FAILED, $reason], [$out->fresh()->status, $out->fresh()->reason]);
        $this->assertSame(1, $sends(), 'never sent after the stop');
        $this->assertSame(0, (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars'), 'its credits go back');
    }

    public function test_under_stop_all_calls_now_a_customer_who_writes_again_is_not_read_or_answered(): void
    {
        [$number, $out, $sends] = $this->queuedReply();
        SiteSetting::set('agents_calls_stopped', '1', 'agents');
        SiteSetting::flushGroupCache('agents');
        $this->metaUp = true;
        $before = count($this->graphRequests());

        $this->deliver($this->text('are you there?', 'wamid.IN2'))->assertOk();

        // No read mark, no typing dots, and the waiting reply is not sent either.
        $this->assertCount($before, $this->graphRequests());
        $this->assertSame([WhatsAppMessage::SKIPPED, 'stopped'], [WhatsAppMessage::query()->where('wamid', 'wamid.IN2')->value('status'), WhatsAppMessage::query()->where('wamid', 'wamid.IN2')->value('reason')]);
        $this->assertSame(1, $this->modelCalls());
        $this->assertSame('stopped', WhatsAppNumberResource::standing($number->fresh()));

        $this->travel(30)->seconds();
        $this->artisan('agents:whatsapp')->assertSuccessful();
        $this->assertSame([WhatsAppMessage::FAILED, 'stopped'], [$out->fresh()->status, $out->fresh()->reason]);
        $this->assertSame(1, $sends());
    }

    public function test_a_reply_that_waits_is_not_sent_while_a_run_answers_the_same_customer(): void
    {
        [, $out, $sends] = $this->queuedReply();
        $this->metaUp = true;
        $this->travel(30)->seconds();

        // A run holds this customer (it writes them a newer reply): the sweep leaves theirs to it.
        $lock = Cache::lock('whatsapp-thread:'.$out->whatsapp_thread_id, 150);
        $this->assertTrue($lock->get());
        $this->artisan('agents:whatsapp')->assertSuccessful();
        $this->assertSame([WhatsAppMessage::QUEUED, 1], [$out->fresh()->status, $sends()]);

        $lock->release();
        $this->artisan('agents:whatsapp')->assertSuccessful();
        $this->assertSame([WhatsAppMessage::SENT, 2], [$out->fresh()->status, $sends()]);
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

    public function test_what_the_business_sends_from_its_phone_is_known_to_the_agent_after(): void
    {
        $this->fake([self::says('Hello! How can I help?'), self::says('Yes, Sunday at 10.')]);
        $this->number();
        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();
        $thread = WhatsAppThread::query()->sole();

        $echo = fn (string $id, string $type, array $content): array => ['message_echoes' => [['from' => '15550001111', 'to' => self::PHONE,
            'to_user_id' => self::BSUID, 'id' => $id, 'timestamp' => (string) now()->getTimestamp(), 'type' => $type, $type => $content]]];
        $this->deliver($echo('wamid.E1', 'text', ['body' => 'Dr. Hany here: Sunday at 10 works.']), 'smb_message_echoes')->assertOk();
        $this->deliver($echo('wamid.E2', 'image', ['caption' => 'Our clinic on the map', 'mime_type' => 'image/jpeg']), 'smb_message_echoes')->assertOk();
        // Deleted from the phone a moment later: nothing more to tell the agent.
        $this->deliver($echo('wamid.E3', 'revoke', ['original_message_id' => 'wamid.E2']), 'smb_message_echoes')->assertOk();

        $this->assertTrue($thread->fresh()->isPaused());
        $this->assertSame(['Dr. Hany here: Sunday at 10 works.', '(a photo) Our clinic on the map'],
            collect(AgentConversation::query()->sole()->transcript)->where('by', WhatsAppReplies::PHONE)->pluck('text')->values()->all());

        // Let back in: the agent knows what the business wrote, as the team's words.
        app(WhatsAppReplies::class)->resume($thread->fresh());
        $this->deliver($this->text('so sunday is fine?', 'wamid.IN2'))->assertOk();
        $this->assertSame(2, $this->modelCalls());
        $said = (string) json_encode(data_get(Http::recorded(fn (HttpRequest $r): bool => str_contains($r->url(), ':generateContent'))->last()[0]->data(), 'contents'), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('someone from the team wrote to the customer themselves', $said);
        $this->assertStringContainsString('Dr. Hany here: Sunday at 10 works.', $said);
        $this->assertStringContainsString('(a photo) Our clinic on the map', $said);
        $this->assertSame(2, AgentChats::repliesIn(AgentConversation::query()->sole()), 'never a reply of the agent\'s, never charged');
    }

    /** The business's reply from its phone, as Meta sends a copy of it (smb_message_echoes). */
    private function echoFromPhone(string $id, string $body): array
    {
        return ['message_echoes' => [['from' => '15550001111', 'to' => self::PHONE, 'to_user_id' => self::BSUID, 'id' => $id,
            'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $body]]]];
    }

    /**
     * The owner's wish (17 Dec 2026): once the quiet time after the business's own reply is over,
     * what the customer wrote after it, and no one answered, is answered by the agent; it reads it
     * once, as the message it answers, with what the business wrote before it.
     */
    public function test_after_the_quiet_hour_the_agent_answers_what_the_customer_wrote_after_the_business(): void
    {
        SiteSetting::set('whatsapp_pause_hours', '1', WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
        $this->fake([self::says('Hello! How can I help?'), self::says('Sunday at 10 is booked, and a cleaning is 200 pounds.')]);
        $this->number();
        $replies = app(WhatsAppReplies::class);

        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();
        $thread = WhatsAppThread::query()->sole();
        $this->deliver($this->echoFromPhone('wamid.E1', 'Dr. Hany here: Sunday at 10 works.'), 'smb_message_echoes')->assertOk();
        $this->assertTrue($thread->fresh()->isPaused());
        $this->assertEqualsWithDelta(now()->addHour()->getTimestamp(), $thread->fresh()->paused_until->getTimestamp(), 5);

        // The customer writes during the hour: left to the business, and kept as a note.
        $this->deliver($this->text('great, and how much is a cleaning?', 'wamid.IN2'))->assertOk();
        $this->assertSame('paused', WhatsAppMessage::query()->where('wamid', 'wamid.IN2')->value('reason'));
        $this->assertSame(1, $this->modelCalls());

        // Still within the hour: nothing yet.
        $this->travel(50)->minutes();
        $replies->sweep();
        $this->assertSame(1, $this->modelCalls());

        // The hour is over: the agent answers it, once.
        $this->travel(11)->minutes();
        $done = $replies->sweep();
        $this->assertSame(1, $done['picked_up']);
        $this->assertSame(2, $this->modelCalls());
        $in = WhatsAppMessage::query()->where('wamid', 'wamid.IN2')->sole();
        $this->assertSame(WhatsAppMessage::ANSWERED, $in->status);
        $this->assertNull($thread->fresh()->paused_until);
        $said = (string) json_encode(data_get(Http::recorded(fn (HttpRequest $r): bool => str_contains($r->url(), ':generateContent'))->last()[0]->data(), 'contents'), JSON_UNESCAPED_UNICODE);
        $this->assertSame(1, substr_count($said, 'great, and how much is a cleaning?'), 'read once, as the message it answers');
        $this->assertStringContainsString('Dr. Hany here: Sunday at 10 works.', $said);
        // The team's message, then the customer's as a turn of its own: what the team answered is not answered again.
        $contents = (array) data_get(Http::recorded(fn (HttpRequest $r): bool => str_contains($r->url(), ':generateContent'))->last()[0]->data(), 'contents');
        $lastTurn = $contents[count($contents) - 1];
        $this->assertSame('user', $lastTurn['role']);
        $this->assertSame('great, and how much is a cleaning?', $lastTurn['parts'][0]['text']);
        $this->assertSame(['role' => 'model', 'parts' => [['text' => '(Noted.)']]], $contents[count($contents) - 2]);
        $this->assertStringContainsString('What the team answered is answered: never answer it again.', (string) $contents[count($contents) - 3]['parts'][0]['text']);
        $transcript = AgentConversation::query()->sole()->transcript;
        $asked = collect($transcript)->where('text', 'great, and how much is a cleaning?')->values();
        $this->assertCount(1, $asked);
        $this->assertArrayNotHasKey('noted', $asked[0]);
        $this->assertSame('Sunday at 10 is booked, and a cleaning is 200 pounds.', collect($transcript)->last()['text']);
        $sent = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->where('sent_by', WhatsAppReplies::AGENT)->orderByDesc('id')->first();
        $this->assertSame('Sunday at 10 is booked, and a cleaning is 200 pounds.', $sent->body);

        // Nothing more the next minute.
        $this->travel(1)->minutes();
        $this->assertSame(0, $replies->sweep()['picked_up']);
        $this->assertSame(2, $this->modelCalls());
    }

    public function test_several_messages_written_in_the_quiet_hour_get_one_answer_and_every_note_is_taken_back(): void
    {
        SiteSetting::set('whatsapp_pause_hours', '1', WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
        $this->fake([self::says('Hello!'), self::says('Sunday at 10 is yours, a cleaning is 200 pounds, and we take cards.')]);
        $this->number();
        $replies = app(WhatsAppReplies::class);
        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();
        $this->deliver($this->echoFromPhone('wamid.E1', 'Dr. Hany here: Sunday works.'), 'smb_message_echoes')->assertOk();
        foreach (['great', 'how much is a cleaning?', 'do you take cards?'] as $i => $words) {
            $this->travel(2)->minutes();
            $this->deliver($this->text($words, 'wamid.W'.$i))->assertOk();
        }
        $this->assertSame(3, collect(AgentConversation::query()->sole()->transcript)->where('noted', true)->where('role', 'caller')->count());

        $this->travel(61)->minutes();
        $this->assertSame(3, $replies->sweep()['picked_up']);

        $this->assertSame(2, $this->modelCalls());
        $this->assertSame(3, WhatsAppMessage::query()->whereIn('wamid', ['wamid.W0', 'wamid.W1', 'wamid.W2'])->where('status', WhatsAppMessage::ANSWERED)->count());
        $this->assertSame(2, WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->where('sent_by', WhatsAppReplies::AGENT)->count());
        $transcript = collect(AgentConversation::query()->sole()->transcript);
        $this->assertSame(0, $transcript->where('noted', true)->where('role', 'caller')->count());
        $said = (string) json_encode(data_get(Http::recorded(fn (HttpRequest $r): bool => str_contains($r->url(), ':generateContent'))->last()[0]->data(), 'contents'), JSON_UNESCAPED_UNICODE);
        foreach (['great', 'how much is a cleaning?', 'do you take cards?'] as $words) {
            $this->assertSame(1, substr_count($said, $words), $words);
        }
    }

    public function test_a_quiet_time_the_admin_chose_is_not_picked_up_after(): void
    {
        $this->fake([self::says('Hello!'), self::says('Never.')]);
        $this->number();
        $replies = app(WhatsAppReplies::class);
        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();
        $thread = WhatsAppThread::query()->sole();
        $replies->pause($thread, WhatsAppReplies::QUIET, 1, true);
        $this->deliver($this->text('are you there?', 'wamid.IN2'))->assertOk();
        $this->assertSame('paused', WhatsAppMessage::query()->where('wamid', 'wamid.IN2')->value('reason'));

        $this->travel(61)->minutes();
        $this->assertSame(0, $replies->sweep()['picked_up']);
        $this->assertSame(1, $this->modelCalls());
        $this->assertSame('paused', WhatsAppMessage::query()->where('wamid', 'wamid.IN2')->value('reason'));
        // What they write next is answered as always.
        $this->fake([self::says('Yes, I am here.')]);
        $this->deliver($this->text('hello?', 'wamid.IN3'))->assertOk();
        $this->assertSame(WhatsAppMessage::ANSWERED, WhatsAppMessage::query()->where('wamid', 'wamid.IN3')->value('status'));
    }

    public function test_thanks_or_an_emoji_in_the_quiet_hour_is_not_answered_an_hour_later(): void
    {
        SiteSetting::set('whatsapp_pause_hours', '1', WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
        $this->fake([self::says('Hello!'), self::says('Never.')]);
        $this->number();
        $this->deliver($this->text('is my plan on?', 'wamid.IN1'))->assertOk();
        $this->deliver($this->echoFromPhone('wamid.E1', 'Hi, Ahmed here: your plan is now active, enjoy!'), 'smb_message_echoes')->assertOk();
        $this->deliver($this->text('ok great, thank you!', 'wamid.IN2'))->assertOk();
        $this->deliver($this->text('👍', 'wamid.IN3'))->assertOk();
        $this->travel(61)->minutes();
        $this->assertSame(0, app(WhatsAppReplies::class)->sweep()['picked_up']);
        $this->assertSame(1, $this->modelCalls());
    }

    public function test_a_chat_that_starts_again_keeps_the_customers_language_from_the_earlier_messages(): void
    {
        $this->fake([self::says('Whitening is 900 SAR.'), self::says('You are welcome!')]);
        $this->number();
        $this->deliver($this->text('how much is whitening please?', 'wamid.IN1'))->assertOk();
        $this->travel(AgentChats::idleMinutes() + 1)->minutes();
        app(AgentChats::class)->closeQuiet();
        $this->deliver($this->text('ok', 'wamid.IN2'))->assertOk();
        $this->assertSame(2, AgentConversation::query()->count());
        // "ok" tells nothing; the earlier messages do: the Arabic agent is told the customer writes in English.
        $last = Http::recorded(fn (HttpRequest $r): bool => str_contains($r->url(), ':generateContent'))->last()[0]->data();
        $parts = array_column((array) end($last['contents'])['parts'], 'text');
        $this->assertStringStartsWith("(Note, not the customer's words: the customer writes in English", (string) end($parts));
    }

    public function test_a_quiet_hour_that_ended_long_before_is_not_picked_up(): void
    {
        SiteSetting::set('whatsapp_pause_hours', '1', WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
        $this->fake([self::says('Hello!'), self::says('Never.')]);
        $this->number();
        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();
        $this->deliver($this->echoFromPhone('wamid.E1', 'Dr. Hany here.'), 'smb_message_echoes')->assertOk();
        $this->deliver($this->text('thanks, bye', 'wamid.IN2'))->assertOk();
        // As on the first run after a deploy, or after the scheduler was down: the hour ended 20 minutes ago.
        $this->travel(80)->minutes();
        $this->assertSame(0, app(WhatsAppReplies::class)->sweep()['picked_up']);
        $this->assertSame('paused', WhatsAppMessage::query()->where('wamid', 'wamid.IN2')->value('reason'));
        $this->assertSame(1, $this->modelCalls());
    }

    public function test_a_quiet_time_with_no_reply_of_the_business_behind_it_is_not_picked_up(): void
    {
        // As the admin's "Keep the agent quiet" was stored before it was marked QUIET.
        $this->fake([self::says('Hello!'), self::says('Never.')]);
        $this->number();
        $replies = app(WhatsAppReplies::class);
        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();
        $replies->pause(WhatsAppThread::query()->sole(), WhatsAppReplies::OWNER, 1, true);
        $this->deliver($this->text('are you there?', 'wamid.IN2'))->assertOk();
        $this->travel(61)->minutes();
        $this->assertSame(0, $replies->sweep()['picked_up']);
        $this->assertSame('paused', WhatsAppMessage::query()->where('wamid', 'wamid.IN2')->value('reason'));
    }

    public function test_when_the_agent_may_not_answer_at_pick_up_the_messages_and_their_notes_stay(): void
    {
        SiteSetting::set('whatsapp_pause_hours', '1', WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
        $this->fake([self::says('Hello!'), self::says('Your order 4471 arrives tomorrow.')]);
        $this->number();
        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();
        $this->deliver($this->echoFromPhone('wamid.E1', 'What is your order number?'), 'smb_message_echoes')->assertOk();
        $this->travel(55)->minutes();
        $this->deliver($this->text('my order number is 4471, when does it arrive?', 'wamid.IN2'))->assertOk();
        // Listen's stop for WhatsApp is on when the hour ends.
        SiteSetting::set('whatsapp_stopped', '1', WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
        $this->travel(6)->minutes();
        $this->assertSame(0, app(WhatsAppReplies::class)->sweep()['picked_up']);
        $this->assertSame('paused', WhatsAppMessage::query()->where('wamid', 'wamid.IN2')->value('reason'));
        $this->assertSame(1, collect(AgentConversation::query()->sole()->transcript)->where('noted', true)->where('role', 'caller')->count());
    }

    public function test_listens_own_line_after_a_payment_does_not_keep_a_note_from_being_taken_back(): void
    {
        SiteSetting::set('whatsapp_pause_hours', '1', WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
        $this->fake([self::says('Hello!'), self::says('Yes, your plan is on.')]);
        $this->number();
        $replies = app(WhatsAppReplies::class);
        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();
        $thread = WhatsAppThread::query()->sole();
        $this->deliver($this->echoFromPhone('wamid.E1', 'Here is how to pay.'), 'smb_message_echoes')->assertOk();
        $this->deliver($this->text('I paid, is my plan on?', 'wamid.IN2'))->assertOk();
        // Listen's own line once the payment went through (PayLinks::afterClaim).
        $line = WhatsAppMessage::query()->create(['whatsapp_thread_id' => $thread->id, 'direction' => WhatsAppMessage::OUT, 'type' => 'text',
            'body' => 'Payment received.', 'status' => WhatsAppMessage::SENT, 'sent_by' => WhatsAppReplies::LISTEN, 'wamid' => 'wamid.L1', 'sent_at' => now()]);
        $replies->businessWrote($thread, $line);

        $this->travel(61)->minutes();
        $this->assertSame(1, $replies->sweep()['picked_up']);
        $said = (string) json_encode(data_get(Http::recorded(fn (HttpRequest $r): bool => str_contains($r->url(), ':generateContent'))->last()[0]->data(), 'contents'), JSON_UNESCAPED_UNICODE);
        $this->assertSame(1, substr_count($said, 'I paid, is my plan on?'));
    }

    public function test_nothing_is_picked_up_that_the_business_answered_or_let_go_or_that_is_too_old(): void
    {
        SiteSetting::set('whatsapp_pause_hours', '1', WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
        $this->fake([self::says('Hello!'), self::says('Anything else?')]);
        $this->number();
        $replies = app(WhatsAppReplies::class);
        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();
        $thread = WhatsAppThread::query()->sole();

        // The business answered the customer's message itself: nothing left to answer.
        $this->deliver($this->echoFromPhone('wamid.E1', 'Dr. Hany here.'), 'smb_message_echoes')->assertOk();
        $this->deliver($this->text('ok thanks', 'wamid.IN2'))->assertOk();
        $this->travel(10)->minutes();
        $this->deliver($this->echoFromPhone('wamid.E2', 'You are welcome!'), 'smb_message_echoes')->assertOk();
        $this->travel(61)->minutes();
        $this->assertSame(0, $replies->sweep()['picked_up']);
        $this->assertSame('paused', WhatsAppMessage::query()->where('wamid', 'wamid.IN2')->value('reason'));
        $this->assertSame(1, $this->modelCalls());

        // Let back in by the business itself: only what comes next, as its button says.
        $this->deliver($this->echoFromPhone('wamid.E3', 'One more thing.'), 'smb_message_echoes')->assertOk();
        $this->deliver($this->text('what is it?', 'wamid.IN3'))->assertOk();
        $replies->resume($thread->fresh());
        $this->travel(61)->minutes();
        $this->assertSame(0, $replies->sweep()['picked_up']);
        $this->assertSame('paused', WhatsAppMessage::query()->where('wamid', 'wamid.IN3')->value('reason'));

        // A pause that ended long ago is never looked at again.
        $this->deliver($this->echoFromPhone('wamid.E4', 'Hello again.'), 'smb_message_echoes')->assertOk();
        $this->deliver($this->text('hi', 'wamid.IN4'))->assertOk();
        $this->travel(25)->hours();
        $this->assertSame(0, $replies->sweep()['picked_up']);
        $this->assertSame(1, $this->modelCalls());
    }

    // ---- Where a reply stands, and when Meta cannot take it ----------------------------------

    public function test_a_replys_status_only_moves_forward_and_a_failure_keeps_metas_code(): void
    {
        $this->fake([self::says('Hello!'), self::says('Hello again!')]);
        $number = $this->number();
        $used = fn (): int => (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars');
        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();

        $status = fn (string $id, string $state, array $extra = []): array => ['statuses' => [['id' => $id, 'status' => $state, 'timestamp' => (string) now()->getTimestamp(), 'recipient_id' => self::PHONE] + $extra]];
        $failed = ['errors' => [['code' => 131026, 'title' => 'Message undeliverable', 'message' => 'some words']]];
        $this->deliver($status('wamid.OUT1', 'read'))->assertOk();
        $this->deliver($status('wamid.OUT1', 'delivered'))->assertOk();
        $this->assertSame(WhatsAppMessage::READ, WhatsAppMessage::query()->where('wamid', 'wamid.OUT1')->value('status'));

        // It reached the customer: a failure after that changes nothing, and it stays charged.
        $this->deliver($status('wamid.OUT1', 'failed', $failed))->assertOk();
        $this->assertSame(WhatsAppMessage::READ, WhatsAppMessage::query()->where('wamid', 'wamid.OUT1')->value('status'));
        $this->assertSame(self::RATE, $used());

        // One that never reached them keeps Meta's code (never its words), and nothing moves it on.
        $this->deliver($this->text('hello?', 'wamid.IN2'))->assertOk();
        $this->deliver($status('wamid.OUT2', 'failed', $failed))->assertOk();
        $this->deliver($status('wamid.OUT2', 'delivered'))->assertOk();
        $out = WhatsAppMessage::query()->where('wamid', 'wamid.OUT2')->sole();
        $this->assertSame([WhatsAppMessage::FAILED, '131026'], [$out->status, $out->reason]);
        $this->assertSame(self::RATE, $used());
    }

    public function test_a_reply_meta_could_not_take_goes_out_before_the_next_one(): void
    {
        $sends = [];
        $this->fake([self::says('First.'), self::says('Second.')], function (HttpRequest $r) use (&$sends) {
            if (($r->data()['status'] ?? null) === 'read') {
                return Http::response(['success' => true]);
            }
            $sends[] = (string) data_get($r->data(), 'text.body');

            return count($sends) === 1
                ? Http::response(['error' => ['code' => 131016, 'message' => 'Service unavailable']], 503)
                : Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT'.count($sends)]]]);
        });
        $this->number();

        $this->deliver($this->text('first question', 'wamid.IN1'))->assertOk();
        $this->assertSame(WhatsAppMessage::QUEUED, WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->value('status'));

        // The customer writes again before the sweep: the reply that waits goes first.
        $this->deliver($this->text('second question', 'wamid.IN2'))->assertOk();
        $this->assertSame(['First.', 'First.', 'Second.'], $sends);
        $this->assertSame([WhatsAppMessage::SENT, WhatsAppMessage::SENT],
            WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->orderBy('id')->pluck('status')->all());
        // The agent wrote the second knowing the first had gone out.
        $said = (string) json_encode(data_get(Http::recorded(fn (HttpRequest $r): bool => str_contains($r->url(), ':generateContent'))->last()[0]->data(), 'contents'), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('First.', $said);
    }

    public function test_a_reply_meta_still_cannot_take_is_never_sent_after_a_newer_one(): void
    {
        $sends = [];
        $this->fake([self::says('First.'), self::says('Second.')], function (HttpRequest $r) use (&$sends) {
            if (($r->data()['status'] ?? null) === 'read') {
                return Http::response(['success' => true]);
            }
            $sends[] = (string) data_get($r->data(), 'text.body');

            return count($sends) <= 2
                ? Http::response(['error' => ['code' => 131016, 'message' => 'Service unavailable']], 503)
                : Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT'.count($sends)]]]);
        });
        $number = $this->number();
        $used = fn (): int => (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars');

        $this->deliver($this->text('first question', 'wamid.IN1'))->assertOk();
        $this->deliver($this->text('second question', 'wamid.IN2'))->assertOk();

        // Still not taken: the newer reply answers both questions, and the first is left, not
        // charged, and never read by the agent as said.
        $out = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->orderBy('id')->get();
        $this->assertSame([[WhatsAppMessage::FAILED, 'superseded'], [WhatsAppMessage::SENT, null]],
            $out->map(fn (WhatsAppMessage $m): array => [$m->status, $m->reason])->all());
        $this->assertSame(['First.', 'First.', 'Second.'], $sends);
        $said = (string) json_encode(data_get(Http::recorded(fn (HttpRequest $r): bool => str_contains($r->url(), ':generateContent'))->last()[0]->data(), 'contents'), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('First.', $said);
        $this->assertStringContainsString('first question', $said);
        $this->assertSame(self::RATE, $used());
        $this->assertSame(1, (int) AgentConversation::query()->sole()->usage['unsent']);

        // Never sent later either.
        $this->travel(30)->seconds();
        $this->artisan('agents:whatsapp')->assertSuccessful();
        $this->assertCount(3, $sends);
    }

    public function test_a_reply_put_back_to_wait_after_a_newer_one_went_out_is_never_sent(): void
    {
        $sends = [];
        $this->fake([self::says('First.'), self::says('Second.')], function (HttpRequest $r) use (&$sends) {
            if (($r->data()['status'] ?? null) === 'read') {
                return Http::response(['success' => true]);
            }
            $sends[] = (string) data_get($r->data(), 'text.body');

            return count($sends) === 1
                ? Http::response(['error' => ['code' => 131016, 'message' => 'Service unavailable']], 503)
                : Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT'.count($sends)]]]);
        });
        $number = $this->number();

        $this->deliver($this->text('first question', 'wamid.IN1'))->assertOk();
        $first = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole();
        // The sweep is sending it again just as the customer writes: the new run leaves it alone...
        $first->forceFill(['claimed_at' => now()])->save();
        $this->deliver($this->text('second question', 'wamid.IN2'))->assertOk();
        // ...and Meta could not take it then either, so it waits again, behind the newer reply.
        $first->forceFill(['claimed_at' => null])->save();

        $this->travel(30)->seconds();
        $this->artisan('agents:whatsapp')->assertSuccessful();

        $this->assertSame([WhatsAppMessage::FAILED, 'superseded'], [$first->fresh()->status, $first->fresh()->reason]);
        $this->assertSame(['First.', 'Second.'], $sends);
        $this->assertSame(self::RATE, (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars'));
    }

    public function test_an_older_message_meta_delivers_late_never_moves_the_24_hours_back(): void
    {
        $this->fake([self::says('Hello!'), self::says('Hello again!')]);
        $this->number();

        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();
        $latest = WhatsAppThread::query()->sole()->last_in_at;
        $this->deliver($this->text('an older one', 'wamid.IN0', now()->subHours(3)->getTimestamp()))->assertOk();

        $this->assertSame($latest->getTimestamp(), WhatsAppThread::query()->sole()->last_in_at->getTimestamp());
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

    public function test_a_reply_meta_took_without_giving_its_id_is_sent_once(): void
    {
        $sends = 0;
        $this->fake([self::says('First.'), self::says('Second.')], function (HttpRequest $r) use (&$sends) {
            if (($r->data()['status'] ?? null) === 'read') {
                return Http::response(['success' => true]);
            }
            $sends++;

            return Http::response(['messaging_product' => 'whatsapp']);
        });
        $this->number();

        $this->deliver($this->text('one', 'wamid.IN1'))->assertOk();
        $this->deliver($this->text('two', 'wamid.IN2'))->assertOk();
        $this->travel(30)->seconds();
        $this->artisan('agents:whatsapp')->assertSuccessful();

        $out = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->orderBy('id')->get();
        $this->assertSame([[WhatsAppMessage::SENT, null], [WhatsAppMessage::SENT, null]], $out->map(fn (WhatsAppMessage $m): array => [$m->status, $m->wamid])->all());
        $this->assertSame(2, $sends, 'taken by Meta: never sent again');
    }

    public function test_a_reply_metas_gateway_gave_up_on_is_not_sent_again_and_stays_charged(): void
    {
        $sends = 0;
        $this->fake([self::says('First.'), self::says('Second.'), self::says('Third.')], function (HttpRequest $r) use (&$sends) {
            if (($r->data()['status'] ?? null) === 'read') {
                return Http::response(['success' => true]);
            }
            $sends++;

            return match ($sends) {
                1 => Http::response('<html>Gateway Timeout</html>', 504),
                2 => Http::response('<html>Bad Gateway</html>', 502),
                3 => Http::response('<html>Service Unavailable</html>', 503),
                default => Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT'.$sends]]]),
            };
        });
        $number = $this->number();

        foreach (['one', 'two', 'three'] as $i => $words) {
            $this->deliver($this->text($words, 'wamid.IN'.($i + 1)))->assertOk();
        }
        $this->travel(30)->seconds();
        $this->artisan('agents:whatsapp')->assertSuccessful();
        $this->artisan('agents:whatsapp')->assertSuccessful();

        // 504 and 502: it may have reached the customer, so it is never sent again and stays
        // charged. 503: Meta did not take it, so it is sent again.
        $out = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->orderBy('id')->get();
        $this->assertSame([[WhatsAppMessage::FAILED, 'http_504'], [WhatsAppMessage::FAILED, 'http_502'], [WhatsAppMessage::SENT, null]],
            $out->map(fn (WhatsAppMessage $m): array => [$m->status, $m->reason])->all());
        $this->assertSame(4, $sends);
        $this->assertSame(3 * self::RATE, (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars'));
    }

    public function test_a_numbers_own_token_that_cannot_be_read_gives_way_to_the_sites(): void
    {
        $this->fake([self::says('Hello!')]);
        $number = $this->number();
        // Kept under another app key: it cannot be read here.
        DB::table('whatsapp_numbers')->where('id', $number->id)
            ->update(['token' => (new Encrypter(str_repeat('k', 32), 'aes-256-cbc'))->encryptString('an-old-token')]);

        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();

        $send = collect($this->graphRequests())->first(fn (HttpRequest $r): bool => ($r->data()['type'] ?? null) === 'text');
        $this->assertNotNull($send);
        $this->assertTrue($send->hasHeader('Authorization', 'Bearer site-token'));
        $this->assertSame(WhatsAppMessage::SENT, WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->value('status'));
    }

    // ---- A reply that never reaches the customer ---------------------------------------------

    public function test_a_reply_that_never_reaches_the_customer_is_not_charged_or_read_as_said(): void
    {
        $sends = 0;
        $this->fake([self::says('First answer.'), self::says('Second answer.'), self::says('Third answer.')], function (HttpRequest $r) use (&$sends) {
            if (($r->data()['status'] ?? null) === 'read') {
                return Http::response(['success' => true]);
            }
            $sends++;

            return match ($sends) {
                1 => Http::response(['error' => ['code' => 131047, 'message' => 'Re-engagement message']], 400),
                // Sent with no answer in time: it may have arrived.
                2 => Http::failedConnection('cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received')($r),
                default => Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT'.$sends]]]),
            };
        });
        $number = $this->number();
        $used = fn (): int => (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars');
        $conversation = fn (): AgentConversation => AgentConversation::query()->sole();

        // Refused by Meta: not charged.
        $this->deliver($this->text('one', 'wamid.IN1'))->assertOk();
        $this->assertSame([0, 0], [$conversation()->credits, $used()]);
        $first = collect($conversation()->transcript)->firstWhere('re');
        $this->assertSame([true, 0], [$first['unsent'], $first['credits']]);

        // No answer from Meta in time: it may have reached the customer, so it stays charged.
        $this->deliver($this->text('two', 'wamid.IN2'))->assertOk();
        $this->assertSame('timeout', WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->orderByDesc('id')->value('reason'));
        $this->assertSame([self::RATE, self::RATE], [$conversation()->credits, $used()]);

        // Sent, then reported undelivered by Meta: given back, once however often Meta says so.
        $this->deliver($this->text('three', 'wamid.IN3'))->assertOk();
        $this->assertSame([2 * self::RATE, 2 * self::RATE], [$conversation()->credits, $used()]);
        $failed = ['statuses' => [['id' => 'wamid.OUT3', 'status' => 'failed', 'timestamp' => (string) now()->getTimestamp(), 'recipient_id' => self::PHONE,
            'errors' => [['code' => 131026, 'title' => 'Message undeliverable']]]]];
        $this->deliver($failed)->assertOk();
        $this->deliver($failed)->assertOk();
        $this->assertSame([self::RATE, self::RATE], [$conversation()->credits, $used()]);

        // The agent read the second answer as said (it may have arrived), never the first.
        $third = Http::recorded(fn (HttpRequest $r): bool => str_contains($r->url(), ':generateContent'))->last()[0];
        $said = (string) json_encode(data_get($third->data(), 'contents'), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Second answer.', $said);
        $this->assertStringNotContainsString('First answer.', $said);
        $this->assertStringContainsString('one', $said);

        // Closed: what it settles is the reply that may have arrived, and nothing more goes back.
        app(AgentChats::class)->close($conversation());
        $this->assertSame(AgentConversation::ENDED, $conversation()->status);
        $this->assertSame([self::RATE, self::RATE], [$conversation()->credits, $used()]);

        // The member's usage page counts that one reply, the one charged.
        $chat = collect(CreditUsage::for(User::query()->findOrFail($number->user_id))['items'])->firstWhere('kind', 'chat');
        $this->assertSame([1, self::RATE], [$chat['replies'], $chat['credits']]);
    }

    public function test_a_reply_that_never_arrived_gives_its_credits_back_where_they_came_from(): void
    {
        $this->fake([self::says('Hello!')]);
        $number = $this->number();
        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();
        $conversation = AgentConversation::query()->sole();
        $month = UsageCounter::query()->where('user_id', $number->user_id)->sole();
        $this->assertSame(self::RATE, (int) $month->total_chars);
        $turn = collect($conversation->transcript)->firstWhere('re');
        $this->assertSame([$month->period_ym, false], [$turn['period'], $turn['pack']]);

        // A later reply's credits came from a pack: this one's still go back to the month.
        $conversation->forceFill(['reservation' => ['period' => '2020-01', 'billed_to_pack' => true] + $conversation->reservation])->save();
        $this->deliver(['statuses' => [['id' => 'wamid.OUT1', 'status' => 'failed', 'timestamp' => (string) now()->getTimestamp(), 'recipient_id' => self::PHONE,
            'errors' => [['code' => 131026, 'title' => 'Message undeliverable']]]]])->assertOk();

        $this->assertSame(0, (int) $month->fresh()->total_chars);
        $this->assertSame(0, (int) $conversation->fresh()->credits);
    }

    public function test_a_reply_that_fails_after_its_quiet_conversation_closed_gives_its_credits_back_once(): void
    {
        $this->fake([self::says('Hello!')]);
        $number = $this->number();
        $used = fn (): int => (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars');
        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();
        $conversation = AgentConversation::query()->sole();

        $this->travel(AgentChats::idleMinutes() + 1)->minutes();
        $this->assertSame(1, app(AgentChats::class)->closeQuiet());
        $this->assertSame('All of it used by its replies', AgentConversationResource::chatBackLine($conversation->fresh()));

        // Meta reports after the close that the reply never arrived.
        $this->deliver(['statuses' => [['id' => 'wamid.OUT1', 'status' => 'failed', 'timestamp' => (string) now()->getTimestamp(), 'recipient_id' => self::PHONE,
            'errors' => [['code' => 131026, 'title' => 'Message undeliverable']]]]])->assertOk();

        $after = $conversation->fresh();
        $this->assertSame([0, 0, 0], [$used(), (int) $after->credits, (int) $after->reservation['credits']]);
        $this->assertSame('50 given back: 1 reply not delivered', AgentConversationResource::chatBackLine($after));
        // Taken from the plan, less what went back, is what it was charged: 50 − 50 = 0.
        $this->assertSame(self::RATE, AgentConversationResource::chatTaken($after));
    }

    public function test_a_reply_that_closes_its_conversation_for_cost_and_is_refused_gives_back_only_its_own_credits(): void
    {
        $texts = 0;
        $this->fake([self::says('One.'), self::says('Two.'), self::says('Three.'), self::says('Four.')], function (HttpRequest $r) use (&$texts) {
            if (($r->data()['status'] ?? null) === 'read') {
                return Http::response(['success' => true]);
            }
            $texts++;

            return $texts === 4
                ? Http::response(['error' => ['message' => '(#131026) Message Undeliverable.', 'type' => 'OAuthException', 'code' => 131026]], 400)
                : Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT'.$texts]]]);
        });
        $number = $this->number();
        $used = fn (): int => (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars');
        foreach (['one', 'two', 'three'] as $i => $words) {
            $this->deliver($this->text($words, 'wamid.IN'.($i + 1)))->assertOk();
        }
        $conversation = AgentConversation::query()->sole();
        $this->assertSame([3 * self::RATE, AgentChats::OPEN], [$used(), $conversation->status]);
        $this->assertNotNull(AgentCost::dollarsPerCredit(), 'the cost check can close it');

        // The text model costs far more from now on: the fourth reply costs more than the chat
        // earns, so it closes the conversation, and Meta refuses that very reply.
        config(['listen.agents.chat_price_per_million' => ['in' => 100000.0, 'out' => 100000.0]]);
        $this->deliver($this->text('four', 'wamid.IN4'))->assertOk();

        $after = $conversation->fresh();
        $last = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->orderByDesc('id')->first();
        $this->assertSame(['cost', true, WhatsAppMessage::FAILED, '131026'], [$after->end_reason, $after->settled_at !== null, $last->status, $last->reason]);
        // Four taken, the refused one's given back once: nothing more at the close.
        $this->assertSame([3 * self::RATE, 3 * self::RATE, 3 * self::RATE], [$used(), (int) $after->credits, (int) $after->reservation['credits']]);
        $this->assertSame('50 given back: 1 reply not delivered', AgentConversationResource::chatBackLine($after));
        $this->assertSame(4 * self::RATE, AgentConversationResource::chatTaken($after));
    }

    public function test_a_run_held_up_while_another_took_the_same_messages_sends_one_reply_charged_once(): void
    {
        $calls = 0;
        Http::fake([
            '*:generateContent' => function () use (&$calls) {
                if (++$calls === 1) {
                    // Held up so long that the sweep freed its message and another run took it.
                    WhatsAppMessage::query()->where('wamid', 'wamid.IN1')->update(['claimed_at' => now()->addSeconds(5)]);
                }

                return Http::response(self::says('Hello! How can I help?'));
            },
            'graph.facebook.com/*' => fn () => Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT1']]]),
        ]);
        $number = $this->number();

        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();
        // The held-up run sends nothing; its reply stays charged for the run that took over.
        $this->assertSame(0, WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->count());
        $this->assertSame(self::RATE, (int) AgentConversation::query()->sole()->credits);

        // That run answers: the chat gives it the same reply, charged once, and it is sent once.
        $this->travel(4)->minutes();
        $this->artisan('agents:whatsapp')->assertSuccessful();
        $out = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole();
        $this->assertSame([WhatsAppMessage::SENT, 'Hello! How can I help?'], [$out->status, $out->body]);
        $this->assertSame(1, $calls);
        $this->assertSame(self::RATE, (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars'));
    }

    public function test_a_run_held_up_while_another_took_its_messages_with_more_gives_its_reply_back(): void
    {
        $calls = 0;
        Http::fake([
            '*:generateContent' => function () use (&$calls) {
                if (++$calls > 1) {
                    return Http::response(self::says('Whitening is 900 SAR.'));
                }
                // Held up so long that another run took its message, with a newer one.
                $first = WhatsAppMessage::query()->where('wamid', 'wamid.IN1')->sole();
                $first->forceFill(['claimed_at' => now()->addSeconds(5)])->save();
                WhatsAppMessage::query()->create(['whatsapp_thread_id' => $first->whatsapp_thread_id, 'direction' => WhatsAppMessage::IN, 'wamid' => 'wamid.IN2',
                    'type' => 'text', 'body' => 'how much is whitening?', 'status' => WhatsAppMessage::ANSWERING, 'claimed_at' => now()->addSeconds(5), 'attempts' => 1, 'sent_at' => now()]);

                return Http::response(self::says('First answer.'));
            },
            'graph.facebook.com/*' => fn () => Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT1']]]),
        ]);
        $number = $this->number();
        $used = fn (): int => (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars');

        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();
        // Its reply is never sent: not charged, and never read by the agent as said.
        $this->assertSame(0, WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->count());
        $turn = collect(AgentConversation::query()->sole()->transcript)->firstWhere('re');
        $this->assertSame([true, 0], [$turn['unsent'], $turn['credits']]);
        $this->assertSame(0, $used());

        $this->travel(4)->minutes();
        $this->artisan('agents:whatsapp')->assertSuccessful();

        $out = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole();
        $this->assertSame([WhatsAppMessage::SENT, 'Whitening is 900 SAR.'], [$out->status, $out->body]);
        $this->assertSame([2, self::RATE], [$calls, $used()]);
        $said = (string) json_encode(data_get(Http::recorded(fn (HttpRequest $r): bool => str_contains($r->url(), ':generateContent'))->last()[0]->data(), 'contents'), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('how much is whitening?', $said);
        $this->assertStringNotContainsString('First answer.', $said);
    }

    public function test_a_reply_written_while_the_business_took_over_is_not_sent_or_charged(): void
    {
        Http::fake([
            // The business answers from its phone while the agent writes.
            '*:generateContent' => function () {
                app(WhatsAppReplies::class)->pause(WhatsAppThread::query()->sole(), WhatsAppReplies::PHONE);

                return Http::response(self::says('Hello! How can I help?'));
            },
            'graph.facebook.com/*' => Http::response(['success' => true]),
        ]);
        $number = $this->number();

        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();

        $out = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole();
        $this->assertSame([WhatsAppMessage::FAILED, 'paused'], [$out->status, $out->reason]);
        $this->assertSame([], array_values(array_filter($this->graphRequests(), fn (HttpRequest $r): bool => ($r->data()['type'] ?? null) === 'text')));
        $this->assertSame(0, (int) AgentConversation::query()->sole()->credits);
        $this->assertSame(0, (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars'));
    }

    public function test_listens_own_agents_count_their_website_and_whatsapp_replies_apart(): void
    {
        $this->fake([self::says('Hello!')]);
        $number = $this->number();
        $agent = $number->agent;
        $agent->forceFill(['settings' => ['house' => 'ar']])->save();
        $day = fn (string $channel): AgentConversation => AgentConversation::create(['agent_id' => $agent->id, 'user_id' => $agent->user_id, 'channel' => $channel,
            'status' => AgentConversation::ENDED, 'call_key_hash' => hash('sha256', $channel), 'started_at' => now(), 'free' => true, 'transcript' => [],
            'usage' => ['chat' => true, 'replies' => AgentChats::houseDailyReplies()]]);

        // The website's chats had all their replies today: WhatsApp still answers (it has its own).
        $site = $day('chat');
        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();
        $this->assertSame(WhatsAppMessage::SENT, WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->value('status'));

        // A busy WhatsApp day never turns the website's visitors away.
        $site->delete();
        $day(AgentChats::WHATSAPP);
        $this->assertTrue(app(AgentChats::class)->start($agent->fresh())['ok']);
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
        $this->assertStringContainsString('After "It says:" come the words of their voice message', $told);
        $this->assertStringContainsString('After "what the photo shows:" comes a short description of their photo', $told);
        $this->assertStringContainsString('You cannot watch videos, open files or play audio files.', $told);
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

    public function test_a_customer_who_changes_their_number_or_id_keeps_their_chat(): void
    {
        $this->number();
        $this->fake([self::says('Hello!'), self::says('Yes, I am here.')]);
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

        // A new id alone, with no number: the number they had is not taken as theirs any more.
        $this->deliver(['messages' => [[
            'id' => 'wamid.SYS2', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'system',
            'system' => ['body' => 'User changed from '.$newId.' to SA.88888888888888888888', 'type' => 'user_changed_user_id',
                'user_id' => 'SA.88888888888888888888', 'previous_user_id' => $newId],
        ]]])->assertOk();
        $thread->refresh();
        $this->assertSame('SA.88888888888888888888', $thread->bsuid);
        $this->assertNull($thread->wa_id);

        // Their next message, by the new id alone, is the same chat and answered by that id; neither
        // notice was kept or answered as a message.
        $this->deliver($this->text('still there?', 'wamid.A2', null, '', 'SA.88888888888888888888'))->assertOk();
        $this->assertSame(1, WhatsAppThread::query()->count());
        $this->assertSame(['wamid.A1', 'wamid.A2'], WhatsAppMessage::query()->where('direction', WhatsAppMessage::IN)->orderBy('id')->pluck('wamid')->all());
        $this->assertSame(2, $this->modelCalls());
        $send = collect($this->graphRequests())->filter(fn (HttpRequest $r): bool => ($r->data()['type'] ?? null) === 'text')->last();
        $this->assertSame('SA.88888888888888888888', $send->data()['recipient']);
        $this->assertArrayNotHasKey('to', $send->data());
    }

    public function test_a_number_change_meta_tells_after_the_customer_wrote_from_it_frees_the_number_they_left(): void
    {
        $this->number();
        $this->fake([self::says('Hi!'), self::says('Hello again!'), self::says('Welcome!')]);
        $this->deliver($this->text('hi', 'wamid.A1'))->assertOk();
        $newPhone = '966509999999';
        $newId = 'SA.99999999999999999999';

        // They write from their new number before Meta's notice comes: a second thread for now.
        $this->deliver($this->text('it is me, new number', 'wamid.A2', null, $newPhone, $newId))->assertOk();
        $this->assertSame(2, WhatsAppThread::query()->count());

        $this->deliver(['messages' => [[
            'from' => self::PHONE, 'id' => 'wamid.SYS1', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'system',
            'system' => ['body' => 'User changed from '.self::PHONE.' to '.$newPhone, 'wa_id' => $newPhone, 'type' => 'user_changed_number',
                'user_id' => $newId, 'previous_user_id' => self::BSUID],
        ]]])->assertOk();
        $old = WhatsAppThread::query()->where('bsuid', self::BSUID)->sole();
        $this->assertNull($old->wa_id, 'the number they left is no longer theirs');
        $this->assertSame($newPhone, WhatsAppThread::query()->where('bsuid', $newId)->value('wa_id'));

        // Someone who later has the number they left starts a chat of their own.
        $this->deliver($this->text('hello, who is this?', 'wamid.C1', null, self::PHONE, 'SA.77777777777777777777'))->assertOk();
        $this->assertSame(3, WhatsAppThread::query()->count());
        $this->assertSame('SA.77777777777777777777', WhatsAppMessage::query()->where('wamid', 'wamid.C1')->sole()->thread->bsuid);
    }

    public function test_every_message_of_a_big_delivery_is_kept(): void
    {
        Http::fake();
        $number = $this->number();
        $number->forceFill(['status' => WhatsAppNumber::OFF])->save();
        $messages = [];
        $contacts = [];
        for ($i = 0; $i < 150; $i++) {
            $phone = '9665'.str_pad((string) $i, 8, '0', STR_PAD_LEFT);
            $contacts[] = ['profile' => ['name' => 'Customer '.$i], 'wa_id' => $phone];
            $messages[] = ['from' => $phone, 'id' => 'wamid.BIG'.$i, 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => 'hello '.$i]];
        }

        $this->deliver(['contacts' => $contacts, 'messages' => $messages])->assertOk();

        $this->assertSame(150, WhatsAppMessage::query()->where('direction', WhatsAppMessage::IN)->count());
        $this->assertSame(150, WhatsAppThread::query()->count());
        Http::assertNothingSent();
    }

    public function test_a_reply_that_waits_still_goes_out_when_the_next_message_needs_no_reply(): void
    {
        [$number, $out, $sends] = $this->queuedReply();

        // A form's answer with no words in it: the agent writes no reply to it.
        $this->deliver([
            'contacts' => [['profile' => ['name' => 'Ahmed'], 'wa_id' => self::PHONE, 'user_id' => self::BSUID]],
            'messages' => [['from' => self::PHONE, 'from_user_id' => self::BSUID, 'id' => 'wamid.IN2', 'timestamp' => (string) now()->getTimestamp(),
                'type' => 'interactive', 'interactive' => ['type' => 'nfm_reply', 'nfm_reply' => ['name' => 'flow', 'body' => 'Sent', 'response_json' => '{"flow_token":"t"}']]]],
        ])->assertOk();
        $in2 = WhatsAppMessage::query()->where('wamid', 'wamid.IN2')->sole();
        $this->assertSame([WhatsAppMessage::SKIPPED, 'empty'], [$in2->status, $in2->reason]);
        // The reply to "hello" still waits: not given up for a newer reply that never comes.
        $this->assertSame([WhatsAppMessage::QUEUED, 1], [$out->fresh()->status, $sends()]);

        $this->metaUp = true;
        $this->travel(30)->seconds();
        $this->artisan('agents:whatsapp')->assertSuccessful();

        $this->assertSame([WhatsAppMessage::SENT, 2], [$out->fresh()->status, $sends()]);
        $this->assertSame(self::RATE, (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars'));
    }

    public function test_a_reply_that_waits_is_held_when_its_number_now_answers_with_an_agent_not_live(): void
    {
        [$number, $out, $sends] = $this->queuedReply();
        // The number is moved to another of the owner's agents, one that is paused.
        $other = $this->liveAgent($number->user);
        $other->forceFill(['status' => Agent::PAUSED])->save();
        $number->forceFill(['agent_id' => $other->id])->save();
        $this->assertSame('agent_off', WhatsAppNumberResource::standing($number->fresh()));

        $this->metaUp = true;
        $this->travel(30)->seconds();
        $this->artisan('agents:whatsapp')->assertSuccessful();

        $out->refresh();
        $this->assertSame([WhatsAppMessage::FAILED, 'agent_off', 1], [$out->status, $out->reason, $sends()]);
        $this->assertSame(0, (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars'));
    }

    public function test_a_reply_that_waits_when_its_number_is_deleted_gives_its_credits_back(): void
    {
        [$number] = $this->queuedReply();
        $used = fn (): int => (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars');

        // Admin → WhatsApp numbers → Delete: its chats and their messages go with it.
        $number->delete();
        $this->assertSame(0, WhatsAppMessage::query()->count());
        $this->assertSame(0, $used());

        $this->travel(AgentChats::idleMinutes() + 1)->minutes();
        $this->artisan('agents:whatsapp')->assertSuccessful();
        app(AgentChats::class)->closeQuiet();
        $conversation = AgentConversation::query()->sole();
        $this->assertSame([0, 0], [$used(), (int) $conversation->credits]);
        $this->assertSame('50 given back: 1 reply not delivered', AgentConversationResource::chatBackLine($conversation));
    }

    public function test_a_reply_that_waits_when_its_agent_is_deleted_for_good_gives_its_credits_back(): void
    {
        [$number, $out, $sends] = $this->queuedReply();

        // Admin → Agents → Delete: its conversations go with it.
        $this->assertTrue(AgentPurge::purge($number->agent));
        $this->assertSame(0, AgentConversation::query()->count());
        $out->refresh();
        $this->assertSame([WhatsAppMessage::FAILED, 'agent_off'], [$out->status, $out->reason]);
        $this->assertSame(0, (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars'));

        // Nor is it sent later.
        $this->metaUp = true;
        $this->travel(30)->seconds();
        $this->artisan('agents:whatsapp')->assertSuccessful();
        $this->assertSame(1, $sends());
    }

    public function test_a_chat_page_adds_up_when_a_reply_is_reported_not_delivered_after_it_closed(): void
    {
        $this->fake([self::says('First.'), self::says('Second.')]);
        $number = $this->number();
        $used = fn (): int => (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars');
        $this->deliver($this->text('one', 'wamid.IN1'))->assertOk();
        $this->deliver($this->text('two', 'wamid.IN2'))->assertOk();
        $conversation = AgentConversation::query()->sole();

        // A third reply's credits, taken by a server that stopped before its answer came (as
        // take() leaves them): the close gives them back.
        $c = $conversation->fresh();
        $c->forceFill(['reservation' => ['credits' => (int) $c->reservation['credits'] + self::RATE, 'replies' => (int) $c->reservation['replies'] + 1] + $c->reservation])->save();
        UsageCounter::query()->where('user_id', $number->user_id)->increment('total_chars', self::RATE);
        $this->travel(AgentChats::idleMinutes() + 1)->minutes();
        $this->assertSame(1, app(AgentChats::class)->closeQuiet());

        // Then Meta reports the second reply never arrived.
        $this->deliver(['statuses' => [['id' => 'wamid.OUT2', 'status' => 'failed', 'timestamp' => (string) now()->getTimestamp(), 'recipient_id' => self::PHONE,
            'errors' => [['code' => 131026, 'title' => 'Message undeliverable']]]]])->assertOk();

        // 150 taken, 50 back at the close, 50 back for the reply: 50 charged, and the page says so.
        $after = $conversation->fresh();
        $this->assertSame([self::RATE, self::RATE], [$used(), (int) $after->credits]);
        $this->assertSame(3 * self::RATE, AgentConversationResource::chatTaken($after));
        $line = '50 given back: 1 reply not delivered · 50 given back when it closed';
        $this->assertSame($line, AgentConversationResource::chatBackLine($after));
        $this->actingAs(User::query()->findOrFail($number->user_id));
        $this->get(AgentConversationResource::getUrl('view', ['record' => $after]))->assertOk()
            ->assertSee('150 credits')
            ->assertSee($line);
    }

    public function test_a_reply_reported_not_delivered_while_the_summary_is_written_stays_given_back(): void
    {
        $sent = 0;
        $summaries = 0;
        Http::fake([
            '*:generateContent' => function (HttpRequest $r) use (&$summaries) {
                if (str_contains((string) json_encode($r->data()), 'Summarise this written chat')) {
                    $summaries++;
                    // Meanwhile Meta reports the reply never arrived.
                    app(WhatsAppInbox::class)->receive((array) json_decode($this->payload(['statuses' => [['id' => 'wamid.OUT1', 'status' => 'failed',
                        'timestamp' => (string) now()->getTimestamp(), 'recipient_id' => self::PHONE, 'errors' => [['code' => 131026, 'title' => 'Message undeliverable']]]]]), true));

                    return Http::response(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => json_encode(['summary' => 'Said hello.', 'outcome' => 'answered'])]]]]],
                        'usageMetadata' => ['promptTokenCount' => 300, 'candidatesTokenCount' => 20]]);
                }

                return Http::response(self::says('Hello!'));
            },
            'graph.facebook.com/*' => function (HttpRequest $r) use (&$sent) {
                if (($r->data()['status'] ?? null) === 'read') {
                    return Http::response(['success' => true]);
                }
                $sent++;

                return Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT'.$sent]]]);
            },
        ]);
        $number = $this->number();
        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();
        $conversation = AgentConversation::query()->sole();

        $this->travel(AgentChats::idleMinutes() + 1)->minutes();
        $this->assertSame(1, app(AgentChats::class)->closeQuiet());
        $this->assertSame(1, $summaries);

        $after = $conversation->fresh();
        $this->assertSame('Said hello.', $after->summary);
        $this->assertSame([0, 1], [(int) $after->credits, (int) ($after->usage['unsent'] ?? 0)]);
        $this->assertArrayHasKey('summary', (array) $after->usage);
        // The owner's usage page: no reply charged.
        $chat = collect(CreditUsage::for(User::query()->findOrFail($number->user_id))['items'])->firstWhere('kind', 'chat');
        $this->assertSame(0, (int) ($chat['replies'] ?? -1));
    }

    public function test_a_reply_that_waits_still_goes_out_when_no_words_come_for_the_next_message(): void
    {
        // The model answers "hello", then gives no words at all.
        [$number, $out] = $this->queuedReply();

        // The customer writes again while Meta still cannot take messages: no newer reply is
        // written, so the one that waits is not given up for it.
        $this->travel(5)->seconds();
        $this->deliver($this->text('are you there?', 'wamid.IN2'))->assertOk();
        $this->assertSame(WhatsAppMessage::PENDING, WhatsAppMessage::query()->where('wamid', 'wamid.IN2')->value('status'));
        $this->assertSame(WhatsAppMessage::QUEUED, $out->fresh()->status);

        // Meta takes messages again: the sweep sends it (no words come on the message's tries).
        $this->metaUp = true;
        foreach ([1, 2, 3] as $minute) {
            $this->travel(30)->seconds();
            $this->artisan('agents:whatsapp')->assertSuccessful();
        }
        $in2 = WhatsAppMessage::query()->where('wamid', 'wamid.IN2')->sole();
        $this->assertSame([WhatsAppMessage::FAILED, 'no_answer'], [$in2->status, $in2->reason]);
        $this->assertSame(1, WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->count());
        $this->assertSame(WhatsAppMessage::SENT, $out->fresh()->status);
        $this->assertSame(self::RATE, (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars'));
    }

    public function test_a_reply_that_waits_still_goes_out_when_its_used_up_chat_cannot_go_on(): void
    {
        // An owner with 100 credits: a chat of two replies. The second waits (Meta could not take it).
        $sends = [];
        $this->fake([self::says('One.'), self::says('Two.'), self::says('Three.')], function (HttpRequest $r) use (&$sends) {
            if (($r->data()['status'] ?? null) === 'read') {
                return Http::response(['success' => true]);
            }
            $sends[] = $body = (string) data_get($r->data(), 'text.body');

            return ! $this->metaUp && $body === 'Two.'
                ? Http::response(['error' => ['code' => 131016, 'message' => 'Service unavailable']], 503)
                : Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT'.count($sends)]]]);
        });
        $number = $this->number($this->owner(true, 100));
        $used = fn (): int => (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars');
        $this->deliver($this->text('question one', 'wamid.IN1'))->assertOk();
        $this->travel(5)->seconds();
        $this->deliver($this->text('question two', 'wamid.IN2'))->assertOk();
        $two = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->where('body', 'Two.')->sole();
        $this->assertSame([WhatsAppMessage::QUEUED, 2 * self::RATE], [$two->status, $used()]);

        // The third message: the chat's two replies are used, and no new chat opens on what is left.
        $this->travel(5)->seconds();
        $this->deliver($this->text('question three', 'wamid.IN3'))->assertOk();
        $in3 = WhatsAppMessage::query()->where('wamid', 'wamid.IN3')->sole();
        $this->assertSame([WhatsAppMessage::SKIPPED, 'credits'], [$in3->status, $in3->reason]);
        $this->assertSame(WhatsAppMessage::QUEUED, $two->fresh()->status);

        $this->metaUp = true;
        $this->travel(30)->seconds();
        $this->artisan('agents:whatsapp')->assertSuccessful();
        $this->assertSame(WhatsAppMessage::SENT, $two->fresh()->status);
        $this->assertSame(['One.', 'Two.', 'Two.', 'Two.'], $sends);
        $this->assertSame(2 * self::RATE, $used());
    }

    public function test_the_typing_dots_show_again_after_a_reply_that_waited_goes_out(): void
    {
        $order = [];
        $this->fake([self::says('Hello!'), self::says('Second.')], function (HttpRequest $r) use (&$order) {
            if (($r->data()['status'] ?? null) === 'read') {
                $order[] = 'dots:'.$r->data()['message_id'];

                return Http::response(['success' => true]);
            }
            $order[] = 'text:'.data_get($r->data(), 'text.body');

            return $this->metaUp
                ? Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT'.count($order)]]])
                : Http::response(['error' => ['code' => 131016, 'message' => 'Service unavailable']], 503);
        });
        $this->number();
        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();
        $this->assertSame(['dots:wamid.IN1', 'text:Hello!'], $order);

        // Meta takes messages again as the customer writes: the reply that waited goes out first,
        // which ends the dots, so they show again while the newer reply is written.
        $this->metaUp = true;
        $this->travel(5)->seconds();
        $order = [];
        $this->deliver($this->text('are you there?', 'wamid.IN2'))->assertOk();
        $this->assertSame(['dots:wamid.IN2', 'text:Hello!', 'dots:wamid.IN2', 'text:Second.'], $order);
    }

    public function test_a_reply_that_waits_is_held_once_its_number_may_no_longer_answer_with_its_agent(): void
    {
        $sends = 0;
        $this->fake([self::says('Hello!')], function (HttpRequest $r) use (&$sends) {
            if (($r->data()['status'] ?? null) === 'read') {
                return Http::response(['success' => true]);
            }
            $sends++;

            return $this->metaUp
                ? Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT'.$sends]]])
                : Http::response(['error' => ['code' => 131016, 'message' => 'Service unavailable']], 503);
        });
        // An admin's number answered by one of Listen's own agents.
        $admin = $this->owner();
        $team = $this->owner();
        $house = $this->liveAgent($team);
        $house->forceFill(['settings' => ['house' => 'ar']])->save();
        $number = WhatsAppNumber::query()->create([
            'user_id' => $admin->id, 'agent_id' => $house->id, 'phone_number_id' => self::PNID,
            'waba_id' => '102290129340398', 'display_phone_number' => '+1 555 000 1111', 'status' => WhatsAppNumber::ON,
        ]);
        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();
        $out = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole();
        $this->assertSame(WhatsAppMessage::QUEUED, $out->status);

        // The account behind Listen's agent is no longer an admin: the number may not answer with it.
        $team->forceFill(['is_admin' => false])->save();
        $this->assertSame('access', WhatsAppNumberResource::standing($number->fresh()));

        $this->metaUp = true;
        $this->travel(30)->seconds();
        $this->artisan('agents:whatsapp')->assertSuccessful();
        $out->refresh();
        $this->assertSame([WhatsAppMessage::FAILED, 'access', 1], [$out->status, $out->reason, $sends]);
    }

    public function test_a_number_without_an_access_token_has_no_reply_written(): void
    {
        $this->fake([self::says('Hello!')]);
        config(['services.whatsapp.token' => '']);
        $number = $this->number();
        $this->assertSame('setup', WhatsAppNumberResource::standing($number->fresh()));

        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();
        $in = WhatsAppMessage::query()->where('wamid', 'wamid.IN1')->sole();
        $this->assertSame([WhatsAppMessage::SKIPPED, 'no_token'], [$in->status, $in->reason]);
        $this->assertSame([0, 0, 0], [WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->count(), $this->modelCalls(),
            (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars')]);
    }

    public function test_a_reply_that_waits_whose_number_is_deleted_while_it_is_sent_gives_its_credits_back(): void
    {
        $sends = 0;
        $number = null;
        $this->fake([self::says('Hello!')], function (HttpRequest $r) use (&$sends, &$number) {
            if (($r->data()['status'] ?? null) === 'read') {
                return Http::response(['success' => true]);
            }
            // Sent again by the sweep: the admin deletes the number at that moment, and Meta is busy.
            if (++$sends === 2) {
                WhatsAppNumber::query()->findOrFail($number->id)->delete();
            }

            return Http::response(['error' => ['code' => 131016, 'message' => 'Service unavailable']], 503);
        });
        $number = $this->number();
        $used = fn (): int => (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars');
        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();
        $this->assertSame([WhatsAppMessage::QUEUED, self::RATE], [WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->value('status'), $used()]);

        $this->travel(30)->seconds();
        $this->artisan('agents:whatsapp')->assertSuccessful();
        $this->assertSame([0, 2], [WhatsAppMessage::query()->count(), $sends]);
        // It never reached the customer, and never can.
        $this->assertSame([0, 1], [$used(), (int) (AgentConversation::query()->sole()->usage['unsent'] ?? 0)]);
    }

    public function test_the_agent_page_counts_replies_in_arabic_as_the_usage_page_does(): void
    {
        app()->setLocale('ar');
        $forms = [0 => 'بلا ردود', 1 => 'رد واحد', 2 => 'ردّان', 3 => '3 ردود', 10 => '10 ردود', 11 => '11 ردًّا', 99 => '99 ردًّا',
            100 => '100 رد', 102 => '102 رد', 103 => '103 ردود', 111 => '111 ردًّا'];
        foreach ($forms as $n => $words) {
            $this->assertSame($words, trans_choice('agents.conversation_replies', $n, ['count' => $n]), 'agent page, count '.$n);
            $this->assertSame($words, trans_choice('usage.replies', $n, ['count' => $n]), 'usage page, count '.$n);
        }
    }

    public function test_a_reply_that_waits_is_not_sent_once_its_chat_kept_a_newer_reply_a_stopped_run_never_sent(): void
    {
        $sends = [];
        $this->fake([self::says('Whitening costs 900 SAR.'), self::says('Cleaning is 300 SAR, and whitening 900 SAR.')], function (HttpRequest $r) use (&$sends) {
            if (($r->data()['status'] ?? null) === 'read') {
                return Http::response(['success' => true]);
            }
            $sends[] = (string) data_get($r->data(), 'text.body');

            return $this->metaUp
                ? Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT'.count($sends)]]])
                : Http::response(['error' => ['code' => 131016, 'message' => 'Service unavailable']], 503);
        });
        $number = $this->number();
        $this->deliver($this->text('how much is whitening?', 'wamid.IN1'))->assertOk();
        $waiting = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole();
        $this->assertSame(WhatsAppMessage::QUEUED, $waiting->status);

        // The customer asks again: the newer reply is written (as if the waiting one was never
        // said) and kept in the chat, and the server stops before it is kept here.
        $stop = true;
        WhatsAppMessage::creating(function (WhatsAppMessage $m) use (&$stop): void {
            if ($stop && $m->direction === WhatsAppMessage::OUT) {
                $stop = false;
                throw new \RuntimeException('server stopped');
            }
        });
        $this->travel(5)->seconds();
        $threads = app(WhatsAppInbox::class)->receive((array) json_decode($this->payload($this->text('and cleaning?', 'wamid.IN2')), true));
        try {
            app(WhatsAppReplies::class)->answer((int) $threads[0]);
            $this->fail('The run was to stop.');
        } catch (\RuntimeException $e) {
            $this->assertSame('server stopped', $e->getMessage());
        }
        $this->assertSame(WhatsAppMessage::QUEUED, $waiting->fresh()->status);

        // Meta takes messages again; the minute's job finds the stopped run's message.
        $this->metaUp = true;
        $this->travel(4)->minutes();
        $this->artisan('agents:whatsapp')->assertSuccessful();

        // Only the reply the chat kept goes out (it answers both questions): the waiting one is
        // left, its credits back, and no reply was written twice.
        $this->assertSame([WhatsAppMessage::FAILED, 'superseded'], [$waiting->fresh()->status, $waiting->fresh()->reason]);
        $this->assertSame(['Whitening costs 900 SAR.', 'Whitening costs 900 SAR.', 'Cleaning is 300 SAR, and whitening 900 SAR.'], $sends);
        $this->assertSame(2, $this->modelCalls());
        $this->assertSame(self::RATE, (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars'));
    }

    public function test_a_reply_that_waits_is_tried_for_minutes_however_quickly_its_tries_come(): void
    {
        // The model answers "hello", then gives no words.
        [$number, $out] = $this->queuedReply();
        $this->travel(5)->seconds();
        $this->deliver($this->text('are you there?', 'wamid.IN2'))->assertOk();

        // The minute's job, Meta still down: the reply has had its four tries within its first
        // minute (the customer's run, then the job twice), and still waits.
        $this->travel(60)->seconds();
        $this->artisan('agents:whatsapp')->assertSuccessful();
        $this->assertSame(WhatsAppMessage::QUEUED, $out->fresh()->status);
        $this->assertGreaterThanOrEqual(4, $out->fresh()->attempts);

        $this->metaUp = true;
        $this->travel(60)->seconds();
        $this->artisan('agents:whatsapp')->assertSuccessful();
        $this->assertSame(WhatsAppMessage::SENT, $out->fresh()->status);
        $this->assertSame(self::RATE, (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars'));
    }

    public function test_a_reply_meta_cannot_take_for_minutes_is_given_up_and_its_credits_go_back(): void
    {
        [$number, $out] = $this->queuedReply();
        foreach ([1, 2] as $minute) {
            $this->travel(61)->seconds();
            $this->artisan('agents:whatsapp')->assertSuccessful();
        }
        $this->assertSame([WhatsAppMessage::QUEUED, 3], [$out->fresh()->status, $out->fresh()->attempts]);

        // Its fourth try, three minutes after it was written.
        $this->travel(61)->seconds();
        $this->artisan('agents:whatsapp')->assertSuccessful();
        $this->assertSame([WhatsAppMessage::FAILED, '131016', 4], [$out->fresh()->status, $out->fresh()->reason, $out->fresh()->attempts]);
        $this->assertSame(0, (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars'));
    }

    public function test_a_chats_summary_is_written_without_the_replies_that_never_reached_the_customer(): void
    {
        $prompt = null;
        $sends = 0;
        $model = 0;
        Http::fake([
            '*:generateContent' => function (HttpRequest $r) use (&$prompt, &$model) {
                $body = (string) json_encode($r->data(), JSON_UNESCAPED_UNICODE);
                if (str_contains($body, 'Summarise this written chat')) {
                    $prompt = $body;

                    return Http::response(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => json_encode(['summary' => 'Asked about hours.', 'outcome' => 'answered'])]]]]],
                        'usageMetadata' => ['promptTokenCount' => 300, 'candidatesTokenCount' => 20]]);
                }

                return Http::response(self::says(++$model === 1 ? 'Whitening is 900 SAR, book now.' : 'Our hours are 9 to 5.'));
            },
            'graph.facebook.com/*' => function (HttpRequest $r) use (&$sends) {
                if (($r->data()['status'] ?? null) === 'read') {
                    return Http::response(['success' => true]);
                }
                $sends++;

                // Meta refuses the first reply for good: it never reaches the customer.
                return $sends === 1
                    ? Http::response(['error' => ['code' => 131026, 'message' => 'Message undeliverable']], 400)
                    : Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT'.$sends]]]);
            },
        ]);
        $this->number();
        $this->deliver($this->text('how much is whitening?', 'wamid.IN1'))->assertOk();
        $this->travel(5)->seconds();
        $this->deliver($this->text('and your hours?', 'wamid.IN2'))->assertOk();
        $this->assertSame(1, (int) (AgentConversation::query()->sole()->usage['unsent'] ?? 0));

        $this->travel(AgentChats::idleMinutes() + 1)->minutes();
        $this->assertSame(1, app(AgentChats::class)->closeQuiet());
        $this->assertStringContainsString('Our hours are 9 to 5.', (string) $prompt);
        $this->assertStringNotContainsString('900 SAR', (string) $prompt);
    }

    // ---- Helpers -----------------------------------------------------------------------------

    /**
     * A reply Meta could not take (an error that is not final): it waits to go out, charged.
     * Meta takes messages again once $this->metaUp is set. Returns the number, the reply, and
     * how many texts were sent so far.
     *
     * @return array{0: WhatsAppNumber, 1: WhatsAppMessage, 2: \Closure(): int}
     */
    private function queuedReply(): array
    {
        $sends = 0;
        $this->fake([self::says('Hello!')], function (HttpRequest $r) use (&$sends) {
            if (($r->data()['status'] ?? null) === 'read') {
                return Http::response(['success' => true]);
            }
            $sends++;

            return $this->metaUp
                ? Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT'.$sends]]])
                : Http::response(['error' => ['code' => 131016, 'message' => 'Service unavailable']], 503);
        });
        $number = $this->number();
        $this->deliver($this->text('hello', 'wamid.IN1'))->assertOk();
        $out = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole();
        $this->assertSame([WhatsAppMessage::QUEUED, '131016'], [$out->status, $out->reason]);
        $this->assertSame(self::RATE, (int) UsageCounter::query()->where('user_id', $number->user_id)->sum('total_chars'));

        return [$number, $out, function () use (&$sends): int {
            return $sends;
        }];
    }

    /** Settings → Who can use it: all members. */
    private function openToMembers(): void
    {
        SiteSetting::set('whatsapp_audience', WhatsAppAccess::MEMBERS, WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
    }

    private function owner(bool $admin = true, int $credits = 500000): User
    {
        $plan = Plan::factory()->create(['slug' => 'pro-'.uniqid(), 'price_cents' => 4500, 'voice_tier' => 'hd', 'monthly_chars' => $credits, 'allow_overage' => false,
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
                // A photo's or voice message's file is not given here (WhatsAppMediaTest gives one).
                if ($r->method() === 'GET' && ! str_contains($r->url(), 'fields=')) {
                    return Http::response(['error' => ['code' => 100, 'message' => 'Unsupported get request.']], 400);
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
