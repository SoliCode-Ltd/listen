<?php

namespace Tests\Feature\InApp;

use App\Models\DemoVoiceGeneration;
use App\Models\SiteSetting;
use App\Models\UsageCounter;
use App\Models\User;
use App\Support\DemoAllowance;
use App\Support\FreeAllowance;
use App\Support\Transcription\TranscriptionSettings;

/**
 * A member on the free plan inside the app: the studio is theirs from the first
 * moment, with the same free tries as on the website (the free characters, one
 * Voice Design take, a call with a sample business's agent, speech to text),
 * and nothing is sold.
 */
class AppFreeMemberTest extends InAppTestCase
{
    /** A link to a page where something is bought. */
    private const TO_PAY = '#href="[^"]*/(billing|pricing|checkout)#';

    public function test_a_free_member_has_the_free_tries_in_the_studio_with_nothing_sold(): void
    {
        $this->seedPlansWithEverythingOpen();
        SiteSetting::set(FreeAllowance::NEW_MEMBERS_KEY, '0');
        SiteSetting::set(DemoAllowance::SETTING_KEY, '300');
        config(['services.gemini_tts.api_key' => 'test-key']);
        $free = $this->memberOn('free');

        foreach ([self::APP_UA, self::IPHONE_APP_UA] as $app) {
            foreach (['en', 'ar'] as $locale) {
                $page = $this->as($free, $locale, $app)->page('dashboard')->assertOk()
                    ->assertSee('data-free-left>300</strong>', false)
                    ->assertSee('id="sampleTexts"', false)
                    ->assertSee('data-vd-free-left', false)
                    ->assertSee('data-demo-agent', false)
                    // The way to a page of its own is gone.
                    ->assertDontSee('id="inAppTryDemo"', false);
                $this->assertDoesNotMatchRegularExpression(self::TO_PAY, $page->getContent(), "$app ($locale)");
                $this->assertNothingSold($page->getContent(), "$app ($locale)");
            }
        }
    }

    public function test_the_account_page_promises_no_renewal_to_a_plan_that_gives_no_credits(): void
    {
        $this->seedPlansWithEverythingOpen();
        SiteSetting::set(FreeAllowance::NEW_MEMBERS_KEY, '0');
        $free = $this->memberOn('free');
        $paid = $this->memberOn('starter');

        // Nothing comes back on any day for this member, so no day is named (both apps).
        foreach ([self::APP_UA, self::IPHONE_APP_UA] as $userAgent) {
            $this->as($free, 'en', $userAgent)->page('app.plan')->assertOk()->assertDontSee(__('app.plan.renews'));
        }
        // A plan with monthly credits still says when they renew.
        $this->inApp($paid)->page('app.plan')->assertOk()->assertSee(__('app.plan.renews'));
    }

    public function test_the_account_page_counts_the_free_characters_the_admin_set_given_once(): void
    {
        $this->seedPlansWithEverythingOpen();
        SiteSetting::set(FreeAllowance::NEW_MEMBERS_KEY, '0');
        SiteSetting::set(DemoAllowance::SETTING_KEY, '500');
        $free = $this->memberOn('free');

        foreach ([self::APP_UA, self::IPHONE_APP_UA] as $app) {
            foreach (['en', 'ar'] as $locale) {
                $page = $this->as($free, $locale, $app)->page('app.plan')->assertOk()
                    ->assertSee(__('app.plan.free_left', [], $locale))
                    ->assertSee(__('app.plan.free_used', ['used' => '0', 'total' => '500'], $locale))
                    ->assertDontSee(__('app.plan.renews', [], $locale))
                    ->assertDontSee(__('app.plan.gift_until', [], $locale));
                $this->assertMatchesRegularExpression('#data-free-left[^>]*>\s*500\s*<#', $page->getContent());
                $this->assertDoesNotMatchRegularExpression(self::TO_PAY, $page->getContent());
            }
        }

        // The admin's new number, and what was used of it: it does not come back in a new month.
        SiteSetting::set(DemoAllowance::SETTING_KEY, '1000');
        $this->useFree($free, 400);
        $this->travel(40)->days();
        $this->assertMatchesRegularExpression('#data-free-left[^>]*>\s*600\s*<#', (string) $this->inApp($free)->page('app.plan')->assertOk()
            ->assertSee(__('app.plan.free_used', ['used' => '400', 'total' => '1,000']))->getContent());
    }

    public function test_gift_credits_show_their_last_day_not_a_renewal(): void
    {
        $this->travelTo('2026-12-10 12:00:00');
        $this->seedPlansWithEverythingOpen();
        SiteSetting::set(FreeAllowance::NEW_MEMBERS_KEY, '0');
        SiteSetting::set(DemoAllowance::SETTING_KEY, '300');
        $gifted = $this->memberOn('free');
        UsageCounter::query()->updateOrCreate(['user_id' => $gifted->id, 'period_ym' => now()->format('Y-m')], ['bonus_chars' => 200]);
        $this->useFree($gifted, 60);

        foreach ([self::APP_UA, self::IPHONE_APP_UA] as $app) {
            $this->as($gifted, 'en', $app)->page('app.plan')->assertOk()
                ->assertSee(__('app.plan.gift_until'))->assertSee('31 December')
                ->assertDontSee(__('app.plan.renews'))
                ->assertDontSee('<strong dir="ltr" data-free-left', false)
                // The free characters that wait beside the gift, by the number really left.
                ->assertSee('<li><span>'.__('app.plan.free_left').'</span><b dir="ltr" data-free-waiting>240</b></li>', false);
        }

        // Too little of it left for a second of voice: the free characters are what counts, and they have no last day.
        UsageCounter::query()->where('user_id', $gifted->id)->update(['total_chars' => 190]);
        $this->as($gifted, 'en', self::IPHONE_APP_UA)->page('app.plan')->assertOk()
            ->assertSee('data-free-left', false)
            ->assertDontSee(__('app.plan.gift_until'));
    }

    public function test_the_dimmed_options_and_the_invites_to_plans_stay_out_of_the_apps(): void
    {
        $this->seedPlansWithEverythingOpen();
        SiteSetting::set(FreeAllowance::NEW_MEMBERS_KEY, '0');
        $gifted = $this->memberOn('free');
        UsageCounter::query()->updateOrCreate(['user_id' => $gifted->id, 'period_ym' => now()->format('Y-m')], ['bonus_chars' => 1000]);
        $new = $this->memberOn('free');

        foreach ([self::APP_UA, self::IPHONE_APP_UA] as $app) {
            foreach ([$gifted, $new] as $member) {
                $html = (string) $this->as($member, 'en', $app)->page('dashboard')->assertOk()->getContent();
                $this->assertStringNotContainsString('class="vs-plan-line', $html);
                $this->assertStringNotContainsString('id="historyPlans"', $html);
                $this->assertNothingSold($html, $app);
            }
        }
    }

    public function test_a_free_member_with_monthly_credits_keeps_the_studio(): void
    {
        $this->seedPlansWithEverythingOpen();
        SiteSetting::set(FreeAllowance::NEW_MEMBERS_KEY, '1');
        $free = $this->memberOn('free');

        $voices = (string) $this->inApp($free)->page('samples')->getContent();
        $this->assertSame(route('dashboard'), $this->studioTab($voices));
    }

    public function test_the_studio_in_the_app_offers_the_free_speech_to_text_try_with_nothing_sold(): void
    {
        $this->seedPlansWithEverythingOpen();
        SiteSetting::set('transcription_audience', TranscriptionSettings::AUDIENCE_EVERYONE, TranscriptionSettings::GROUP);
        $free = $this->memberOn('free');

        foreach (['en', 'ar'] as $locale) {
            $studio = $this->inApp($free, $locale)->page('dashboard')->assertOk()
                ->assertSee('href="#transcribeSection"', false)
                ->assertSee('data-tr-studio', false)
                // Its free try is told plainly: no plan to get, no link to the plans.
                ->assertDontSee('class="tr-rule-action"', false);
            $this->assertDoesNotMatchRegularExpression(self::TO_PAY, $studio->getContent(), $locale);
        }

        // As on the website, where it was already offered.
        $this->inBrowser($free)->page('dashboard')->assertOk()->assertSee('href="#transcribeSection"', false);
    }

    public function test_with_the_free_characters_used_the_android_app_alone_offers_the_upgrade(): void
    {
        $this->seedPlansWithEverythingOpen();
        SiteSetting::set(FreeAllowance::NEW_MEMBERS_KEY, '0');
        SiteSetting::set(DemoAllowance::SETTING_KEY, '300');
        $free = $this->memberOn('free');
        $this->useFree($free, 300);

        // Android: in place of the button, one that leads to the app's hand-over, never to billing in the app.
        $html = (string) $this->inApp($free)->page('dashboard')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<div class="free-note" id="freeUsedUp"(?![^>]*\shidden).*?</div>#s', $html, $note));
        $this->assertSame(1, preg_match('#<a class="free-note-go is-main" href="([^"]+)" data-app-upgrade#', $note[0], $m));
        $this->assertStringContainsString('/app/upgrade?plan=', html_entity_decode($m[1]));
        $this->assertDoesNotMatchRegularExpression(self::TO_PAY, $html);

        // Tapped: the billing page with that plan, opened in the phone's browser, signed in.
        $plan = (string) parse_url(html_entity_decode($m[1]), PHP_URL_QUERY);
        $handOver = (string) $this->inApp($free)->get($this->localizedRoute('app.upgrade').'?'.$plan)->assertOk()->getContent();
        $this->assertSame(1, preg_match('#/app/continue\?code=[A-Za-z0-9]{64}&(?:amp;)?to=([^"&<\s]+)#', $handOver, $to));
        $this->assertStringEndsWith('/billing?'.$plan, urldecode($to[1]));
        // A plan that is not a plan's name is left out.
        $odd = (string) $this->inApp($free)->get($this->localizedRoute('app.upgrade').'?plan=../x')->getContent();
        preg_match('#to=([^"&<\s]+)#', $odd, $oddTo);
        $this->assertStringEndsWith('/billing', urldecode($oddTo[1]));

        // iPhone: nothing may lead to a place to pay, so the notice stands alone.
        $iphone = (string) $this->as($free, 'en', self::IPHONE_APP_UA)->page('dashboard')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<div class="free-note" id="freeUsedUp"(?![^>]*\shidden)#', $iphone);
        $this->assertStringNotContainsString('data-app-upgrade', $iphone);
        $this->assertStringNotContainsString('/app/upgrade', $iphone);
    }

    private function useFree(User $user, int $chars): void
    {
        DemoVoiceGeneration::query()->create([
            'user_id' => $user->id, 'primary_identity_hash' => hash('sha256', 'member-'.$user->id), 'input_text' => 'Hello.', 'speech_text' => 'Hello.', 'source_language' => 'en', 'target_language' => 'en',
            'voice_name' => 'Kore', 'voice_provider' => 'gemini', 'voice_tier' => 'hd', 'audio_path' => 'demo/a.wav', 'billable_chars' => $chars,
        ]);
    }

    /** The address the app's Studio tab leads to on this page. */
    private function studioTab(string $html): ?string
    {
        return preg_match('#<a href="([^"]+)" class="app-tab[^"]*" data-app-tab="studio"#', $html, $m) ? html_entity_decode($m[1]) : null;
    }
}
