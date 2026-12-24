<?php

namespace Tests\Feature;

use App\Models\Newsletter;
use App\Services\Newsletter\NewsletterRenderer;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Unsubscribe links are signed for the site's https address. Behind the host's
 * proxy the request can reach PHP as http: the link must still work, and a
 * changed or expired link must still be refused.
 */
class NewsletterUnsubscribeLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_https_link_works_when_the_request_arrives_as_http(): void
    {
        $link = $this->httpsLink('reader@example.com');
        $this->assertStringStartsWith('https://listen.test/', $link);

        $this->get($this->overHttp($link))->assertOk()->assertSee('You are unsubscribed');

        $this->assertDatabaseHas('newsletter_suppressions', ['email' => 'reader@example.com']);
    }

    public function test_an_https_link_still_works_over_https(): void
    {
        $this->get($this->httpsLink('reader@example.com'))->assertOk();

        $this->assertDatabaseHas('newsletter_suppressions', ['email' => 'reader@example.com']);
    }

    public function test_a_changed_link_is_refused_over_http_and_https(): void
    {
        $link = str_replace('reader%40example.com', 'someone-else%40example.com', $this->httpsLink('reader@example.com'));
        $this->assertStringContainsString('someone-else', $link);

        $this->get($link)->assertForbidden();
        $this->get($this->overHttp($link))->assertForbidden();
        $this->get($this->overHttp($this->httpsLink('reader@example.com')).'&lang=ar')->assertForbidden();

        $this->assertDatabaseCount('newsletter_suppressions', 0);
    }

    public function test_a_mail_programs_own_unsubscribe_button_posts_to_the_same_link(): void
    {
        $link = $this->httpsLink('reader@example.com');

        // One-click unsubscribe (RFC 8058): the mail program's servers post this one field, with no
        // cookie and no form token. The address comes from the signed link, never from what is posted.
        $this->post($this->overHttp($link), ['List-Unsubscribe' => 'One-Click', 'email' => 'someone-else@example.com'])
            ->assertOk()
            ->assertSee('Unsubscribed.');

        $this->assertDatabaseHas('newsletter_suppressions', ['email' => 'reader@example.com']);
        $this->assertDatabaseMissing('newsletter_suppressions', ['email' => 'someone-else@example.com']);

        // No form token is asked for on this route (in a browser's own forms the site always asks).
        $route = Route::getRoutes()->getByName('newsletter.unsubscribe');
        $this->assertEqualsCanonicalizing(['GET', 'HEAD', 'POST'], $route->methods());
        $this->assertContains(ValidateCsrfToken::class, $route->excludedMiddleware());
        $this->assertContains(PreventRequestForgery::class, $route->excludedMiddleware());
    }

    public function test_a_changed_or_expired_link_is_refused_by_post_too(): void
    {
        $changed = str_replace('reader%40example.com', 'someone-else%40example.com', $this->httpsLink('reader@example.com'));
        $this->post($changed, ['List-Unsubscribe' => 'One-Click'])->assertForbidden();
        $this->post($this->overHttp($changed), ['List-Unsubscribe' => 'One-Click'])->assertForbidden();

        $expired = URL::temporarySignedRoute('newsletter.unsubscribe', now()->subMinute(), ['email' => 'reader@example.com', 'lang' => 'en']);
        $this->post($expired, ['List-Unsubscribe' => 'One-Click'])->assertForbidden();

        // An unsigned post names an address and proves nothing.
        $this->post('/newsletter/unsubscribe', ['email' => 'reader@example.com'])->assertForbidden();
        $this->post('/newsletter/unsubscribe?email=reader%40example.com&lang=en', ['List-Unsubscribe' => 'One-Click'])->assertForbidden();

        $this->assertDatabaseCount('newsletter_suppressions', 0);
    }

    public function test_an_expired_link_is_refused_over_http_and_https(): void
    {
        URL::forceRootUrl('https://listen.test');
        URL::forceScheme('https');
        $link = URL::temporarySignedRoute('newsletter.unsubscribe', now()->subMinute(), ['email' => 'reader@example.com', 'lang' => 'en']);

        $this->get($link)->assertForbidden();
        $this->get($this->overHttp($link))->assertForbidden();

        $this->assertDatabaseCount('newsletter_suppressions', 0);
    }

    /** A link as the newsletters build it on the live site (APP_URL is https). */
    private function httpsLink(string $email): string
    {
        URL::forceRootUrl('https://listen.test');
        URL::forceScheme('https');

        return app(NewsletterRenderer::class)->unsubscribeUrl($email, Newsletter::LANGUAGE_EN);
    }

    private function overHttp(string $link): string
    {
        return 'http://'.substr($link, strlen('https://'));
    }
}
