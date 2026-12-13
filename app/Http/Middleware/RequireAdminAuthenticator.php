<?php

namespace App\Http\Middleware;

use App\Support\Admin\AdminAuthenticator;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Before any admin page or admin-only address: an admin must have given the code from their
 * authenticator app in this session (App\Support\Admin\AdminAuthenticator). Without an app
 * yet, they are sent to set one up; with one, to the page that asks for the code, and then
 * back to the page they asked for. A click inside an admin page (a Livewire request) is
 * refused outright. Members pass straight through: whatever the page did for them before
 * (a 403, or their own page) it still does.
 */
class RequireAdminAuthenticator
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! AdminAuthenticator::appliesTo($user)
            || $request->routeIs(...AdminAuthenticator::OPEN_ROUTES)
            || AdminAuthenticator::passes($request, $user)) {
            return $next($request);
        }

        if ($request->hasHeader('X-Livewire') || $request->expectsJson()) {
            abort(403, 'Enter the code from your authenticator app first: reload the page.');
        }

        AdminAuthenticator::rememberIntended($request);

        $route = AdminAuthenticator::hasSecret($user) ? AdminAuthenticator::CHALLENGE_ROUTE : AdminAuthenticator::SET_UP_ROUTE;

        return redirect()->route($route);
    }
}
