<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Laravel skips CSRF checks while running tests, which hid that Stripe's calls
 * to /stripe/webhook were refused with 419. These tests switch the check back on.
 */
class StripeWebhookCsrfTest extends TestCase
{
    private function withCsrfCheckOn(): void
    {
        // PreventRequestForgery only skips itself when the environment is "testing".
        $this->app['env'] = 'local';
    }

    public function test_stripe_can_post_to_the_webhook_without_a_csrf_token(): void
    {
        $this->withCsrfCheckOn();
        config(['services.stripe.webhook_secret' => null]);

        $response = $this->call('POST', '/stripe/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}');

        $this->assertNotSame(419, $response->getStatusCode());
        $response->assertStatus(503); // reached the controller: no secret configured, Stripe retries
    }

    public function test_other_posts_still_need_a_csrf_token(): void
    {
        $this->withCsrfCheckOn();

        $this->post('/login', ['email' => 'someone@example.org', 'password' => 'x'])->assertStatus(419);
    }
}
