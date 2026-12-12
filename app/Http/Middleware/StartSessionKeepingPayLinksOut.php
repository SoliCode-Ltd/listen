<?php

namespace App\Http\Middleware;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;

/**
 * The web pages' session (in place of Laravel's own, bootstrap/app.php), which keeps the address
 * of each page opened as "the previous page" in the session, except a pay link's
 * (App\Http\Controllers\PayLinkController): its address holds the link's token, which the site
 * keeps only hashed and encrypted, and the sessions are rows in the database. Going back from a
 * pay link's form is done by name instead (RateLimitServiceProvider, bootstrap's stale-form answer).
 */
class StartSessionKeepingPayLinksOut extends StartSession
{
    public function __construct(SessionManager $manager, ?callable $cacheFactoryResolver = null)
    {
        // As Laravel makes its own (SessionServiceProvider): the cache that blocking sessions use.
        parent::__construct($manager, $cacheFactoryResolver ?? fn () => app(CacheFactory::class));
    }

    /** @param  \Illuminate\Contracts\Session\Session  $session */
    protected function storeCurrentUrl(Request $request, $session)
    {
        if ($request->routeIs('billing.pay-link.*')) {
            return;
        }

        parent::storeCurrentUrl($request, $session);
    }
}
