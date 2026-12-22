<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BillingSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Card payments and card checks a member starts (checkout, free trial, new card, packs, extra credits)
 * are limited for each member: 6 a minute and 20 an hour (the billing-card limit). Stripe is never
 * reached: without Stripe keys every request is refused before it (422), and refused requests still count.
 */
class BillingCardAttemptLimitTest extends TestCase
{
    use RefreshDatabase;

    /** The routes where a member starts a card payment or a card check. */
    private const START_ROUTES = [
        'billing.subscribe',
        'billing.trial.setup',
        'billing.payment-method.intent',
        'billing.pack.card',
        'billing.extra-credits.card',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.stripe.key' => '',
            'services.stripe.secret' => '',
            'cashier.key' => '',
            'cashier.secret' => '',
        ]);
        $this->mock(BillingSyncService::class, fn ($mock) => $mock->shouldIgnoreMissing());
    }

    private function attempt(User $user, string $route): TestResponse
    {
        return $this->actingAs($user)->postJsonLocalizedRoute($route);
    }

    private function assertLimited(TestResponse $response): void
    {
        $response->assertStatus(429);
        $seconds = (int) $response->headers->get('Retry-After');
        $this->assertGreaterThan(0, $seconds);
        $response->assertExactJson([
            'ok' => false,
            'message' => __('ui.backend.auth_too_many_attempts', ['seconds' => $seconds]),
        ]);
    }

    public function test_the_seventh_attempt_in_a_minute_is_asked_to_wait_and_other_members_are_not(): void
    {
        $member = User::factory()->create();
        $other = User::factory()->create();

        // Six tries in a minute, across every way of starting one: each is answered as usual.
        foreach ([...self::START_ROUTES, 'billing.subscribe'] as $route) {
            $this->assertSame(422, $this->attempt($member, $route)->status(), $route);
        }

        // The seventh, on any of them, gets the limit's own answer in the member's language.
        foreach (self::START_ROUTES as $route) {
            $this->assertLimited($this->attempt($member, $route));
        }

        // Another member is not touched by it.
        foreach (self::START_ROUTES as $route) {
            $this->assertSame(422, $this->attempt($other, $route)->status(), $route);
        }

        // The step after the bank's check has its own count: a card the bank has just approved still goes in.
        $this->assertSame(422, $this->attempt($member, 'billing.trial.confirm')->status());
        $this->assertSame(422, $this->attempt($member, 'billing.payment-method')->status());

        // A minute later the member can try again.
        $this->travel(61)->seconds();
        $this->assertSame(422, $this->attempt($member, 'billing.subscribe')->status());
    }

    public function test_no_more_than_twenty_attempts_an_hour(): void
    {
        $member = User::factory()->create();

        // 6 + 6 + 6 + 2 tries, each group in its own minute.
        foreach ([6, 6, 6, 2] as $group) {
            for ($i = 0; $i < $group; $i++) {
                $this->assertSame(422, $this->attempt($member, self::START_ROUTES[$i % count(self::START_ROUTES)])->status());
            }
            $this->travel(61)->seconds();
        }

        // The 21st within the hour waits, however long since the last minute's tries.
        $this->assertLimited($this->attempt($member, 'billing.pack.card'));
        $this->travel(61)->seconds();
        $this->assertLimited($this->attempt($member, 'billing.subscribe'));

        // Past the hour it is open again.
        $this->travel(1)->hours();
        $this->assertSame(422, $this->attempt($member, 'billing.subscribe')->status());
    }

    public function test_only_the_card_routes_carry_the_limit(): void
    {
        $routes = app('router')->getRoutes();
        foreach ([...self::START_ROUTES, 'billing.trial.confirm', 'billing.payment-method'] as $name) {
            $this->assertContains('throttle:billing-card', $routes->getByName($name)->gatherMiddleware(), $name);
        }
        foreach (['billing.page', 'billing.pack', 'billing.extra-credits', 'billing.sync', 'billing.pack.card.confirm', 'billing.extra-credits.card.confirm'] as $name) {
            $this->assertNotContains('throttle:billing-card', $routes->getByName($name)->gatherMiddleware(), $name);
        }
    }
}
