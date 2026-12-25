<?php

namespace Tests\Feature;

use App\Models\AudioGeneration;
use App\Models\DemoVoiceGeneration;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\PlanAccessService;
use App\Services\Referral\DemoRewardLedgerService;
use App\Support\DemoAllowance;
use App\Support\DemoInvite;
use App\Support\FreeAllowance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The studio leads a member without credits to the free demo while characters are left there (App\Support\DemoInvite). */
class DemoInviteTest extends TestCase
{
    use RefreshDatabase;

    private const CARD = '<section class="demo-invite" data-demo-invite>';

    protected function setUp(): void
    {
        parent::setUp();

        Plan::factory()->create(['slug' => 'free', 'name' => 'Free', 'price_cents' => 0, 'monthly_chars' => 10000]);
        Plan::factory()->create(['slug' => 'starter', 'name' => 'Starter', 'price_cents' => 900, 'monthly_chars' => 500000, 'voice_tier' => 'hd']);
        SiteSetting::set(FreeAllowance::NEW_MEMBERS_KEY, '0');
        SiteSetting::set(DemoAllowance::SETTING_KEY, '300');
    }

    public function test_a_new_member_is_led_to_the_demo_from_the_studio_and_the_overview(): void
    {
        $page = $this->studio($this->member());

        $this->assertSame(2, substr_count($page->getContent(), self::CARD));
        $page->assertSee(__('ui.demo_invite.title'))
            ->assertSee('<strong dir="ltr" data-free-left>300</strong>', false)
            // One way to it: the Overview leads to the studio, and the studio makes the voice itself.
            ->assertSee('<a class="demo-invite-go" href="#generateVoiceSection" data-dashboard-go="generateVoiceSection">', false)
            ->assertSee('js/demo-device.js', false)
            // One message at the button: the free characters it counts, never "0 credits".
            ->assertSee('<span id="charLimit">300</span>', false)
            ->assertSee(__('ui.demo_invite.generate_button'))
            ->assertSee(json_encode(route('demo.preview')), false)
            // Downloading needs a plan, as on the demo page.
            ->assertSee('id="freeDownload"', false)
            ->assertDontSee('id="creditLive"', false)
            ->assertDontSee('class="plan-showcase-note"', false)
            // The plans stay on the Overview, under it, and do not say there is nothing to use.
            ->assertSee(__('ui.demo_invite.plans_body'))
            ->assertDontSee(__('ui.pack.offer_no_chars_body_plans'))
            ->assertSee('id="packOffer"', false);
    }

    public function test_it_shows_what_is_really_left_and_follows_the_admins_number(): void
    {
        SiteSetting::set(DemoAllowance::SETTING_KEY, '1000');
        $user = $this->member();
        $this->used($user, 180);
        app(DemoRewardLedgerService::class)->grant($user, 50);

        $invite = DemoInvite::for($user);
        $this->assertSame([870, 1000, 87, true], [$invite['left'], $invite['limit'], $invite['percent'], $invite['started']]);
        $this->studio($user)->assertSee(__('ui.demo_invite.title_started'))->assertSee('<strong dir="ltr" data-free-left>870</strong>', false);
        // The demo page says the same.
        $this->assertSame(870, $this->actingAs($user)->getLocalizedRoute('demo.page')->assertOk()->viewData('demoQuota')['total_remaining_chars']);
    }

    public function test_a_used_up_demo_leaves_the_plans_alone(): void
    {
        $user = $this->member();
        $this->used($user, 300 - DemoInvite::LEAST_CHARS + 1);

        $this->studio($user)
            ->assertDontSee(self::CARD, false)
            ->assertDontSee('js/demo-device.js', false)
            ->assertSee('id="creditLive"', false)
            ->assertSee(__('ui.dashboard.generate_voice_now'))
            ->assertSee('class="plan-showcase-note"', false)
            ->assertSee(__('ui.pack.showcase_note'));
    }

    public function test_only_members_who_can_use_the_demo_and_have_no_credits_see_it(): void
    {
        $paying = $this->member();
        app(PlanAccessService::class)->assignPlan($paying, Plan::query()->where('slug', 'starter')->firstOrFail());
        $this->studio($paying)->assertDontSee(self::CARD, false);

        $this->assertNull(DemoInvite::for(null));
        $this->assertNull(DemoInvite::for(User::factory()->create(['is_admin' => true])));

        // While the free plan gives monthly characters, they are spent in the studio itself.
        SiteSetting::set(FreeAllowance::NEW_MEMBERS_KEY, '1');
        $this->studio($this->member())->assertDontSee(self::CARD, false);
    }

    public function test_an_admins_studio_does_not_have_it(): void
    {
        $this->studio(User::factory()->create(['is_admin' => true]))->assertDontSee(self::CARD, false);
    }

    public function test_someone_who_made_voices_in_the_studio_before_is_not_promised_a_first_voice(): void
    {
        $user = $this->member();
        AudioGeneration::query()->create([
            'user_id' => $user->id, 'input_text' => 'Hello.', 'target_language' => 'en', 'voice_tier' => 'hd', 'status' => 'done',
        ]);

        $this->studio($user)->assertSee(__('ui.demo_invite.title_started'))->assertDontSee(__('ui.demo_invite.title'));
    }

    public function test_one_text_is_never_longer_than_the_demo_takes(): void
    {
        $user = $this->member();
        app(DemoRewardLedgerService::class)->grant($user, 500);

        $invite = DemoInvite::for($user);
        $this->assertSame([800, 300], [$invite['left'], $invite['longest']]);
        $this->studio($user)->assertSee('let maxCharsPerRequest = 300;', false);
    }

    public function test_the_studio_still_opens_when_the_free_characters_cannot_be_read(): void
    {
        $this->app->bind(DemoRewardLedgerService::class, fn () => throw new \RuntimeException('It cannot be read.'));

        $this->studio($this->member())->assertDontSee(self::CARD, false)->assertSee('class="plan-showcase-note"', false);
    }

    public function test_the_studio_and_the_demo_page_send_the_same_device_and_fields(): void
    {
        $user = $this->member();
        $demo = $this->actingAs($user)->getLocalizedRoute('demo.page')->assertOk()->assertSee('ListenDemoDevice?.headers()', false);
        $studio = $this->studio($user)->assertSee('ListenDemoDevice?.headers()', false);

        // The studio's form is read by the demo's address: the fields have one name on both pages.
        foreach (['target_language', 'voice_key', 'dialect', 'performance_style', 'emotion', 'speed', 'pitch', 'translate', 'keep_words', 'is_dialogue', 'dialogue_speakers[0][voice]'] as $name) {
            $demo->assertSee('name="'.$name.'"', false);
            $studio->assertSee('name="'.$name.'"', false);
        }
        foreach (['demo.blade.php', 'dashboard.blade.php'] as $view) {
            $this->assertStringNotContainsString("headers['X-Client-FP']", file_get_contents(resource_path('views/'.$view)));
        }
    }

    public function test_a_member_who_has_not_confirmed_their_email_finds_the_notice_in_the_studio(): void
    {
        $user = $this->member();
        $this->studio($user)->assertDontSee('id="verifyEmailNotice"', false);
        $user->forceFill(['email_verified_at' => null])->save();

        $this->studio($user)->assertSee('id="verifyEmailNotice"', false)->assertSee(self::CARD, false)
            ->assertSee(__('ui.demo_invite.confirm_title'))->assertDontSee(__('ui.verify_email.studio_notice_title'));
    }

    public function test_the_card_is_in_arabic_on_the_arabic_site(): void
    {
        $this->app->setLocale('ar');

        $this->studio($this->member())->assertSee('أول صوت لك هدية منا')->assertSee('الأحرف المجانية المتبقية');
    }

    public function test_the_apps_keep_their_own_line(): void
    {
        $user = $this->member();
        $this->actingAs($user)->withHeader('User-Agent', 'Mozilla/5.0 (Linux; Android 14) ListenApp/1.4.0 (Android)')
            ->getLocalizedRoute('dashboard')->assertOk()
            ->assertDontSee(self::CARD, false)
            ->assertSee('id="inAppTryDemo"', false);

        $iPhone = Request::create('/en/dashboard', server: ['HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone) ListenApp/1.2.0 (iOS)']);
        $this->assertNull(DemoInvite::for($user, $iPhone));
        $this->assertNotNull(DemoInvite::for($user, Request::create('/en/dashboard')));
    }

    private function studio(User $user): TestResponse
    {
        return $this->actingAs($user)->getLocalizedRoute('dashboard')->assertOk();
    }

    private function member(): User
    {
        return User::factory()->create(['subscription_status_checked_at' => now()]);
    }

    private function used(User $user, int $chars): void
    {
        DemoVoiceGeneration::query()->create([
            'user_id' => $user->id, 'primary_identity_hash' => hash('sha256', 'member-'.$user->id), 'input_text' => 'Hello.', 'speech_text' => 'Hello.', 'source_language' => 'en', 'target_language' => 'en',
            'voice_name' => 'Kore', 'voice_provider' => 'gemini', 'voice_tier' => 'hd', 'audio_path' => 'demo/a.wav', 'billable_chars' => $chars,
        ]);
    }
}
