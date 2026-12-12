<?php

namespace Tests\Feature\PayLinks;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\Support\PayLinkFixtures;
use Tests\TestCase;

/**
 * The pay page and the browser's session: the payer signed in on the spot gets the new session's
 * form token with the answer, so Change works in a browser that sends no Sec-Fetch-Site.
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

    public function test_the_page_script_takes_the_new_token_from_a_success_answer(): void
    {
        [$link, $token] = $this->payLink();
        $html = (string) $this->page($token)->assertOk()->getContent();

        $this->assertStringContainsString("if (data && typeof data.csrf === 'string' && data.csrf) { csrf = data.csrf;", $html);
        $this->assertStringContainsString("'X-CSRF-TOKEN': csrf", $html);
    }
}
