<?php

namespace App\Support;

use App\Http\Middleware\ServePagesToAgents;
use App\Models\Plan;
use App\Models\SiteSetting;
use App\Models\Voice;
use App\Models\VoiceSample;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * The server's own copy of the public pages, for visitors nobody knows yet: a page is built
 * once and the same copy is given to the next visitors for up to PublicPageCache::SECONDS,
 * instead of being built again for each of them.
 *
 * It keeps exactly what PublicPageCache marks as the same for everyone (X-Page-Cache: public),
 * and gives it only to a visitor that PublicPageCache would have given it to: a GET or HEAD of
 * one of its pages, with no query string, no session, "remember me" or app cookie, not the
 * Listen app, and not an AI agent asking for Markdown. Everyone else, signed-in members
 * included, gets the page built for them, as before.
 *
 * - Switched on and off in the admin (SEO Settings → Fast public pages) or with
 *   `php artisan pages:copies on|off`. Off unless switched on.
 * - Its own store (config/cache.php → page_copies, a folder of its own), so clearing it never
 *   touches the app cache (Stripe and email de-duplication, spend ceilings, rate limits).
 * - Cleared when something the pages show changes: a site setting (not the emails' own), a
 *   plan, a catalogue voice or a voice sample; when the SEO settings are saved; by the admin's
 *   "Clear now" button; and at the end of every deploy (`php artisan pages:copies clear`).
 * - Any trouble with the store and the page is built as usual: a copy is never needed.
 */
final class PageCopies
{
    /** The admin's switch (a site setting, '1' or '0'). */
    public const ENABLED = 'page_copies_enabled';

    public const STORE = 'page_copies';

    /** Says what happened, to check from outside: hit (the copy), stored (built and kept). */
    public const HEADER = 'X-Page-Copy';

    /** Pages larger than this are not kept. */
    private const MAX_BYTES = 3_000_000;

    /** Settings only the emails read: changing them leaves the pages as they are. */
    private const EMAIL_GROUPS = ['newsletter', 'mail', 'cancellation_email', 'plan_reminder', 'paid_welcome', 'credits_ended', 'purchase_followup'];

    /** Headers the copy does not carry (the time is the hit's own; cookies are never kept). */
    private const DROP_HEADERS = ['date', 'set-cookie', 'x-page-copy'];

    public static function enabled(): bool
    {
        return (string) SiteSetting::get(self::ENABLED, '0') === '1';
    }

    /** The kept copy of this page for this visitor, or null to build it. */
    public static function serve(Request $request): ?Response
    {
        if (! self::mayUse($request)) {
            return null;
        }

        return rescue(function () use ($request): ?Response {
            $entry = self::store()->get(self::key($request));
            if (! is_array($entry) || ! is_string($entry['body'] ?? null) || ! is_array($entry['headers'] ?? null)) {
                return null;
            }
            $body = gzinflate($entry['body']);
            if ($body === false) {
                return null;
            }

            $response = new Response($body, 200, $entry['headers']);
            $response->headers->set(self::HEADER, 'hit');

            return $response;
        }, null, false);
    }

    /** Keeps the page just built when it is the same for everyone. */
    public static function keep(Request $request, Response $response): void
    {
        if ($request->getMethod() !== 'GET'
            || $response->getStatusCode() !== 200
            || $response->headers->get(PublicPageCache::HEADER) !== 'public'
            || $response->headers->getCookies() !== []
            || ! self::mayUse($request)) {
            return;
        }

        $content = $response->getContent();
        if (! is_string($content) || $content === '' || strlen($content) > self::MAX_BYTES) {
            return;
        }

        $headers = array_filter(
            $response->headers->allPreserveCaseWithoutCookies(),
            fn (string $name): bool => ! in_array(strtolower($name), self::DROP_HEADERS, true),
            ARRAY_FILTER_USE_KEY,
        );

        $kept = rescue(function () use ($request, $content, $headers): bool {
            $body = gzdeflate($content, 6);

            return $body !== false && self::store()->put(self::key($request), ['body' => $body, 'headers' => $headers], PublicPageCache::SECONDS);
        }, false, false);

        if ($kept) {
            $response->headers->set(self::HEADER, 'stored');
        }
    }

    /** Lets every copy go: the next visitor of each page gets it built afresh. */
    public static function forget(): void
    {
        rescue(fn () => self::store()->flush(), null, false);
    }

    /** Clears the copies when something the public pages show changes (AppServiceProvider). */
    public static function watchChanges(): void
    {
        foreach ([Plan::class, Voice::class, VoiceSample::class] as $model) {
            // Only a real change: a save that changed nothing leaves the copies.
            $model::saved(function ($saved): void {
                if ($saved->wasRecentlyCreated || $saved->wasChanged()) {
                    self::forget();
                }
            });
            $model::deleted(fn () => self::forget());
        }

        SiteSetting::saved(function (SiteSetting $setting): void {
            if (($setting->wasRecentlyCreated || $setting->wasChanged('value'))
                && ! in_array((string) $setting->group, self::EMAIL_GROUPS, true)) {
                self::forget();
            }
        });
        SiteSetting::deleted(fn () => self::forget());
    }

    /** The request side of the rule: switched on, and a visitor PublicPageCache keeps pages for. */
    private static function mayUse(Request $request): bool
    {
        return in_array($request->getMethod(), ['GET', 'HEAD'], true)
            && $request->getQueryString() === null
            && $request->route() !== null
            && $request->routeIs(...PublicPageCache::PAGES)
            && ! PublicPageCache::bringsAnIdentity($request)
            // Nobody signed in, however (with none of the cookies above this reads no account).
            && Auth::guest()
            && ! ServePagesToAgents::wantsMarkdown($request)
            && rescue(fn (): bool => self::enabled(), false, false);
    }

    /** The page's own address: scheme, host and path (never a query string, see mayUse). */
    private static function key(Request $request): string
    {
        return 'page:'.sha1($request->getSchemeAndHttpHost().$request->getPathInfo());
    }

    private static function store(): Repository
    {
        return Cache::store(self::STORE);
    }
}
