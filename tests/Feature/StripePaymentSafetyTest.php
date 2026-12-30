<?php

namespace Tests\Feature;

use App\Mail\RegistrationConfirmation;
use App\Models\Child;
use App\Models\ParentModel;
use App\Models\Payment;
use App\Services\CheckoutPayments;
use App\Support\SchoolYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FakeStripeHttpClient;
use Tests\Support\PaysWithStripe;
use Tests\TestCase;

/**
 * Stripe, not the success URL, is the proof of payment; the webhook records a
 * payment when the parent never returns; nothing is recorded twice.
 */
class StripePaymentSafetyTest extends TestCase
{
    use PaysWithStripe;
    use RefreshDatabase;

    private const SECRET = 'whsec_test';

    private ParentModel $parent;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->fakeStripe();
        config(['services.stripe.webhook_secret' => self::SECRET]);

        $this->parent = ParentModel::factory()->create(['parent2_email' => null]);
        Child::factory()->create(['parent_id' => $this->parent->id, 'day_school_year' => 'Grade 2']);
        app(CheckoutPayments::class)->start($this->parent, 100);
    }

    private function returnFromStripe(?string $sessionId = FakeStripeHttpClient::SESSION_ID)
    {
        $query = $sessionId === null ? '' : '?session_id='.$sessionId;

        return $this->get(route('registration.success', $this->parent).$query);
    }

    private function webhook(array $session, ?string $secret = self::SECRET, string $type = 'checkout.session.completed')
    {
        $payload = json_encode(['id' => 'evt_1', 'object' => 'event', 'type' => $type, 'data' => ['object' => $session]]);
        $t = time();
        $sig = 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$payload, $secret ?? 'wrong');

        return $this->call('POST', '/stripe/webhook', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => $sig,
            'CONTENT_TYPE' => 'application/json',
        ], $payload);
    }

    public function test_the_session_tells_stripe_who_is_paying(): void
    {
        $this->assertSame((string) $this->parent->id, FakeStripeHttpClient::$lastParams['client_reference_id']);
        $this->assertSame((string) SchoolYear::current(), FakeStripeHttpClient::$lastParams['metadata']['school_year']);
        $this->assertStringContainsString('session_id={CHECKOUT_SESSION_ID}', FakeStripeHttpClient::$lastParams['success_url']);
    }

    public function test_a_paid_session_is_recorded_for_the_amount_stripe_charged(): void
    {
        $this->returnFromStripe()->assertOk();

        $this->assertDatabaseHas('payments', [
            'parent_id' => $this->parent->id, 'amount_paid' => 100, 'method' => 'online',
            'school_year' => SchoolYear::current(), 'stripe_session_id' => FakeStripeHttpClient::SESSION_ID,
        ]);
        $this->assertSame(1, Child::query()->paid()->count());
    }

    public function test_an_unpaid_session_records_nothing(): void
    {
        FakeStripeHttpClient::$retrieved = ['payment_status' => 'unpaid'];

        $this->returnFromStripe()->assertRedirect(route('registration.form'));

        $this->assertSame(0, Payment::query()->count());
        $this->assertSame(ParentModel::STATUS_PENDING, $this->parent->fresh()->registration_status);
    }

    public function test_a_link_without_a_session_records_nothing(): void
    {
        $this->returnFromStripe(null)->assertRedirect(route('registration.form'));
        $this->get(route('registration.success', $this->parent).'?token=anything&amount=1')->assertRedirect();

        $this->assertSame(0, Payment::query()->count());
    }

    public function test_another_familys_paid_session_does_not_mark_this_family_paid(): void
    {
        FakeStripeHttpClient::$retrieved = ['client_reference_id' => (string) ($this->parent->id + 1000)];

        $this->returnFromStripe()->assertRedirect(route('registration.form'));

        $this->assertSame(0, Payment::query()->count());
    }

    public function test_returning_twice_records_one_payment_and_sends_one_set_of_emails(): void
    {
        $this->returnFromStripe()->assertOk();
        $this->returnFromStripe()->assertOk(); // refresh / back button

        $this->assertSame(1, Payment::query()->count());
        Mail::assertQueued(RegistrationConfirmation::class, 1);
    }

    public function test_the_webhook_records_a_payment_when_the_parent_never_comes_back(): void
    {
        $this->webhook(FakeStripeHttpClient::paidSession())->assertOk();

        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(ParentModel::STATUS_COMPLETED, $this->parent->fresh()->registration_status);
        Mail::assertQueued(RegistrationConfirmation::class, 1);

        // The parent does come back later: no second payment or email.
        $this->returnFromStripe()->assertOk();
        $this->assertSame(1, Payment::query()->count());
        Mail::assertQueued(RegistrationConfirmation::class, 1);
    }

    public function test_the_webhook_rejects_a_bad_signature(): void
    {
        $this->webhook(FakeStripeHttpClient::paidSession(), 'not-the-secret')->assertStatus(400);

        $this->assertSame(0, Payment::query()->count());
    }

    public function test_the_webhook_refuses_to_run_without_a_secret(): void
    {
        config(['services.stripe.webhook_secret' => null]);

        $this->webhook(FakeStripeHttpClient::paidSession())->assertStatus(503);
    }

    public function test_the_webhook_ignores_other_events_and_unpaid_sessions(): void
    {
        $this->webhook(FakeStripeHttpClient::paidSession(), type: 'checkout.session.expired')->assertOk();
        $this->webhook(FakeStripeHttpClient::paidSession(['payment_status' => 'unpaid']))->assertOk();

        $this->assertSame(0, Payment::query()->count());
    }

    public function test_last_years_session_paid_after_the_roll_over_does_not_enrol_for_this_year(): void
    {
        $session = FakeStripeHttpClient::paidSession([
            'metadata' => ['parent_id' => (string) $this->parent->id, 'school_year' => (string) (SchoolYear::current() - 1), 'purpose' => 'registration'],
        ]);

        $this->webhook($session)->assertOk();

        $this->assertDatabaseHas('payments', ['parent_id' => $this->parent->id, 'school_year' => SchoolYear::current() - 1]);
        $this->assertSame(0, Child::query()->paid()->count());
    }
}
