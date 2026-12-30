<?php

namespace Tests\Support;

use App\Models\ParentModel;
use App\Services\CheckoutPayments;
use App\Services\RegistrationFee;
use Illuminate\Testing\TestResponse;
use Stripe\ApiRequestor;

/**
 * Pay for a family the way production does: start a Checkout session for what
 * the family owes, then return to the success page with the session id (the
 * fake Stripe client reports it paid).
 */
trait PaysWithStripe
{
    protected function fakeStripe(): void
    {
        config(['services.stripe.secret' => 'sk_test_fake']);
        FakeStripeHttpClient::reset();
        ApiRequestor::setHttpClient(new FakeStripeHttpClient);
    }

    protected function payViaStripe(ParentModel $parent, ?float $amount = null): TestResponse
    {
        $this->fakeStripe();
        app(CheckoutPayments::class)->start($parent, $amount ?? app(RegistrationFee::class)->dueFor($parent));

        return $this->get(route('registration.success', $parent).'?session_id='.FakeStripeHttpClient::SESSION_ID);
    }
}
