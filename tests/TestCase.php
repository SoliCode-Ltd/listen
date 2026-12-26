<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Mcamara\LaravelLocalization\Facades\LaravelLocalization;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Tests must never reach real services (Google, Gemini, Stripe, geo-IP):
        // any HTTP call that is not faked fails the test instead of leaving the machine.
        \Illuminate\Support\Facades\Http::preventStrayRequests();

        // A migration can ask about a column before a later one adds it, and once() keeps the
        // answer: let it go, so the first test of a run sees the finished database like the rest.
        \Illuminate\Support\Once::flush();

        // Livewire keeps in a static that an earlier test drew a component (an admin page), and would
        // then add its own script to every page a later test reads. Each test starts as a request
        // of the site does: without it.
        \Livewire\Livewire::flushState();

        // Who the staff are is looked up once per request and kept in a static: an earlier test's
        // admin would otherwise pass for staff here, and a member with the same number with them.
        \App\Support\VoiceRatingStats::forget();

        // The admin tests written before the admin's authenticator code sign an admin in directly:
        // they go on as if the code had been given (tests/Feature/Admin/AdminAuthenticatorTest turns
        // this off to test the code itself). Members are never asked for it either way.
        \App\Support\Admin\AdminAuthenticator::assumePassedInTests();

        // The sign-up tests written before the sign-up guard post the form without opening its
        // page: they are sent their confirmation link as before (tests/Feature/SignUpGuardTest
        // turns this off to test the guard itself).
        \App\Support\Auth\SignUpGuard::assumePassedInTests();
    }

    /**
     * Generate a localized URL for the given route name.
     *
     * In test context, LaravelLocalization::setLocale() resolves to ''
     * (no prefix) during route registration, so routes are at '/', '/contact-us', etc.
     * The localization middleware then redirects bare URLs to /{locale}/...
     * which results in 404 (no route registered at /en/...).
     *
     * This helper simply returns the non-prefixed path for the given route name
     * and disables the localization redirect middleware for the request.
     */
    protected function localizedRoute(string $name, array $parameters = []): string
    {
        return parse_url(route($name, $parameters), PHP_URL_PATH) ?: '/';
    }

    /**
     * GET request to a localized route, skipping locale-redirect middleware
     * that would otherwise 302 to a route prefix that doesn't exist in tests.
     */
    protected function getLocalizedRoute(string $routeName, array $parameters = []): \Illuminate\Testing\TestResponse
    {
        return $this->withoutMiddleware([
            \Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect::class,
            \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter::class,
            \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath::class,
        ])->get($this->localizedRoute($routeName, $parameters));
    }

    /**
     * POST request to a localized route, skipping locale-redirect middleware.
     */
    protected function postLocalizedRoute(string $routeName, array $data = [], array $parameters = []): \Illuminate\Testing\TestResponse
    {
        return $this->withoutMiddleware([
            \Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect::class,
            \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter::class,
            \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath::class,
            ValidateCsrfToken::class,
        ])->post($this->localizedRoute($routeName, $parameters), $data);
    }

    /**
     * POST JSON request to a localized route, skipping locale-redirect middleware.
     */
    protected function postJsonLocalizedRoute(string $routeName, array $data = [], array $parameters = []): \Illuminate\Testing\TestResponse
    {
        return $this->withoutMiddleware([
            \Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect::class,
            \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter::class,
            \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath::class,
            ValidateCsrfToken::class,
        ])->postJson($this->localizedRoute($routeName, $parameters), $data);
    }
}
