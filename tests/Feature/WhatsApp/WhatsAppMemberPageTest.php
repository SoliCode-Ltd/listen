<?php

namespace Tests\Feature\WhatsApp;

use App\Models\Agent;
use App\Models\AgentConversation;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Voice;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppNumber;
use App\Models\WhatsAppThread;
use App\Services\Agents\AgentChats;
use App\Services\WhatsApp\WhatsAppInbox;
use App\Services\WhatsApp\WhatsAppReplies;
use App\Support\WhatsApp\AgentWhatsApp;
use App\Support\WhatsApp\WhatsAppAccess;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\TestCase;

/**
 * WhatsApp on a member's own agent page: its section on Go live (connecting their own number
 * through Meta's sign-up, its switch, disconnecting it, its PIN), its customers in Conversations
 * (every message, why the agent did not answer one, writing to them), and the page that connects
 * a number in the phone's browser. An admin sees it always; members once "Who can use it" says
 * all members; a blocked account never. Meta is faked: nothing here reaches it.
 */
class WhatsAppMemberPageTest extends TestCase
{
    use RefreshDatabase;

    private const APP = '1219472326999392';

    private const CONFIG = '884412093551207';

    private const WABA = '102290129340398';

    private const PNID = '106540352242922';

    private const PHONE = '966501234567';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.whatsapp.app_secret' => 'test-app-secret',
            'services.whatsapp.verify_token' => 'verify-me',
            'services.whatsapp.token' => 'site-token',
            'services.whatsapp.app_id' => self::APP,
            'services.whatsapp.signup_config_id' => self::CONFIG,
        ]);
        Cache::flush();
        // Sara speaks with a woman's voice, as the studio's voice library has it.
        Voice::query()->create(['language' => 'ar', 'gender' => 'female', 'tier' => 'hd', 'display_name' => 'Fatima', 'dialect' => 'ar-EG',
            'internal_voice_id' => 'ar-Gemini-HD-Achernar', 'provider' => 'gemini', 'provider_voice_id' => 'Achernar', 'is_active' => true]);
    }

    private function owner(bool $admin = false): User
    {
        $plan = Plan::factory()->create(['slug' => 'pro-'.uniqid(), 'price_cents' => 4500, 'voice_tier' => 'hd', 'monthly_chars' => 500000, 'allow_overage' => false,
            'agents_enabled' => true, 'agent_concurrent_calls' => 20]);
        $user = User::factory()->create();
        $user->forceFill(['is_admin' => $admin])->save();
        Subscription::create(['user_id' => $user->id, 'plan_id' => $plan->id, 'status' => 'active']);

        return $user;
    }

    private function agent(User $owner, array $attributes = []): Agent
    {
        return Agent::create($attributes + [
            'user_id' => $owner->id, 'name' => 'Sara', 'business_name' => 'Cairo Smiles', 'business_type' => 'healthcare',
            'jobs' => ['answer'], 'language' => 'ar', 'dialect' => 'ar-EG', 'speaker_id' => 'ar-Gemini-HD-Achernar', 'live_voice' => 'Achernar',
            'status' => Agent::LIVE, 'max_call_seconds' => 600, 'first_message' => 'أهلًا بيك',
        ]);
    }

    private function number(Agent $agent, array $attributes = []): WhatsAppNumber
    {
        return WhatsAppNumber::query()->create($attributes + [
            'user_id' => $agent->user_id, 'agent_id' => $agent->id, 'phone_number_id' => self::PNID, 'waba_id' => self::WABA,
            'display_phone_number' => '+20 100 555 0142', 'verified_name' => 'Cairo Smiles', 'token' => 'business-token',
            'status' => WhatsAppNumber::ON, 'connected_via' => WhatsAppNumber::SIGNUP,
        ]);
    }

    private function thread(WhatsAppNumber $number, array $attributes = []): WhatsAppThread
    {
        return WhatsAppThread::query()->create($attributes + [
            'whatsapp_number_id' => $number->id, 'wa_id' => self::PHONE, 'name' => 'Mona', 'last_in_at' => now()->subMinutes(5),
        ]);
    }

    private function message(WhatsAppThread $thread, array $attributes): WhatsAppMessage
    {
        return WhatsAppMessage::query()->create($attributes + [
            'whatsapp_thread_id' => $thread->id, 'type' => 'text', 'sent_at' => now()->subMinutes(5),
        ]);
    }

    private function openToMembers(): void
    {
        SiteSetting::set('whatsapp_audience', WhatsAppAccess::MEMBERS, WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
    }

    private function agentPage(Agent $agent, string $locale = 'en'): TestResponse
    {
        app()->setLocale($locale);

        return $this->localGet($this->localizedRoute('voice-agents.show', ['agent' => $agent]));
    }

    /** A page as its link opens it, without the redirect to the visitor's saved language. */
    private function localGet(string $url, array $headers = []): TestResponse
    {
        return $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class])
            ->get($url, $headers);
    }

    private function url(string $name, Agent $agent, array $more = []): string
    {
        return $this->localizedRoute($name, ['agent' => $agent] + $more);
    }

    /**
     * Meta as the sign-up finds it: the code is the business's token, the token is this app's and
     * covers the account, the number is in it. $answers changes one call's answer, by its path.
     *
     * @param  array<string, mixed>  $answers
     */
    private function fakeMeta(array $answers = []): void
    {
        // A fresh fake each time: Http::fake keeps the earlier fakes, and the first one that answers wins.
        Http::swap(new Factory(app(Dispatcher::class)));
        Http::fake(function (HttpRequest $r) use ($answers) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            foreach ($answers as $ends => $answer) {
                if (str_ends_with($path, $ends)) {
                    return $answer instanceof \Closure ? $answer($r) : $answer;
                }
            }
            if (str_ends_with($path, '/oauth/access_token')) {
                return Http::response(['access_token' => 'business-token', 'token_type' => 'bearer']);
            }
            if (str_ends_with($path, '/debug_token')) {
                return Http::response(['data' => ['app_id' => self::APP, 'is_valid' => true, 'granular_scopes' => [
                    ['scope' => 'whatsapp_business_management', 'target_ids' => [self::WABA]],
                ]]]);
            }
            if (str_ends_with($path, '/'.self::WABA.'/phone_numbers')) {
                return Http::response(['data' => [['id' => self::PNID, 'display_phone_number' => '+20 100 555 0142', 'verified_name' => 'Cairo Smiles']]]);
            }
            if (str_ends_with($path, '/'.self::PNID) && $r->method() === 'GET') {
                return Http::response(['is_on_biz_app' => false, 'platform_type' => 'CLOUD_API', 'id' => self::PNID]);
            }

            return Http::response(['success' => true, 'messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT'.uniqid()]]]);
        });
    }

    /** @return list<string> the paths Meta was called on, in order */
    private function calls(?string $method = null): array
    {
        return Http::recorded(fn (HttpRequest $r): bool => $method === null || $r->method() === $method)
            ->map(fn (array $pair): string => $pair[0]->method().' '.parse_url($pair[0]->url(), PHP_URL_PATH))->values()->all();
    }

    private function connect(Agent $agent, array $body = []): TestResponse
    {
        return $this->postJson($this->url('voice-agents.whatsapp.connect', $agent), $body + [
            'code' => 'one-time-code', 'phone_number_id' => self::PNID, 'waba_id' => self::WABA,
        ]);
    }

    public function test_an_admin_sees_whatsapp_and_members_only_once_it_is_open_to_all_members(): void
    {
        $admin = $this->owner(true);
        $this->actingAs($admin);
        $this->agentPage($this->agent($admin))->assertOk()
            ->assertSee('Let her answer your WhatsApp')
            ->assertSee('data-ag-wa', false)
            ->assertSee('Connect WhatsApp')
            ->assertSee('data-config-id="'.self::CONFIG.'"', false)
            ->assertSee('agents-whatsapp.js', false);

        $member = $this->owner();
        $agent = $this->agent($member);
        $this->actingAs($member);
        $this->agentPage($agent)->assertOk()
            ->assertDontSee('answer your WhatsApp')
            ->assertDontSee('data-ag-wa', false)
            ->assertDontSee('agents-whatsapp.js', false);
        $this->connect($agent)->assertNotFound();
        $this->get($this->localizedRoute('voice-agents.whatsapp.page', ['agent' => $agent]))->assertNotFound();

        $this->openToMembers();
        $this->agentPage($agent)->assertOk()->assertSee('Let her answer your WhatsApp')->assertSee('Connect WhatsApp');

        // A blocked account never (the site turns it away before it gets here).
        $member->forceFill(['is_blocked' => true])->save();
        $this->actingAs($member->refresh());
        $this->connect($agent)->assertForbidden();
    }

    public function test_before_the_sign_up_is_set_up_an_admin_sees_what_is_missing_and_members_see_nothing(): void
    {
        config(['services.whatsapp.app_id' => '', 'services.whatsapp.signup_config_id' => 'not-a-number']);
        $admin = $this->owner(true);
        $this->actingAs($admin);
        $html = $this->agentPage($this->agent($admin))->assertOk()
            ->assertSee('Only you see this, as an admin')
            ->assertSee('<code>WHATSAPP_APP_ID</code>', false)
            ->assertSee('<code>WHATSAPP_SIGNUP_CONFIG_ID</code>', false)
            ->assertDontSee('data-ag-wa-connect', false)
            ->getContent();
        $this->assertMatchesRegularExpression('~<button type="button" class="ag-btn ag-btn-primary is-off" disabled>~', $html);
        // The two keys read as a sentence ("… and …").
        $this->assertStringContainsString('<code>WHATSAPP_APP_ID</code> and <code>WHATSAPP_SIGNUP_CONFIG_ID</code>', $html);

        $this->openToMembers();
        $member = $this->owner();
        $agent = $this->agent($member);
        $this->actingAs($member);
        $this->agentPage($agent)->assertOk()->assertDontSee('answer your WhatsApp')->assertDontSee('WHATSAPP_APP_ID');
        $this->connect($agent)->assertStatus(422)->assertJson(['message' => __('agents.whatsapp.errors.not_ready')]);
        Http::assertNothingSent();
    }

    public function test_connecting_checks_everything_with_meta_and_keeps_the_number(): void
    {
        $this->openToMembers();
        $member = $this->owner();
        $agent = $this->agent($member);
        $this->fakeMeta();
        $this->actingAs($member);

        $this->connect($agent)->assertOk()->assertJson(['ok' => true]);

        $number = WhatsAppNumber::query()->where('phone_number_id', self::PNID)->sole();
        $this->assertSame($member->id, (int) $number->user_id);
        $this->assertSame($agent->id, (int) $number->agent_id);
        $this->assertSame(WhatsAppNumber::SIGNUP, $number->connected_via);
        $this->assertSame(WhatsAppNumber::ON, $number->status);
        $this->assertSame('business-token', $number->accessToken());
        $this->assertSame('+20 100 555 0142', $number->display_phone_number);
        $this->assertSame('Cairo Smiles', $number->verified_name);
        $this->assertFalse($number->settings['app_kept']);
        $this->assertNotEmpty($number->settings['pin']);
        $this->assertStringNotContainsString('business-token', (string) $number->getRawOriginal('token'));

        $this->assertSame([
            'GET /v27.0/oauth/access_token',
            'GET /v27.0/debug_token',
            'GET /v27.0/'.self::WABA.'/phone_numbers',
            'GET /v27.0/'.self::PNID,
            'POST /v27.0/'.self::WABA.'/subscribed_apps',
            'POST /v27.0/'.self::PNID.'/register',
        ], $this->calls());
        // The app's own secret only where Meta asks for it, and the site's token never.
        Http::assertSent(fn (HttpRequest $r): bool => str_contains($r->url(), '/oauth/access_token')
            && $r['client_id'] === self::APP && $r['client_secret'] === 'test-app-secret' && $r['code'] === 'one-time-code');
        Http::assertNotSent(fn (HttpRequest $r): bool => $r->hasHeader('Authorization', 'Bearer site-token'));
        Http::assertSent(fn (HttpRequest $r): bool => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/register')
            && $r->hasHeader('Authorization', 'Bearer business-token') && preg_match('/^\d{6}$/', (string) $r['pin']) === 1);

        // The page now shows the number with its switch.
        $this->agentPage($agent)->assertOk()->assertSee('+20 100 555 0142')->assertSee('Sara answers on WhatsApp')->assertSee('Disconnect');
    }

    public function test_connecting_refuses_what_meta_does_not_confirm(): void
    {
        $this->openToMembers();
        $member = $this->owner();
        $agent = $this->agent($member);
        $this->actingAs($member);
        $notFound = ['message' => __('agents.whatsapp.errors.not_found')];

        // A number that is not in the account the browser named.
        $this->fakeMeta(['/'.self::WABA.'/phone_numbers' => Http::response(['data' => [['id' => '999999999999', 'display_phone_number' => '+1 555 000 0000']]])]);
        $this->connect($agent)->assertStatus(422)->assertJson($notFound);

        // A token of another app.
        $this->fakeMeta(['/debug_token' => Http::response(['data' => ['app_id' => '5555555555', 'is_valid' => true]])]);
        $this->connect($agent)->assertStatus(422)->assertJson($notFound);

        // An account the token does not cover.
        $this->fakeMeta(['/debug_token' => Http::response(['data' => ['app_id' => self::APP, 'is_valid' => true, 'granular_scopes' => [
            ['scope' => 'whatsapp_business_management', 'target_ids' => ['111111111111']],
        ]]])]);
        $this->connect($agent)->assertStatus(422)->assertJson($notFound);

        // A code Meta does not take.
        $this->fakeMeta(['/oauth/access_token' => Http::response(['error' => ['code' => 100, 'message' => 'bad code']], 400)]);
        $this->connect($agent)->assertStatus(422)->assertJson(['message' => __('agents.whatsapp.errors.failed')]);

        // IDs that are not Meta's.
        $this->connect($agent, ['phone_number_id' => '../me'])->assertStatus(422);
        $this->connect($agent, ['waba_id' => 'abc'])->assertStatus(422);

        $this->assertSame(0, WhatsAppNumber::query()->count());
        $this->assertSame([], array_values(array_filter($this->calls(), fn (string $call): bool => str_contains($call, 'subscribed_apps') || str_contains($call, '/register'))));
    }

    public function test_a_number_another_account_holds_is_refused_and_left_as_it_is(): void
    {
        $this->openToMembers();
        $other = $this->owner();
        $held = $this->number($this->agent($other));
        $member = $this->owner();
        $agent = $this->agent($member);
        $this->fakeMeta();
        $this->actingAs($member);

        $this->connect($agent)->assertStatus(422)->assertJson(['message' => __('agents.whatsapp.errors.taken')]);
        $held->refresh();
        $this->assertSame($other->id, (int) $held->user_id);
        $this->assertSame('business-token', $held->accessToken());
        $this->assertSame([], array_values(array_filter($this->calls('POST'))));
    }

    public function test_a_number_kept_on_the_business_app_is_never_registered_and_is_synced_once(): void
    {
        $this->openToMembers();
        $member = $this->owner();
        $agent = $this->agent($member);
        $this->fakeMeta(['/'.self::PNID => fn (HttpRequest $r) => $r->method() === 'GET'
            ? Http::response(['is_on_biz_app' => true, 'platform_type' => 'CLOUD_API'])
            : Http::response(['success' => true])]);
        $this->actingAs($member);

        // The browser said nothing of the app: Meta's word decides.
        $this->connect($agent, ['app_kept' => false])->assertOk();

        $number = WhatsAppNumber::query()->sole();
        $this->assertTrue($number->settings['app_kept']);
        $this->assertArrayNotHasKey('pin', $number->settings);
        $this->assertNotEmpty($number->settings['synced_at']);
        $posts = $this->calls('POST');
        $this->assertNotContains('POST /v27.0/'.self::PNID.'/register', $posts);
        $this->assertSame(2, count(array_filter($posts, fn (string $call): bool => str_ends_with($call, '/smb_app_data'))));
        Http::assertSent(fn (HttpRequest $r): bool => str_ends_with($r->url(), '/smb_app_data') && $r['sync_type'] === 'smb_app_state_sync');
        Http::assertSent(fn (HttpRequest $r): bool => str_ends_with($r->url(), '/smb_app_data') && $r['sync_type'] === 'history');

        // Replying from the phone is named in How it works.
        $this->agentPage($agent)->assertOk()->assertSee('from the WhatsApp Business app on your phone');
    }

    public function test_a_number_with_its_own_pin_waits_for_it(): void
    {
        $this->openToMembers();
        $member = $this->owner();
        $agent = $this->agent($member);
        $pins = [];
        $this->fakeMeta(['/register' => function (HttpRequest $r) use (&$pins) {
            $pins[] = (string) $r['pin'];

            return (string) $r['pin'] === '246810' ? Http::response(['success' => true]) : Http::response(['error' => ['code' => 133005, 'message' => 'Two step verification PIN Mismatch']], 400);
        }]);
        $this->actingAs($member);

        $this->connect($agent)->assertOk()->assertJson(['message' => __('agents.whatsapp.pin.needed', ['number' => self::inText('+20 100 555 0142')])]);
        $number = WhatsAppNumber::query()->sole();
        $this->assertSame(WhatsAppNumber::OFF, $number->status);
        $this->assertTrue($number->settings['needs_pin']);
        $this->agentPage($agent)->assertOk()->assertSee('Needs its PIN')->assertSee('Two-step verification PIN')->assertSee('data-ag-wa-pin-form', false);
        // The switch cannot turn it on before.
        $this->patchJson($this->url('voice-agents.whatsapp.update', $agent, ['number' => $number->id]), ['on' => true])->assertStatus(422);

        $pin = $this->url('voice-agents.whatsapp.pin', $agent, ['number' => $number->id]);
        $this->postJson($pin, ['pin' => '12345'])->assertStatus(422);
        $this->postJson($pin, ['pin' => '111111'])->assertStatus(422)->assertJson(['message' => __('agents.whatsapp.pin.wrong')]);
        $this->postJson($pin, ['pin' => '246810'])->assertOk()
            ->assertJson(['message' => self::inText('+20 100 555 0142').' is connected. Sara answers on it now.', 'state' => 'answering']);
        $number->refresh();
        $this->assertSame(WhatsAppNumber::ON, $number->status);
        $this->assertArrayNotHasKey('needs_pin', $number->settings);
        $this->assertSame('246810', decrypt($number->settings['pin'], false));
        $this->assertSame('246810', end($pins));
    }

    public function test_connecting_again_after_disconnecting_keeps_the_same_number_and_its_chats(): void
    {
        $this->openToMembers();
        $member = $this->owner();
        $agent = $this->agent($member);
        $number = $this->number($agent);
        $thread = $this->thread($number);
        $this->message($thread, ['direction' => WhatsAppMessage::IN, 'wamid' => 'wamid.IN1', 'body' => 'Hello', 'status' => WhatsAppMessage::ANSWERED]);
        $queued = $this->message($thread, ['direction' => WhatsAppMessage::OUT, 'body' => 'Waiting reply', 'sent_by' => WhatsAppReplies::AGENT, 'status' => WhatsAppMessage::QUEUED]);
        $this->fakeMeta();
        $this->actingAs($member);

        $this->deleteJson($this->url('voice-agents.whatsapp.disconnect', $agent, ['number' => $number->id]))->assertOk()
            ->assertJson(['message' => __('agents.whatsapp.disconnected', ['number' => self::inText('+20 100 555 0142')])]);
        $number->refresh();
        $this->assertSame('', $number->accessToken());
        $this->assertNull($number->agent_id);
        $this->assertSame(WhatsAppNumber::OFF, $number->status);
        $this->assertNotEmpty($number->settings['disconnected_at']);
        $this->assertSame(WhatsAppMessage::FAILED, $queued->refresh()->status);
        Http::assertSent(fn (HttpRequest $r): bool => $r->method() === 'DELETE' && str_ends_with($r->url(), '/'.self::WABA.'/subscribed_apps'));
        // Gone from Go live; its chat stays in Conversations (Mona's, whom the agent never answered
        // in a conversation of its own, too). Meta is asked to stop: no other number of the account is here.
        $this->agentPage($agent)->assertOk()->assertDontSee('Sara answers on WhatsApp')->assertSee('Connect WhatsApp')
            ->assertSee('<bdi>Mona</bdi>', false)->assertSee('Hello');
        $this->assertSame($agent->id, (int) $number->settings['left_agent_id']);

        $this->connect($agent)->assertOk();
        $this->assertSame(1, WhatsAppNumber::query()->count());
        $number->refresh();
        $this->assertSame('business-token', $number->accessToken());
        $this->assertSame($agent->id, (int) $number->agent_id);
        $this->assertArrayNotHasKey('disconnected_at', $number->settings);
        $this->assertArrayNotHasKey('left_agent_id', $number->settings);
    }

    public function test_a_number_listens_team_added_keeps_the_sites_token(): void
    {
        $admin = $this->owner(true);
        $agent = $this->agent($admin);
        $manual = $this->number($agent, ['token' => null, 'connected_via' => WhatsAppNumber::MANUAL]);
        $this->assertSame('site-token', $manual->accessToken());
        $signup = WhatsAppNumber::query()->create(['user_id' => $admin->id, 'phone_number_id' => '200000000001', 'token' => null, 'connected_via' => WhatsAppNumber::SIGNUP, 'status' => WhatsAppNumber::OFF]);
        $this->assertSame('', $signup->accessToken());
    }

    public function test_the_owner_disconnects_a_number_listens_team_added_and_meta_is_asked_nothing(): void
    {
        $this->openToMembers();
        $member = $this->owner();
        $agent = $this->agent($member);
        // Sent with the site's own token, in a WhatsApp account no other number here shares.
        $number = $this->number($agent, ['token' => null, 'connected_via' => WhatsAppNumber::MANUAL, 'waba_id' => '777000111222333']);
        $thread = $this->thread($number);
        $this->message($thread, ['direction' => WhatsAppMessage::IN, 'wamid' => 'wamid.IN1', 'body' => 'Hello', 'status' => WhatsAppMessage::ANSWERED]);
        $queued = $this->message($thread, ['direction' => WhatsAppMessage::OUT, 'body' => 'Waiting reply', 'sent_by' => WhatsAppReplies::AGENT, 'status' => WhatsAppMessage::QUEUED]);
        Http::fake();
        $this->actingAs($member);

        // Its row says who added it, and has the button and the question like any other number.
        $this->agentPage($agent)->assertOk()->assertSee('Added by Listen&#039;s team', false)
            ->assertSee('data-ag-wa-disconnect', false)
            ->assertSee('data-disconnect-url=', false)->assertSee('/whatsapp/numbers/'.$number->id.'"', false)
            ->assertSee(__('agents.whatsapp.disconnect_team'))
            ->assertDontSee(__('agents.whatsapp.disconnect_team_admin'));

        $this->deleteJson($this->url('voice-agents.whatsapp.disconnect', $agent, ['number' => $number->id]))->assertOk()
            ->assertJson(['message' => __('agents.whatsapp.disconnected', ['number' => self::inText('+20 100 555 0142')])]);
        // Nothing is asked of Meta with the site's token (that would stop Listen's own account).
        Http::assertNothingSent();
        $number->refresh();
        $this->assertNull($number->agent_id);
        $this->assertSame(WhatsAppNumber::OFF, $number->status);
        $this->assertTrue($number->isDisconnected());
        $this->assertSame($agent->id, (int) $number->settings['left_agent_id']);
        $this->assertSame(WhatsAppMessage::FAILED, $queued->refresh()->status);

        // Gone from Go live, where another number can be connected; its chat stays in Conversations.
        $this->agentPage($agent)->assertOk()->assertDontSee('Sara answers on WhatsApp')->assertDontSee('Added by Listen&#039;s team', false)
            ->assertSee('Connect WhatsApp')->assertSee('<bdi>Mona</bdi>', false)->assertSee('Hello');
        // Nothing new is kept for it, and it cannot be disconnected twice.
        $incoming = fn (string $id): array => ['object' => 'whatsapp_business_account', 'entry' => [['id' => '777000111222333', 'changes' => [[
            'field' => 'messages',
            'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '201005550142', 'phone_number_id' => self::PNID],
                'contacts' => [['profile' => ['name' => 'Mona'], 'wa_id' => self::PHONE]],
                'messages' => [['from' => self::PHONE, 'id' => $id, 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => 'Anyone there?']]]],
        ]]]]];
        $this->assertSame([], app(WhatsAppInbox::class)->receive($incoming('wamid.IN2')));
        $this->assertSame(0, WhatsAppMessage::query()->where('wamid', 'wamid.IN2')->count());
        $this->deleteJson($this->url('voice-agents.whatsapp.disconnect', $agent, ['number' => $number->id]))->assertNotFound();

        // Listen's team gives it an agent again (the admin's form saves the agent and the switch):
        // it is connected again, on the agent's page, and its messages are kept again.
        $number->forceFill(['agent_id' => $agent->id, 'status' => WhatsAppNumber::ON])->save();
        $number->refresh();
        $this->assertFalse($number->isDisconnected());
        $this->assertArrayNotHasKey('left_agent_id', (array) $number->settings);
        $this->assertSame('site-token', $number->accessToken());
        $this->agentPage($agent)->assertOk()->assertSee('Sara answers on WhatsApp')->assertSee('Added by Listen&#039;s team', false);
        app(WhatsAppInbox::class)->receive($incoming('wamid.IN3'));
        $this->assertSame(1, WhatsAppMessage::query()->where('wamid', 'wamid.IN3')->count());
        Http::assertNothingSent();
    }

    public function test_an_admin_reads_where_a_team_number_is_given_back_and_a_sign_up_number_comes_back_only_through_the_sign_up(): void
    {
        $admin = $this->owner(true);
        $agent = $this->agent($admin);
        $this->number($agent, ['token' => null, 'connected_via' => WhatsAppNumber::MANUAL]);
        $this->actingAs($admin);
        $this->agentPage($agent)->assertOk()->assertSee(__('agents.whatsapp.disconnect_team_admin'))->assertDontSee(__('agents.whatsapp.disconnect_team'));
        $this->agentPage($agent, 'ar')->assertOk()->assertSee(__('agents.whatsapp.disconnect_team_admin', [], 'ar'));

        // One its owner connected and disconnected has no token: an agent chosen for it in the
        // admin does not bring it back (only Meta's sign-up does, with a token of its own).
        $own = WhatsAppNumber::query()->create(['user_id' => $admin->id, 'phone_number_id' => '200000000002', 'token' => null, 'connected_via' => WhatsAppNumber::SIGNUP,
            'status' => WhatsAppNumber::OFF, 'settings' => ['disconnected_at' => now()->subDay()->toIso8601String(), 'left_agent_id' => $agent->id]]);
        $own->forceFill(['agent_id' => $agent->id])->save();
        $this->assertTrue($own->refresh()->isDisconnected());
    }

    public function test_after_disconnecting_without_the_sign_up_keys_an_admin_reads_what_is_missing_and_a_member_sees_no_section(): void
    {
        // The sign-up is not set up: no number can be connected from the page yet.
        config(['services.whatsapp.app_id' => '', 'services.whatsapp.signup_config_id' => '']);
        $this->openToMembers();
        Http::fake();
        foreach ([true, false] as $isAdmin) {
            $owner = $this->owner($isAdmin);
            $agent = $this->agent($owner);
            $number = $this->number($agent, ['token' => null, 'connected_via' => WhatsAppNumber::MANUAL, 'phone_number_id' => '30000000000'.(int) $isAdmin]);
            $this->actingAs($owner);
            $this->agentPage($agent)->assertOk()->assertSee('data-ag-wa-disconnect', false)->assertDontSee('Connect another number');
            $this->deleteJson($this->url('voice-agents.whatsapp.disconnect', $agent, ['number' => $number->id]))->assertOk();

            $page = $this->agentPage($agent)->assertOk()->assertDontSee('data-ag-wa-disconnect', false)->assertDontSee('data-ag-wa-connect', false);
            if ($isAdmin) {
                // The button is there, switched off, with the two keys to set.
                $page->assertSee('id="ag-whatsapp"', false)->assertSee('WHATSAPP_APP_ID')->assertSee('WHATSAPP_SIGNUP_CONFIG_ID')->assertSee('is-off" disabled', false);
            } else {
                $page->assertDontSee('id="ag-whatsapp"', false)->assertDontSee('WHATSAPP_APP_ID');
            }
        }
        Http::assertNothingSent();
    }

    public function test_how_it_works_is_a_title_over_each_rule_and_its_last_row_opens_the_chats(): void
    {
        $this->openToMembers();
        $member = $this->owner();
        $agent = $this->agent($member);
        $this->actingAs($member);

        // Not connected yet: each point under its own title, beside the steps.
        $this->agentPage($agent)->assertOk()
            ->assertSeeInOrder(['The same knowledge', 'The customer writes first', 'Step in any time', 'Photos and voice notes', 'Connect WhatsApp']);

        // Connected: rows like the number's own, in both languages, the last one opening the chats.
        $this->number($agent);
        foreach (['en' => ['The customer writes first', 'Step in any time', 'Photos and voice notes', 'WhatsApp chats'], 'ar' => ['يبدأ العميل دائمًا', 'تدخّل متى شئت', 'الصور والرسائل الصوتية', 'محادثات واتساب']] as $locale => $titles) {
            $html = $this->agentPage($agent, $locale)->assertOk()->getContent();
            $this->assertSame(1, substr_count($html, 'class="ag-sites-list ag-wa-how"'), $locale);
            $how = substr($html, strpos($html, 'class="ag-sites-list ag-wa-how"'));
            $how = substr($how, 0, strpos($how, '</ul>'));
            $this->assertSame(4, substr_count($how, '<li'), $locale);
            $this->assertStringContainsString('data-ag-tab-go="conversations"', $how);
            $last = -1;
            foreach ($titles as $title) {
                $at = strpos($how, '<b>'.e($title).'</b>');
                $this->assertNotFalse($at, $locale.': '.$title);
                $this->assertGreaterThan($last, $at, $locale.': '.$title);
                $last = $at;
            }
            // The old two-column list and its separate button are gone.
            $this->assertStringNotContainsString('class="ag-wa-points"', substr($html, strpos($html, 'data-ag-wa-number')));
        }
    }

    public function test_the_switch_turns_answering_off_and_on(): void
    {
        $this->openToMembers();
        $member = $this->owner();
        $agent = $this->agent($member);
        $number = $this->number($agent);
        $this->fakeMeta();
        $this->actingAs($member);
        $url = $this->url('voice-agents.whatsapp.update', $agent, ['number' => $number->id]);

        $this->patchJson($url, ['on' => false])->assertOk()->assertJson(['state' => 'off', 'on' => false, 'label' => 'Off', 'why' => null]);
        $this->assertSame(WhatsAppNumber::OFF, $number->refresh()->status);
        $this->assertSame([], $this->calls());
        $this->patchJson($url, ['on' => true])->assertOk()->assertJson(['state' => 'answering', 'on' => true, 'overall' => ['pill' => 'is-live'], 'message' => 'Sara answers on WhatsApp now.']);
        $this->assertSame(WhatsAppNumber::ON, $number->refresh()->status);
        // Switched on, Meta is asked again to send the account's messages here (another number of the account may have stopped them).
        $this->assertSame(['POST /v27.0/'.self::WABA.'/subscribed_apps'], $this->calls());

        // A paused agent: the number stays on, the switch's line and the message say it does not
        // answer yet, and the band says why.
        $agent->forceFill(['status' => Agent::PAUSED])->save();
        $nb = "\u{00A0}";
        $this->patchJson($url, ['on' => false])->assertOk();
        $this->patchJson($url, ['on' => true])->assertOk()->assertJson(['state' => 'paused'])
            ->assertJsonPath('message', 'Switched on, but Sara can\'t answer yet: see why below.')
            ->assertJsonPath('switch_line', 'On, but Sara can\'t answer yet: see why below.')
            ->assertJsonPath('why', "Sara is paused, so doesn't answer here. Press “Go{$nb}live{$nb}again” on the agent's page to start the replies.");
    }

    public function test_every_change_is_the_owners_own(): void
    {
        $this->openToMembers();
        $owner = $this->owner();
        $agent = $this->agent($owner);
        $number = $this->number($agent);
        $thread = $this->thread($number);
        $stranger = $this->owner();
        $theirs = $this->agent($stranger);
        Http::fake();

        // Another member, on the owner's agent.
        $this->actingAs($stranger);
        $this->connect($agent)->assertNotFound();
        $this->patchJson($this->url('voice-agents.whatsapp.update', $agent, ['number' => $number->id]), ['on' => false])->assertNotFound();
        $this->deleteJson($this->url('voice-agents.whatsapp.disconnect', $agent, ['number' => $number->id]))->assertNotFound();
        $this->postJson($this->url('voice-agents.whatsapp.write', $agent, ['thread' => $thread->id]), ['text' => 'Hi'])->assertNotFound();
        $this->postJson($this->url('voice-agents.whatsapp.resume', $agent, ['thread' => $thread->id]))->assertNotFound();
        // ... or on their own agent with the owner's number and customer.
        $this->patchJson($this->url('voice-agents.whatsapp.update', $theirs, ['number' => $number->id]), ['on' => false])->assertNotFound();
        $this->postJson($this->url('voice-agents.whatsapp.write', $theirs, ['thread' => $thread->id]), ['text' => 'Hi'])->assertNotFound();

        $this->assertSame(WhatsAppNumber::ON, $number->refresh()->status);
        $this->assertSame(0, WhatsAppMessage::query()->count());
        Http::assertNothingSent();
    }

    public function test_conversations_show_each_customer_with_every_message_and_why_one_was_not_answered(): void
    {
        $this->openToMembers();
        $member = $this->owner();
        $agent = $this->agent($member);
        $number = $this->number($agent, ['settings' => ['app_kept' => true]]);
        $thread = $this->thread($number);
        $this->message($thread, ['direction' => WhatsAppMessage::IN, 'wamid' => 'wamid.IN1', 'body' => '<b>Do you accept insurance?</b>', 'status' => WhatsAppMessage::ANSWERED]);
        $this->message($thread, ['direction' => WhatsAppMessage::OUT, 'body' => 'We work with most insurers.', 'sent_by' => WhatsAppReplies::AGENT, 'status' => WhatsAppMessage::READ]);
        $this->message($thread, ['direction' => WhatsAppMessage::OUT, 'body' => 'This is Dr. Hany, send me your card.', 'sent_by' => WhatsAppReplies::PHONE, 'status' => WhatsAppMessage::SENT]);
        $this->message($thread, ['direction' => WhatsAppMessage::IN, 'wamid' => 'wamid.IN2', 'type' => 'image', 'body' => 'my card', 'status' => WhatsAppMessage::SKIPPED, 'reason' => 'paused']);
        $this->message($thread, ['direction' => WhatsAppMessage::IN, 'wamid' => 'wamid.IN3', 'body' => 'hello?', 'status' => WhatsAppMessage::SKIPPED, 'reason' => 'credits']);
        $this->message($thread, ['direction' => WhatsAppMessage::IN, 'wamid' => 'wamid.IN4', 'type' => 'reaction', 'body' => '👍', 'status' => WhatsAppMessage::SKIPPED, 'reason' => 'empty']);
        $thread->forceFill(['paused_until' => now()->addHours(3), 'paused_by' => WhatsAppReplies::PHONE])->save();
        // A website chat beside it, and the owner's own test.
        AgentConversation::query()->forceCreate(['agent_id' => $agent->id, 'user_id' => $member->id, 'channel' => 'chat', 'status' => AgentConversation::ENDED,
            'started_at' => now()->subHour(), 'transcript' => [['role' => 'caller', 'text' => 'What time do you close?', 'at' => 1], ['role' => 'agent', 'text' => 'At 9 pm.', 'at' => 2]]]);
        AgentConversation::query()->forceCreate(['agent_id' => $agent->id, 'user_id' => $member->id, 'channel' => 'test', 'status' => AgentConversation::ENDED,
            'started_at' => now()->subHours(2), 'transcript' => [['role' => 'caller', 'text' => 'Testing one two', 'at' => 1]]]);
        $this->actingAs($member);

        $html = $this->agentPage($agent)->assertOk()
            ->assertSee('ag-wa-chat', false)
            ->assertSee('<bdi>Mona</bdi>', false)
            ->assertSee('dir="ltr" class="is-beside">+'.self::PHONE.'</a>', false)
            ->assertSee('&lt;b&gt;Do you accept insurance?&lt;/b&gt;', false)
            ->assertDontSee('<b>Do you accept insurance?</b>', false)
            ->assertSee('We work with most insurers.')
            ->assertSee('You · from your phone')
            ->assertSee('This is Dr. Hany, send me your card.')
            ->assertSee('Photo · see it in WhatsApp on your phone')
            ->assertSee('>my card<', false)
            ->assertSee('Not answered: Sara was quiet, because you wrote to them')
            ->assertSee('Not answered: no credits were left')
            ->assertSee('Sara stays quiet with this customer until')
            ->assertSee('Let Sara answer again')
            ->assertSee('Write to Mona…')
            ->assertSee('What time do you close?')
            ->assertSee('Testing one two')
            ->assertDontSee('Chat (messages)')
            ->getContent();
        // A reaction is shown, never "not answered".
        $this->assertSame(2, substr_count($html, 'class="ag-wa-note"'));
        // The website's visitor is the customer; "You" only in the owner's own test.
        $this->assertMatchesRegularExpression('~<small>Customer</small>What time do you close\?~', $html);
        $this->assertMatchesRegularExpression('~<small>You</small>Testing one two~', $html);
        // Three conversations in the tab: the WhatsApp customer, the chat, the test.
        $this->assertMatchesRegularExpression('~data-ag-tab="conversations".*?<small class="ag-tab-count">3</small>~s', $html);
    }

    public function test_the_owner_writes_to_a_customer_and_lets_the_agent_answer_again(): void
    {
        $this->openToMembers();
        $member = $this->owner();
        $agent = $this->agent($member);
        $number = $this->number($agent);
        $thread = $this->thread($number);
        $this->message($thread, ['direction' => WhatsAppMessage::IN, 'wamid' => 'wamid.IN1', 'body' => 'Hello', 'status' => WhatsAppMessage::ANSWERED]);
        $this->fakeMeta();
        $this->actingAs($member);

        $this->postJson($this->url('voice-agents.whatsapp.write', $agent, ['thread' => $thread->id]), ['text' => '  Hi Mona, this is the clinic.  '])->assertOk()
            ->assertJson(['ok' => true, 'text' => 'Hi Mona, this is the clinic.', 'label' => 'You']);
        $out = WhatsAppMessage::query()->where('direction', WhatsAppMessage::OUT)->sole();
        $this->assertSame(WhatsAppReplies::OWNER, $out->sent_by);
        $this->assertTrue($thread->refresh()->isPaused());
        Http::assertSent(fn (HttpRequest $r): bool => str_ends_with($r->url(), '/'.self::PNID.'/messages') && $r->hasHeader('Authorization', 'Bearer business-token'));

        $this->postJson($this->url('voice-agents.whatsapp.resume', $agent, ['thread' => $thread->id]))->assertOk();
        $this->assertFalse($thread->refresh()->isPaused());

        // After 24 hours WhatsApp allows no message until the customer writes again.
        $thread->forceFill(['last_in_at' => now()->subHours(25)])->save();
        $this->postJson($this->url('voice-agents.whatsapp.write', $agent, ['thread' => $thread->id]), ['text' => 'Still there?'])->assertStatus(422)
            ->assertJson(['message' => __('agents.whatsapp.errors.window')]);
        $this->agentPage($agent)->assertOk()->assertSee(__('agents.whatsapp.closed'))->assertDontSee('data-ag-wa-write', false);
    }

    /** A number inside a sentence, kept in one piece (WhatsAppNumber::labelInText). */
    private static function inText(string $number): string
    {
        return "\u{2066}".$number."\u{2069}";
    }

    public function test_the_arabic_page_speaks_of_a_womans_voice_as_she(): void
    {
        $admin = $this->owner(true);
        $agent = $this->agent($admin);
        $this->number($agent);
        $this->actingAs($admin);

        $this->agentPage($agent, 'ar')->assertOk()
            ->assertSee('دعها تردّ على واتساب')
            ->assertSee('Sara تردّ على واتساب')
            ->assertDontSee('دعه يردّ على واتساب');
    }

    public function test_from_the_app_connecting_opens_in_the_phones_browser(): void
    {
        $this->openToMembers();
        $member = $this->owner();
        $agent = $this->agent($member);
        $this->actingAs($member);
        // The Android app (the iPhone app first asks its AI question, as on every page: InAppMode).
        $app = ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) ListenApp/1.4.0 (Android)'];

        $page = $this->localizedRoute('voice-agents.whatsapp.page', ['agent' => $agent]);
        $this->localGet($this->url('voice-agents.whatsapp.browser', $agent))->assertRedirect($page);
        $this->localGet($this->url('voice-agents.whatsapp.browser', $agent), $app)->assertOk()->assertSee('data-app-open-web', false);

        // In the browser, the same section with Meta's sign-up.
        $this->localGet($page)->assertOk()->assertSee('Connect WhatsApp to Sara')->assertSee('data-ag-wa-connect', false);
    }

    public function test_the_privacy_policy_says_what_whatsapp_keeps_in_both_languages(): void
    {
        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            $this->getLocalizedRoute('legal.privacy')->assertOk()
                ->assertSee(__('ui.legal.privacy.s1_18', [], $locale))
                ->assertSee(__('ui.legal.privacy.s5_whatsapp', [], $locale));
        }
        $this->assertStringContainsString('WhatsApp', __('ui.legal.privacy.s5_whatsapp', [], 'en'));
        $this->assertStringContainsString('واتساب', __('ui.legal.privacy.s5_whatsapp', [], 'ar'));
    }

    public function test_every_whatsapp_line_is_in_english_and_arabic(): void
    {
        $flat = function (array $lines, string $prefix = '') use (&$flat): array {
            $out = [];
            foreach ($lines as $key => $value) {
                $out += is_array($value) ? $flat($value, $prefix.$key.'.') : [$prefix.$key => $value];
            }

            return $out;
        };
        $en = $flat((array) trans('agents.whatsapp', [], 'en'));
        $ar = $flat((array) trans('agents.whatsapp', [], 'ar'));
        // A woman's-voice form (_female) may be in one language only (Arabic has many, English few).
        $base = fn (array $lines): array => array_filter($lines, fn (string $key): bool => ! str_ends_with($key, '_female'), ARRAY_FILTER_USE_KEY);
        $enBase = $base($en);
        $arBase = $base($ar);
        $this->assertSame([], array_keys(array_diff_key($enBase, $arBase)), 'missing in Arabic');
        $this->assertSame([], array_keys(array_diff_key($arBase, $enBase)), 'missing in English');
        foreach ([$en, $ar] as $lines) {
            foreach (array_keys($lines) as $key) {
                if (str_ends_with($key, '_female')) {
                    $this->assertArrayHasKey(substr($key, 0, -7), $lines, $key.' has no line to replace');
                }
            }
        }
        // Placeholders match: each line its other language's, and a woman's-voice form its own line's.
        $pairs = [];
        foreach ($enBase as $key => $line) {
            $pairs[$key] = [$line, $ar[$key]];
        }
        foreach (['en' => $en, 'ar' => $ar] as $locale => $lines) {
            foreach ($lines as $key => $line) {
                if (str_ends_with($key, '_female')) {
                    $pairs[$locale.':'.$key] = [$line, $lines[substr($key, 0, -7)]];
                }
            }
        }
        foreach ($pairs as $key => [$line, $other]) {
            preg_match_all('/:([a-z_]+)/', $line, $a);
            preg_match_all('/:([a-z_]+)/', $other, $b);
            sort($a[1]);
            sort($b[1]);
            $this->assertSame(array_unique($a[1]), array_unique($b[1]), $key);
        }
        // No other company is named in these lines (WhatsApp is, at the owner's request).
        foreach ($en + $ar as $key => $line) {
            $this->assertDoesNotMatchRegularExpression('/facebook|meta\b|ميتا|فيسبوك/i', $line, $key);
        }
    }

    public function test_once_whatsapp_is_for_admins_again_a_members_chats_no_longer_name_it(): void
    {
        $this->openToMembers();
        $member = $this->owner();
        $agent = $this->agent($member);
        $thread = $this->thread($this->number($agent));
        AgentConversation::query()->forceCreate(['agent_id' => $agent->id, 'user_id' => $member->id, 'channel' => 'whatsapp', 'status' => AgentConversation::ENDED,
            'started_at' => now()->subMinutes(20), 'reservation' => ['whatsapp_thread' => $thread->id],
            'transcript' => [['role' => 'caller', 'text' => 'Are you open on Friday?', 'at' => 1], ['role' => 'agent', 'text' => 'Yes, from 2 pm.', 'at' => 2]]]);
        $this->actingAs($member);

        // The owner closes WhatsApp to members again: the chat stays, as a plain chat.
        SiteSetting::set('whatsapp_audience', WhatsAppAccess::ADMINS, WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
        $html = $this->agentPage($agent)->assertOk()
            ->assertSee('Are you open on Friday?')
            ->assertSee('Chat (messages)')
            ->assertDontSee('ag-convo-icon is-wa', false)
            ->assertDontSee('agents-whatsapp.css', false)
            ->getContent();
        $read = preg_replace(['~<div id="whatsappWidget".*?</script>~s', '~<script\b.*?</script>~s', '~<style\b.*?</style>~s'], '', $html);
        $this->assertStringNotContainsString('WhatsApp', (string) $read);

        $this->agentPage($agent, 'ar')->assertOk()->assertSee('محادثة (رسائل)')->assertDontSee('ag-convo-icon is-wa', false);
    }

    public function test_a_disconnected_number_keeps_nothing_new_but_its_failed_replies_still_count(): void
    {
        $member = $this->owner();
        $agent = $this->agent($member);
        $number = $this->number($agent, ['token' => null, 'agent_id' => null, 'status' => WhatsAppNumber::OFF,
            'settings' => ['disconnected_at' => now()->subHour()->toIso8601String(), 'left_agent_id' => $agent->id]]);
        $thread = $this->thread($number);
        $sent = $this->message($thread, ['direction' => WhatsAppMessage::OUT, 'wamid' => 'wamid.OUT1', 'body' => 'Before', 'sent_by' => WhatsAppReplies::AGENT, 'status' => WhatsAppMessage::SENT]);
        Http::fake();
        $value = fn (array $more): array => ['object' => 'whatsapp_business_account', 'entry' => [['id' => self::WABA, 'changes' => [[
            'field' => $more['field'] ?? 'messages',
            'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '201005550142', 'phone_number_id' => self::PNID]] + $more['value'],
        ]]]]];

        $waiting = app(WhatsAppInbox::class)->receive($value(['value' => [
            'contacts' => [['profile' => ['name' => 'Mona'], 'wa_id' => self::PHONE]],
            'messages' => [['from' => self::PHONE, 'id' => 'wamid.IN9', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => 'Anyone there?']]],
            'statuses' => [['id' => 'wamid.OUT1', 'status' => 'failed', 'timestamp' => (string) now()->getTimestamp(), 'recipient_id' => self::PHONE,
                'errors' => [['code' => 131026, 'title' => 'Message undeliverable']]]],
        ]]));
        app(WhatsAppInbox::class)->receive($value(['field' => 'smb_message_echoes', 'value' => [
            'message_echoes' => [['from' => '201005550142', 'to' => self::PHONE, 'id' => 'wamid.ECHO1', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => 'From the phone']]],
        ]]));

        $this->assertSame([], $waiting);
        $this->assertSame(0, WhatsAppMessage::query()->whereIn('wamid', ['wamid.IN9', 'wamid.ECHO1'])->count());
        $this->assertSame(WhatsAppMessage::FAILED, $sent->refresh()->status);
    }

    public function test_disconnecting_leaves_meta_sending_while_another_number_of_the_account_is_here(): void
    {
        $this->openToMembers();
        $member = $this->owner();
        $agent = $this->agent($member);
        $number = $this->number($agent);
        // A second number of the same WhatsApp account, switched off.
        $this->number($agent, ['phone_number_id' => '106540352242999', 'display_phone_number' => '+20 100 555 0199', 'status' => WhatsAppNumber::OFF]);
        $this->fakeMeta();
        $this->actingAs($member);

        $this->deleteJson($this->url('voice-agents.whatsapp.disconnect', $agent, ['number' => $number->id]))->assertOk();
        $this->assertSame([], $this->calls('DELETE'));
        $this->assertNotEmpty($number->refresh()->settings['disconnected_at']);
    }

    public function test_a_registration_that_fails_undoes_the_subscription_unless_the_account_is_shared(): void
    {
        $this->openToMembers();
        $member = $this->owner();
        $agent = $this->agent($member);
        $this->fakeMeta(['/register' => Http::response(['error' => ['code' => 1, 'message' => 'An unknown error occurred']], 500)]);
        $this->actingAs($member);

        $this->connect($agent)->assertStatus(422)->assertJson(['message' => __('agents.whatsapp.errors.failed')]);
        $this->assertSame(0, WhatsAppNumber::query()->count());
        $this->assertSame(['DELETE /v27.0/'.self::WABA.'/subscribed_apps'], $this->calls('DELETE'));

        // Another number of the same account is connected here: Meta keeps sending.
        $this->number($agent, ['phone_number_id' => '106540352242999', 'display_phone_number' => '+20 100 555 0199']);
        $this->fakeMeta(['/register' => Http::response(['error' => ['code' => 1, 'message' => 'An unknown error occurred']], 500)]);
        $this->connect($agent)->assertStatus(422);
        $this->assertSame([], $this->calls('DELETE'));
    }

    public function test_when_the_browser_did_not_hear_which_number_meta_says_it_if_there_is_one(): void
    {
        $this->openToMembers();
        $member = $this->owner();
        $agent = $this->agent($member);
        $this->actingAs($member);
        $two = Http::response(['data' => [
            ['id' => self::PNID, 'display_phone_number' => '+20 100 555 0142', 'verified_name' => 'Cairo Smiles'],
            ['id' => '106540352242999', 'display_phone_number' => '+20 100 555 0199', 'verified_name' => 'Cairo Smiles'],
        ]]);

        // Two numbers in the account: which one is not guessed.
        $this->fakeMeta(['/'.self::WABA.'/phone_numbers' => $two]);
        $this->connect($agent, ['phone_number_id' => null, 'waba_id' => null])->assertStatus(422)->assertJson(['message' => __('agents.whatsapp.errors.which')]);
        // Two accounts covered by the token, and none named: not guessed either.
        $this->fakeMeta(['/debug_token' => Http::response(['data' => ['app_id' => self::APP, 'is_valid' => true, 'granular_scopes' => [
            ['scope' => 'whatsapp_business_management', 'target_ids' => [self::WABA, '102290129340111']],
        ]]])]);
        $this->connect($agent, ['phone_number_id' => null, 'waba_id' => null])->assertStatus(422)->assertJson(['message' => __('agents.whatsapp.errors.which')]);
        // An account with no number yet.
        $this->fakeMeta(['/'.self::WABA.'/phone_numbers' => Http::response(['data' => []])]);
        $this->connect($agent, ['phone_number_id' => null])->assertStatus(422)->assertJson(['message' => __('agents.whatsapp.errors.no_number')]);
        $this->assertSame(0, WhatsAppNumber::query()->count());
        $this->assertSame([], array_values(array_filter($this->calls(), fn (string $call): bool => str_contains($call, 'subscribed_apps') || str_contains($call, '/register'))));

        // One account, one number: that one.
        $this->fakeMeta();
        $this->connect($agent, ['phone_number_id' => null, 'waba_id' => null])->assertOk();
        $number = WhatsAppNumber::query()->sole();
        $this->assertSame([self::PNID, self::WABA], [$number->phone_number_id, $number->waba_id]);
    }

    public function test_a_number_another_account_left_is_refused_with_its_own_words(): void
    {
        $this->openToMembers();
        $other = $this->owner();
        $this->number($this->agent($other), ['token' => null, 'agent_id' => null, 'status' => WhatsAppNumber::OFF,
            'settings' => ['disconnected_at' => now()->subDay()->toIso8601String()]]);
        $member = $this->owner();
        $agent = $this->agent($member);
        $this->fakeMeta();
        $this->actingAs($member);

        $this->connect($agent)->assertStatus(422)->assertJson(['message' => __('agents.whatsapp.errors.taken_before')]);
        $this->assertSame($other->id, (int) WhatsAppNumber::query()->sole()->user_id);
    }

    public function test_connected_says_whether_the_agent_answers_yet(): void
    {
        $this->openToMembers();
        $member = $this->owner();
        $agent = $this->agent($member, ['status' => Agent::DRAFT]);
        $this->fakeMeta();
        $this->actingAs($member);

        $this->connect($agent)->assertOk()->assertJson(['message' => self::inText('+20 100 555 0142').' is connected, but Sara can\'t answer on it yet: see why below.']);
    }

    public function test_the_connect_page_says_connected_only_just_after_a_number_is_connected(): void
    {
        $this->openToMembers();
        $member = $this->owner();
        $agent = $this->agent($member);
        $this->fakeMeta();
        $this->actingAs($member);
        $page = $this->localizedRoute('voice-agents.whatsapp.page', ['agent' => $agent]);

        $this->localGet($page)->assertOk()->assertSee('Connect WhatsApp to Sara')->assertDontSee(__('agents.whatsapp.page.done'))
            // One heading on the page: the section's own is left out.
            ->assertDontSee('answer your WhatsApp');
        $this->connect($agent)->assertOk();
        $this->localGet($page)->assertOk()->assertSee(__('agents.whatsapp.page.done'))->assertSee('WhatsApp for Sara');
        $this->localGet($page)->assertOk()->assertDontSee(__('agents.whatsapp.page.done'));
    }

    public function test_credits_for_one_reply_are_not_enough_to_answer_a_new_customer(): void
    {
        $member = $this->owner();
        $agent = $this->agent($member);
        $number = $this->number($agent);
        $this->partialMock(AgentChats::class, fn ($mock) => $mock->shouldReceive('affordableReplies')->andReturn(1));
        $this->assertSame('credits', AgentWhatsApp::state($number, $agent));

        $this->partialMock(AgentChats::class, fn ($mock) => $mock->shouldReceive('affordableReplies')->andReturn(2));
        $this->assertSame('answering', AgentWhatsApp::state($number, $agent));
    }

    public function test_times_are_the_businesss_own_and_hours_are_counted_in_each_language(): void
    {
        // Thursday 10 December 2026, 21:30 in London; 23:30 in Cairo, where the agent's business is.
        $this->travelTo(Carbon::parse('2026-12-10 21:30:00', 'UTC'));
        $this->openToMembers();
        $member = $this->owner();
        $agent = $this->agent($member);
        $thread = $this->thread($this->number($agent));
        $this->message($thread, ['direction' => WhatsAppMessage::IN, 'wamid' => 'wamid.IN1', 'body' => 'Late question', 'status' => WhatsAppMessage::ANSWERED, 'sent_at' => now()->subMinutes(5)]);
        $this->message($thread, ['direction' => WhatsAppMessage::IN, 'wamid' => 'wamid.IN0', 'body' => 'Monday question', 'status' => WhatsAppMessage::ANSWERED, 'sent_at' => now()->subDays(3)]);
        $this->message($thread, ['direction' => WhatsAppMessage::IN, 'wamid' => 'wamid.INOLD', 'body' => 'Old question', 'status' => WhatsAppMessage::ANSWERED, 'sent_at' => now()->subDays(20)]);
        $this->fakeMeta();
        $this->actingAs($member);

        $this->agentPage($agent)->assertOk()->assertSee('11:25 pm')->assertDontSee('9:25 pm')->assertSee('Mon 11:30 pm')->assertSee('20 Nov, 11:30 pm');
        // The reply written now carries the same clock.
        $this->postJson($this->url('voice-agents.whatsapp.write', $agent, ['thread' => $thread->id]), ['text' => 'Yes'])->assertOk()->assertJson(['at' => '11:30 pm']);
        $this->agentPage($agent, 'ar')->assertOk()->assertSee('الاثنين')->assertDontSee('>اثنين ', false);

        // The quiet hours as each language counts them.
        SiteSetting::set('whatsapp_pause_hours', 1, WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
        $this->agentPage($agent)->assertOk()->assertSee("for 1\u{00A0}hour,", false);
        SiteSetting::set('whatsapp_pause_hours', 2, WhatsAppAccess::GROUP);
        SiteSetting::flushGroupCache(WhatsAppAccess::GROUP);
        $this->agentPage($agent, 'ar')->assertOk()->assertSee('عن الرد عليه ساعتين');
    }

    public function test_numbers_inside_sentences_keep_their_order_and_each_switch_names_its_number(): void
    {
        $admin = $this->owner(true);
        $agent = $this->agent($admin);
        $this->number($agent);
        $this->number($agent, ['phone_number_id' => '106540352242999', 'display_phone_number' => '+20 100 555 0199']);
        $this->actingAs($admin);

        $this->agentPage($agent, 'ar')->assertOk()
            ->assertSee('تفصل '.self::inText('+20 100 555 0142').'؟')
            ->assertSee('Sara تردّ على '.self::inText('+20 100 555 0199'))
            ->assertSee('ag-wa-numbers is-many', false)
            ->assertSee('autocomplete="off"', false);
    }
}
