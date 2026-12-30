<?php

namespace App\Services;

use App\Mail\JoinWhatsAppGroup;
use App\Mail\RegistrationConfirmation;
use App\Models\ParentModel;
use App\Models\Payment;
use App\Support\SchoolYear;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Stripe\Checkout\Session;
use Stripe\Stripe;

/**
 * Starts Stripe Checkout for a family and records the payment once Stripe
 * says it is paid. Stripe is the proof of payment: the browser returning to
 * the success page and the signed webhook both end in record(), which checks
 * the session with Stripe's own data, so a copied or guessed success link
 * can't mark a family paid, and a parent who closes the tab is still recorded.
 *
 * record() is idempotent per Checkout session (unique payments.stripe_session_id,
 * under a lock on the family row): the success page, the webhook and a double
 * click all record one payment and send one set of emails.
 */
class CheckoutPayments
{
    public const PURPOSE = 'registration';

    public function __construct(private EnrolmentRecorder $recorder) {}

    public function start(ParentModel $parent, float $amount): Session
    {
        Stripe::setApiKey(config('services.stripe.secret'));

        $session = Session::create([
            'allowed_payment_method_types' => ['card'],
            'client_reference_id' => (string) $parent->id,
            'metadata' => [
                'parent_id' => (string) $parent->id,
                'school_year' => (string) SchoolYear::current(),
                'purpose' => self::PURPOSE,
            ],
            'line_items' => [[
                'price_data' => [
                    'currency' => 'aud',
                    'product_data' => ['name' => 'School Registration Payment '.SchoolYear::current()],
                    'unit_amount' => (int) round($amount * 100), // cents; Stripe requires an integer
                ],
                'quantity' => 1,
            ]],
            'mode' => 'payment',
            // Stripe fills in {CHECKOUT_SESSION_ID}; the page then asks Stripe about it.
            'success_url' => route('registration.success', ['parent' => $parent->id]).'?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => route('registration.form'),
        ]);

        Log::info('Stripe session created', ['parent_id' => $parent->id, 'amount' => $amount, 'session' => $session->id]);

        return $session;
    }

    /** Ask Stripe for the session (the browser only tells us its id). */
    public function retrieve(string $sessionId): Session
    {
        Stripe::setApiKey(config('services.stripe.secret'));

        return Session::retrieve($sessionId);
    }

    /**
     * Record a paid Checkout session for its family. Returns the family, or
     * null when the session isn't ours or isn't paid. Safe to call any number
     * of times for the same session.
     */
    public function record(Session $session): ?ParentModel
    {
        if ($session->payment_status !== 'paid' || ($session->metadata['purpose'] ?? null) !== self::PURPOSE) {
            Log::info('Checkout session not recorded: not a paid registration', ['session' => $session->id, 'status' => $session->payment_status]);

            return null;
        }

        $created = false;

        try {
            $parent = DB::transaction(function () use ($session, &$created) {
                $parent = ParentModel::query()->lockForUpdate()->find($session->client_reference_id);

                if ($parent === null) {
                    Log::warning('Paid Checkout session for an unknown family', ['session' => $session->id]);

                    return null;
                }

                if (Payment::query()->where('stripe_session_id', $session->id)->exists()) {
                    return $parent; // already recorded (success page vs webhook)
                }

                $schoolYear = (int) ($session->metadata['school_year'] ?? SchoolYear::current());

                $payment = Payment::create([
                    'parent_id' => $parent->id,
                    'amount_paid' => $session->amount_total / 100,
                    'paid_date' => now(),
                    'method' => 'online',
                    'school_year' => $schoolYear,
                    'stripe_session_id' => $session->id,
                ]);
                $created = true;

                Log::info('Payment recorded', ['id' => $payment->id, 'parent_id' => $parent->id, 'amount' => $payment->amount_paid]);

                // A session from before a roll-over that is paid after it is
                // last year's money; it doesn't enrol anyone for this year.
                if ($schoolYear === SchoolYear::current()) {
                    $parent->update(['registration_status' => ParentModel::STATUS_COMPLETED, 'payment_token' => null]);
                    $this->recorder->enrolUnpaidChildren($parent);
                }

                return $parent;
            });
        } catch (UniqueConstraintViolationException) {
            // Lost a race with the other path; that one recorded it.
            return ParentModel::query()->find($session->client_reference_id);
        }

        if ($created && $parent !== null) {
            $this->sendConfirmation($parent->fresh());
        }

        return $parent;
    }

    private function sendConfirmation(ParentModel $parent): void
    {
        foreach (array_filter([$parent->parent1_email, $parent->parent2_email]) as $email) {
            Mail::to($email)->send(new RegistrationConfirmation($parent));
            Mail::to($email)->send(new JoinWhatsAppGroup($parent));
        }
    }
}
