<?php

namespace App\Http\Middleware;

use App\Support\InApp\InApp;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A signed-out visitor who opens the free demo (the home page's main button, the header and
 * footer links, an ad that points at it) is new more often than not: they are sent to
 * "create your account", not to the sign-in page that greets them with "welcome back".
 *
 * The demo stays where they land after signing up or in (the address is kept as the one they
 * were heading to, as Laravel's own guest redirect keeps it), and the sign-up page still links
 * to sign-in for a member who was only signed out. Runs before `auth`, on the demo page alone.
 *
 * The phone apps keep their own sign-in screen, and a request that wants data (not a page)
 * gets the usual answer.
 */
class SendDemoGuestsToSignUp
{
    /** Tells the sign-up page the visitor came for the demo, so it can say so (one request). */
    public const CAME_FOR_DEMO = 'came_for_demo';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() !== null
            || ! $request->isMethod('GET')
            || ! $request->routeIs('demo.page')
            || $request->expectsJson()
            || InApp::active($request)) {
            return $next($request);
        }

        return redirect()->guest(route('register'))->with(self::CAME_FOR_DEMO, true);
    }
}
