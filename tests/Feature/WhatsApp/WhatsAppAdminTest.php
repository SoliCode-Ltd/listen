<?php

namespace Tests\Feature\WhatsApp;

use App\Filament\Pages\AgentSettings;
use App\Filament\Pages\WhatsAppSettings;
use App\Filament\Resources\AgentConversationResource;
use App\Filament\Resources\WhatsAppNumberResource;
use App\Filament\Resources\WhatsAppNumberResource\Pages\CreateWhatsAppNumber;
use App\Filament\Resources\WhatsAppNumberResource\Pages\EditWhatsAppNumber;
use App\Filament\Resources\WhatsAppNumberResource\Pages\ListWhatsAppNumbers;
use App\Filament\Resources\WhatsAppThreadResource;
use App\Filament\Resources\WhatsAppThreadResource\Pages\ListWhatsAppThreads;
use App\Filament\Resources\WhatsAppThreadResource\Pages\ViewWhatsAppThread;
use App\Models\Agent;
use App\Models\AgentConversation;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppNumber;
use App\Models\WhatsAppThread;
use App\Services\WhatsApp\WhatsAppReplies;
use App\Support\WhatsApp\WhatsAppAccess;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\TestCase;

/**
 * The admin's WhatsApp pages: the chats with every message, the numbers and the agent each is
 * answered by, writing to a customer as the business, keeping the agent quiet, and the site's
 * switches. Admins only, and nothing of it before the tables exist (migrations run by hand).
 */
class WhatsAppAdminTest extends TestCase
{
    use RefreshDatabase;

    private const PNID = '106540352242922';

    private const PHONE = '966501234567';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.whatsapp.app_secret' => 'test-app-secret',
            'services.whatsapp.verify_token' => 'verify-me',
            'services.whatsapp.token' => 'site-token',
        ]);
        Cache::flush();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        return $admin;
    }

    private function agent(User $owner, array $attributes = []): Agent
    {
        return Agent::create($attributes + [
            'user_id' => $owner->id, 'name' => 'Sara', 'business_name' => 'Cairo Smiles', 'business_type' => 'healthcare',
            'language' => 'ar', 'live_voice' => 'Achernar', 'status' => Agent::LIVE,
        ]);
    }

    private function chat(User $owner, array $attributes = []): WhatsAppThread
    {
        $number = WhatsAppNumber::query()->create([
            'user_id' => $owner->id, 'agent_id' => $this->agent($owner)->id, 'phone_number_id' => self::PNID,
            'display_phone_number' => '+1 555 000 1111', 'status' => WhatsAppNumber::ON,
        ]);

        return WhatsAppThread::query()->create($attributes + [
            'whatsapp_number_id' => $number->id, 'bsuid' => 'SA.13491208655302741918', 'wa_id' => self::PHONE,
            'name' => 'Ahmed', 'last_in_at' => now()->subMinutes(5),
        ]);
    }

    private function message(WhatsAppThread $thread, array $attributes): WhatsAppMessage
    {
        return WhatsAppMessage::query()->create($attributes + [
            'whatsapp_thread_id' => $thread->id, 'type' => 'text', 'sent_at' => now()->subMinutes(5),
        ]);
    }

    /** Meta takes every message it is sent (or answers as $graph says). */
    private function fakeMeta(?\Closure $graph = null): void
    {
        $sent = 0;
        Http::fake(['graph.facebook.com/*' => $graph ?? function (HttpRequest $r) use (&$sent) {
            if ($r->method() === 'GET') {
                return Http::response(['display_phone_number' => '+1 555-000-1111', 'verified_name' => 'Listen Studio', 'id' => self::PNID]);
            }
            $sent++;

            return Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OWNER'.$sent]]]);
        }]);
    }

    /** @return list<HttpRequest> */
    private function sends(): array
    {
        return Http::recorded(fn (HttpRequest $r): bool => $r->method() === 'POST' && str_contains($r->url(), 'graph.facebook.com'))
            ->map(fn (array $pair) => $pair[0])->values()->all();
    }

    public function test_nothing_of_whatsapp_shows_before_its_tables_exist(): void
    {
        Schema::dropIfExists('whatsapp_messages');
        Schema::dropIfExists('whatsapp_threads');
        Schema::dropIfExists('whatsapp_numbers');
        Cache::flush();
        $this->actingAs($this->admin());

        // Every admin page draws the menu: it opens, without WhatsApp in it.
        $this->get(AgentSettings::getUrl())->assertOk()->assertDontSee('whatsapp-chats', false);
        $this->get('/admin/whatsapp-chats')->assertForbidden();
        $this->get('/admin/whatsapp-numbers')->assertForbidden();
        $this->get('/admin/whatsapp-settings')->assertForbidden();
    }

    public function test_the_admin_reads_every_chat_and_message_and_customers_words_stay_text(): void
    {
        $admin = $this->admin();
        $thread = $this->chat($admin);
        $this->message($thread, ['direction' => WhatsAppMessage::IN, 'wamid' => 'wamid.IN1', 'body' => '<script>alert(1)</script> how much is whitening?', 'status' => WhatsAppMessage::ANSWERED]);
        $this->message($thread, ['direction' => WhatsAppMessage::OUT, 'wamid' => 'wamid.OUT1', 'body' => 'Whitening is 900 pounds.', 'sent_by' => WhatsAppReplies::AGENT, 'status' => WhatsAppMessage::READ]);
        $this->message($thread, ['direction' => WhatsAppMessage::IN, 'wamid' => 'wamid.IN2', 'type' => 'image', 'body' => 'this one', 'status' => WhatsAppMessage::SKIPPED, 'reason' => 'paused']);
        $this->message($thread, ['direction' => WhatsAppMessage::OUT, 'body' => 'Late reply', 'sent_by' => WhatsAppReplies::OWNER, 'status' => WhatsAppMessage::FAILED, 'reason' => '131047']);
        $this->actingAs($admin);

        $this->get(WhatsAppThreadResource::getUrl('index'))->assertOk()
            ->assertSee('Ahmed')
            ->assertSee('Reply not sent')
            // Why, in a few words under it (a phone has no tooltip).
            ->assertSee('Too late (24 hours)')
            ->assertSee('Late reply');

        $this->get(WhatsAppThreadResource::getUrl('view', ['record' => $thread]))->assertOk()
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt; how much is whitening?', false)
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('Whitening is 900 pounds.')
            ->assertSee('Read')
            ->assertSee('Photo')
            ->assertSee('The photo itself is not kept here, so it cannot be opened.')
            ->assertSee('The business had taken over: the agent was leaving this customer to it')
            ->assertSee('More than 24 hours since the customer last wrote (Meta error 131047)')
            ->assertSee('+'.self::PHONE);

        $this->get(WhatsAppNumberResource::getUrl('index'))->assertOk()->assertSee('+1 555 000 1111')->assertSee('Answers');
        $this->get(WhatsAppSettings::getUrl())->assertOk()->assertSee('Callback URL')->assertSee('WHATSAPP_APP_SECRET');
    }

    public function test_members_cannot_open_any_whatsapp_page(): void
    {
        $thread = $this->chat($this->admin());
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        $this->get(WhatsAppThreadResource::getUrl('index'))->assertForbidden();
        $this->get(WhatsAppThreadResource::getUrl('view', ['record' => $thread]))->assertForbidden();
        $this->get(WhatsAppNumberResource::getUrl('index'))->assertForbidden();
        $this->get(WhatsAppSettings::getUrl())->assertForbidden();
    }

    public function test_the_admin_adds_a_number_and_meta_is_asked_for_it_at_once(): void
    {
        $admin = $this->admin();
        $own = $this->agent($admin);
        $this->fakeMeta();
        $this->actingAs($admin);

        Livewire::test(CreateWhatsAppNumber::class)
            ->fillForm(['phone_number_id' => self::PNID, 'waba_id' => '102290129340398', 'agent_id' => $own->id, 'status' => true])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified('Connected: +1 555-000-1111');

        $number = WhatsAppNumber::query()->sole();
        $this->assertSame((int) $admin->id, (int) $number->user_id);
        $this->assertSame(WhatsAppNumber::ON, $number->status);
        $this->assertSame((int) $own->id, (int) $number->agent_id);
        $this->assertSame('Listen Studio', $number->verified_name);
        $this->assertSame('+1 555-000-1111', $number->display_phone_number);

        $asked = Http::recorded()->map(fn (array $pair) => $pair[0])->values();
        $this->assertCount(1, $asked);
        $this->assertSame('https://graph.facebook.com/v27.0/'.self::PNID.'?fields=display_phone_number%2Cverified_name', $asked[0]->url());
        $this->assertSame(['Bearer site-token'], $asked[0]->header('Authorization'));

        // The same number cannot be connected twice.
        Livewire::test(CreateWhatsAppNumber::class)
            ->fillForm(['phone_number_id' => self::PNID, 'agent_id' => $own->id])
            ->call('create')
            ->assertHasFormErrors(['phone_number_id' => 'unique']);
    }

    public function test_a_number_is_answered_only_by_its_admins_own_agent_or_listens(): void
    {
        $admin = $this->admin();
        $own = $this->agent($admin);
        $house = $this->agent($this->admin(), ['name' => 'Listen', 'business_name' => 'Listen', 'settings' => ['house' => true]]);
        $members = $this->agent(User::factory()->create(), ['name' => 'Huda', 'business_name' => 'Beirut Shoes']);
        $otherAdmins = $this->agent($this->admin(), ['name' => 'Omar', 'business_name' => 'Another admin']);
        $this->fakeMeta();
        $this->actingAs($admin);

        $options = WhatsAppNumberResource::agentOptions(null);
        $this->assertArrayHasKey($own->id, $options);
        $this->assertArrayHasKey($house->id, $options);
        $this->assertArrayNotHasKey($members->id, $options);
        $this->assertArrayNotHasKey($otherAdmins->id, $options);

        // Even sent by hand, a member's agent is refused.
        Livewire::test(CreateWhatsAppNumber::class)
            ->fillForm(['phone_number_id' => self::PNID, 'agent_id' => $members->id])
            ->call('create')
            ->assertHasFormErrors(['agent_id']);
        $this->assertSame(0, WhatsAppNumber::query()->count());

        Livewire::test(CreateWhatsAppNumber::class)
            ->fillForm(['phone_number_id' => self::PNID, 'agent_id' => $house->id])
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertSame((int) $house->id, (int) WhatsAppNumber::query()->sole()->agent_id);
    }

    public function test_writing_to_the_customer_sends_at_once_and_keeps_the_agent_quiet(): void
    {
        $admin = $this->admin();
        $thread = $this->chat($admin);
        $this->fakeMeta();
        $this->actingAs($admin);

        Livewire::test(ViewWhatsAppThread::class, ['record' => $thread->getRouteKey()])
            ->callAction('write', data: ['text' => 'We open at 9 tomorrow.'])
            ->assertHasNoActionErrors()
            ->assertNotified('Sent.');

        $out = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole();
        $this->assertSame(WhatsAppReplies::OWNER, $out->sent_by);
        $this->assertSame(WhatsAppMessage::SENT, $out->status);
        $this->assertSame('wamid.OWNER1', $out->wamid);
        $sends = $this->sends();
        $this->assertCount(1, $sends);
        $this->assertSame('+'.self::PHONE, $sends[0]->data()['to']);
        $this->assertSame('We open at 9 tomorrow.', data_get($sends[0]->data(), 'text.body'));

        $thread->refresh();
        $this->assertTrue($thread->isPaused());
        $this->assertSame(WhatsAppReplies::OWNER, $thread->paused_by);
        $this->assertEqualsWithDelta(now()->addHours(WhatsAppAccess::pauseHours())->getTimestamp(), $thread->paused_until->getTimestamp(), 5);
    }

    public function test_a_message_meta_did_not_take_is_never_sent_later(): void
    {
        $admin = $this->admin();
        $thread = $this->chat($admin);
        $this->fakeMeta(fn () => Http::response(['error' => ['message' => 'busy']], 503));
        $this->actingAs($admin);

        Livewire::test(ViewWhatsAppThread::class, ['record' => $thread->getRouteKey()])
            ->callAction('write', data: ['text' => 'Hello from the clinic.'])
            ->assertNotified('Not sent');

        $out = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole();
        $this->assertSame(WhatsAppMessage::FAILED, $out->status);
        $this->assertSame('http_503', $out->reason);

        // A message whose page stopped before it went out is not sent by the minute's run either.
        $stopped = $this->message($thread, ['direction' => WhatsAppMessage::OUT, 'body' => 'Half written', 'sent_by' => WhatsAppReplies::OWNER, 'status' => WhatsAppMessage::QUEUED]);
        $this->travel(5)->minutes();
        $this->fakeMeta();
        $this->artisan('agents:whatsapp')->assertSuccessful();

        $this->assertSame([], $this->sends());
        $this->assertSame(WhatsAppMessage::FAILED, $out->fresh()->status);
        $this->assertSame(WhatsAppMessage::FAILED, $stopped->fresh()->status);
        $this->assertSame('interrupted', $stopped->fresh()->reason);
    }

    public function test_a_message_that_was_not_sent_leaves_the_agent_as_it_was(): void
    {
        $admin = $this->admin();
        $thread = $this->chat($admin);
        $this->fakeMeta(fn () => Http::response(['error' => ['message' => 'busy']], 503));
        $this->actingAs($admin);

        Livewire::test(ViewWhatsAppThread::class, ['record' => $thread->getRouteKey()])
            ->callAction('write', data: ['text' => 'Hello from the clinic.'])
            ->assertNotified('Not sent');
        // Nothing reached the customer: the agent answers them as before.
        $this->assertFalse($thread->fresh()->isPaused());

        // A pause the business set from its phone stays as it was.
        $replies = app(WhatsAppReplies::class);
        $replies->pause($thread, WhatsAppReplies::PHONE, 1, true);
        $until = $thread->fresh()->paused_until->getTimestamp();
        $this->assertFalse($replies->ownerReply($thread->fresh(), 'Hello again.')['ok']);
        $thread->refresh();
        $this->assertSame([WhatsAppReplies::PHONE, $until], [$thread->paused_by, $thread->paused_until->getTimestamp()]);
    }

    public function test_the_chats_list_shows_a_question_left_unanswered_under_a_reaction(): void
    {
        $admin = $this->admin();
        $thread = $this->chat($admin);
        $this->message($thread, ['direction' => WhatsAppMessage::IN, 'wamid' => 'wamid.Q', 'body' => 'Do you open on Friday?', 'status' => WhatsAppMessage::SKIPPED, 'reason' => 'customer_daily']);
        $this->message($thread, ['direction' => WhatsAppMessage::IN, 'wamid' => 'wamid.R', 'type' => 'reaction', 'body' => '👍', 'status' => WhatsAppMessage::SKIPPED, 'reason' => 'reaction']);
        $quiet = WhatsAppThread::query()->create(['whatsapp_number_id' => $thread->whatsapp_number_id, 'bsuid' => 'SA.2', 'wa_id' => '966500000002', 'last_in_at' => now()]);
        $this->message($quiet, ['direction' => WhatsAppMessage::IN, 'wamid' => 'wamid.S', 'type' => 'sticker', 'status' => WhatsAppMessage::SKIPPED, 'reason' => 'sticker']);
        $this->actingAs($admin);

        $listed = fn (WhatsAppThread $t): WhatsAppThread => WhatsAppThreadResource::getEloquentQuery()->findOrFail($t->id);
        $this->assertSame('not_answered', WhatsAppThreadResource::state($listed($thread)));
        $this->assertSame('nothing', WhatsAppThreadResource::state($listed($quiet)));
        Livewire::test(ListWhatsAppThreads::class)->assertOk()->assertSee('Not answered')->assertSee('Nothing to answer');
    }

    public function test_a_number_whose_owner_is_no_longer_an_admin_can_still_be_switched_off(): void
    {
        $owner = $this->admin();
        $number = $this->chat($owner)->number;
        $owner->forceFill(['is_admin' => false])->save();
        $members = $this->agent(User::factory()->create(), ['name' => 'Huda']);
        $this->actingAs($this->admin());

        Livewire::test(EditWhatsAppNumber::class, ['record' => $number->getRouteKey()])
            ->fillForm(['agent_id' => $members->id])
            ->call('save')
            ->assertHasFormErrors(['agent_id']);

        Livewire::test(EditWhatsAppNumber::class, ['record' => $number->getRouteKey()])
            ->fillForm(['status' => false])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(WhatsAppNumber::OFF, $number->fresh()->status);
    }

    public function test_a_team_number_its_owner_disconnected_is_connected_again_when_the_admin_gives_it_an_agent(): void
    {
        $admin = $this->admin();
        $agent = $this->agent($admin);
        // As the owner's "Disconnect" on the agent's page leaves it (WhatsAppConnect::disconnect).
        $number = WhatsAppNumber::query()->create([
            'user_id' => $admin->id, 'agent_id' => null, 'phone_number_id' => self::PNID, 'display_phone_number' => '+1 555 000 1111',
            'status' => WhatsAppNumber::OFF, 'connected_via' => WhatsAppNumber::MANUAL,
            'settings' => ['disconnected_at' => now()->subHour()->toIso8601String(), 'left_agent_id' => $agent->id],
        ]);
        $this->assertTrue($number->isDisconnected());
        $this->actingAs($admin);

        Livewire::test(EditWhatsAppNumber::class, ['record' => $number->getRouteKey()])
            ->fillForm(['agent_id' => $agent->id, 'status' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $number->refresh();
        $this->assertFalse($number->isDisconnected());
        $this->assertArrayNotHasKey('left_agent_id', (array) $number->settings);
        $this->assertSame((int) $agent->id, (int) $number->agent_id);
        $this->assertSame(WhatsAppNumber::ON, $number->status);
        $this->assertSame('answers', WhatsAppNumberResource::standing($number));
    }

    public function test_the_numbers_list_reads_the_same_whatever_how_many_numbers(): void
    {
        $admin = $this->admin();
        $add = function (int $n) use ($admin): void {
            foreach (range(1, $n) as $i) {
                WhatsAppNumber::query()->create(['user_id' => $admin->id, 'agent_id' => $this->agent($admin)->id,
                    'phone_number_id' => (string) random_int(100000000, 999999999), 'status' => WhatsAppNumber::ON]);
            }
        };
        $this->actingAs($admin);
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(ListWhatsAppNumbers::class)->assertOk();

            return count(DB::getQueryLog());
        };

        $add(2);
        $two = $queries();
        $add(6);
        $this->assertLessThanOrEqual($two, $queries());
    }

    public function test_writing_is_closed_24_hours_after_the_customer_last_wrote(): void
    {
        $admin = $this->admin();
        $thread = $this->chat($admin, ['last_in_at' => now()->subHours(25)]);
        $this->fakeMeta();
        $this->actingAs($admin);

        Livewire::test(ViewWhatsAppThread::class, ['record' => $thread->getRouteKey()])
            ->assertActionDisabled('write');
        $this->assertSame(['ok' => false, 'error' => 'window'], app(WhatsAppReplies::class)->ownerReply($thread, 'Hello?'));
        $this->assertSame([], $this->sends());
    }

    public function test_the_admin_keeps_the_agent_quiet_for_the_time_chosen_and_lets_it_back(): void
    {
        $admin = $this->admin();
        $thread = $this->chat($admin, ['paused_until' => now()->addHours(12), 'paused_by' => WhatsAppReplies::PHONE]);
        $this->actingAs($admin);

        // Shorter than the pause already on: the admin's choice is what holds.
        Livewire::test(ViewWhatsAppThread::class, ['record' => $thread->getRouteKey()])
            ->callAction('pause', data: ['hours' => 1])
            ->assertHasNoActionErrors();
        $thread->refresh();
        $this->assertEqualsWithDelta(now()->addHour()->getTimestamp(), $thread->paused_until->getTimestamp(), 5);
        // A quiet time chosen, not a reply: what the customer writes meanwhile is not picked up after it.
        $this->assertSame(WhatsAppReplies::QUIET, $thread->paused_by);

        Livewire::test(ViewWhatsAppThread::class, ['record' => $thread->getRouteKey()])
            ->assertActionVisible('resume')
            ->callAction('resume');
        $this->assertFalse($thread->fresh()->isPaused());

        Livewire::test(ViewWhatsAppThread::class, ['record' => $thread->getRouteKey()])
            ->assertActionHidden('resume');
    }

    public function test_the_settings_are_saved_and_kept_in_bounds(): void
    {
        $this->actingAs($this->admin());

        Livewire::test(WhatsAppSettings::class)
            ->assertFormSet(['webhook_url' => url('/api/whatsapp/webhook'), 'whatsapp_audience' => WhatsAppAccess::ADMINS, 'whatsapp_stopped' => false, 'whatsapp_customer_daily_replies' => 40, 'whatsapp_pause_hours' => 12])
            ->fillForm([
                'whatsapp_audience' => WhatsAppAccess::MEMBERS,
                'whatsapp_stopped' => true,
                'whatsapp_customer_hourly_replies' => 50,
                'whatsapp_customer_daily_replies' => 10,
                'whatsapp_daily_replies' => 300,
                'whatsapp_pause_hours' => 6,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(WhatsAppAccess::MEMBERS, WhatsAppAccess::audience());
        $this->assertTrue(WhatsAppAccess::stopped());
        $this->assertSame(10, WhatsAppAccess::customerDailyReplies());
        // Never more in an hour than in a day.
        $this->assertSame(10, WhatsAppAccess::customerHourlyReplies());
        $this->assertSame(300, WhatsAppAccess::dailyReplies());
        $this->assertSame(6, WhatsAppAccess::pauseHours());

        // Back to only admins; and nothing but the two choices is taken.
        Livewire::test(WhatsAppSettings::class)
            ->assertFormSet(['whatsapp_audience' => WhatsAppAccess::MEMBERS])
            ->fillForm(['whatsapp_audience' => 'everyone'])
            ->call('save')
            ->assertHasFormErrors(['whatsapp_audience'])
            ->fillForm(['whatsapp_audience' => WhatsAppAccess::ADMINS])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(WhatsAppAccess::ADMINS, WhatsAppAccess::audience());
    }

    public function test_the_settings_page_says_who_can_use_it_and_which_server_settings_are_missing(): void
    {
        config(['services.whatsapp.token' => '']);
        $this->actingAs($this->admin());

        $this->get(WhatsAppSettings::getUrl())->assertOk()
            ->assertSee('Who can use it')
            ->assertSee('Only admins (until Meta approves Listen)')
            ->assertSee('All members')
            // The server settings in one block, so the space after "missing" is kept on screen.
            ->assertSee('<div><b>WHATSAPP_APP_SECRET</b>: set <span', false)
            ->assertSee('<b>WHATSAPP_TOKEN</b>: <span style="color:var(--danger-600)">missing</span> <span', false);
    }

    public function test_the_chat_page_leads_to_the_agents_conversation_by_its_address(): void
    {
        $admin = $this->admin();
        $thread = $this->chat($admin);
        $conversation = AgentConversation::create([
            'agent_id' => $thread->number->agent_id, 'user_id' => $admin->id, 'channel' => 'whatsapp', 'status' => AgentConversation::ENDED,
            'started_at' => now()->subMinutes(5), 'last_seen_at' => now()->subMinutes(4), 'ended_at' => now()->subMinutes(4),
            'reservation' => ['whatsapp_thread' => $thread->id],
        ]);
        $thread->forceFill(['agent_conversation_id' => $conversation->id])->save();
        $this->actingAs($admin);

        $url = AgentConversationResource::getUrl('view', ['record' => $conversation]);
        $this->assertStringContainsString('/'.$conversation->getRouteKey(), $url);
        $this->assertStringStartsWith('cnv_', (string) $conversation->getRouteKey());
        Livewire::test(ViewWhatsAppThread::class, ['record' => $thread->getRouteKey()])
            ->assertActionVisible('conversation')
            ->assertActionHasUrl('conversation', $url);
        $this->get($url)->assertOk();

        // Once the conversation is gone, the button is too.
        $conversation->delete();
        Livewire::test(ViewWhatsAppThread::class, ['record' => $thread->getRouteKey()])
            ->assertActionHidden('conversation');
    }

    public function test_a_reply_that_was_not_sent_is_not_counted_in_what_was_charged(): void
    {
        $admin = $this->admin();
        $thread = $this->chat($admin);
        $conversation = AgentConversation::query()->forceCreate([
            'agent_id' => $thread->number->agent_id, 'user_id' => $admin->id, 'channel' => 'whatsapp', 'status' => AgentConversation::ENDED,
            'started_at' => now()->subMinutes(5), 'last_seen_at' => now()->subMinutes(4), 'ended_at' => now()->subMinutes(4), 'settled_at' => now()->subMinutes(4),
            'credits' => 90,
            'usage' => ['chat' => true, 'replies' => 2, 'in' => 0, 'out' => 0],
            'reservation' => ['credits' => 90, 'rate' => 90, 'replies' => 2, 'max' => 10, 'whatsapp_thread' => $thread->id],
            'transcript' => [
                ['role' => 'caller', 'text' => 'hi', 'at' => 1, 'id' => 'm1'],
                ['role' => 'agent', 'text' => 'Hello!', 'at' => 2, 're' => 'm1', 'credits' => 90],
                ['role' => 'caller', 'text' => 'and?', 'at' => 3, 'id' => 'm2'],
                ['role' => 'agent', 'text' => 'Never arrived.', 'at' => 4, 're' => 'm2', 'credits' => 0, 'unsent' => true],
            ],
        ]);

        $this->assertSame('1 reply × 90 · 1 not sent, not charged', AgentConversationResource::chargedLine($conversation));
        $conversation->forceFill(['transcript' => array_slice($conversation->transcript, 0, 2), 'usage' => ['chat' => true, 'replies' => 1]])->save();
        $this->assertSame('1 reply × 90', AgentConversationResource::chargedLine($conversation->fresh()));
    }

    public function test_a_message_whose_reply_never_went_out_says_so(): void
    {
        $admin = $this->admin();
        $thread = $this->chat($admin);
        $pair = function (int $i, string $status, ?string $reason) use ($thread): void {
            $this->message($thread, ['direction' => WhatsAppMessage::IN, 'wamid' => 'wamid.IN'.$i, 'body' => 'question '.$i, 'status' => WhatsAppMessage::ANSWERED, 'reply_key' => 'k'.$i]);
            $this->message($thread, ['direction' => WhatsAppMessage::OUT, 'body' => 'Reply '.$i.'.', 'sent_by' => WhatsAppReplies::AGENT, 'status' => $status, 'reason' => $reason, 'reply_key' => 'k'.$i]);
        };
        // Left for the agent's next reply, which went out: answered there.
        $pair(1, WhatsAppMessage::FAILED, 'superseded');
        $pair(2, WhatsAppMessage::SENT, null);
        // One that may have arrived is not said to be lost.
        $pair(3, WhatsAppMessage::FAILED, 'timeout');
        // Refused by Meta for good, and one left for a next reply that never came: not answered.
        $pair(4, WhatsAppMessage::FAILED, '131026');
        $pair(5, WhatsAppMessage::FAILED, 'superseded');
        $this->actingAs($admin);

        $html = (string) $this->get(WhatsAppThreadResource::getUrl('view', ['record' => $thread]))->assertOk()
            ->assertSee(WhatsAppThreadResource::REASONS['superseded'])
            ->assertSee('Meta did not answer in time: not sent again, in case it arrived')
            ->getContent();
        $next = e('Answered in the agent\'s next reply');
        $this->assertSame(1, substr_count($html, $next));
        $this->assertSame(0, substr_count($html, 'lsa-error">'.$next), 'answered after all: not red');
        $this->assertSame(2, substr_count($html, 'Answered by the agent</span>'), 'its reply sent, or perhaps arrived');
        $this->assertSame(2, substr_count($html, '<span class="lsa-error">Answered by the agent: the reply was not sent</span>'));
        $this->get(WhatsAppThreadResource::getUrl('index'))->assertOk()->assertSee('Reply not sent')->assertSee('Left for the next reply');
    }

    public function test_a_number_says_when_the_server_settings_are_missing(): void
    {
        $admin = $this->admin();
        $this->chat($admin);
        $this->actingAs($admin);
        $this->get(WhatsAppNumberResource::getUrl('index'))->assertOk()->assertSee('Answers')->assertDontSee('Not set up');

        config(['services.whatsapp.app_secret' => '']);
        $this->get(WhatsAppNumberResource::getUrl('index'))->assertOk()
            ->assertSee('Not set up: server settings missing')
            ->assertSee('Not set up yet: WHATSAPP_APP_SECRET missing in the server settings.');
    }

    public function test_a_whatsapp_conversation_names_the_customer_and_what_its_replies_did(): void
    {
        $admin = $this->admin();
        $thread = $this->chat($admin);
        $conversation = AgentConversation::query()->forceCreate([
            'agent_id' => $thread->number->agent_id, 'user_id' => $admin->id, 'channel' => 'whatsapp', 'status' => AgentConversation::ENDED, 'end_reason' => 'replies',
            'origin' => 'https://example.com', 'page_url' => 'https://example.com/pricing',
            'started_at' => now()->subMinutes(5), 'last_seen_at' => now()->subMinutes(4), 'ended_at' => now()->subMinutes(4), 'settled_at' => now()->subMinutes(4),
            'credits' => 90,
            'usage' => ['chat' => true, 'replies' => 2, 'unsent' => 1, 'in' => 0, 'out' => 0],
            // As AgentChats::unsent() leaves it: the reply's 90 no longer held, so counted once.
            'reservation' => ['credits' => 90, 'rate' => 90, 'replies' => 2, 'max' => 2, 'period' => now()->format('Y-m'), 'billed_to_pack' => false, 'whatsapp_thread' => $thread->id],
            'transcript' => [
                ['role' => 'caller', 'text' => '(Note: the customer sent a photo.) this one', 'shown' => '[Photo] this one', 'at' => 1, 'id' => 'm1'],
                ['role' => 'agent', 'text' => 'Nice smile!', 'at' => 2, 're' => 'm1', 'credits' => 90],
                ['role' => 'caller', 'text' => 'and?', 'at' => 3, 'id' => 'm2'],
                ['role' => 'agent', 'text' => 'Never arrived.', 'at' => 4, 're' => 'm2', 'credits' => 0, 'unsent' => true, 'back' => 90],
            ],
        ]);
        $this->actingAs($admin);

        $this->get(AgentConversationResource::getUrl('view', ['record' => $conversation]))->assertOk()
            ->assertSee('WhatsApp with')
            ->assertSee('2 replies, 1 not sent')
            ->assertSee('Out of replies')
            ->assertSee('Last message')
            ->assertSee('+'.self::PHONE)
            ->assertSee(WhatsAppThreadResource::getUrl('view', ['record' => $thread]), false)
            // The customer's message as they sent it, not the note the agent read.
            ->assertSee('[Photo] this one')
            ->assertDontSee('(Note: the customer sent a photo.)')
            // Taken from the plan 180, less 90 given back: the 90 charged.
            ->assertSee('180 credits')
            ->assertSee('90 given back: 1 reply not delivered')
            ->assertDontSee('given back when it closed')
            // A website's details, never WhatsApp's (only the stored row below still holds them, as text).
            ->assertDontSee('href="https://example.com/pricing"', false)
            ->assertDontSee('Signed in as');

        // The owner's studio page shows the message as sent too.
        $html = (string) $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class])
            ->get($this->localizedRoute('voice-agents.show', ['agent' => $thread->number->agent]))->assertOk()
            ->assertSee('[Photo] this one')
            ->assertDontSee('(Note: the customer sent a photo.)')
            // The reply that never arrived is not counted, as on the usage page, nor shown as said.
            ->assertSee('1 reply · 90 credits')
            ->assertDontSee('2 replies ·')
            ->assertSee('Nice smile!')
            ->assertDontSee('Never arrived.')
            ->getContent();
        // The owner approved naming WhatsApp to members (10 December 2026): the chat says where it
        // came from, and the customer's lines are the customer's, not "You" (the site's own contact
        // button, components/whatsapp-widget, is on every page: left out here).
        $read = preg_replace(['~<div id="whatsappWidget".*?</script>~s', '~<script\b.*?</script>~s', '~<style\b.*?</style>~s'], '', $html);
        $this->assertIsString($read);
        $this->assertStringContainsString('[Photo] this one', $read);
        $this->assertStringContainsString('WhatsApp', $read);
        $this->assertStringContainsString('>Customer<', $read);
        $this->assertStringNotContainsString('Facebook', $read);
    }

    public function test_a_visit_of_two_whatsapp_conversations_says_which_replies_were_not_sent(): void
    {
        $admin = $this->admin();
        $thread = $this->chat($admin);
        $chat = fn (array $attributes): AgentConversation => AgentConversation::query()->forceCreate($attributes + [
            'agent_id' => $thread->number->agent_id, 'user_id' => $admin->id, 'channel' => 'whatsapp', 'status' => AgentConversation::ENDED,
            'last_seen_at' => now()->subMinutes(4), 'ended_at' => now()->subMinutes(4), 'settled_at' => now()->subMinutes(4),
        ]);
        $first = $chat([
            'started_at' => now()->subMinutes(30), 'credits' => 90, 'usage' => ['chat' => true, 'replies' => 1],
            'reservation' => ['credits' => 90, 'rate' => 90, 'whatsapp_thread' => $thread->id],
            'transcript' => [['role' => 'caller', 'text' => 'hi', 'at' => 1, 'id' => 'm1'], ['role' => 'agent', 'text' => 'Hello!', 'at' => 2, 're' => 'm1', 'credits' => 90]],
        ]);
        $chat([
            'started_at' => now()->subMinutes(5), 'credits' => 0, 'usage' => ['chat' => true, 'replies' => 1, 'unsent' => 1],
            'reservation' => ['credits' => 0, 'rate' => 90, 'whatsapp_thread' => $thread->id, 'visit' => $first->id],
            'transcript' => [['role' => 'caller', 'text' => 'and?', 'at' => 1, 'id' => 'm2'], ['role' => 'agent', 'text' => 'Never arrived.', 'at' => 2, 're' => 'm2', 'credits' => 0, 'unsent' => true, 'back' => 90]],
        ]);
        $this->actingAs($admin);

        $this->get(AgentConversationResource::getUrl('view', ['record' => $first]))->assertOk()
            ->assertSee('One visit of 2 conversations')
            ->assertSee('1 reply, not sent')
            ->assertSee('2 replies, 1 not sent');
    }

    public function test_a_whatsapp_conversation_in_calls_leads_to_its_chat(): void
    {
        $admin = $this->admin();
        $thread = $this->chat($admin);
        $conversation = AgentConversation::create([
            'agent_id' => $thread->number->agent_id, 'user_id' => $admin->id, 'channel' => 'whatsapp', 'status' => AgentConversation::ENDED,
            'started_at' => now()->subMinutes(5), 'last_seen_at' => now()->subMinutes(4), 'ended_at' => now()->subMinutes(4),
            'reservation' => ['whatsapp_thread' => $thread->id],
        ]);
        $this->actingAs($admin);

        $this->get(AgentConversationResource::getUrl('view', ['record' => $conversation]))->assertOk()
            ->assertSee('WhatsApp chat')
            ->assertSee(WhatsAppThreadResource::getUrl('view', ['record' => $thread]), false);
    }
}
