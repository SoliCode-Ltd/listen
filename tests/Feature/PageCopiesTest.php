<?php

namespace Tests\Feature;

use App\Filament\Pages\SeoSettings;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\User;
use App\Support\InApp\InApp;
use App\Support\PageCopies;
use App\Support\PublicPageCache;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\TestCase;

/**
 * The server's own copies of the public pages (App\Support\PageCopies): given only to visitors
 * nobody knows yet, only for the pages that are the same for everyone, cleared when what they
 * show changes, and never in the way when switched off or when the store fails.
 */
class PageCopiesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Plan::query()->create([
            'slug' => 'free', 'name' => 'FREE', 'price_cents' => 0, 'monthly_minutes' => 300, 'monthly_chars' => 30000,
            'monthly_requests' => 60, 'max_chars_per_request' => 600, 'is_active' => true,
        ]);
        Plan::query()->create([
            'slug' => 'creator', 'name' => 'Creator', 'price_cents' => 1900, 'monthly_minutes' => 5000, 'monthly_chars' => 500000,
            'monthly_requests' => 0, 'max_chars_per_request' => 5000, 'is_active' => true,
        ]);
        Cache::store(PageCopies::STORE)->flush();
    }

    private function switchOn(): void
    {
        $this->artisan('pages:copies', ['action' => 'on'])->assertSuccessful();
    }

    private function page(string $route, array $parameters = [], array $headers = [], array $cookies = [], string $query = '', string $method = 'GET'): TestResponse
    {
        // Each visit is a visitor of its own: nothing carried over from the visit before.
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        $this->flushHeaders();
        $test = $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class, LaravelLocalizationViewPath::class]);
        foreach ($cookies as $name => $value) {
            $test = $test->withUnencryptedCookie($name, $value);
        }

        $uri = $this->localizedRoute($route, $parameters).($query !== '' ? '?'.$query : '');

        // get() and head() send the cookies and headers set above (call() would not).
        return $method === 'HEAD' ? $test->withHeaders($headers)->head($uri) : $test->withHeaders($headers)->get($uri);
    }

    private function copy(TestResponse $response): ?string
    {
        return $response->headers->get(PageCopies::HEADER);
    }

    public function test_it_is_off_unless_switched_on(): void
    {
        $this->assertFalse(PageCopies::enabled());

        foreach ([1, 2] as $visit) {
            $response = $this->page('home');
            $response->assertOk();
            $this->assertNull($this->copy($response), "visit {$visit}");
        }
    }

    public function test_a_public_page_is_built_once_then_given_from_the_copy(): void
    {
        $this->switchOn();

        foreach (['home' => [], 'samples' => [], 'seo.dialect' => ['dialect' => 'saudi'], 'seo.guides' => [], 'legal.privacy' => [], 'developers' => []] as $route => $parameters) {
            $first = $this->page($route, $parameters);
            $first->assertOk();
            $this->assertSame('stored', $this->copy($first), $route);

            $second = $this->page($route, $parameters);
            $second->assertOk();
            $this->assertSame('hit', $this->copy($second), $route);
            // The very page that was built, with the same headers: still public for Cloudflare,
            // private for everyone else, no cookie.
            $this->assertSame($first->getContent(), $second->getContent(), $route);
            $this->assertSame('public', $second->headers->get(PublicPageCache::HEADER), $route);
            $this->assertSame($first->headers->get(PublicPageCache::CLOUDFLARE_HEADER), $second->headers->get(PublicPageCache::CLOUDFLARE_HEADER), $route);
            $this->assertStringContainsString('private', (string) $second->headers->get('Cache-Control'), $route);
            $this->assertStringStartsWith('text/html', (string) $second->headers->get('Content-Type'), $route);
            $this->assertSame([], $second->headers->getCookies(), $route);
        }

        // A HEAD is answered from the same copy.
        $head = $this->page('home', method: 'HEAD');
        $head->assertOk();
        $this->assertSame('hit', $this->copy($head));
    }

    public function test_someone_known_never_gets_the_copy(): void
    {
        $this->switchOn();
        $this->assertSame('stored', $this->copy($this->page('home')));

        foreach ([
            'session' => [[], [(string) config('session.cookie') => 'abc']],
            'remember me' => [[], ['remember_web_59ba36addc2b2f9401580f014c7f58ea4e30989d' => 'x']],
            'app cookie' => [[], [InApp::COOKIE => InApp::COOKIE_ANDROID]],
            'app name' => [['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) ListenApp/1.4 (Android)'], []],
            'AI agent asking for Markdown' => [['Accept' => 'text/markdown, text/html;q=0.5'], []],
        ] as $what => [$headers, $cookies]) {
            $response = $this->page('home', [], $headers, $cookies);
            $this->assertNull($this->copy($response), $what);
        }

        // The agent got its Markdown, and it was not kept for the next browser.
        $markdown = $this->page('home', [], ['Accept' => 'text/markdown, text/html;q=0.5']);
        $this->assertStringStartsWith('text/markdown', (string) $markdown->headers->get('Content-Type'));
        $browser = $this->page('home');
        $this->assertSame('hit', $this->copy($browser));
        $this->assertStringStartsWith('text/html', (string) $browser->headers->get('Content-Type'));
    }

    public function test_a_signed_in_member_gets_their_own_page(): void
    {
        $this->switchOn();
        $this->assertSame('stored', $this->copy($this->page('home')));

        $member = User::factory()->create(['name' => 'Mona Member', 'subscription_status_checked_at' => now()]);
        $response = $this->actingAs($member)->page('home');
        $response->assertOk();
        $this->assertNull($this->copy($response));
        $response->assertSee(route('logout'), false);
        $response->assertSee(route('dashboard'), false);
    }

    public function test_links_with_codes_pricing_and_forms_are_never_kept(): void
    {
        $this->switchOn();

        foreach (['gclid=abc123', 'utm_source=news', 'ref=friend'] as $query) {
            foreach ([1, 2] as $visit) {
                $this->assertNull($this->copy($this->page('home', query: $query)), "{$query} visit {$visit}");
            }
        }
        foreach (['pricing', 'contact', 'login', 'register'] as $route) {
            foreach ([1, 2] as $visit) {
                $this->assertNull($this->copy($this->page($route)), "{$route} visit {$visit}");
            }
        }
        // A page that does not exist is never kept either.
        foreach ([1, 2] as $visit) {
            $missing = $this->page('seo.guide', ['guide' => 'no-such-guide']);
            $missing->assertNotFound();
            $this->assertNull($this->copy($missing));
        }
    }

    public function test_the_copies_go_when_what_the_pages_show_changes(): void
    {
        $this->switchOn();
        $stored = fn (): ?string => $this->copy($this->page('home'));

        $this->assertSame('stored', $stored());
        $this->assertSame('hit', $stored());

        // A site setting.
        SiteSetting::set('default_theme', 'light', 'general');
        $this->assertSame('stored', $stored());
        $this->assertSame('hit', $stored());

        // The same value again changes nothing.
        SiteSetting::set('default_theme', 'light', 'general');
        $this->assertSame('hit', $stored());

        // An email's own setting leaves the pages as they are.
        SiteSetting::set('newsletter_send_hold_reason', 'testing', 'mail');
        $this->assertSame('hit', $stored());

        // A plan; saving it unchanged changes nothing.
        Plan::query()->where('slug', 'creator')->first()->update(['price_cents' => 2100]);
        $this->assertSame('stored', $stored());
        Plan::query()->where('slug', 'creator')->first()->save();
        $this->assertSame('hit', $stored());

        // The admin's button, and the deploy's last step.
        $this->artisan('pages:copies', ['action' => 'clear'])->assertSuccessful();
        $this->assertSame('stored', $stored());
    }

    public function test_switching_off_stops_the_copies_at_once(): void
    {
        $this->switchOn();
        $this->assertSame('stored', $this->copy($this->page('home')));
        $this->assertSame('hit', $this->copy($this->page('home')));

        $this->artisan('pages:copies', ['action' => 'off'])->assertSuccessful();
        $this->assertFalse(PageCopies::enabled());
        $response = $this->page('home');
        $response->assertOk();
        $this->assertNull($this->copy($response));

        $this->artisan('pages:copies', ['action' => 'status'])->expectsOutput('Page copies: off.')->assertSuccessful();
        $this->artisan('pages:copies', ['action' => 'maybe'])->assertFailed();
    }

    public function test_the_admin_switches_the_copies_and_clears_them(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(SeoSettings::class)
            ->assertSet('data.'.PageCopies::ENABLED, false)
            ->set('data.'.PageCopies::ENABLED, true)
            ->call('save')
            ->assertHasNoErrors();
        $this->assertTrue(PageCopies::enabled());

        // A visitor nobody knows (signed out again) is given the copy...
        $this->app['auth']->forgetGuards();
        $this->assertSame('stored', $this->copy($this->page('home')));
        $this->assertSame('hit', $this->copy($this->page('home')));

        // ...until the admin clears them.
        $this->actingAs($admin);
        Livewire::test(SeoSettings::class)
            ->assertSet('data.'.PageCopies::ENABLED, true)
            ->callAction(TestAction::make('clear_page_copies')->schemaComponent('page_copies_actions', schema: 'form'))
            ->assertNotified();
        $this->app['auth']->forgetGuards();
        $this->assertSame('stored', $this->copy($this->page('home')));
    }

    public function test_a_store_that_fails_never_stops_a_page(): void
    {
        $this->switchOn();
        // A folder that cannot be made: every read and write fails.
        config(['cache.stores.'.PageCopies::STORE => ['driver' => 'file', 'path' => base_path('composer.json').'/copies']]);
        Cache::forgetDriver(PageCopies::STORE);

        foreach ([1, 2] as $visit) {
            $response = $this->page('home');
            $response->assertOk();
            $this->assertNull($this->copy($response), "visit {$visit}");
        }
        PageCopies::forget();
    }
}
