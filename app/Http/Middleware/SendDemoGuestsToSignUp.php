<?php

namespace App\Http\Middleware;

use App\Support\InApp\InApp;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Try the demo" on the site's own pages is most often tapped by someone new. Signed out, they
 * are sent to "create your account" (which says why), not to the sign-in page that greets them
 * with "welcome back", and they still land on the demo afterwards.
 *
 * Only those buttons, and a friend's invitation: the buttons' link carries a mark (self::link()),
 * and an invitation carries its code (CaptureReferralVisit). The demo's plain address is the one
 * members keep (a bookmark, a newsletter's button, the video page's button), so signed out it
 * leads to sign-in, as every other page that needs an account does.
 */
class SendDemoGuestsToSignUp
{
    /** Kept for the one next page: the sign-up page says the account is for trying the demo. */
    public const CAME_FOR_DEMO = 'came_for_demo';

    /** In the link of the site's own "Try the demo" buttons. */
    public const MARK = 'try';

    /** Where a "Try the demo" button on the site's own pages leads: marked for a visitor not signed in. */
    public static function link(): string
    {
        return auth()->check() ? route('demo.page') : route('demo.page', [self::MARK => 1]);
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('GET') || ! $request->routeIs('demo.page') || $request->expectsJson()) {
            return $next($request);
        }

        $marked = $request->query->has(self::MARK);
        $code = $request->query('ref');
        $invited = is_string($code) && trim($code) !== '';

        if (! $marked && ! $invited) {
            return $next($request);
        }

        // A member who follows a marked link gets the demo at its own address; an invitation opens as it always has.
        if ($request->user() !== null) {
            return $marked ? redirect()->route('demo.page') : $next($request);
        }

        // The phone apps have their own sign-in screen; from it, the lines above lead on to the demo.
        if (InApp::active($request)) {
            return $next($request);
        }

        // After signing up, or signing in from there, the demo at its own address.
        redirect()->setIntendedUrl(route('demo.page'));

        return redirect()->route('register')->with(self::CAME_FOR_DEMO, true);
    }
}
