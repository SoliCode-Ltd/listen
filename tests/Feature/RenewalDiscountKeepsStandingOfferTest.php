<?php

namespace Tests\Feature;

use App\Services\Billing\PurchaseFollowUps;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

/**
 * The discount the team gives on a declined renewal's next renewals (PurchaseFollowUps), for
 * a member who holds their plan's standing offer ("30% off every month"): the standing offer
 * is their price, so the team's discount goes on top of it, and neither giving it nor taking
 * it back removes the standing offer. What is sent to Stripe, read from the requests.
 */
class RenewalDiscountKeepsStandingOfferTest extends TestCase
{
    private RenewalDiscountStripeFake $stripe;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cashier.key' => 'pk_test_fake', 'cashier.secret' => 'sk_test_fake']);
        $this->stripe = new RenewalDiscountStripeFake;
        ApiRequestor::setHttpClient($this->stripe);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);

        parent::tearDown();
    }

    public function test_a_standing_offer_is_not_a_discount_that_stops_the_teams(): void
    {
        $this->stripe->discounts = [];
        $this->assertFalse($this->followUps()->state('sub_1')['discounted']);

        $this->stripe->discounts = [self::standing()];
        $this->assertFalse($this->followUps()->state('sub_1')['discounted']);

        // A welcome offer still running, or anything beside the standing offer, still does.
        $this->stripe->discounts = [self::discount('di_welcome', ['id' => 'listen_creator_discount_20_m3', 'duration' => 'repeating', 'duration_in_months' => 3])];
        $this->assertTrue($this->followUps()->state('sub_1')['discounted']);
        $this->stripe->discounts = [self::standing(), self::discount('di_team', ['id' => 'team_coupon', 'metadata' => []])];
        $this->assertTrue($this->followUps()->state('sub_1')['discounted']);
    }

    public function test_the_teams_discount_goes_on_top_of_the_standing_offer_and_keeps_it(): void
    {
        $this->stripe->discounts = [self::standing()];

        $coupon = $this->followUps()->give('sub_1', 20, 3, 'key-1');

        $this->assertSame('coupon_1', $coupon);
        $this->assertSame(
            [['discount' => 'di_standing'], ['coupon' => 'coupon_1']],
            $this->stripe->last('post', '/v1/subscriptions/sub_1')['discounts'],
        );
    }

    public function test_with_no_standing_offer_the_teams_discount_is_the_only_one(): void
    {
        $this->followUps()->give('sub_1', 20, 3, 'key-1');

        $this->assertSame([['coupon' => 'coupon_1']], $this->stripe->last('post', '/v1/subscriptions/sub_1')['discounts']);
    }

    public function test_taking_the_teams_discount_back_leaves_the_standing_offer(): void
    {
        $this->stripe->discounts = [self::standing(), self::discount('di_team', ['id' => 'coupon_1', 'duration' => 'repeating', 'metadata' => ['listen' => 'renewal discount']])];

        $this->assertTrue($this->followUps()->takeBack('sub_1', 'coupon_1'));

        $this->assertSame([['discount' => 'di_standing']], $this->stripe->last('post', '/v1/subscriptions/sub_1')['discounts']);
        $this->assertTrue($this->stripe->sent('delete', '/v1/coupons/coupon_1'));
    }

    public function test_taking_it_back_from_a_member_with_nothing_else_clears_the_discounts(): void
    {
        $this->stripe->discounts = [self::discount('di_team', ['id' => 'coupon_1', 'duration' => 'repeating', 'metadata' => []])];

        $this->followUps()->takeBack('sub_1', 'coupon_1');

        $this->assertSame('', $this->stripe->last('post', '/v1/subscriptions/sub_1')['discounts']);
    }

    private function followUps(): PurchaseFollowUps
    {
        return new class extends PurchaseFollowUps
        {
            public function __construct() {}

            public function state(string $id): ?array
            {
                return $this->subscriptionState($id);
            }

            public function give(string $id, int $percent, int $months, string $key): string
            {
                return $this->discountRenewals($id, $percent, $months, $key);
            }

            public function takeBack(string $id, string $coupon): bool
            {
                return $this->undiscountRenewals($id, $coupon);
            }
        };
    }

    private static function standing(): array
    {
        return self::discount('di_standing');
    }

    /** A discount as Stripe sends it expanded: by default the plan's standing offer. */
    private static function discount(string $id, array $coupon = []): array
    {
        return [
            'id' => $id, 'object' => 'discount', 'end' => null,
            'source' => ['type' => 'coupon', 'coupon' => $coupon + [
                'id' => 'listen_creator_discount_30_forever', 'object' => 'coupon', 'percent_off' => 30, 'amount_off' => null,
                'duration' => 'forever', 'metadata' => ['listen_plan_id' => '2', 'listen_plan_slug' => 'creator'],
            ]],
        ];
    }
}

class RenewalDiscountStripeFake implements ClientInterface
{
    /** @var list<array{method:string, path:string, params:array}> */
    public array $requests = [];

    /** The discounts on the subscription, as Stripe sends them expanded. */
    public array $discounts = [];

    private int $coupons = 0;

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $method = strtolower($method);
        $path = (string) parse_url($absUrl, PHP_URL_PATH);
        $this->requests[] = ['method' => $method, 'path' => $path, 'params' => (array) $params];

        if ($path === '/v1/subscriptions/sub_1') {
            return $this->json([
                'id' => 'sub_1', 'object' => 'subscription', 'status' => 'active', 'discounts' => $this->discounts,
                'items' => ['object' => 'list', 'data' => [[
                    'id' => 'si_1', 'object' => 'subscription_item',
                    'price' => ['id' => 'price_1', 'object' => 'price', 'recurring' => ['interval' => 'month', 'interval_count' => 1]],
                ]], 'has_more' => false],
            ]);
        }
        if ($path === '/v1/coupons' && $method === 'post') {
            $this->coupons++;

            return $this->json(['id' => 'coupon_'.$this->coupons, 'object' => 'coupon'] + (array) $params);
        }
        if (str_starts_with($path, '/v1/coupons/') && $method === 'delete') {
            return $this->json(['id' => substr($path, 12), 'object' => 'coupon', 'deleted' => true]);
        }

        return $this->json(['id' => 'obj_fake', 'object' => 'unknown']);
    }

    public function sent(string $method, string $path): bool
    {
        return array_filter($this->requests, fn ($r) => $r['method'] === $method && $r['path'] === $path) !== [];
    }

    public function last(string $method, string $path): ?array
    {
        $all = array_values(array_filter($this->requests, fn ($r) => $r['method'] === $method && $r['path'] === $path));

        return $all === [] ? null : end($all)['params'];
    }

    private function json(array $body): array
    {
        return [json_encode($body), 200, []];
    }
}
