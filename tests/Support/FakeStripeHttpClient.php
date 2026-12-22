<?php

namespace Tests\Support;

use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;

/**
 * Stands in for Stripe's API (Stripe\ApiRequestor::setHttpClient): each test
 * says what a request is answered with, every request is kept, and nothing
 * ever leaves the machine. A request no test set up gets Stripe's 404.
 *
 * A path that must answer differently later in the same test takes queued
 * answers, used once each before its fixed one; failNext() makes the next
 * requests to a path time out, as a request that may have reached Stripe.
 */
class FakeStripeHttpClient implements ClientInterface
{
    /** @var list<array{method:string, path:string, params:array, headers:array<string, string>}> */
    public array $requests = [];

    /** @var list<string> Requests nothing answered ("method path"): a test's missing fixture shows here. */
    public array $missed = [];

    /** @var array<string, array{0:int, 1:array<string, mixed>}> */
    private array $answers = [];

    /** @var array<string, list<array{0:int, 1:array<string, mixed>}>> */
    private array $queued = [];

    /** @var array<string, int> */
    private array $failures = [];

    /** Stripe cannot be reached at all. */
    public bool $unreachable = false;

    /** @param  array<string, mixed>  $body */
    public function answer(string $method, string $path, array $body, int $status = 200): self
    {
        $this->answers[strtolower($method).' '.$path] = [$status, $body];

        return $this;
    }

    /**
     * An answer used once, before answer()'s fixed one: for a path that must answer differently
     * later in the same test. Queued answers are used in the order they were queued.
     *
     * @param  array<string, mixed>  $body
     */
    public function queue(string $method, string $path, array $body, int $status = 200): self
    {
        $this->queued[strtolower($method).' '.$path][] = [$status, $body];

        return $this;
    }

    /** The next $times requests to this path throw ApiConnectionException (a timeout after Stripe may have acted). */
    public function failNext(string $method, string $path, int $times = 1): self
    {
        $this->failures[strtolower($method).' '.$path] = $times;

        return $this;
    }

    public function subscription(string $id, string $status, string $customer = 'cus_test', string $price = 'price_test'): self
    {
        return $this->answer('get', '/v1/subscriptions/'.$id, [
            'id' => $id, 'object' => 'subscription', 'customer' => $customer, 'status' => $status,
            'items' => ['object' => 'list', 'data' => [[
                'id' => 'si_'.$id, 'object' => 'subscription_item', 'quantity' => 1,
                'price' => ['id' => $price, 'object' => 'price', 'product' => 'prod_test'],
            ]]],
        ]);
    }

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $method = strtolower($method);
        $path = (string) parse_url($absUrl, PHP_URL_PATH);
        $key = $method.' '.$path;
        $this->requests[] = ['method' => $method, 'path' => $path, 'params' => (array) $params, 'headers' => self::headers((array) $headers)];

        if ($this->unreachable) {
            throw ApiConnectionException::factory('Could not connect to Stripe (test).');
        }

        if (($this->failures[$key] ?? 0) > 0) {
            $this->failures[$key]--;

            throw ApiConnectionException::factory('Stripe did not answer in time (test).');
        }

        if (! empty($this->queued[$key])) {
            [$status, $body] = array_shift($this->queued[$key]);

            return [json_encode($body), $status, []];
        }

        if (! isset($this->answers[$key])) {
            $this->missed[] = $key;
        }

        [$status, $body] = $this->answers[$key] ?? [404, ['error' => [
            'type' => 'invalid_request_error',
            'code' => 'resource_missing',
            'message' => 'Nothing set up in the test for '.$method.' '.$path,
        ]]];

        return [json_encode($body), $status, []];
    }

    public function sent(string $method, string $path): bool
    {
        foreach ($this->requests as $request) {
            if ($request['method'] === strtolower($method) && $request['path'] === $path) {
                return true;
            }
        }

        return false;
    }

    /** The params of the last request to this path, or null. */
    public function last(string $method, string $path): ?array
    {
        return $this->lastRequest($method, $path)['params'] ?? null;
    }

    /** The headers of the last request to this path (the idempotency key among them), by name, or null. */
    public function lastHeaders(string $method, string $path): ?array
    {
        return $this->lastRequest($method, $path)['headers'] ?? null;
    }

    /** How many requests went to this path. */
    public function count(string $method, string $path): int
    {
        return count(array_filter($this->requests, fn (array $request): bool => $request['method'] === strtolower($method) && $request['path'] === $path));
    }

    /** @return array{method:string, path:string, params:array, headers:array<string, string>}|null */
    private function lastRequest(string $method, string $path): ?array
    {
        foreach (array_reverse($this->requests) as $request) {
            if ($request['method'] === strtolower($method) && $request['path'] === $path) {
                return $request;
            }
        }

        return null;
    }

    /**
     * Every request in the order sent, as "method path".
     *
     * @return list<string>
     */
    public function paths(): array
    {
        return array_map(fn (array $request): string => $request['method'].' '.$request['path'], $this->requests);
    }

    /**
     * The headers Stripe's library sends ("Name: value" lines), by name.
     *
     * @param  array<int|string, string>  $raw
     * @return array<string, string>
     */
    private static function headers(array $raw): array
    {
        $headers = [];
        foreach ($raw as $name => $line) {
            if (is_string($name)) {
                $headers[$name] = (string) $line;

                continue;
            }
            [$name, $value] = array_pad(explode(':', (string) $line, 2), 2, '');
            $headers[trim($name)] = trim($value);
        }

        return $headers;
    }
}
