<?php

namespace Tests\Support;

use Stripe\HttpClient\ClientInterface;

/**
 * Offline stand-in for Stripe's HTTP client so feature tests can exercise the
 * real registration/update code paths (which create and retrieve Checkout
 * sessions) without network access or a live API key.
 *
 * Install it in a test with:
 *   config(['services.stripe.secret' => 'sk_test_fake']);
 *   \Stripe\ApiRequestor::setHttpClient(new \Tests\Support\FakeStripeHttpClient);
 *
 * Creating a session remembers its params. Retrieving one returns that
 * session as PAID for the amount, family and metadata it was created with;
 * set $retrieved to change any field (e.g. ['payment_status' => 'unpaid']).
 */
class FakeStripeHttpClient implements ClientInterface
{
    public const SESSION_ID = 'cs_test_fake';

    /** @var array<string,mixed>|null the params of the last create, for assertions */
    public static ?array $lastParams = null;

    /** @var array<string,mixed> overrides for the retrieved session */
    public static array $retrieved = [];

    public static function reset(): void
    {
        self::$lastParams = null;
        self::$retrieved = [];
    }

    /** The session as a paid Checkout session object, for webhooks and retrieves. */
    public static function paidSession(array $overrides = []): array
    {
        $params = self::$lastParams ?? [];

        return array_merge([
            'id' => self::SESSION_ID,
            'object' => 'checkout.session',
            'url' => 'https://checkout.stripe.com/c/pay/'.self::SESSION_ID,
            'payment_status' => 'paid',
            'status' => 'complete',
            'amount_total' => $params['line_items'][0]['price_data']['unit_amount'] ?? 0,
            'client_reference_id' => $params['client_reference_id'] ?? null,
            'metadata' => $params['metadata'] ?? [],
        ], self::$retrieved, $overrides);
    }

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        if (strtolower($method) === 'get') {
            return [json_encode(self::paidSession()), 200, []];
        }

        self::$lastParams = $params;

        return [json_encode([
            'id' => self::SESSION_ID,
            'object' => 'checkout.session',
            'url' => 'https://checkout.stripe.com/c/pay/'.self::SESSION_ID,
            'payment_status' => 'unpaid',
            'status' => 'open',
        ]), 200, []];
    }
}
