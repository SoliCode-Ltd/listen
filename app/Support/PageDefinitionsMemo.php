<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use WeakReference;

/**
 * The site's page list (SeoHelper::pageDefinitions) kept for one web request, so a page builds it
 * once instead of 15 to 21 times (each build reads the plans and many settings).
 *
 * When it is kept, and when it is not:
 * - Only while a web request is being answered: the list belongs to that request, and is used
 *   again only for the same request, once its route is known. Requests that come after it (the
 *   next page, or the next request inside one test) build their own. When the request has been
 *   answered (RequestHandled) the list is thrown away, and nothing is kept for that request again.
 * - Commands, scheduled tasks and queue jobs have no route, so they keep nothing and build the
 *   list every time, as before. The holder is also a scoped binding, which the queue worker
 *   forgets after every job.
 * - Thrown away at once when anything the list is built from changes inside the request: a site
 *   setting saved, deleted or let go from the cache, a plan, voice or voice sample saved or
 *   deleted (AppServiceProvider). And built again whenever one of the values it is keyed on
 *   differs (key()).
 *
 * What the list is built from (traced with everything open): the settings agents_audience,
 * video_dubbing_audience, transcription_audience, transcription_languages, whatsapp_audience,
 * tts_emotions_catalog and tts_performance_styles_catalog; the plans on sale and their switches;
 * whether the agents and WhatsApp tables exist; the WhatsApp sign-up keys in the server settings;
 * whether the AI apps' address is there; and today's date. Not the visitor, the language or the
 * app: every page is listed by its English name, and whether a page may mention WhatsApp to the
 * visitor in front of it (SeoWhatsAppPage::mentioned) is asked outside the list. The language,
 * the signed-in member and the app flag are part of the key all the same, so the list could
 * never pass from one of them to another.
 */
final class PageDefinitionsMemo
{
    /** @var WeakReference<Request>|null The request the list was built for. */
    private ?WeakReference $request = null;

    /** @var WeakReference<Request>|null The last request already answered: nothing is kept for it. */
    private ?WeakReference $answered = null;

    private ?string $key = null;

    /** @var array<string, array<string, mixed>>|null */
    private ?array $pages = null;

    /**
     * The list for this request: kept from earlier in the request when nothing it is built from
     * has changed, else built now by $build.
     *
     * @param  callable(): array<string, array<string, mixed>>  $build
     * @return array<string, array<string, mixed>>
     */
    public static function remember(callable $build): array
    {
        $request = self::request();
        if ($request === null) {
            return $build();
        }

        $memo = app(self::class);
        if ($memo->answered?->get() === $request) {
            return $build();
        }

        $key = self::key($request);
        if ($memo->pages !== null && $memo->key === $key && $memo->request?->get() === $request) {
            return $memo->pages;
        }

        $pages = $build();
        $memo->request = WeakReference::create($request);
        $memo->key = $key;
        $memo->pages = $pages;

        return $pages;
    }

    /** Something the list is built from has changed: the next read builds it again. */
    public static function forget(): void
    {
        if (! app()->resolved(self::class)) {
            return;
        }
        $memo = app(self::class);
        $memo->pages = null;
        $memo->key = null;
        $memo->request = null;
    }

    /** The request has been answered: throw the list away, and keep nothing for it again. */
    public static function answered(Request $request): void
    {
        self::forget();
        app(self::class)->answered = WeakReference::create($request);
    }

    /** The web request being answered, once its route is known; null in a command or a job. */
    private static function request(): ?Request
    {
        if (! app()->bound('request')) {
            return null;
        }
        $request = app('request');

        return $request instanceof Request && $request->route() !== null ? $request : null;
    }

    /**
     * The values read from outside the database that the list (or the visitor in front of it)
     * depends on. Each is cheap to read, so a change of any of them inside one request builds
     * the list again.
     */
    private static function key(Request $request): string
    {
        $userId = app('auth')->hasResolvedGuards() && Auth::hasUser() ? Auth::id() : null;

        return implode('|', [
            app()->getLocale(),
            now()->toDateString(),
            // The WhatsApp sign-up keys (WhatsAppAccess::signupReady).
            (string) config('services.whatsapp.app_id', ''),
            (string) config('services.whatsapp.signup_config_id', ''),
            sha1((string) config('services.whatsapp.app_secret', '')),
            // The AI apps' address (AgentDiscovery::mcpAvailable).
            Route::has('mcp') ? 'mcp' : 'no-mcp',
            // Read as it stands, never worked out here (InApp::active would remember its answer).
            var_export($request->attributes->get('in_app'), true),
            (string) $userId,
        ]);
    }
}
