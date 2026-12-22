<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Support\Admin\AdminAuthenticator;
use Filament\Facades\Filament;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PragmaRX\Google2FAQRCode\Google2FA;
use Tests\TestCase;

/**
 * The admin's authenticator code (App\Support\Admin\AdminAuthenticator): an admin gives a
 * 6-digit code from an authenticator app once per session before any admin page, any click
 * inside one and any admin-only address outside /admin, however they signed in; members
 * never meet it. Setting it up, the code page, its limits, recovery codes, the 12 hours,
 * signing out, the reset command and the columns kept out of every output.
 */
class AdminAuthenticatorTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'JBSWY3DPEHPK3PXP';

    /** The admin-only addresses outside /admin (routes/web.php), with made-up records. */
    private const OUTSIDE_ADMIN = [
        '/manual-payment-proof/someone@example.test/abcdefabcdef',
        '/admin-audio/cloned-voices/1/sample',
        '/admin-audio/agent-calls/cnv_abcdefghijklmnopqrstuvwx',
        '/admin-audio/hidden/1',
        '/admin-audio/transcripts/tr_abcdefghijklmnopqrstuvwx',
        '/admin-video/dubs/1/clean',
        '/admin-drive/google/connect',
        '/admin-drive/google/callback',
    ];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        AdminAuthenticator::assumePassedInTests(false);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->admin = User::factory()->create(['is_admin' => true, 'email' => 'owner@example.test']);
    }

    protected function tearDown(): void
    {
        AdminAuthenticator::openForServerChecks(false);
        parent::tearDown();
    }

    // ---- setting it up ----

    public function test_an_admin_signed_in_on_the_main_site_without_an_app_is_sent_to_set_it_up(): void
    {
        $this->actingAs($this->admin)->get('/admin/users?tableSearch=x')
            ->assertRedirect(route(AdminAuthenticator::SET_UP_ROUTE));
        $this->assertSame('/admin/users?tableSearch=x', session(AdminAuthenticator::INTENDED));

        // First the set-up code made on the server: no QR code, no secret, before it.
        $page = $this->get(route(AdminAuthenticator::SET_UP_ROUTE))->assertOk();
        $page->assertSee('Set up your authenticator app')
            ->assertSee('Set-up code')
            ->assertSee('admin-mfa-enrol')
            ->assertDontSee('data:image/svg+xml;base64,', false)
            ->assertDontSee('Google')
            ->assertDontSee('Authy');
        $this->assertNull($this->snapshotOf($page, 'set-up-authenticator')['data']['pending']);

        // With it: the QR code.
        $this->enrolledSetUpSnapshot();
        $this->get(route(AdminAuthenticator::SET_UP_ROUTE))->assertOk()->assertSee('data:image/svg+xml;base64,', false);
    }

    public function test_setting_it_up_with_a_right_code_keeps_the_secret_and_shows_the_recovery_codes_once(): void
    {
        $this->actingAs($this->admin);
        $this->get('/admin/users')->assertRedirect(route(AdminAuthenticator::SET_UP_ROUTE));
        $snapshot = $this->enrolledSetUpSnapshot();
        $secret = decrypt($snapshot['data']['pending'])['secret'];
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{16}$/', $secret);

        $response = $this->livewireCall($snapshot, 'confirm', ['code' => $this->codeFor($secret)])->assertOk();
        $html = $response->json('components.0.effects.html');

        $admin = $this->admin->fresh();
        $this->assertSame($secret, $admin->getAppAuthenticationSecret());
        $hashes = $admin->getAppAuthenticationRecoveryCodes();
        $this->assertCount(8, $hashes);
        preg_match_all('/<li class="font-mono[^"]*">([^<]+)<\/li>/', (string) $html, $shown);
        $this->assertCount(8, $shown[1]);
        $this->assertTrue(Hash::check(trim($shown[1][0]), $hashes[0]));
        $this->assertStringNotContainsString(trim($shown[1][0]), json_encode($hashes));
        $this->assertStringContainsString('/admin/users', (string) $html, 'The way on leads to the page asked for.');
        $row = \DB::table('users')->where('id', $this->admin->id)->first();
        $this->assertNull($row->app_authentication_enrol_code, 'The set-up code is used up.');
        $this->assertNull($row->app_authentication_enrol_expires_at);

        // In: the admin and its pages open, and the codes are never shown again.
        $this->get('/admin')->assertOk();
        $this->get(route(AdminAuthenticator::SET_UP_ROUTE))->assertRedirect(route(AdminAuthenticator::CHALLENGE_ROUTE));
        $this->get(route(AdminAuthenticator::CHALLENGE_ROUTE))->assertRedirect();
        $this->assertStringNotContainsString(trim($shown[1][0]), $this->get('/admin/sign-in-security')->assertOk()->getContent());
    }

    public function test_reloading_set_up_shows_the_same_qr_code_until_a_new_set_up_code(): void
    {
        $this->actingAs($this->admin);
        $scanned = decrypt($this->enrolledSetUpSnapshot()['data']['pending'])['secret'];

        // A reload (or the phone's browser dropping the tab): the same secret, so the app scanned still matches.
        $page = $this->get(route(AdminAuthenticator::SET_UP_ROUTE))->assertOk()->assertSee(trim(chunk_split($scanned, 4, ' ')));
        $this->assertSame($scanned, decrypt($this->snapshotOf($page, 'set-up-authenticator')['data']['pending'])['secret']);

        // A new set-up code from the server: a new secret, kept in turn across a reload.
        $fresh = decrypt($this->enrolledSetUpSnapshot()['data']['pending'])['secret'];
        $this->assertNotSame($scanned, $fresh);
        $reloaded = $this->snapshotOf($this->get(route(AdminAuthenticator::SET_UP_ROUTE))->assertOk(), 'set-up-authenticator');
        $this->assertSame($fresh, decrypt($reloaded['data']['pending'])['secret']);

        // The code from the app scanned before the reload sets it up, and the session keeps nothing of it after.
        $this->livewireCall($reloaded, 'confirm', ['code' => $this->codeFor($fresh)])->assertOk();
        $this->assertSame($fresh, $this->admin->fresh()->getAppAuthenticationSecret());
        $this->assertNull(session(AdminAuthenticator::ENROL_SESSION));
    }

    public function test_a_wrong_code_on_set_up_saves_nothing(): void
    {
        $this->actingAs($this->admin);
        $snapshot = $this->enrolledSetUpSnapshot();
        $secret = decrypt($snapshot['data']['pending'])['secret'];

        $response = $this->livewireCall($snapshot, 'confirm', ['code' => $this->wrongCodeFor($secret)])->assertOk();

        $this->assertStringContainsString('That code is not right', (string) $response->json('components.0.effects.html'));
        $this->assertNull($this->admin->fresh()->getAppAuthenticationSecret());
        $this->get('/admin')->assertRedirect(route(AdminAuthenticator::SET_UP_ROUTE));
    }

    public function test_set_up_cannot_replace_an_app_already_set_up(): void
    {
        $this->withSecret();
        $this->actingAs($this->admin);

        $this->get(route(AdminAuthenticator::SET_UP_ROUTE))->assertRedirect(route(AdminAuthenticator::CHALLENGE_ROUTE));

        // A page left open from before the app was set up, its action called now: nothing changes.
        $snapshot = $this->staleSetUpSnapshot();
        $other = decrypt($snapshot['data']['pending'])['secret'];
        $this->livewireCall($snapshot, 'confirm', ['code' => $this->codeFor($other)]);

        $this->assertSame(self::SECRET, $this->admin->fresh()->getAppAuthenticationSecret());
        $this->assertFalse(AdminAuthenticator::sessionPassed(request(), $this->admin->fresh()));
        $this->get('/admin')->assertRedirect(route(AdminAuthenticator::CHALLENGE_ROUTE));
    }

    // ---- the lock ----

    public function test_without_the_code_every_admin_page_click_and_admin_address_is_refused(): void
    {
        $this->withSecret();
        $this->actingAs($this->admin);

        foreach (['/admin', '/admin/users', '/admin/sign-in-security', '/admin/env-editor'] as $page) {
            $this->get($page)->assertRedirect(route(AdminAuthenticator::CHALLENGE_ROUTE));
        }
        foreach (self::OUTSIDE_ADMIN as $address) {
            $this->get($address)->assertRedirect(route(AdminAuthenticator::CHALLENGE_ROUTE));
        }

        // With the code: the same addresses reach their own pages (a record that is not there is a 404).
        $this->passChallenge();
        foreach (['/admin', '/admin/users', '/admin/sign-in-security'] as $page) {
            $this->get($page)->assertOk();
        }
        foreach (self::OUTSIDE_ADMIN as $address) {
            $this->assertStringNotContainsString('/admin/authenticator', (string) $this->get($address)->headers->get('Location'), $address);
        }
    }

    public function test_a_livewire_click_on_an_admin_list_is_refused_without_the_code(): void
    {
        $this->withSecret();
        $this->actingAs($this->admin);
        $this->passChallenge();

        // The users list, drawn while the code was given...
        $snapshot = $this->snapshotOf($this->get('/admin/users')->assertOk(), 'ListUsers');
        $this->livewireCall($snapshot, '$refresh')->assertOk();

        // ...and clicked once the session no longer has it: refused, the click never runs.
        session()->forget(AdminAuthenticator::SESSION);
        $this->get('/admin')->assertRedirect(route(AdminAuthenticator::CHALLENGE_ROUTE));
        $this->livewireCall($snapshot, '$refresh')->assertForbidden();

        // Given again: the same click works.
        $this->passChallenge(1);
        $this->livewireCall($snapshot, '$refresh')->assertOk();
    }

    public function test_the_right_code_opens_the_admin_and_goes_back_to_the_page_asked_for(): void
    {
        $this->withSecret();
        $this->actingAs($this->admin);
        $this->get('/admin/users')->assertRedirect(route(AdminAuthenticator::CHALLENGE_ROUTE));
        $before = session()->getId();

        $snapshot = $this->snapshotOf($this->get(route(AdminAuthenticator::CHALLENGE_ROUTE))->assertOk(), 'challenge-authenticator');
        $response = $this->livewireCall($snapshot, 'verify', ['code' => $this->codeFor(self::SECRET)])->assertOk();

        $this->assertStringEndsWith('/admin/users', (string) $response->json('components.0.effects.redirect'));
        $this->assertNotSame($before, session()->getId(), 'The session gets a new id once the code is given.');
        $this->get('/admin/users')->assertOk();
    }

    public function test_a_wrong_code_shows_a_plain_error(): void
    {
        $this->withSecret();
        $this->actingAs($this->admin);

        $snapshot = $this->snapshotOf($this->get(route(AdminAuthenticator::CHALLENGE_ROUTE)), 'challenge-authenticator');
        $response = $this->livewireCall($snapshot, 'verify', ['code' => $this->wrongCodeFor(self::SECRET)])->assertOk();

        $this->assertStringContainsString('That code is not right', (string) $response->json('components.0.effects.html'));
        $this->get('/admin')->assertRedirect(route(AdminAuthenticator::CHALLENGE_ROUTE));
    }

    public function test_the_sixth_try_in_a_minute_is_refused_without_looking_at_the_code(): void
    {
        $this->withSecret();
        $this->actingAs($this->admin);
        $snapshot = $this->snapshotOf($this->get(route(AdminAuthenticator::CHALLENGE_ROUTE)), 'challenge-authenticator');

        for ($i = 0; $i < 5; $i++) {
            $try = $this->livewireCall($snapshot, 'verify', ['code' => $this->wrongCodeFor(self::SECRET)])->assertOk();
            $this->assertStringContainsString('That code is not right', (string) $try->json('components.0.effects.html'));
            $snapshot = json_decode($try->json('components.0.snapshot'), true);
        }
        $right = $this->codeFor(self::SECRET);
        $response = $this->livewireCall($snapshot, 'verify', ['code' => $right])->assertOk();

        $this->assertStringContainsString('Too many tries', (string) $response->json('components.0.effects.html'));
        $this->get('/admin')->assertRedirect(route(AdminAuthenticator::CHALLENGE_ROUTE));

        // A minute later the same code still works: the refused try never used it up.
        $this->travel(61)->seconds();
        $this->assertTrue(AdminAuthenticator::checkCode($this->admin->fresh(), $right));
    }

    public function test_twenty_tries_in_an_hour_are_the_most(): void
    {
        $this->withSecret();
        $admin = $this->admin->fresh();

        for ($i = 0; $i < 20; $i++) {
            if ($i > 0 && $i % 5 === 0) {
                $this->travel(61)->seconds();
            }
            $this->assertNull(AdminAuthenticator::tooManyTries($admin), "Try {$i}");
        }
        $this->travel(61)->seconds();
        $wait = AdminAuthenticator::tooManyTries($admin);
        $this->assertNotNull($wait);
        $this->assertGreaterThan(60, $wait);
        $this->assertStringContainsString('minutes', AdminAuthenticator::waitMessage($wait));
    }

    public function test_a_recovery_code_works_once(): void
    {
        $this->withSecret();
        $codes = AdminAuthenticator::newRecoveryCodes($this->admin);
        $this->actingAs($this->admin);

        $snapshot = $this->snapshotOf($this->get(route(AdminAuthenticator::CHALLENGE_ROUTE)), 'challenge-authenticator');
        $snapshot = json_decode($this->livewireCall($snapshot, 'toggleRecoveryCode')->json('components.0.snapshot'), true);
        $this->livewireCall($snapshot, 'verify', ['recoveryCode' => $codes[2]])->assertOk();

        $this->get('/admin')->assertOk();
        $this->assertCount(7, $this->admin->fresh()->getAppAuthenticationRecoveryCodes());

        // A new session: the same recovery code no longer works, another one does.
        $this->newSession();
        $snapshot = $this->snapshotOf($this->get(route(AdminAuthenticator::CHALLENGE_ROUTE)), 'challenge-authenticator');
        $snapshot = json_decode($this->livewireCall($snapshot, 'toggleRecoveryCode')->json('components.0.snapshot'), true);
        $response = $this->livewireCall($snapshot, 'verify', ['recoveryCode' => $codes[2]])->assertOk();
        $this->assertStringContainsString('already used', (string) $response->json('components.0.effects.html'));
        $this->get('/admin')->assertRedirect(route(AdminAuthenticator::CHALLENGE_ROUTE));

        $snapshot = json_decode($response->json('components.0.snapshot'), true);
        $this->livewireCall($snapshot, 'verify', ['recoveryCode' => $codes[5]])->assertOk();
        $this->get('/admin')->assertOk();
    }

    public function test_with_every_recovery_code_used_a_recovery_code_is_refused_plainly(): void
    {
        $this->withSecret();
        $this->admin->saveAppAuthenticationRecoveryCodes([]);

        $this->assertFalse(AdminAuthenticator::useRecoveryCode($this->admin->fresh(), 'abcdefghij-klmnopqrst'));
        $this->assertFalse(AdminAuthenticator::useRecoveryCode($this->admin->fresh(), ''));
    }

    public function test_a_code_already_used_is_refused_and_the_next_one_works(): void
    {
        $this->withSecret();
        $admin = $this->admin->fresh();
        $code = $this->codeFor(self::SECRET);

        $this->assertTrue(AdminAuthenticator::checkCode($admin, $code));
        $this->assertFalse(AdminAuthenticator::checkCode($admin, $code), 'The same code twice in its 30 seconds.');
        $this->assertTrue(AdminAuthenticator::checkCode($admin, $this->codeFor(self::SECRET, 1)));
    }

    public function test_codes_one_step_off_work_and_two_steps_off_do_not(): void
    {
        $this->withSecret();

        $this->assertFalse(AdminAuthenticator::checkCode($this->admin->fresh(), $this->codeFor(self::SECRET, -2)));
        $this->assertTrue(AdminAuthenticator::checkCode($this->admin->fresh(), $this->codeFor(self::SECRET, -1)));
        $this->assertFalse(AdminAuthenticator::checkCode($this->admin->fresh(), $this->codeFor(self::SECRET, 2)));
        $this->assertFalse(AdminAuthenticator::checkCode($this->admin->fresh(), 'abc123'));
    }

    public function test_the_code_lasts_twelve_hours(): void
    {
        $this->withSecret();
        $this->actingAs($this->admin);
        $this->passChallenge();

        $this->travel(11)->hours();
        $this->get('/admin')->assertOk();
        $this->travel(61)->minutes();
        $this->get('/admin')->assertRedirect(route(AdminAuthenticator::CHALLENGE_ROUTE));
        $this->assertNull(session(AdminAuthenticator::SESSION));
    }

    public function test_signing_out_ends_it_on_the_admin_and_on_the_main_site(): void
    {
        $this->withSecret();
        $this->actingAs($this->admin);
        $this->passChallenge();
        $this->post('/admin/logout')->assertRedirect();
        $this->assertNull(session(AdminAuthenticator::SESSION));
        $this->actingAs($this->admin)->get('/admin')->assertRedirect(route(AdminAuthenticator::CHALLENGE_ROUTE));

        $this->passChallenge(1);
        $this->post('/logout')->assertRedirect();
        $this->assertNull(session(AdminAuthenticator::SESSION));
        $this->actingAs($this->admin)->get('/admin')->assertRedirect(route(AdminAuthenticator::CHALLENGE_ROUTE));
    }

    public function test_the_challenge_and_setup_pages_still_let_the_admin_sign_out(): void
    {
        $this->withSecret();
        $this->actingAs($this->admin);

        $this->get(route(AdminAuthenticator::CHALLENGE_ROUTE))->assertOk()->assertSee('Sign out');
        $this->post('/admin/logout')->assertRedirect();
        $this->assertGuest();
    }

    public function test_the_admins_own_sign_in_page_asks_for_the_code_once_after_the_password(): void
    {
        $this->withSecret();
        $this->admin->forceFill(['password' => Hash::make('right-password')])->save();

        $snapshot = $this->snapshotOf($this->get('/admin/login')->assertOk(), 'Login');
        $this->livewireCall($snapshot, 'authenticate', ['data.email' => 'owner@example.test', 'data.password' => 'right-password'])->assertOk();
        $this->assertAuthenticatedAs($this->admin);

        // The password page asks nothing more; /admin then asks for the code, once.
        $this->get('/admin')->assertRedirect(route(AdminAuthenticator::CHALLENGE_ROUTE));
        $this->passChallenge();
        $this->get('/admin')->assertOk();
    }

    public function test_a_session_that_passed_for_one_secret_does_not_pass_for_a_new_one(): void
    {
        $this->withSecret();
        $this->actingAs($this->admin);
        $this->passChallenge();

        $this->admin->saveAppAuthenticationSecret('KRSXG5CTMVRXEZLU');
        $this->get('/admin')->assertRedirect(route(AdminAuthenticator::CHALLENGE_ROUTE));
    }

    // ---- members ----

    public function test_members_are_never_asked_and_get_what_they_got_before(): void
    {
        $member = User::factory()->create(['is_admin' => false]);
        $this->actingAs($member);

        $this->get('/admin')->assertForbidden();
        $this->get('/admin/users')->assertForbidden();
        $this->get(route(AdminAuthenticator::SET_UP_ROUTE))->assertForbidden();
        $this->get(route(AdminAuthenticator::CHALLENGE_ROUTE))->assertForbidden();
        foreach (self::OUTSIDE_ADMIN as $address) {
            $this->get($address)->assertForbidden();
        }
        $this->assertNull(session(AdminAuthenticator::SESSION));
        $this->assertNull(session(AdminAuthenticator::INTENDED));

        // Their own pages: the studio (or the demo), the account, as before.
        $studio = $this->get('/dashboard');
        $this->assertNotSame(route(AdminAuthenticator::CHALLENGE_ROUTE), $studio->headers->get('Location'));
        $this->assertNotSame(route(AdminAuthenticator::SET_UP_ROUTE), $studio->headers->get('Location'));
        $this->assertTrue(AdminAuthenticator::passes(request(), $member));
    }

    public function test_a_guest_opening_the_admin_is_sent_to_sign_in_as_before(): void
    {
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->get(route(AdminAuthenticator::CHALLENGE_ROUTE))->assertRedirect('/admin/login');
        $this->get(route(AdminAuthenticator::SET_UP_ROUTE))->assertRedirect('/admin/login');
    }

    public function test_the_new_columns_never_appear_in_any_output_of_a_user(): void
    {
        $this->withSecret();
        AdminAuthenticator::newRecoveryCodes($this->admin->fresh());
        $admin = $this->admin->fresh();

        AdminAuthenticator::issueEnrolCode($admin->id);
        AdminAuthenticator::codeWrong($admin, 'code page', true);
        $admin = $admin->fresh();
        foreach (AdminAuthenticator::COLUMNS as $column) {
            $this->assertArrayNotHasKey($column, $admin->toArray());
        }
        $this->assertStringNotContainsString('app_authentication', $admin->toJson());
        $this->assertStringNotContainsString(self::SECRET, json_encode($admin));
        $this->assertStringNotContainsString(self::SECRET, (string) \DB::table('users')->where('id', $admin->id)->value('app_authentication_secret'), 'Kept encrypted.');
    }

    // ---- before the migration, the reset, the security page ----

    public function test_before_the_migration_the_admin_opens_as_before(): void
    {
        Schema::table('users', function ($table): void {
            $table->dropColumn(AdminAuthenticator::COLUMNS);
        });
        $this->actingAs(User::query()->find($this->admin->id));

        $this->get('/admin')->assertOk()->assertDontSee('Sign-in security');
        $this->artisan('admin:mfa-reset', ['email' => 'owner@example.test'])->assertFailed();

        // Sign-in security is not there yet (its columns are not), rather than an error on MySQL.
        \DB::enableQueryLog();
        $this->get('/admin/sign-in-security')->assertNotFound();
        $this->assertSame(['in_a_row' => 0, 'total' => 0, 'last' => null], AdminAuthenticator::failureSummary(User::query()->find($this->admin->id)));
        foreach (\DB::getQueryLog() as $query) {
            $this->assertStringNotContainsString('app_authentication_failures', $query['query'], 'No query names a column the migration has not added.');
        }
    }

    public function test_the_reset_command_clears_an_admins_app_so_set_up_is_asked_again(): void
    {
        $this->withSecret();
        AdminAuthenticator::newRecoveryCodes($this->admin->fresh());
        Log::spy();

        $this->artisan('admin:mfa-reset', ['email' => 'OWNER@example.test'])
            ->expectsOutputToContain('Set-up code')
            ->assertSuccessful();

        $admin = $this->admin->fresh();
        $this->assertNull($admin->getAppAuthenticationSecret());
        $this->assertNull($admin->getAppAuthenticationRecoveryCodes());
        $this->assertNotNull(\DB::table('users')->where('id', $admin->id)->value('app_authentication_enrol_code'), 'A new set-up code is waiting.');
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'reset from the command line'))->once();
        $this->actingAs($admin)->get('/admin')->assertRedirect(route(AdminAuthenticator::SET_UP_ROUTE));
    }

    public function test_the_reset_command_refuses_members_and_unknown_addresses(): void
    {
        $member = User::factory()->create(['is_admin' => false, 'email' => 'member@example.test']);
        $member->forceFill(['app_authentication_secret' => self::SECRET])->save();

        $this->artisan('admin:mfa-reset', ['email' => 'member@example.test'])->assertFailed();
        $this->artisan('admin:mfa-reset', ['email' => 'nobody@example.test'])->assertFailed();
        $this->assertSame(self::SECRET, $member->fresh()->getAppAuthenticationSecret());
    }

    public function test_new_recovery_codes_need_the_current_code_and_replace_the_old_ones(): void
    {
        $this->withSecret();
        $old = AdminAuthenticator::newRecoveryCodes($this->admin);
        $this->actingAs($this->admin);
        $this->passChallenge();

        $page = $this->get('/admin/sign-in-security')->assertOk()->assertSee('8 of 8')->assertDontSee('Turn off');
        $snapshot = $this->snapshotOf($page, 'SignInSecurity');

        $wrong = $this->livewireCall($snapshot, 'regenerate', ['code' => $this->wrongCodeFor(self::SECRET)])->assertOk();
        $this->assertStringContainsString('That code is not right', (string) $wrong->json('components.0.effects.html'));
        $this->assertTrue(Hash::check($old[0], $this->admin->fresh()->getAppAuthenticationRecoveryCodes()[0]));

        $snapshot = json_decode($wrong->json('components.0.snapshot'), true);
        $right = $this->livewireCall($snapshot, 'regenerate', ['code' => $this->codeFor(self::SECRET, 1)])->assertOk();
        $html = (string) $right->json('components.0.effects.html');
        preg_match_all('/<li class="font-mono[^"]*">([^<]+)<\/li>/', $html, $shown);
        $this->assertCount(8, $shown[1]);

        $hashes = $this->admin->fresh()->getAppAuthenticationRecoveryCodes();
        $this->assertCount(8, $hashes);
        $this->assertFalse(collect($hashes)->contains(fn ($hash) => Hash::check($old[0], $hash)), 'The old codes stop working.');
        $this->assertTrue(Hash::check(trim($shown[1][0]), $hashes[0]));
    }

    public function test_the_admin_menu_has_sign_in_security_and_no_product_is_named(): void
    {
        $this->withSecret();
        $this->actingAs($this->admin);
        $this->passChallenge();

        $html = $this->get('/admin')->assertOk()->getContent();
        $this->assertStringContainsString('Sign-in security', $html);
        $this->assertStringNotContainsString('Google Authenticator', __('filament-panels::auth/multi-factor/app/actions/set-up.modal.description'));
        foreach ([route(AdminAuthenticator::CHALLENGE_ROUTE), '/admin/sign-in-security'] as $page) {
            $this->newSession();
            $this->actingAs($this->admin);
            if ($page !== route(AdminAuthenticator::CHALLENGE_ROUTE)) {
                $this->passChallenge(1);
            }
            $content = (string) $this->get($page)->getContent();
            foreach (['Google', 'Authy', 'Microsoft', '1Password'] as $name) {
                $this->assertStringNotContainsString($name, strip_tags($content), "{$page} names {$name}");
            }
        }
    }

    // ---- the set-up code made on the server ----

    public function test_set_up_needs_the_set_up_code_made_on_the_server(): void
    {
        $this->actingAs($this->admin);
        $snapshot = $this->snapshotOf($this->get(route(AdminAuthenticator::SET_UP_ROUTE))->assertOk(), 'set-up-authenticator');

        // None made yet: the page says how to get one, and shows no QR code.
        $none = $this->livewireCall($snapshot, 'enrol', ['enrolCode' => 'AAAA-BBBB-CCCC-DDDD'])->assertOk();
        $this->assertStringContainsString('No set-up code is waiting', (string) $none->json('components.0.effects.html'));
        $this->assertNull(json_decode($none->json('components.0.snapshot'), true)['data']['pending']);

        // A confirm sent straight to the page, without the set-up code, saves nothing.
        $this->livewireCall($snapshot, 'confirm', ['code' => '123456'])->assertOk();
        $this->assertNull(\DB::table('users')->where('id', $this->admin->id)->value('app_authentication_secret'));

        // Nor does a page past the set-up code in another session (the code noted in this one only).
        $enrolled = $this->enrolledSetUpSnapshot();
        $secret = decrypt($enrolled['data']['pending'])['secret'];
        session()->forget(AdminAuthenticator::ENROL_SESSION);
        $refused = $this->livewireCall($enrolled, 'confirm', ['code' => $this->codeFor($secret)])->assertOk();
        $this->assertStringContainsString('No set-up code is waiting', (string) $refused->json('components.0.effects.html'));
        $this->assertNull(\DB::table('users')->where('id', $this->admin->id)->value('app_authentication_secret'));

        // A wrong one is refused and logged.
        Log::spy();
        AdminAuthenticator::issueEnrolCode($this->admin->id);
        $wrong = $this->livewireCall($snapshot, 'enrol', ['enrolCode' => 'AAAA-BBBB-CCCC-DDDD'])->assertOk();
        $this->assertStringContainsString('That set-up code is not right', (string) $wrong->json('components.0.effects.html'));
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => $message === 'Admin authenticator: wrong code' && ($context['where'] ?? null) === 'set-up code')->once();
    }

    public function test_a_set_up_code_ends_after_thirty_minutes_and_sets_up_one_app_once(): void
    {
        $this->actingAs($this->admin);
        $code = AdminAuthenticator::issueEnrolCode($this->admin->id);
        $this->travel(31)->minutes();
        $snapshot = $this->snapshotOf($this->get(route(AdminAuthenticator::SET_UP_ROUTE))->assertOk(), 'set-up-authenticator');
        $late = $this->livewireCall($snapshot, 'enrol', ['enrolCode' => $code])->assertOk();
        $this->assertStringContainsString('No set-up code is waiting', (string) $late->json('components.0.effects.html'));

        // Given in time, but ended before the app was confirmed: nothing saved.
        $this->travelBack();
        $snapshot = $this->enrolledSetUpSnapshot();
        $secret = decrypt($snapshot['data']['pending'])['secret'];
        $this->travel(31)->minutes();
        $expired = $this->livewireCall($snapshot, 'confirm', ['code' => $this->codeFor($secret)])->assertOk();
        $this->assertStringContainsString('No set-up code is waiting', (string) $expired->json('components.0.effects.html'));
        $this->assertNull(\DB::table('users')->where('id', $this->admin->id)->value('app_authentication_secret'));
        $this->travelBack();

        // Set up once; the same set-up code cannot set up another app after a reset of the secret alone.
        Log::spy();
        $snapshot = $this->enrolledSetUpSnapshot();
        $secret = decrypt($snapshot['data']['pending'])['secret'];
        $this->livewireCall($snapshot, 'confirm', ['code' => $this->codeFor($secret)])->assertOk();
        $this->assertNotNull(\DB::table('users')->where('id', $this->admin->id)->value('app_authentication_secret'));
        Log::shouldHaveReceived('warning')->withArgs(function ($message, $context = []) {
            return $message === 'Admin authenticator: set up'
                && isset($context['ip'], $context['session'])
                && $context['session'] !== session()->getId()
                && strlen((string) $context['session']) === 16;
        })->once();

        \DB::table('users')->where('id', $this->admin->id)->update(['app_authentication_secret' => null]);
        $this->admin->refresh();
        $this->assertFalse(AdminAuthenticator::enrolStillValid($this->admin->fresh(), AdminAuthenticator::enrolNoted(request(), $this->admin->fresh())));
        $again = $this->snapshotOf($this->get(route(AdminAuthenticator::SET_UP_ROUTE))->assertOk(), 'set-up-authenticator');
        $this->assertNull($again['data']['pending'], 'The used set-up code no longer opens the QR code.');
    }

    public function test_the_enrol_command_makes_a_set_up_code_only_while_no_app_is_set_up(): void
    {
        $this->artisan('admin:mfa-enrol', ['email' => 'owner@example.test'])
            ->expectsOutputToContain('Set-up code')
            ->assertSuccessful();
        $row = \DB::table('users')->where('id', $this->admin->id)->first();
        $this->assertNotNull($row->app_authentication_enrol_code);
        $this->assertStringStartsWith('$2y$', $row->app_authentication_enrol_code, 'Only its hash is kept.');

        $this->withSecret();
        $this->artisan('admin:mfa-enrol', ['email' => 'owner@example.test'])->assertFailed();
        $this->assertSame(self::SECRET, $this->admin->fresh()->getAppAuthenticationSecret(), 'Nothing changed.');

        User::factory()->create(['is_admin' => false, 'email' => 'member@example.test']);
        $this->artisan('admin:mfa-enrol', ['email' => 'member@example.test'])->assertFailed();
        $this->artisan('admin:mfa-enrol', ['email' => 'nobody@example.test'])->assertFailed();
        $this->assertNull(\DB::table('users')->where('email', 'member@example.test')->value('app_authentication_enrol_code'));
    }

    // ---- a secret that can no longer be read (the app key changed) ----

    public function test_a_secret_that_can_no_longer_be_read_keeps_the_admin_closed_and_says_to_reset(): void
    {
        $this->storeSecretUnderAnotherKey();
        $admin = User::query()->find($this->admin->id);
        $this->actingAs($admin);

        // Never "no app yet": set-up stays closed, every admin address goes to the code page.
        $this->assertTrue(AdminAuthenticator::hasSecret($admin));
        $this->assertTrue(AdminAuthenticator::unreadable($admin));
        $this->get('/admin')->assertRedirect(route(AdminAuthenticator::CHALLENGE_ROUTE));
        $this->get('/admin-audio/hidden/1')->assertRedirect(route(AdminAuthenticator::CHALLENGE_ROUTE));
        $this->get(route(AdminAuthenticator::SET_UP_ROUTE))->assertRedirect(route(AdminAuthenticator::CHALLENGE_ROUTE));

        // The code page says what to do, and takes no code.
        $page = $this->get(route(AdminAuthenticator::CHALLENGE_ROUTE))->assertOk();
        $page->assertSee('can no longer be checked')->assertSee('admin-mfa-reset')->assertDontSee('authenticator-code', false);
        $snapshot = $this->snapshotOf($page, 'challenge-authenticator');
        $this->livewireCall($snapshot, 'verify', ['code' => $this->codeFor(self::SECRET)])->assertOk();
        $this->get('/admin')->assertRedirect(route(AdminAuthenticator::CHALLENGE_ROUTE));
        $this->assertFalse(AdminAuthenticator::useRecoveryCode($admin, 'abcdefghij-klmnopqrst'));

        // A click inside an admin page: refused plainly, not a server error.
        $this->get('/admin/users', ['X-Livewire' => 'true'])->assertForbidden();

        // The admin's own studio still opens.
        $this->assertNotSame(500, $this->get('/dashboard')->status());
    }

    public function test_the_reset_command_clears_a_secret_that_can_no_longer_be_read(): void
    {
        $this->storeSecretUnderAnotherKey();
        \DB::table('users')->where('id', $this->admin->id)->update(['app_authentication_failures' => 10]);
        Log::spy();

        $this->artisan('admin:mfa-reset', ['email' => 'owner@example.test'])->assertSuccessful();

        $row = \DB::table('users')->where('id', $this->admin->id)->first();
        $this->assertNull($row->app_authentication_secret);
        $this->assertNull($row->app_authentication_recovery_codes);
        $this->assertNull($row->app_authentication_failures);
        $this->assertNotNull($row->app_authentication_enrol_code);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => str_contains($message, 'reset from the command line') && ($context['had_app'] ?? null) === true)->once();
        $this->actingAs(User::query()->find($this->admin->id))->get('/admin')->assertRedirect(route(AdminAuthenticator::SET_UP_ROUTE));
    }

    // ---- limits that hold ----

    public function test_tries_are_counted_before_they_are_compared_and_a_refused_minute_try_is_not_counted_in_the_hour(): void
    {
        $this->withSecret();
        $admin = $this->admin->fresh();
        for ($i = 0; $i < 5; $i++) {
            $this->assertNull(AdminAuthenticator::tooManyTries($admin));
        }
        for ($i = 0; $i < 10; $i++) {
            $this->assertNotNull(AdminAuthenticator::tooManyTries($admin));
        }
        $this->assertSame(5, RateLimiter::attempts('admin-authenticator:hour:'.$admin->id));
        $this->assertSame(15, RateLimiter::attempts('admin-authenticator:minute:'.$admin->id));
    }

    public function test_ten_wrong_codes_in_a_row_turn_codes_from_the_app_off_until_a_recovery_code(): void
    {
        $this->withSecret();
        $codes = AdminAuthenticator::newRecoveryCodes($this->admin);
        $this->actingAs($this->admin);
        Log::spy();

        $snapshot = $this->snapshotOf($this->get(route(AdminAuthenticator::CHALLENGE_ROUTE)), 'challenge-authenticator');
        for ($i = 1; $i <= 10; $i++) {
            if ($i > 1 && ($i - 1) % 5 === 0) {
                $this->travel(61)->seconds();
            }
            $try = $this->livewireCall($snapshot, 'verify', ['code' => $this->wrongCodeFor(self::SECRET)])->assertOk();
            $snapshot = json_decode($try->json('components.0.snapshot'), true);
        }
        $this->assertStringContainsString('Codes from the app are off', (string) $try->json('components.0.effects.html'));
        $this->assertTrue($snapshot['data']['useRecoveryCode']);
        $this->assertSame(10, AdminAuthenticator::failuresInARow($this->admin));
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => $message === 'Admin authenticator: wrong code' && isset($context['user_id'], $context['ip']) && ! array_key_exists('code', $context))->times(10);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'codes from the app turned off'))->once();

        // Even the right code from the app is refused now, and not looked at.
        $this->travel(61)->seconds();
        $right = $this->codeFor(self::SECRET);
        $locked = $this->livewireCall($snapshot, 'verify', ['useRecoveryCode' => false, 'code' => $right])->assertOk();
        $this->assertStringContainsString('Codes from the app are off', (string) $locked->json('components.0.effects.html'));
        $this->get('/admin')->assertRedirect(route(AdminAuthenticator::CHALLENGE_ROUTE));
        $this->assertSame(10, AdminAuthenticator::failuresInARow($this->admin));

        // The page opens on the recovery code; one turns codes from the app on again.
        $page = $this->get(route(AdminAuthenticator::CHALLENGE_ROUTE))->assertOk()->assertSee('Codes from the app are off');
        $snapshot = $this->snapshotOf($page, 'challenge-authenticator');
        $this->assertTrue($snapshot['data']['useRecoveryCode']);
        $passed = $this->livewireCall($snapshot, 'verify', ['recoveryCode' => $codes[0]])->assertOk();
        // The admin is told, there and on Sign-in security.
        $told = app(NotificationMailbox::class)->pull([$passed->json('filamentNotificationBatch')]);
        $this->assertStringContainsString('10 wrong codes were typed before yours', json_encode($told));
        $this->get('/admin')->assertOk();
        $this->assertSame(0, AdminAuthenticator::failuresInARow($this->admin));
        $this->assertTrue(AdminAuthenticator::checkCode($this->admin->fresh(), $right));

        $security = $this->get('/admin/sign-in-security')->assertOk();
        $security->assertSee('Wrong codes');
        $this->assertMatchesRegularExpression('/data-wrong-codes-total>\s*10\s*</', $security->getContent());
    }

    public function test_the_lasting_limit_takes_one_try_at_a_time(): void
    {
        $this->withSecret();
        \DB::table('users')->where('id', $this->admin->id)->update(['app_authentication_failures' => 8]);

        $this->assertTrue(AdminAuthenticator::takeCodeTry($this->admin));
        $this->assertTrue(AdminAuthenticator::takeCodeTry($this->admin));
        $this->assertFalse(AdminAuthenticator::takeCodeTry($this->admin));
        $this->assertSame(10, AdminAuthenticator::failuresInARow($this->admin));

        // A right code gives back its own try and starts the count again.
        $this->assertSame(9, AdminAuthenticator::codeRight($this->admin, tookATry: true));
        $this->assertSame(0, AdminAuthenticator::failuresInARow($this->admin));
    }

    // ---- the server's own check scripts ----

    public function test_the_server_check_scripts_open_admin_pages_with_their_own_switch_on_the_command_line_only(): void
    {
        // As scripts/support/staging_page_check.php and admin_lists_check.php open a page: the admin set on
        // the guard, a fresh session, the request handed to the kernel (no browser, no code).
        $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        $open = function () use ($kernel): \Symfony\Component\HttpFoundation\Response {
            $this->app['auth']->guard('web')->setUser($this->admin->fresh());
            $this->app['session']->driver()->flush();
            $request = \Illuminate\Http\Request::create('/admin/users', 'GET', [], [], [], ['HTTP_ACCEPT' => 'text/html']);
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);

            return $response;
        };

        foreach (['no app yet' => false, 'an app set up' => true] as $case => $withApp) {
            if ($withApp) {
                $this->withSecret();
            }
            AdminAuthenticator::openForServerChecks(false);
            $this->assertSame(302, $open()->getStatusCode(), $case.': without the switch, the code is asked.');
            AdminAuthenticator::openForServerChecks();
            $this->assertSame(200, $open()->getStatusCode(), $case.': the scripts\' switch opens the page.');
        }

        // Never in a request a browser sends (not on the command line).
        $console = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $console->setValue($this->app, false);
        try {
            $this->assertFalse(AdminAuthenticator::passes(\Illuminate\Http\Request::create('/admin'), $this->admin->fresh()));
        } finally {
            $console->setValue($this->app, null);
        }

        // Both scripts turn it on, and still run on a server whose code does not have it yet.
        foreach (['scripts/support/staging_page_check.php', 'scripts/support/admin_lists_check.php'] as $script) {
            $this->assertStringContainsString(
                "if (method_exists(App\\Support\\Admin\\AdminAuthenticator::class, 'openForServerChecks')) {",
                (string) file_get_contents(base_path($script)), $script);
        }
    }

    // ---- helpers ----

    /** The secret as another app key would have stored it (the key rotated, or the database copied to another server). */
    private function storeSecretUnderAnotherKey(): void
    {
        $other = new Encrypter(random_bytes(32), 'AES-256-CBC');
        \DB::table('users')->where('id', $this->admin->id)->update([
            'app_authentication_secret' => $other->encryptString(self::SECRET),
            'app_authentication_recovery_codes' => $other->encryptString(json_encode([Hash::make('abcdefghij-klmnopqrst')])),
        ]);
    }

    private function withSecret(): void
    {
        $this->admin->forceFill(['app_authentication_secret' => self::SECRET])->save();
        $this->admin->refresh();
    }

    private function codeFor(string $secret, int $steps = 0): string
    {
        $google2fa = app(Google2FA::class);

        return $google2fa->oathTotp($secret, $google2fa->getTimestamp() + $steps);
    }

    private function wrongCodeFor(string $secret): string
    {
        $valid = [$this->codeFor($secret, -1), $this->codeFor($secret), $this->codeFor($secret, 1)];
        foreach (['000000', '111111', '222222', '333333'] as $code) {
            if (! in_array($code, $valid, true)) {
                return $code;
            }
        }

        return '444444';
    }

    /** Gives the code through the real challenge page (steps ahead, when an earlier code was used). */
    private function passChallenge(int $steps = 0): void
    {
        $snapshot = $this->snapshotOf($this->get(route(AdminAuthenticator::CHALLENGE_ROUTE))->assertOk(), 'challenge-authenticator');
        $this->livewireCall($snapshot, 'verify', ['code' => $this->codeFor(self::SECRET, $steps)])->assertOk();
        $this->assertTrue(AdminAuthenticator::sessionPassed(request(), $this->admin->fresh()) || session()->has(AdminAuthenticator::SESSION));
    }

    /** A fresh browser session, still signed in as the same admin. */
    private function newSession(): void
    {
        session()->flush();
        session()->regenerate();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->admin->fresh());
    }

    /** The page component's snapshot from its HTML (the one whose name holds $hint). */
    private function snapshotOf(TestResponse $response, string $hint): array
    {
        preg_match_all('/wire:snapshot="([^"]*)"/', (string) $response->getContent(), $matches);
        $this->assertNotEmpty($matches[1], 'The page has a Livewire component.');
        $snapshots = array_map(fn ($raw) => json_decode(htmlspecialchars_decode($raw, ENT_QUOTES | ENT_SUBSTITUTE), true), $matches[1]);
        foreach ($snapshots as $snapshot) {
            if (str_contains((string) ($snapshot['memo']['name'] ?? ''), $hint)) {
                return $snapshot;
            }
        }
        $this->fail('No component named like '.$hint.': '.implode(', ', array_map(fn ($s) => $s['memo']['name'] ?? '?', $snapshots)));
    }

    /** One click on the page, the way the browser sends it: to Livewire's update address. */
    private function livewireCall(array $snapshot, string $method, array $updates = []): TestResponse
    {
        // Each click is its own request on the server: nothing Livewire noted for the last one carries over.
        Livewire::flushState();

        return $this->postJson(app('livewire')->getUpdateUri(), [
            'components' => [[
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                'updates' => $updates,
                'calls' => [['method' => $method, 'path' => '', 'params' => []]],
            ]],
        ], ['X-Livewire' => 'true']);
    }

    /**
     * The setup page past its first step: a set-up code made as the server does
     * (admin:mfa-enrol), typed on the page; returns the snapshot that carries the new secret.
     */
    private function enrolledSetUpSnapshot(): array
    {
        $code = AdminAuthenticator::issueEnrolCode($this->admin->id);
        $snapshot = $this->snapshotOf($this->get(route(AdminAuthenticator::SET_UP_ROUTE))->assertOk(), 'set-up-authenticator');
        $this->assertNull($snapshot['data']['pending'], 'No secret before the set-up code.');
        $before = session()->getId();
        $response = $this->livewireCall($snapshot, 'enrol', ['enrolCode' => strtolower($code)])->assertOk();
        $this->assertNotSame($before, session()->getId(), 'The session gets a new id once the set-up code is given.');
        $snapshot = json_decode($response->json('components.0.snapshot'), true);
        $this->assertNotNull($snapshot['data']['pending'], 'The set-up code opens the QR code.');

        return $snapshot;
    }

    /** A setup page's snapshot carrying another secret, as if left open from before the app was set up. */
    private function staleSetUpSnapshot(): array
    {
        $this->admin->forceFill(['app_authentication_secret' => null])->save();
        $snapshot = $this->enrolledSetUpSnapshot();
        $this->admin->forceFill(['app_authentication_secret' => self::SECRET])->save();
        $this->admin->refresh();
        $this->assertNotNull($snapshot['data']['pending']);

        return $snapshot;
    }
}
