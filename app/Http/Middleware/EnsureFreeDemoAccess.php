<?php

namespace App\Http\Middleware;

use App\Support\FreeMember;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The free characters, take and call are for members on the free plan (App\Support\FreeMember). */
class EnsureFreeDemoAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return $next($request);
        }

        if (! FreeMember::is($user)) {
            if ($request->expectsJson()) {
                return response()->json([
                    'ok' => false,
                    'message' => __('ui.backend.demo_paid_plan_only'),
                    'redirect_url' => route('dashboard'),
                ], 403);
            }

            return redirect()->route('dashboard');
        }

        return $next($request);
    }
}
