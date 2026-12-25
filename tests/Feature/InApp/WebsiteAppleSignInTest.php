<?php

namespace Tests\Feature\InApp;

use App\Models\User;
use App\Services\Auth\AppleSignIn;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * "Sign in with Apple" on the website, in browsers (AuthController::appleWebRedirect, the
 * callback Apple posts to, and appleWebFinish). Apple is faked: the tests sign their own
 * tokens and serve their own "Apple" public key, as for the iPhone app (IphoneAppleSignInTest).
 */
class WebsiteAppleSignInTest extends InAppTestCase
{
    private const KEY_ID = 'TESTKEY01';

    private const SUB = '001234.abcdef0123456789abcdef0123456789.0123';

    /** @var \OpenSSLAsymmetricKey the key "Apple" signs with in these tests */
    private $appleKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPlansWithEverythingOpen();
        Cache::flush();
        $this->appleKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->fakeApple();
    }

    private function fakeApple(array $more = []): void
    {
        $details = openssl_pkey_get_details($this->appleKey)['rsa'];
        $b64 = fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        Http::fake($more + [
            'appleid.apple.com/auth/keys' => Http::response(['keys' => [
                ['kty' => 'RSA', 'kid' => self::KEY_ID, 'use' => 'sig', 'alg' => 'RS256', 'n' => $b64($details['n']), 'e' => $b64($details['e'])],
            ]]),
        ]);
    }

    /** A token as Apple signs it for the website (its Services ID), with these claims changed or added. */
    private function token(string $nonce, array $claims = []): string
    {
        $b64 = fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $body = array_filter($claims + [
            'iss' => 'https://appleid.apple.com',
            'aud' => 'studio.listenai.web',
            'exp' => time() + 600,
            'iat' => time(),
            'sub' => self::SUB,
            'nonce' => $nonce,
            'email' => 'fatima@example.test',
            'email_verified' => 'true',
        ], fn ($value) => $value !== null);
        $unsigned = $b64((string) json_encode(['alg' => 'RS256', 'kid' => self::KEY_ID])).'.'.$b64((string) json_encode($body));
        openssl_sign($unsigned, $signature, $this->appleKey, OPENSSL_ALGO_SHA256);

        return $unsigned.'.'.$b64($signature);
    }

    /** "Continue with Apple" in a browser: the address of Apple's page, as its parts. */
    private function goToApple(): array
    {
        $response = $this->inBrowser()->get($this->localizedRoute('auth.apple.web'));
        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith('https://appleid.apple.com/auth/authorize?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $query;
    }

    /** Apple's form post back to the site, then the browser following it to the finish. */
    private function comeBack(array $form): TestResponse
    {
        $callback = $this->post('/auth/apple/callback', $form);
        $callback->assertStatus(303);
        $finish = (string) $callback->headers->get('Location');
        $this->assertMatchesRegularExpression('#/(en|ar)/auth/apple/finish\?ticket=[A-Za-z0-9]{48}$#', $finish);

        // On the site the finish is under the language (/en/...); tests run without that prefix.
        return $this->inBrowser()->get((string) preg_replace('#^https?://[^/]+/(en|ar)/#', '/', $finish));
    }

    public function test_the_website_offers_apple_beside_google_and_the_apps_do_not_show_this_one(): void
    {
        foreach (['login', 'register'] as $page) {
            $browser = (string) $this->inBrowser()->page($page)->assertOk()->getContent();
            $this->assertStringContainsString('href="'.route('auth.apple.web').'"', $browser, $page);
            $this->assertStringContainsString($page === 'register' ? 'apple-sign-up-en-white.png' : 'apple-continue-en-white.png', $browser, $page);

            // The apps: Android has no Apple sign-in; the iPhone app has its own, through the phone.
            $android = (string) $this->as(null, 'en', self::APP_UA)->page($page)->assertOk()->getContent();
            $this->assertStringNotContainsString('auth/apple/redirect', $android, $page);
            $iphone = (string) $this->as(null, 'en', self::IPHONE_APP_UA)->page($page)->assertOk()->getContent();
            $this->assertStringNotContainsString('auth/apple/redirect', $iphone, $page);
        }

        // Switched off with an empty Services ID.
        config(['services.apple_sign_in.web_client_id' => '']);
        $this->inBrowser()->page('login')->assertOk()->assertDontSee('auth/apple/redirect', false);
        $this->inBrowser()->get($this->localizedRoute('auth.apple.web'))->assertRedirect($this->localizedRoute('login'));
    }

    public function test_where_apples_fonts_are_missing_the_google_button_takes_the_look_alikes_kept_on_the_site(): void
    {
        foreach (['login', 'register'] as $page) {
            // Browsers (the page itself tells Apple's devices from the rest) and the iPhone app: both show Apple's button.
            foreach ([null, self::IPHONE_APP_UA] as $ua) {
                $html = (string) ($ua ? $this->as(null, 'en', $ua) : $this->inBrowser())->page($page)->assertOk()->getContent();
                $this->assertStringContainsString('listen-no-apple-lettering', $html, $page);
                $this->assertStringContainsString('fonts/sign-in/latin.woff2', $html, $page);
                $this->assertStringContainsString('fonts/sign-in/arabic.woff2', $html, $page);
            }
            // The Android app has no Apple button, so nothing to match.
            $android = (string) $this->as(null, 'en', self::APP_UA)->page($page)->assertOk()->getContent();
            $this->assertStringNotContainsString('fonts/sign-in/', $android, $page);
        }

        // The files are on the site, small, and their licence beside them.
        foreach (['latin.woff2', 'arabic.woff2'] as $file) {
            $this->assertFileExists(public_path('fonts/sign-in/'.$file));
            $this->assertLessThan(60_000, filesize(public_path('fonts/sign-in/'.$file)), $file);
        }
        $this->assertFileExists(public_path('fonts/sign-in/OFL-Inter.txt'));
        $this->assertFileExists(public_path('fonts/sign-in/OFL-NotoKufiArabic.txt'));
    }

    public function test_apple_is_asked_for_this_website_with_its_return_address_and_a_one_time_value(): void
    {
        $query = $this->goToApple();

        $this->assertSame('studio.listenai.web', $query['client_id']);
        $this->assertSame('https://'.parse_url(url('/'), PHP_URL_HOST).'/auth/apple/callback', $query['redirect_uri']);
        $this->assertSame('code id_token', $query['response_type']);
        $this->assertSame('form_post', $query['response_mode']);
        $this->assertSame('name email', $query['scope']);
        $this->assertSame(40, strlen($query['state']));
        $this->assertSame(40, strlen($query['nonce']));
        $this->assertNotSame($query['state'], $query['nonce']);
    }

    public function test_a_new_member_joins_with_apple_on_the_website(): void
    {
        $query = $this->goToApple();

        $response = $this->comeBack([
            'state' => $query['state'],
            'code' => 'c0de',
            'id_token' => $this->token($query['nonce']),
            'user' => json_encode(['name' => ['firstName' => 'Fatima', 'lastName' => 'Al Saud'], 'email' => 'fatima@example.test']),
        ]);

        $response->assertRedirect();
        $member = User::query()->where('email', 'fatima@example.test')->sole();
        $this->assertAuthenticatedAs($member);
        $this->assertSame('Fatima Al Saud', $member->name);
        $this->assertSame(self::SUB, $member->apple_id);
        $this->assertNotNull($member->email_verified_at);
        $this->assertTrue($member->planSubscriptions()->exists());
        $this->assertDoesNotMatchRegularExpression('#pricing|billing#', (string) $response->headers->get('Location'));
    }

    public function test_a_visit_still_heading_to_the_old_demo_page_lands_on_the_dashboard(): void
    {
        $this->withSession(['url.intended' => url('/ar/demo?try=1')]);
        $query = $this->goToApple();

        $this->comeBack(['state' => $query['state'], 'code' => 'c0de', 'id_token' => $this->token($query['nonce'])])
            ->assertRedirect(url('/ar/dashboard'));
    }

    public function test_the_same_apple_person_as_in_the_iphone_app_is_the_same_member(): void
    {
        $member = User::factory()->create(['email' => 'x7k2p9@privaterelay.appleid.com', 'apple_id' => self::SUB, 'name' => 'Omar']);
        $query = $this->goToApple();

        $this->comeBack(['state' => $query['state'], 'id_token' => $this->token($query['nonce'], ['email' => 'other@privaterelay.appleid.com'])])->assertRedirect();

        $this->assertSame(1, User::query()->count());
        $this->assertAuthenticatedAs($member->fresh());
        $this->assertSame('Omar', $member->fresh()->name);
    }

    public function test_closing_apples_page_signs_nobody_in_and_says_nothing(): void
    {
        $query = $this->goToApple();

        $this->comeBack(['state' => $query['state'], 'error' => 'user_cancelled_authorize'])
            ->assertRedirect($this->localizedRoute('login'))
            ->assertSessionHasNoErrors();
        $this->assertGuest();
    }

    public function test_an_answer_for_the_app_or_finished_in_another_browser_signs_nobody_in(): void
    {
        // A token Apple made for the iPhone app, not for the website.
        $query = $this->goToApple();
        $this->comeBack(['state' => $query['state'], 'id_token' => $this->token($query['nonce'], ['aud' => 'studio.listenai.app'])])
            ->assertRedirect($this->localizedRoute('login'))
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        // A good answer, but the browser that finishes never went to Apple (no one-time value in its session).
        $query = $this->goToApple();
        $callback = $this->post('/auth/apple/callback', ['state' => $query['state'], 'id_token' => $this->token($query['nonce'])]);
        $this->flushSession();
        $this->inBrowser()->get((string) preg_replace('#^https?://[^/]+/(en|ar)/#', '/', (string) $callback->headers->get('Location')))
            ->assertRedirect($this->localizedRoute('login'))
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertSame(0, User::query()->count());

        // A question this site never asked.
        $this->post('/auth/apple/callback', ['state' => str_repeat('x', 40), 'id_token' => $this->token('n')])->assertStatus(303);
        $this->assertGuest();
    }

    public function test_with_the_apple_key_set_the_websites_link_can_be_ended_later(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($key, $pem);
        config(['services.apple_sign_in.team_id' => 'A1B2C3D4E5', 'services.apple_sign_in.key_id' => 'KEY1234567', 'services.apple_sign_in.private_key' => base64_encode($pem)]);
        $this->fakeApple([
            'appleid.apple.com/auth/token' => Http::response(['refresh_token' => 'r.web.token', 'access_token' => 'a']),
            'appleid.apple.com/auth/revoke' => Http::response('', 200),
        ]);
        $query = $this->goToApple();

        $this->comeBack(['state' => $query['state'], 'code' => 'c0de.web', 'id_token' => $this->token($query['nonce'])])->assertRedirect();

        // Kept as the website's: ending it later speaks for the website, not the app.
        $member = User::query()->sole();
        $this->assertSame(AppleSignIn::WEB_TOKEN_PREFIX.'r.web.token', $member->apple_refresh_token);
        Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/auth/token')
            && $request['client_id'] === 'studio.listenai.web' && $request['code'] === 'c0de.web');
        $this->assertTrue(app(AppleSignIn::class)->revoke((string) $member->apple_refresh_token));
        Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/auth/revoke')
            && $request['client_id'] === 'studio.listenai.web' && $request['token'] === 'r.web.token');
    }
}
