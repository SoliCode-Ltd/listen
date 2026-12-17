<?php

namespace App\Support\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The browser's own long-lived id, kept in a cookie: it tells the accounts made or used
 * on one browser apart from those on another (the free demo's one-person rule, the
 * linked-accounts check, MultiAccountEnforcementService). The free demo reads the same
 * cookie (DemoLinkedAccounts::BROWSER_COOKIE).
 *
 * It was part of AuthController, moved here so that every page that signs a member in
 * or up reads it, and leaves one on a browser that has none yet, the same way.
 */
final class DeviceCookie
{
    public const NAME = 'listen_demo_device';

    /** The browser's id, or null when it has none or the cookie is not one we made. */
    public static function idFrom(Request $request): ?string
    {
        $raw = trim((string) $request->cookie(self::NAME, ''));

        if ($raw !== '' && preg_match('/^[A-Za-z0-9_-]{24,128}$/', $raw) === 1) {
            return $raw;
        }

        return null;
    }

    /**
     * Leaves a new id on a browser that has none (two years, read by the server alone).
     *
     * @template T of \Symfony\Component\HttpFoundation\Response
     * @param  T  $response
     * @return T
     */
    public static function attach(Request $request, $response)
    {
        if (! method_exists($response, 'cookie')) {
            return $response;
        }

        if (self::idFrom($request) !== null) {
            return $response;
        }

        return $response->cookie(
            cookie(
                self::NAME,
                Str::random(48),
                60 * 24 * 730,
                '/',
                null,
                $request->isSecure(),
                true,
                false,
                'lax'
            )
        );
    }
}
