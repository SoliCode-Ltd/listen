<?php

namespace Tests\Feature;

use App\Models\AudioGeneration;
use App\Models\DemoVoiceGeneration;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\UsageCounter;
use App\Models\User;
use App\Models\Voice;
use App\Services\Auth\EmailVerificationMailer;
use App\Services\PlanAccessService;
use App\Services\Referral\DemoRewardLedgerService;
use App\Services\Tts\GeminiKeyManager;
use App\Services\TtsService;
use App\Support\Auth\DeviceCookie;
use App\Support\DemoAllowance;
use App\Support\DemoInvite;
use App\Support\FreeAllowance;
use App\Support\FreeMember;
use App\Support\VoiceCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** A member without credits makes voices in the studio with the demo's free characters while any are left (App\Support\DemoInvite). */
class DemoInviteTest extends TestCase
{
    use RefreshDatabase;

    private const CARD = '<section class="demo-invite" data-demo-invite>';

    /** A link to a page where something is bought. */
    private const TO_PAY = '#href="[^"]*/(billing|pricing|checkout)#';

    protected function setUp(): void
    {
        parent::setUp();

        Plan::factory()->create(['slug' => 'free', 'name' => 'Free', 'price_cents' => 0, 'monthly_chars' => 10000]);
        Plan::factory()->create(['slug' => 'starter', 'name' => 'Starter', 'price_cents' => 900, 'monthly_chars' => 500000, 'voice_tier' => 'hd']);
        SiteSetting::set(FreeAllowance::NEW_MEMBERS_KEY, '0');
        SiteSetting::set(DemoAllowance::SETTING_KEY, '300');
    }

    public function test_a_new_member_can_use_the_free_characters_in_the_studio(): void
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
            // Downloading needs a plan.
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
        // The characters friends brought are part of the number, and named beside it.
        $this->studio($user)->assertSee('<strong dir="ltr" data-reward-left>50</strong>', false);
    }

    public function test_a_used_up_demo_leaves_the_plans_alone(): void
    {
        $user = $this->member();
        $this->used($user, 300 - DemoInvite::LEAST_CHARS + 1);

        $this->studio($user)
            ->assertDontSee(self::CARD, false)
            ->assertDontSee(route('demo.preview').'"', false)
            ->assertDontSee('id="sampleTexts"', false)
            // One line and one button, to the plans: no "0 credits", and no second button that only refuses.
            ->assertSee(__('ui.demo_invite.used_up'))
            ->assertSee('id="choosePlanBtn" href="'.route('pricing').'">', false)
            ->assertSee('id="generateBtn" type="submit"  hidden', false)
            ->assertDontSee('id="creditLive"', false)
            ->assertDontSee('class="plan-showcase-note"', false);
    }

    public function test_the_last_character_is_offered(): void
    {
        $user = $this->member();
        $this->used($user, 299);

        $this->studio($user)->assertSee('<strong dir="ltr" data-free-left>1</strong>', false)->assertDontSee('id="generateBtn" type="submit"  hidden', false);
    }

    public function test_a_few_gift_credits_do_not_hide_the_free_characters(): void
    {
        // Up to ten seconds of voice (150 credits): too little for most texts, so the free characters come first.
        foreach ([0 => true, 14 => true, 15 => true, 149 => true, 150 => false, 500 => false] as $credits => $offered) {
            $user = $this->member();
            UsageCounter::query()->create(['user_id' => $user->id, 'period_ym' => now()->format('Y-m'), 'bonus_chars' => $credits]);
            $page = $this->studio($user);
            $offered ? $page->assertSee(self::CARD, false) : $page->assertDontSee(self::CARD, false);
        }
    }

    public function test_the_few_credits_are_used_once_the_free_characters_are(): void
    {
        $user = $this->member();
        UsageCounter::query()->create(['user_id' => $user->id, 'period_ym' => now()->format('Y-m'), 'bonus_chars' => 100]);
        $this->used($user, 300);

        $this->studio($user)->assertDontSee(self::CARD, false)->assertDontSee(__('ui.demo_invite.used_up'))
            ->assertSee('id="generateBtn" type="submit" >', false);
    }

    public function test_credits_that_were_paid_for_come_first_to_the_last_second(): void
    {
        foreach ([['pack', 0], ['monthly', 20]] as [$mode, $extra]) {
            $this->assertFalse(FreeMember::hasFewCredits(['mode' => $mode, 'remaining_chars' => 15, 'extra_chars' => $extra]));
            $this->assertTrue(FreeMember::hasFewCredits(['mode' => $mode, 'remaining_chars' => 14, 'extra_chars' => $extra]));
        }
    }

    public function test_only_members_on_the_free_plan_without_credits_see_it(): void
    {
        $paying = $this->member();
        app(PlanAccessService::class)->assignPlan($paying, Plan::query()->where('slug', 'starter')->firstOrFail());
        $this->studio($paying)->assertDontSee(self::CARD, false);

        $this->assertNull(DemoInvite::for(null));

        // While the free plan gives monthly characters, they are spent in the studio itself.
        SiteSetting::set(FreeAllowance::NEW_MEMBERS_KEY, '1');
        $this->studio($this->member())->assertDontSee(self::CARD, false);
    }

    public function test_an_admin_on_the_free_plan_sees_what_its_members_see(): void
    {
        $this->studio(User::factory()->create(['is_admin' => true]))->assertSee(self::CARD, false);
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

        $this->studio($this->member())->assertDontSee(self::CARD, false)->assertSee('id="choosePlanBtn" href="'.route('pricing').'">', false);
    }

    public function test_the_studio_leaves_the_browsers_id(): void
    {
        $user = $this->member();

        $this->assertNotNull($this->studio($user)->getCookie(DeviceCookie::NAME));
        // The app's link that signs a member in on the phone's browser leaves it too.
        $this->assertNotNull($this->get('/app/continue?to=/')->getCookie(DeviceCookie::NAME));
        // A browser that has one keeps it.
        $this->assertNull($this->withCookie(DeviceCookie::NAME, str_repeat('a', 48))->actingAs($user)->getLocalizedRoute('dashboard')->getCookie(DeviceCookie::NAME));
    }

    public function test_the_studio_asks_for_the_true_number_as_it_opens(): void
    {
        $html = $this->studio($this->member())->getContent();

        $this->assertStringContainsString('askFreeVoice('.json_encode(route('demo.quota')), $html);
        $this->assertStringNotContainsString("contentInput?.addEventListener('focus'", $html);
    }

    public function test_every_notice_about_the_free_characters_has_the_same_card(): void
    {
        $html = $this->studio($this->member())->getContent();

        foreach (['freeTooLong', 'freeUsedUp', 'freeDownload'] as $id) {
            $this->assertMatchesRegularExpression('/<div class="free-note[^"]*" id="'.$id.'"[^>]*\shidden/', $html);
        }
    }

    public function test_the_studio_sends_the_device_and_the_fields_the_free_voice_reads(): void
    {
        $studio = $this->studio($this->member())->assertSee('ListenDemoDevice?.headers()', false);

        // The studio's form is read by the free voice's address (HomeController::preview): the fields keep their names.
        foreach (['target_language', 'voice_key', 'dialect', 'performance_style', 'emotion', 'speed', 'pitch', 'translate', 'keep_words', 'is_dialogue', 'dialogue_speakers[0][voice]'] as $name) {
            $studio->assertSee('name="'.$name.'"', false);
        }
        $this->assertStringNotContainsString("headers['X-Client-FP']", file_get_contents(resource_path('views/dashboard.blade.php')));
    }

    public function test_the_studios_own_form_makes_the_free_voice_at_the_demos_address(): void
    {
        [$user, $sent] = [$this->member(), $this->fakeVoices()];
        $text = 'Welcome to our shop.';

        $reply = $this->actingAs($user)->postJsonLocalizedRoute('demo.preview', $this->studioForm($user, $text))->assertOk()
            // What the studio's script reads from the reply.
            ->assertJsonStructure(['ok', 'audio_url', 'rating_id', 'target_language', 'voice_tier_label', 'voice' => ['label'], 'quota' => ['limit_chars', 'total_remaining_chars']])
            ->json();

        $this->assertSame(300 - strlen($text), $reply['quota']['total_remaining_chars']);
        $this->assertSame([$text, 'en', 'hd'], [$sent[0][0], $sent[0][1], $sent[0][2]['tier']]);
        $this->studio($user)->assertSee('<span id="charLimit">'.(300 - strlen($text)).'</span>', false);
    }

    /** Whatever the site's speech setting, the studio lists only voices a free voice may use. */
    public function test_every_voice_the_studio_lists_makes_a_free_voice(): void
    {
        foreach (['google', 'hybrid'] as $mode) {
            Voice::query()->delete();
            [$user, $sent] = [$this->member(), $this->fakeVoices()];
            Voice::query()->create([
                'language' => 'en', 'gender' => 'male', 'tier' => 'hd', 'display_name' => 'Other', 'internal_voice_id' => 'en-Other-HD',
                'provider' => 'google_cloud', 'provider_voice_id' => 'en-Other-HD', 'is_active' => true,
            ]);
            SiteSetting::set('tts_mode', $mode);

            $page = $this->studio($user);
            $listed = array_column($page->viewData('voiceCatalog')['en'], 'key');
            $this->assertCount(2, $listed, $mode);
            $form = $this->studioForm($user, 'Hi all.');
            foreach ($listed as $key) {
                $this->actingAs($user)->postJsonLocalizedRoute('demo.preview', ['voice_key' => $key] + $form)->assertOk();
            }
            $this->assertCount(2, $sent, $mode);
        }
    }

    public function test_the_other_studio_pages_say_the_same_as_the_free_characters(): void
    {
        $user = $this->member();
        $this->used($user, 60);

        // Plan and settings: what is left, not "none" beside a number that never moves.
        $this->studio($user)
            ->assertSee('<span class="info-value" dir="ltr" data-free-left>240</span>', false)
            ->assertDontSee('<span class="info-label">'.__('ui.pricing.lines.label_demo').'</span>', false)
            // History: free voices are not listed there, so it never says that none was made.
            ->assertSee(__('ui.demo_invite.history_empty'))
            ->assertSee(__('ui.demo_invite.history_plans'))
            ->assertSee('id="historyPlans"', false)
            ->assertDontSee(__('ui.dashboard.no_jobs_yet'));
    }

    public function test_with_nothing_left_the_pages_say_so_plainly(): void
    {
        config(['services.gemini_tts.api_key' => 'test-key']);
        SiteSetting::set('voice_design_audience', 'everyone');
        Plan::query()->where('slug', 'starter')->update(['voice_design_enabled' => true, 'voice_design_max_voices' => 5]);
        $user = $this->member();
        $this->used($user, 300);

        $html = $this->studio($user)->getContent();
        // Plan and settings: a number, and one button to the plans, not two to the same page.
        $this->assertSame(1, preg_match('#<section id="planDefaultsSection".*?</section>#s', $html, $settings));
        $this->assertStringContainsString('<span class="info-label">'.__('ui.demo_invite.left').'</span><span class="info-value" dir="ltr">0</span>', $settings[0]);
        $this->assertSame(1, substr_count($settings[0], 'href="'.route('pricing').'"'));
        // Voice Design: they are used, not "not enough"; and no line about writing "within" them, no "0 left" beside it.
        $this->assertSame(1, preg_match('#<section id="voiceDesignSection".*#s', $html, $design));
        $this->assertStringContainsString('<strong data-vd-limit-title>'.__('ui.demo_invite.used_up').'</strong>', $design[0]);
        $this->assertMatchesRegularExpression('#<p class="vd-line-note" data-vd-line-note\s+hidden#', $design[0]);
        $this->assertMatchesRegularExpression('#<p class="vd-free-left"\s+hidden#', $design[0]);
    }

    public function test_a_gift_is_told_in_credits_never_as_no_minutes_or_as_monthly(): void
    {
        // Under a minute from the start; and a little over one, with less than a minute left.
        foreach ([[200, 0, '200', '200'], [1000, 150, '850', '1,000']] as [$gift, $used, $left, $total]) {
            $user = $this->member();
            $this->used($user, 60);
            UsageCounter::query()->create(['user_id' => $user->id, 'period_ym' => now()->format('Y-m'), 'bonus_chars' => $gift, 'total_chars' => $used]);
            $html = $this->studio($user)
                ->assertSee('<strong id="usageCreditsLeft">'.$left.'</strong>', false)
                ->assertSee(__('ui.dashboard.credits_left_of', ['total' => $total]))
                ->assertDontSee('id="usageMinutesLeft"', false)
                ->getContent();
            $this->assertSame(1, substr_count($html, 'id="usageCreditsLeft"'));
            // Beside the plans too, where the page fills it in again after a voice.
            if ($left === '850') {
                $this->assertStringContainsString('data-credits-line="'.e(__('ui.pack.offer_gift_left_body')).'"', $html);
                $this->assertStringContainsString(e(__('ui.pack.offer_gift_left_body', ['count' => $left])).'</p>', $html);
            }

            // Plan and settings: what is left of it, not so many credits every month.
            $this->assertSame(1, preg_match('#<section id="planDefaultsSection".*?</section>#s', $html, $settings));
            $this->assertStringContainsString('<span class="info-value" dir="ltr" data-credits-line=":count">'.$left.'</span>', $settings[0]);
            $this->assertStringNotContainsString(__('ui.pricing.characters_per_month'), $settings[0]);
            // And the free characters still waiting, as many as are really left; no row once they are used.
            $free = fn (string $left): string => '<span class="info-label">'.__('ui.demo_invite.left').'</span><span class="info-value" dir="ltr" data-free-left>'.$left.'</span>';
            $this->assertStringContainsString($free('240'), $settings[0]);
            $this->assertStringNotContainsString(__('ui.pricing.lines.label_demo'), $settings[0]);
            $this->used($user, 240);
            $this->assertSame(1, preg_match('#<section id="planDefaultsSection".*?</section>#s', $this->studio($user)->getContent(), $settings));
            $this->assertStringNotContainsString(__('ui.demo_invite.left'), $settings[0]);
        }
    }

    public function test_a_dialogue_from_the_studios_form_is_made_with_the_free_characters_too(): void
    {
        [$user, $sent] = [$this->member(), $this->fakeVoices()];
        $form = $this->studioForm($user, "Sami: Hello Hind.\nHind: Hello Sami.");
        $form['is_dialogue'] = '1';
        foreach (['Sami' => 'Puck', 'Hind' => 'Kore'] as $name => $voice) {
            $form['dialogue_speakers'][] = ['name' => $name, 'voice' => VoiceCatalog::keyFromId((int) Voice::query()->where('display_name', $voice)->value('id')), 'dialect' => ''];
        }

        $this->actingAs($user)->postJsonLocalizedRoute('demo.preview', $form)->assertOk()->assertJsonPath('ok', true);
        $this->assertSame(['Sami', 'Hind'], array_column($sent[0][2]['speakers'], 'name'));
    }

    public function test_a_member_who_has_not_confirmed_their_email_finds_the_notice_in_the_studio(): void
    {
        $user = $this->member();
        $this->studio($user)->assertDontSee('id="verifyEmailNotice"', false);
        $user->forceFill(['email_verified_at' => null])->save();

        $this->studio($user)->assertSee('id="verifyEmailNotice"', false)->assertSee(self::CARD, false)
            ->assertSee(__('ui.demo_invite.confirm_title'))->assertDontSee(__('ui.verify_email.studio_notice_title'));

        // With nothing left it promises nothing, and nor does the page they land on once it is confirmed.
        $this->used($user, 300);
        $this->studio($user)->assertSee('id="verifyEmailNotice"', false)->assertSee('to finish setting up your account.')
            ->assertDontSee(__('ui.verify_email.studio_notice_title'))->assertDontSee('to start making free voices');
        $this->actingAs($user)->get(app(EmailVerificationMailer::class)->verificationUrl($user))
            ->assertSessionHas('verify_email_notice', ['type' => 'success', 'message' => __('ui.verify_email.verified_plain')]);
    }

    public function test_the_card_is_in_arabic_on_the_arabic_site(): void
    {
        $this->app->setLocale('ar');

        $this->studio($this->member())->assertSee('أول صوت لك هدية منا')->assertSee('الأحرف المجانية المتبقية');
    }

    public function test_the_apps_have_the_same_free_characters_and_no_way_to_pay_beside_them(): void
    {
        foreach (['Mozilla/5.0 (Linux; Android 14) ListenApp/1.4.0 (Android)', 'Mozilla/5.0 (iPhone) ListenApp/1.2.0 (iOS)'] as $app) {
            $user = $this->member();
            $page = $this->actingAs($user)->withHeader('User-Agent', $app)->getLocalizedRoute('dashboard')->assertOk()
                ->assertSee('data-free-left>300</strong>', false)
                ->assertSee('id="generateBtn" type="submit" >', false)
                ->assertSee('id="sampleTexts"', false)
                // A free voice is heard there; downloading it needs a plan, so there is no button for it.
                ->assertSee('data-download-disabled="1"', false)
                ->assertDontSee('id="freeDownload"', false)
                ->assertDontSee('id="freeOffer"', false);
            $this->assertDoesNotMatchRegularExpression(self::TO_PAY, $page->getContent(), $app);
            $this->assertSame(2, substr_count($page->getContent(), self::CARD), $app);

            // Once they are used: said in place of the button, and nothing on how to pay but the Android app's own "Upgrade".
            $this->used($user, 300);
            $page = $this->actingAs($user)->withHeader('User-Agent', $app)->getLocalizedRoute('dashboard')->assertOk()
                ->assertDontSee(self::CARD, false)
                ->assertSee('id="generateBtn" type="submit"  hidden', false)
                ->assertDontSee('id="choosePlanBtn"', false);
            $this->assertDoesNotMatchRegularExpression(self::TO_PAY, $page->getContent(), $app);
            $this->assertSame(str_contains($app, 'Android'), str_contains($page->getContent(), 'data-app-upgrade'), $app);
        }
    }

    private function studio(User $user): TestResponse
    {
        return $this->actingAs($user)->getLocalizedRoute('dashboard')->assertOk();
    }

    /**
     * What the studio sends as it stands on the page: every field of its form with the value it opens with,
     * changed as submitFreeVoice() changes them.
     *
     * @return array<string, mixed>
     */
    private function studioForm(User $user, string $text): array
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$this->studio($user)->getContent());
        $xpath = new \DOMXPath($dom);
        $pairs = [];
        foreach ($xpath->query('//form[@id="voiceForm"]//*[@name]') as $field) {
            $type = strtolower($field->getAttribute('type'));
            // As a browser does: a switched-off field is not sent (the dialogue's, while it is off).
            if ($field->hasAttribute('disabled') || (in_array($type, ['checkbox', 'radio'], true) && ! $field->hasAttribute('checked'))) {
                continue;
            }
            $value = match ($field->nodeName) {
                'textarea' => $field->textContent,
                'select' => (string) $xpath->evaluate('string((.//option[@selected]|.//option[not(../option[@selected])])[1]/@value)', $field),
                default => $field->hasAttribute('value') ? $field->getAttribute('value') : ($type === 'checkbox' ? 'on' : ''),
            };
            $pairs[] = urlencode($field->getAttribute('name')).'='.urlencode($value);
        }
        parse_str(implode('&', $pairs), $form);
        unset($form['content'], $form['title'], $form['_token']);
        $this->assertArrayHasKey('voice_key', $form);

        return ['text' => $text, 'voice_tier' => 'hd'] + $form;
    }

    /** Two premium voices, and a stand-in for the voice itself. @return \ArrayObject<int, array<int, mixed>> what it was asked to say */
    private function fakeVoices(): \ArrayObject
    {
        Storage::fake('public');
        Storage::disk('public')->put('audio/free.wav', 'sound');
        foreach (['Kore' => 'female', 'Puck' => 'male'] as $name => $gender) {
            Voice::query()->create([
                'language' => 'en', 'gender' => $gender, 'tier' => 'hd', 'display_name' => $name, 'internal_voice_id' => 'en-Gemini-HD-'.$name,
                'provider' => 'gemini', 'provider_voice_id' => $name, 'is_active' => true,
            ]);
        }
        $key = ['key' => 'test-key', 'name' => 'GEMINI_TTS_API_KEY', 'index' => 1];
        $keys = \Mockery::mock(GeminiKeyManager::class);
        $keys->shouldReceive('getAllKeys')->andReturn([$key]);
        $keys->shouldReceive('getAvailableKey')->andReturn($key);
        $this->app->instance(GeminiKeyManager::class, $keys);

        $sent = new \ArrayObject;
        $tts = \Mockery::mock(TtsService::class);
        $tts->shouldReceive('synthesizeAdvanced')->andReturnUsing(function (...$asked) use ($sent): array {
            $sent[] = $asked;

            return ['audio_path' => 'audio/free.wav', 'duration_seconds' => 2, 'provider' => 'gemini', 'model' => 'test', 'cost_estimate_usd' => 0.001];
        });
        $this->app->instance(TtsService::class, $tts);

        return $sent;
    }

    /** @param  array<string, mixed>  $with */
    private function member(array $with = []): User
    {
        return tap(User::factory()->create(['subscription_status_checked_at' => now()]), fn (User $user) => $user->forceFill($with)->save());
    }

    private function used(User $user, int $chars): void
    {
        DemoVoiceGeneration::query()->create([
            'user_id' => $user->id, 'primary_identity_hash' => hash('sha256', 'member-'.$user->id), 'input_text' => 'Hello.', 'speech_text' => 'Hello.', 'source_language' => 'en', 'target_language' => 'en',
            'voice_name' => 'Kore', 'voice_provider' => 'gemini', 'voice_tier' => 'hd', 'audio_path' => 'demo/a.wav', 'billable_chars' => $chars,
        ]);
    }
}
