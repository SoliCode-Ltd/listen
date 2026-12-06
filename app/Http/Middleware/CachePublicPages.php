<?php

namespace App\Http\Middleware;

use App\Support\PageCopies;
use App\Support\PublicPageCache;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The public marketing pages, kept by Cloudflare for visitors nobody knows yet
 * (App\Support\PublicPageCache), and by the server itself when switched on
 * (App\Support\PageCopies). First in the web group, so it sees the cookies every
 * other part of the group adds to the answer.
 */
class CachePublicPages
{
    public function handle(Request $request, Closure $next): Response
    {
        $copy = PageCopies::serve($request);
        if ($copy !== null) {
            return $copy;
        }

        $response = PublicPageCache::apply($request, $next($request));
        PageCopies::keep($request, $response);

        return $response;
    }
}
