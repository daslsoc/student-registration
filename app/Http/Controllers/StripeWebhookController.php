<?php

namespace App\Http\Controllers;

use App\Services\CheckoutPayments;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Stripe\Checkout\Session;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use UnexpectedValueException;

/**
 * Stripe → POST /stripe/webhook. Records a registration payment even when the
 * parent never comes back to the success page (closed the tab, lost signal).
 *
 * Only signed events are trusted (STRIPE_WEBHOOK_SECRET, the endpoint's
 * signing secret from the Stripe dashboard). Set the endpoint to send
 * checkout.session.completed and checkout.session.async_payment_succeeded.
 */
class StripeWebhookController extends Controller
{
    private const EVENTS = ['checkout.session.completed', 'checkout.session.async_payment_succeeded'];

    public function __invoke(Request $request, CheckoutPayments $checkout): Response
    {
        $secret = (string) config('services.stripe.webhook_secret');

        if ($secret === '') {
            Log::error('Stripe webhook received but STRIPE_WEBHOOK_SECRET is not set');

            return response('Webhook not configured', 503); // Stripe retries
        }

        try {
            $event = Webhook::constructEvent(
                $request->getContent(),
                (string) $request->header('Stripe-Signature'),
                $secret,
            );
        } catch (SignatureVerificationException|UnexpectedValueException) {
            Log::warning('Stripe webhook with a bad signature or payload');

            return response('Invalid signature', 400);
        }

        if (in_array($event->type, self::EVENTS, true) && $event->data->object instanceof Session) {
            $checkout->record($event->data->object);
        }

        // Anything else is acknowledged so Stripe doesn't retry it.
        return response('ok', 200);
    }
}
