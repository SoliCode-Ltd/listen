<?php

namespace Tests\Feature\PayLinks;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\Support\PayLinkFixtures;
use Tests\TestCase;

/**
 * The pay page and the browser's session: the payer signed in on the spot gets the new session's
 * form token with the answer, so Change works in a browser that sends no Sec-Fetch-Site; the
 * link's address (its token) is never kept in the session; and a refused "Sign in to continue"
 * comes back to the link's own page.
 */
class PayLinkSessionTest extends TestCase
{
    use PayLinkFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPayLinks();
        Mail::fake();
        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class]);
        $this->serverVariables = ['REMOTE_ADDR' => $this->visitorIp];
        $this->withHeaders(['CF-IPCountry' => 'US']);
    }

    protected function tearDown(): void
    {
        $this->tearDownPayLinks();
        parent::tearDown();
    }

    /** The form token checked as on a real server (the framework skips it under unit tests). */
    private function realCsrf(): void
    {
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
    }

    private function page(string $token): TestResponse
    {
        return $this->getLocalizedRoute('billing.pay-link.show', ['token' => $token]);
    }

    /** A step as the page's script sends it: JSON, its form token, and no Sec-Fetch-Site (an older in-app browser). */
    private function step(string $step, array $body, string $token, string $csrf): TestResponse
    {
        return $this->withHeaders(['X-CSRF-TOKEN' => $csrf])->postJson('/pay/'.$token.'/'.$step, $body);
    }

    public function test_change_after_the_sign_in_on_the_spot_sends_the_new_sessions_token(): void
    {
        $this->realCsrf();
        [$link, $token] = $this->payLink();
        $this->stripeFirstPayPaid($link);
        $html = (string) $this->page($token)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<meta name="csrf-token" content="([^"]+)">/', $html, $m));
        $drawn = $m[1];
        $this->assertSame(1, preg_match('/var cfg = (\{.*?\});\n/', $html, $cfg));
        $quote = json_decode($cfg[1], true)['quote'];

        $this->step('email', ['email' => 'ali@example.com'], $token, $drawn)->assertOk()->assertJson(['state' => 'new']);
        $paid = $this->step('pay', ['email' => 'ali@example.com', 'payment_method' => 'pm_card_x', 'quote' => $quote['fingerprint'], 'amount' => $quote['base_usd_cents']], $token, $drawn)
            ->assertOk()->assertJson(['state' => 'success', 'signed_in' => true, 'can_change' => true]);
        $user = User::query()->where('email', 'ali@example.com')->sole();
        $this->assertAuthenticatedAs($user);

        // Signing in made a new session and a new token, and the answer carries it.
        $this->assertNotSame($drawn, session()->token());
        $this->assertSame(session()->token(), $paid->json('csrf'));

        // The page's script sends that one next: Change goes through.
        $this->stripe->answer('post', '/v1/customers/cus_pl', ['id' => 'cus_pl', 'object' => 'customer', 'email' => 'fixed@example.com']);
        $this->step('email/change', ['email' => 'fixed@example.com'], $token, (string) $paid->json('csrf'))->assertOk()->assertJson(['ok' => true]);
        $this->assertSame('fixed@example.com', $user->fresh()->email);
    }

    /**
     * Opening a link keeps nothing of its address in the session (Laravel keeps every page's as
     * "the previous page", and the sessions are rows in the database): the token stays hashed and
     * encrypted only. Any other page is kept as before.
     */
    public function test_opening_the_page_keeps_its_token_out_of_the_session(): void
    {
        [, $token] = $this->payLink();
        config(['session.driver' => 'database']);

        $this->page($token)->assertOk();

        $this->assertStringNotContainsString($token, (string) session()->previousUrl());
        $payloads = DB::table('sessions')->pluck('payload')->map(fn ($p) => (string) base64_decode((string) $p))->implode("\n");
        $this->assertNotSame('', $payloads, 'The session was kept.');
        $this->assertStringNotContainsString($token, $payloads);

        // Another page is still kept as the previous one.
        $this->getLocalizedRoute('login')->assertOk();
        $this->assertStringEndsWith('/login', (string) session()->previousUrl());
    }

    /**
     * "Sign in to continue" refused for too many tries, or for a form token that ran out: back on
     * the link's own page with the message in its place, never on the home page (the page sends
     * only its origin as referrer, and its address is not the session's previous page).
     */
    public function test_a_refused_sign_in_form_lands_on_its_own_page_with_the_message(): void
    {
        [, $token] = $this->payLink();
        $page = route('billing.pay-link.show', ['token' => $token]);
        $this->page($token)->assertOk();
        $origin = ['Referer' => rtrim(url('/'), '/').'/'];

        for ($i = 0; $i < 5; $i++) {
            $this->withHeaders($origin)->post('/pay/'.$token.'/sign-in', ['email' => ''])->assertRedirect($page);
        }
        $this->withHeaders($origin)->post('/pay/'.$token.'/sign-in', ['email' => 'ali@example.com'])->assertRedirect($page);
        $this->assertSame(1, preg_match('#id="pay-message"[^>]*>([^<]+)<#', (string) $this->page($token)->assertOk()->getContent(), $m));
        $this->assertStringStartsWith('Too many attempts.', html_entity_decode($m[1]));

        $this->realCsrf();
        $this->travel(2)->minutes();
        $this->withHeaders($origin)->post('/pay/'.$token.'/sign-in', ['email' => 'ali@example.com', '_token' => 'ran-out'])->assertRedirect($page);
        $this->assertSame(1, preg_match('#id="pay-message"[^>]*>([^<]+)<#', (string) $this->page($token)->assertOk()->getContent(), $m));
        $this->assertSame(__('ui.auth.session_expired'), html_entity_decode($m[1], ENT_QUOTES));
    }

    /**
     * "Your account": the address sits in a cell of the page's own direction (under its label, on
     * the right in Arabic), its own characters left to right inside it; never a left-to-right block
     * of its own beside the label.
     */
    public function test_the_account_address_lines_up_with_its_label_in_arabic(): void
    {
        [$link, $token] = $this->payLink();
        $this->stripeFirstPayPaid($link);
        $html = (string) $this->page($token)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/var cfg = (\{.*?\});\n/', $html, $cfg));
        $quote = json_decode($cfg[1], true)['quote'];
        $csrf = (string) session()->token();
        $this->step('pay', ['email' => 'ali@example.com', 'payment_method' => 'pm_card_x', 'quote' => $quote['fingerprint'], 'amount' => $quote['base_usd_cents']], $token, $csrf)
            ->assertOk()->assertJson(['state' => 'success']);

        app()->setLocale('ar');
        $html = (string) $this->page($token)->assertOk()->assertSee('<html lang="ar" dir="rtl"', false)->getContent();
        $this->assertStringContainsString('<div class="pay-account-email"><bdi dir="ltr" id="pay-account-email">ali@example.com</bdi></div>', $html);
        $this->assertStringContainsString('.pay-body .pay-account-email { margin: 0; min-width: 0; text-align: start; }', $html);
        // Under the label's row, not a cell of the account box's own (a block of its own direction).
        $this->assertDoesNotMatchRegularExpression('#<div class="pay-account">\s*(<div class="pay-account-row">.*?</div>)?\s*<bdi#s', $html);
    }

    public function test_the_page_script_takes_the_new_token_from_a_success_answer(): void
    {
        [$link, $token] = $this->payLink();
        $html = (string) $this->page($token)->assertOk()->getContent();

        $this->assertStringContainsString("if (data && typeof data.csrf === 'string' && data.csrf) { csrf = data.csrf;", $html);
        $this->assertStringContainsString("'X-CSRF-TOKEN': csrf", $html);
    }
}
