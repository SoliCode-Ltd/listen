<?php

namespace Tests\Feature;

use App\Models\AudioGeneration;
use App\Models\DemoVoiceGeneration;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\VoiceShare;
use App\Services\Sharing\VoiceShares;
use App\Support\PublicPageCache;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\TestCase;

/**
 * "Share this voice" (App\Services\Sharing\VoiceShares, VoiceShareController): one link per voice,
 * only by the member who made it; anyone with the link hears it on its page; the page and its
 * card never show the member's text or name; a stopped, ended or deleted voice's link shows the
 * same page saying it is gone; real plays and the accounts made from it are counted.
 */
class VoiceShareTest extends TestCase
{
    use RefreshDatabase;

    private const LOCALIZED = [ValidateCsrfToken::class, LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class];

    protected function setUp(): void
    {
        parent::setUp();
        VoiceShares::forgetReady();
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        VoiceShares::forgetReady();

        parent::tearDown();
    }

    // ── Making and stopping a link ──────────────────────────────────────────────

    public function test_a_member_makes_one_link_for_their_voice_and_gets_it_again(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice();

        $first = $this->share($member, 'audio', $voice->id)->assertOk()->assertJson(['ok' => true, 'existed' => false, 'plays' => 0, 'played' => null]);
        $this->assertMatchesRegularExpression('#/s/[A-Za-z0-9]{10}$#', $first->json('url'));
        $this->assertStringContainsString('ولا يرى نصّك', $first->json('note'));
        $this->assertStringContainsString('يعمل الرابط حتى', $first->json('until'));

        $again = $this->share($member, 'audio', $voice->id)->assertOk()->assertJson(['existed' => true]);
        $this->assertSame($first->json('url'), $again->json('url'));
        $this->assertSame(1, VoiceShare::query()->count());

        $share = VoiceShare::query()->firstOrFail();
        $this->assertSame([VoiceShare::KIND_AUDIO, $voice->id, $member->id, 'ar', 'ar-SA', false, false, 21], [$share->clip_kind, $share->clip_id, $share->user_id, $share->locale, $share->dialect, $share->is_own_voice, $share->is_dialogue, $share->duration_seconds]);
        // Until the voice leaves the member's history (their plan keeps voices 30 days here).
        $this->assertSame($voice->created_at->copy()->addDays(30)->toDateString(), $share->expires_at->toDateString());
    }

    public function test_a_plan_that_keeps_voices_always_gives_a_link_with_no_end(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice(days: 0);

        $this->share($member, 'audio', $voice->id, 'en')->assertOk()->assertJson(['until' => 'The link has no end date.']);
        $this->assertNull(VoiceShare::query()->firstOrFail()->expires_at);
    }

    public function test_only_the_member_who_made_a_finished_voice_can_share_it(): void
    {
        [, $voice] = $this->paidMemberWithVoice();
        $stranger = User::factory()->create(['subscription_status_checked_at' => now()]);
        $this->share($stranger, 'audio', $voice->id)->assertNotFound()->assertJson(['ok' => false, 'reason' => 'missing']);

        [$member, $making] = $this->paidMemberWithVoice(voice: ['status' => 'processing']);
        $this->share($member, 'audio', $making->id)->assertNotFound();

        auth()->logout();
        $this->withoutMiddleware(self::LOCALIZED)->postJson($this->localizedRoute('voice-shares.store'), ['kind' => 'audio', 'id' => $voice->id])->assertUnauthorized();
        $this->share($member, 'video', $voice->id)->assertUnprocessable();
        $this->assertSame(0, VoiceShare::query()->count());
    }

    public function test_a_voice_past_its_history_days_cannot_be_shared(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice();
        $voice->forceFill(['created_at' => now()->subDays(31)])->save();

        $this->share($member, 'audio', $voice->id)->assertStatus(410)->assertJson(['reason' => 'expired']);
        $this->assertSame(0, VoiceShare::query()->count());
    }

    public function test_stopping_ends_the_link_for_good_and_sharing_again_makes_a_new_one(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice();
        $old = $this->tokenOf($this->share($member, 'audio', $voice->id));

        $this->actingAs($member)->withoutMiddleware(self::LOCALIZED)
            ->postJson($this->localizedRoute('voice-shares.stop'), ['kind' => 'audio', 'id' => $voice->id])
            ->assertOk()->assertJson(['ok' => true, 'stopped' => true]);
        $this->page($old)->assertNotFound()->assertSee('هذا الصوت لم يعد متاحاً');
        $this->get('/s/'.$old.'/audio')->assertNotFound();

        $new = $this->tokenOf($this->share($member, 'audio', $voice->id)->assertJson(['existed' => false]));
        $this->assertNotSame($old, $new);
        $this->page($old)->assertNotFound();
        $this->page($new)->assertOk();
    }

    public function test_a_stranger_cannot_stop_someone_elses_link(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice();
        $token = $this->tokenOf($this->share($member, 'audio', $voice->id));
        $stranger = User::factory()->create(['subscription_status_checked_at' => now()]);

        $this->actingAs($stranger)->withoutMiddleware(self::LOCALIZED)
            ->postJson($this->localizedRoute('voice-shares.stop'), ['kind' => 'audio', 'id' => $voice->id])
            ->assertOk()->assertJson(['stopped' => false]);
        $this->page($token)->assertOk();
    }

    // ── The page a link opens ───────────────────────────────────────────────────

    public function test_the_page_plays_the_voice_with_its_own_card_and_never_shows_the_text(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice();
        $token = $this->tokenOf($this->share($member, 'audio', $voice->id));
        auth()->logout();

        $page = $this->page($token)->assertOk();
        $html = $page->getContent();
        $page->assertSee('صوت صُنع في إسمع')
            ->assertSee('/s/'.$token.'/audio', false)
            ->assertSee('<meta name="robots" content="noindex,nofollow">', false)
            ->assertSee('<meta property="og:image:width" content="1200">', false)
            ->assertSee('<meta property="og:image:height" content="630">', false)
            ->assertSee('<meta name="twitter:card" content="summary_large_image">', false)
            ->assertSee('0:21 · صُنع من نص في إسمع. اصنع صوتك مجاناً.', false)
            ->assertDontSee('هلا والله، حياكم')
            ->assertDontSee($member->name)
            ->assertDontSee('<link rel="alternate" hreflang', false)
            ->assertDontSee('application/ld+json', false);
        $this->assertMatchesRegularExpression('#<meta property="og:image" content="[^"]*/s/'.$token.'/card\?l=ar&amp;v=\d+">#', $html);
        $this->assertMatchesRegularExpression('#<meta property="og:title" content="اسمع هذا الصوت: [^"]+">#u', $html);
        $this->assertSame('noindex, nofollow', $page->headers->get('X-Robots-Tag'));
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $this->assertNull($page->headers->get(PublicPageCache::CLOUDFLARE_HEADER));
        // Not one of the pages Cloudflare keeps.
        $this->assertNotContains('share.show', PublicPageCache::PAGES);
    }

    public function test_a_members_own_voice_and_a_dialogue_show_the_orb_not_a_name(): void
    {
        [$member, $own] = $this->paidMemberWithVoice(voice: ['voice_name' => 'cloned_12']);
        $dialogue = $this->voiceFor($member, ['is_dialogue' => true, 'voice_name' => 'ar-XA-Chirp3-HD-Achird']);
        $ownShare = $this->tokenOf($this->share($member, 'audio', $own->id, 'en'));
        $dialogueShare = $this->tokenOf($this->share($member, 'audio', $dialogue->id, 'en'));

        $this->page($ownShare, 'en')->assertOk()->assertSee('Custom voice')->assertSee('s2-orb', false)->assertDontSee('cloned_12');
        $this->page($dialogueShare, 'en')->assertOk()->assertSee('Dialogue')->assertSee('s2-orb', false);
        $this->assertNull(VoiceShare::query()->where('clip_id', $own->id)->value('avatar'));
        $this->assertTrue((bool) VoiceShare::query()->where('clip_id', $own->id)->value('is_own_voice'));
    }

    public function test_an_unknown_ended_or_deleted_voice_shows_the_gone_page(): void
    {
        $this->page('nothing12345')->assertNotFound()->assertSee('هذا الصوت لم يعد متاحاً')->assertSee('<meta name="robots" content="noindex,nofollow">', false);
        $this->page('bad-token!')->assertNotFound();

        [$member, $voice] = $this->paidMemberWithVoice();
        $token = $this->tokenOf($this->share($member, 'audio', $voice->id));
        Carbon::setTestNow(now()->addDays(31));
        $this->page($token)->assertNotFound();
        Carbon::setTestNow();

        $voice->delete();
        $this->page($token)->assertNotFound();
        $this->get('/s/'.$token.'/card')->assertRedirect()->assertHeader('X-Share-Card', 'fallback');
    }

    public function test_a_voice_whose_file_is_gone_cannot_be_shared_and_its_link_shows_the_gone_page(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice();
        $token = $this->tokenOf($this->share($member, 'audio', $voice->id));
        $this->page($token)->assertOk();

        Storage::disk('public')->delete($voice->audio_path);
        $this->page($token)->assertNotFound()->assertSee('هذا الصوت لم يعد متاحاً');
        $this->get('/s/'.$token.'/audio')->assertNotFound();
        $this->get('/s/'.$token.'/card')->assertRedirect()->assertHeader('X-Share-Card', 'fallback');

        $other = $this->voiceFor($member);
        Storage::disk('public')->delete($other->audio_path);
        $this->share($member, 'audio', $other->id)->assertNotFound()->assertJsonPath('reason', 'missing');
    }

    public function test_the_free_demos_voice_is_shared_and_its_deleted_voice_is_gone(): void
    {
        $member = User::factory()->create(['subscription_status_checked_at' => now()]);
        $demo = DemoVoiceGeneration::query()->create([
            'user_id' => $member->id, 'primary_identity_hash' => 'h', 'input_text' => 'هلا والله', 'target_language' => 'ar',
            'voice_name' => 'Zephyr', 'voice_tier' => 'hd', 'audio_path' => 'demo/a.mp3', 'dialect' => 'ar-EG', 'duration_seconds' => 6,
        ]);
        Storage::disk('public')->put('demo/a.mp3', str_repeat('x', 2000));

        $token = $this->tokenOf($this->share($member, 'demo', $demo->id)->assertOk());
        $this->page($token)->assertOk();
        $this->get('/s/'.$token.'/audio')->assertOk();

        $demo->forceFill(['metadata' => ['deleted_by_member_at' => now()->toIso8601String()]])->save();
        $this->page($token)->assertNotFound();
        $this->get('/s/'.$token.'/audio')->assertNotFound();
    }

    public function test_the_report_link_fills_in_the_message(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice();
        $token = $this->tokenOf($this->share($member, 'audio', $voice->id, 'en'));

        $this->page($token, 'en')->assertSee('topic=voices&amp;report='.$token, false);
        $this->withoutMiddleware(self::LOCALIZED)->get($this->localizedRoute('contact').'?topic=voices&report='.$token)
            ->assertOk()->assertSee('I want to report this shared voice:', false)->assertSee('/s/'.$token, false);
        $this->withoutMiddleware(self::LOCALIZED)->get($this->localizedRoute('contact').'?report=%3Cscript%3E')->assertOk()->assertDontSee('report this shared voice');
    }

    // ── Its audio, card picture and plays ───────────────────────────────────────

    public function test_the_audio_streams_with_seeking_and_stays_out_of_search(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice();
        $token = $this->tokenOf($this->share($member, 'audio', $voice->id));

        $full = $this->get('/s/'.$token.'/audio')->assertOk();
        $this->assertSame('audio/mpeg', $full->headers->get('Content-Type'));
        $this->assertSame('noindex, nofollow', $full->headers->get('X-Robots-Tag'));
        $this->assertStringContainsString('private', (string) $full->headers->get('Cache-Control'));

        $part = $this->get('/s/'.$token.'/audio', ['Range' => 'bytes=0-99'])->assertStatus(206);
        $this->assertSame('bytes 0-99/4000', $part->headers->get('Content-Range'));
        $this->assertSame([], $full->headers->getCookies(), 'no session for the audio');
    }

    public function test_the_card_picture_is_made_once_and_kept(): void
    {
        if (! function_exists('imagecreatefromjpeg')) {
            $this->markTestSkipped('GD is not here.');
        }
        [$member, $voice] = $this->paidMemberWithVoice(voice: ['voice_name' => 'cloned_3']);
        $token = $this->tokenOf($this->share($member, 'audio', $voice->id));

        $card = $this->get('/s/'.$token.'/card?l=en')->assertOk()->assertHeader('X-Share-Card', 'built');
        $this->assertSame('image/jpeg', $card->headers->get('Content-Type'));
        $this->assertStringContainsString('public', (string) $card->headers->get('Cache-Control'));
        $size = getimagesize($card->baseResponse->getFile()->getPathname());
        $this->assertSame([1200, 630], [$size[0], $size[1]]);
        $this->get('/s/zzzzzzzzzz/card')->assertRedirect()->assertHeader('X-Share-Card', 'fallback');
    }

    public function test_a_visitors_play_counts_once_and_the_members_own_never(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice();
        $token = $this->tokenOf($this->share($member, 'audio', $voice->id));

        $this->actingAs($member)->withoutMiddleware([ValidateCsrfToken::class])->post('/s/'.$token.'/played')->assertNoContent();
        $this->assertSame(0, VoiceShare::query()->value('plays'));

        auth()->logout();
        $this->withoutMiddleware([ValidateCsrfToken::class])->post('/s/'.$token.'/played')->assertNoContent();
        $this->withoutMiddleware([ValidateCsrfToken::class])->post('/s/'.$token.'/played')->assertNoContent();
        $this->assertSame(2, VoiceShare::query()->value('plays'));
        $this->assertNotNull(VoiceShare::query()->value('last_played_at'));

        // The member's panel says so.
        $this->share($member, 'audio', $voice->id, 'en')->assertJson(['plays' => 2, 'played' => 'Played 2 times']);
        $this->share($member, 'audio', $voice->id)->assertJson(['played' => 'شُغِّل مرتين']);
    }

    public function test_an_account_made_after_opening_a_link_counts_for_it(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice();
        $token = $this->tokenOf($this->share($member, 'audio', $voice->id));
        $shares = app(VoiceShares::class);

        $shares->signedUp($token, User::factory()->create());
        $shares->signedUp($token, $member);
        $shares->signedUp('not a token', User::factory()->create());
        $this->assertSame(1, VoiceShare::query()->value('signups'));
    }

    // ── Where members find it ───────────────────────────────────────────────────

    public function test_the_studio_and_the_demo_offer_share(): void
    {
        [$member] = $this->paidMemberWithVoice();
        app()->setLocale('en');
        $this->actingAs($member)->withoutMiddleware(self::LOCALIZED)->get($this->localizedRoute('dashboard'))
            ->assertOk()->assertSee('js/voice-share.js', false)->assertSee('data-hx-m="share"', false)->assertSee('"share":"Share"', false);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────────

    private function paidMemberWithVoice(array $voice = [], int $days = 30): array
    {
        static $plans = 0;
        $plan = Plan::factory()->create(['slug' => 'creator-'.(++$plans), 'name' => 'Creator', 'price_cents' => 2200, 'voice_tier' => 'hd', 'is_active' => true,
            'monthly_chars' => 100000, 'max_chars_per_request' => 5000, 'monthly_requests' => 0, 'recent_voices_days' => $days]);
        $member = User::factory()->create(['subscription_status_checked_at' => now()]);
        Subscription::query()->create(['user_id' => $member->id, 'plan_id' => $plan->id, 'status' => 'active']);

        return [$member, $this->voiceFor($member, $voice)];
    }

    private function voiceFor(User $member, array $values = []): AudioGeneration
    {
        static $n = 0;
        $n++;
        Storage::disk('public')->put('audio/v'.$n.'.mp3', str_repeat('a', 4000));

        return AudioGeneration::query()->create($values + [
            'user_id' => $member->id, 'user_sequence_number' => $n, 'input_text' => 'هلا والله، حياكم في متجرنا.', 'source_language' => 'ar',
            'target_language' => 'ar', 'voice_tier' => 'hd', 'voice_name' => 'Zephyr', 'status' => 'done', 'dialect' => 'ar-SA',
            'audio_path' => 'audio/v'.$n.'.mp3', 'duration_seconds' => 21,
        ]);
    }

    private function share(User $member, string $kind, int $id, string $locale = 'ar'): TestResponse
    {
        app()->setLocale($locale);

        return $this->actingAs($member)->withoutMiddleware(self::LOCALIZED)
            ->postJson($this->localizedRoute('voice-shares.store'), ['kind' => $kind, 'id' => $id]);
    }

    private function page(string $token, string $locale = 'ar'): TestResponse
    {
        app()->setLocale($locale);

        return $this->withoutMiddleware(self::LOCALIZED)->get($this->localizedRoute('share.show', ['token' => $token]));
    }

    private function tokenOf(TestResponse $response): string
    {
        return (string) preg_replace('#^.*/s/#', '', (string) $response->json('url'));
    }
}
