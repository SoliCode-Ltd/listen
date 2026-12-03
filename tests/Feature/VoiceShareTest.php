<?php

namespace Tests\Feature;

use App\Filament\Resources\VoiceShareResource;
use App\Filament\Resources\VoiceShareResource\Pages\ListVoiceShares;
use App\Filament\Widgets\VoiceShareSummary;
use App\Models\AudioGeneration;
use App\Models\DemoVoiceGeneration;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\Subscription;
use App\Models\User;
use App\Models\VoiceShare;
use App\Models\VoiceShareListener;
use App\Models\VoiceShareSignup;
use App\Services\Acquisition\VisitSources;
use App\Services\Sharing\VoiceShares;
use App\Support\Acquisition\Channels;
use App\Support\PublicPageCache;
use App\Support\VoiceRatingStats;
use Filament\Facades\Filament;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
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
        VoiceRatingStats::forget();
        VoiceShareResource::forgetSales();
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        VoiceShares::forgetReady();
        // Kept for the request in the app; tests reuse ids, so none may outlive its test.
        VoiceRatingStats::forget();
        VoiceShareResource::forgetSales();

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
        $page->assertSee('/s/'.$token.'/audio', false)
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

    public function test_an_account_made_after_opening_a_link_counts_for_it_once(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice();
        $token = $this->tokenOf($this->share($member, 'audio', $voice->id));
        $shares = app(VoiceShares::class);
        $newcomer = User::factory()->create();

        $shares->signedUp($token, $newcomer);
        $shares->signedUp($token, $newcomer);
        $shares->signedUp($token, $member);
        $shares->signedUp('not a token', User::factory()->create());
        $this->assertSame(1, VoiceShare::query()->value('signups'));
        $this->assertSame([$newcomer->id], VoiceShareSignup::query()->pluck('user_id')->all());
    }

    // ── What happens to a link (Content → Shared voices) ───────────────────────

    public function test_signing_up_after_opening_a_link_counts_for_it_and_for_where_members_come_from(): void
    {
        SiteSetting::set('pricing_forced_country_code', 'EG', 'billing');
        [$member, $voice] = $this->paidMemberWithVoice();
        $token = $this->tokenOf($this->share($member, 'audio', $voice->id));
        auth()->logout();

        // Found the site on Google first, then a friend's voice came through WhatsApp (which hides the link).
        $visits = json_encode([
            'f' => ['h' => 'google.com', 'p' => '/en', 'u' => [], 'k' => [], 't' => now()->subDays(5)->timestamp],
            'l' => ['h' => '', 'p' => '/ar/s/'.$token, 'u' => [], 'k' => [], 't' => now()->subHour()->timestamp],
        ]);
        $this->withCookie(VisitSources::COOKIE, $visits)->postLocalizedRoute('register.submit', [
            'name' => 'Friend', 'email' => 'friend@example.test', 'password' => 'password123', 'password_confirmation' => 'password123',
        ]);

        $friend = User::query()->where('email', 'friend@example.test')->firstOrFail();
        $this->assertSame(1, VoiceShare::query()->value('signups'));
        $this->assertSame([$friend->id], VoiceShareSignup::query()->pluck('user_id')->all());
        $this->assertSame(Channels::SHARED_VOICE, $friend->memberSource?->channel);
        $this->assertSame('/ar/s/'.$token, $friend->memberSource?->landing_path);
        $this->assertSame(Channels::SEARCH, $friend->memberSource?->first_channel);
    }

    public function test_a_link_opened_where_the_consent_rules_apply_does_not_follow_the_account(): void
    {
        SiteSetting::set('pricing_forced_country_code', 'DE', 'billing');
        [$member, $voice] = $this->paidMemberWithVoice();
        $token = $this->tokenOf($this->share($member, 'audio', $voice->id));
        auth()->logout();

        $visits = json_encode(['f' => ['h' => '', 'p' => '/ar/s/'.$token, 'u' => [], 'k' => [], 't' => now()->timestamp]]);
        $this->withCookie(VisitSources::COOKIE, $visits)->postLocalizedRoute('register.submit', [
            'name' => 'Friend', 'email' => 'friend-de@example.test', 'password' => 'password123', 'password_confirmation' => 'password123',
        ]);

        $this->assertTrue(User::query()->where('email', 'friend-de@example.test')->exists());
        $this->assertSame(0, VoiceShare::query()->value('signups'));
        $this->assertSame(0, VoiceShareSignup::query()->count());
    }

    public function test_opening_counts_people_not_chat_apps_previews_or_the_member(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice();
        $token = $this->tokenOf($this->share($member, 'audio', $voice->id));
        auth()->logout();
        $phone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1';

        $this->withHeader('User-Agent', $phone)->get($this->pageUrl($token))->assertOk();
        foreach (['WhatsApp/2.24.1.6 A', 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)', 'TelegramBot (like TwitterBot)', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', ''] as $reader) {
            $this->withHeader('User-Agent', $reader)->get($this->pageUrl($token))->assertOk();
        }
        $this->withHeaders(['User-Agent' => $phone, 'Sec-Purpose' => 'prefetch'])->get($this->pageUrl($token))->assertOk();
        $this->actingAs($member)->withHeader('User-Agent', $phone)->get($this->pageUrl($token))->assertOk();

        $this->assertSame(1, VoiceShare::query()->value('opens'));
        $this->assertNotNull(VoiceShare::query()->value('last_opened_at'));
        // A phone in a chat app's own browser is a person.
        $this->assertFalse(VoiceShares::isReader('Mozilla/5.0 (Linux; Android 14; CUBOT X30) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36 Telegram-Android/11.5.3'));
        $this->assertFalse(VoiceShares::isReader('Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 [FBAN/FBIOS;FBAV/490.0]'));
    }

    public function test_each_person_who_plays_is_kept_once_and_never_by_their_address(): void
    {
        SiteSetting::set('pricing_forced_country_code', 'EG', 'billing');
        [$member, $voice] = $this->paidMemberWithVoice();
        $token = $this->tokenOf($this->share($member, 'audio', $voice->id));
        auth()->logout();
        $play = fn (string $ip, string $agent) => $this->withoutMiddleware([ValidateCsrfToken::class])
            ->withServerVariables(['REMOTE_ADDR' => $ip])->withHeader('User-Agent', $agent)->post('/s/'.$token.'/played')->assertNoContent();

        $play('203.0.113.7', 'Phone A');
        $play('203.0.113.7', 'Phone A');
        $play('203.0.113.7', 'Laptop B');
        $friend = User::factory()->create();
        $this->actingAs($friend);
        $play('198.51.100.2', 'Phone C');
        $play('198.51.100.9', 'Phone C');
        auth()->logout();

        $this->assertSame(5, VoiceShare::query()->value('plays'));
        $listeners = VoiceShareListener::query()->orderBy('id')->get();
        $this->assertSame([2, 1, 2], $listeners->pluck('plays')->all());
        $this->assertSame('u:'.$friend->id, $listeners[2]->listener);
        $this->assertSame($friend->id, $listeners[2]->user_id);
        foreach ($listeners as $listener) {
            $this->assertStringNotContainsString('203.0.113', $listener->listener);
        }

        // Where the consent rules apply: the play counts, who played does not.
        SiteSetting::set('pricing_forced_country_code', 'FR', 'billing');
        $play('192.0.2.44', 'Phone D');
        $this->assertSame(6, VoiceShare::query()->value('plays'));
        $this->assertSame(3, VoiceShareListener::query()->count());
    }

    public function test_the_member_tells_how_they_sent_it_and_only_for_their_own_live_link(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice();
        $this->share($member, 'audio', $voice->id);
        $sent = fn (User $who, string $how) => $this->actingAs($who)->withoutMiddleware(self::LOCALIZED)
            ->postJson($this->localizedRoute('voice-shares.sent'), ['kind' => 'audio', 'id' => $voice->id, 'how' => $how]);

        $sent($member, 'copy')->assertNoContent();
        $sent($member, 'copy')->assertNoContent();
        $sent($member, 'sheet')->assertNoContent();
        $sent($member, 'file')->assertNoContent();
        $sent($member, 'print')->assertUnprocessable();
        $sent(User::factory()->create(), 'copy')->assertNoContent();

        $share = VoiceShare::query()->firstOrFail();
        $this->assertSame([2, 1, 1], [$share->copies, $share->sheet_shares, $share->file_sends]);
    }

    public function test_sharing_again_after_a_stop_keeps_the_voices_counts(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice();
        $old = $this->tokenOf($this->share($member, 'audio', $voice->id));
        auth()->logout();
        $this->withoutMiddleware([ValidateCsrfToken::class])->post('/s/'.$old.'/played')->assertNoContent();
        app(VoiceShares::class)->signedUp($old, User::factory()->create());
        app(VoiceShares::class)->stop($member, 'audio', $voice->id);

        $this->share($member, 'audio', $voice->id)->assertJson(['existed' => false, 'plays' => 1]);
        $this->assertSame(1, VoiceShare::query()->value('signups'));
    }

    public function test_the_admin_lists_every_link_with_its_numbers_and_what_its_accounts_paid(): void
    {
        [$member, $voice] = $this->paidMemberWithVoice();
        $token = $this->tokenOf($this->share($member, 'audio', $voice->id));
        $this->actingAs($member)->withoutMiddleware(self::LOCALIZED)
            ->postJson($this->localizedRoute('voice-shares.sent'), ['kind' => 'audio', 'id' => $voice->id, 'how' => 'sheet'])->assertNoContent();
        auth()->logout();
        $this->withHeader('User-Agent', 'Mozilla/5.0 (iPhone) Safari/604.1')->get($this->pageUrl($token))->assertOk();
        $this->withoutMiddleware([ValidateCsrfToken::class])->post('/s/'.$token.'/played')->assertNoContent();
        $buyer = User::factory()->create(['name' => 'Buyer Friend']);
        $browser = User::factory()->create(['name' => 'Free Friend']);
        app(VoiceShares::class)->signedUp($token, $buyer);
        app(VoiceShares::class)->signedUp($token, $browser);
        foreach ([[2200, 0], [2200, 2200], [900, 0]] as $i => [$amount, $refunded]) {
            Payment::query()->create(['user_id' => $buyer->id, 'reference' => 'test:'.$i, 'method' => Payment::METHOD_CARD,
                'amount_minor' => $amount, 'refunded_minor' => $refunded, 'currency' => 'USD', 'paid_at' => now()]);
        }
        // Someone else's link with nothing from it, and staff's own test link, left out of the totals.
        [$other, $otherVoice] = $this->paidMemberWithVoice();
        $this->share($other, 'audio', $otherVoice->id);
        $admin = User::factory()->create(['is_admin' => true]);
        $this->share($admin, 'audio', $this->voiceFor($admin)->id);
        VoiceRatingStats::forget();
        VoiceShareResource::forgetSales();

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $share = VoiceShare::query()->where('token', $token)->firstOrFail();

        Livewire::test(VoiceShareSummary::class)->assertOk()
            ->assertSee('2 by 2 members')
            ->assertSee('Copied 0 · Sheet 1 · File 0')
            ->assertSee('1 account · USD 31.00');
        Livewire::test(ListVoiceShares::class)->assertOk()
            ->assertCanSeeTableRecords([$share])
            ->assertSee('Share sheet 1')
            ->assertSee('1 · USD 31.00')
            ->assertCanNotSeeTableRecords(VoiceShare::query()->where('user_id', $admin->id)->get())
            ->searchTable((string) $other->email)
            ->assertCanNotSeeTableRecords([$share])
            ->searchTable((string) $member->email)
            ->assertCanSeeTableRecords([$share])
            ->searchTable('')
            ->set('activeTab', 'signups')
            ->assertCanSeeTableRecords([$share])
            ->assertCountTableRecords(1);
        $this->get(VoiceShareResource::getUrl('view', ['record' => $share]))->assertOk()
            ->assertSee('Buyer Friend')->assertSee('Free Friend')->assertSee('USD 31.00')
            ->assertSee('Accounts made after opening it (2)');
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

    private function pageUrl(string $token): string
    {
        app()->setLocale('ar');
        $this->withoutMiddleware(self::LOCALIZED);

        return $this->localizedRoute('share.show', ['token' => $token]);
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
