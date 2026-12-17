<?php

namespace Tests\Feature;

use App\Http\Controllers\RegistrationController;
use App\Models\Child;
use App\Models\Enrolment;
use App\Models\ParentModel;
use App\Models\Payment;
use App\Models\PaymentOverride;
use App\Models\User;
use App\Services\RegistrationFee;
use App\Support\SchoolYear;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Stripe\ApiRequestor;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * A child added to a family that has already paid is not paid for until the
 * difference is settled. In 2026, five families paid the single-child $100 and
 * then had a second child on the roster for free (see docs/BACKLOG.md).
 * Prices in phpunit.xml: one child $100, two or more $150.
 */
class AddedChildPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['services.stripe.secret' => 'sk_test_fake']);
        FakeStripeHttpClient::$lastParams = null;
        ApiRequestor::setHttpClient(new FakeStripeHttpClient);
    }

    /** A family that paid this year for the given number of children. */
    private function paidFamily(int $children, float $paid, string $method = 'online'): ParentModel
    {
        $parent = ParentModel::factory()->create([
            'registration_status' => ParentModel::STATUS_COMPLETED,
            'update_token' => 'tok',
            'token_expires_at' => Carbon::now()->addHour(),
        ]);
        Child::factory()->count($children)->enrolledThisYear()->create([
            'parent_id' => $parent->id,
            'day_school_year' => 'Grade 3',
            'allocated_dhamma_class' => 'Class A', // an admin override; must survive
            'allocated_sinhala_class' => 'Class A',
        ]);
        Payment::create([
            'parent_id' => $parent->id, 'amount_paid' => $paid, 'paid_date' => now(),
            'method' => $method, 'school_year' => SchoolYear::current(),
        ]);

        return $parent;
    }

    /** Submit the update form with the family's children plus one new child. */
    private function addChild(ParentModel $parent)
    {
        $children = $parent->children->map(fn (Child $c) => [
            'id' => $c->id,
            'first_name' => $c->first_name,
            'last_name' => $c->last_name,
            'gender' => $c->gender,
            'date_of_birth' => '2016-01-01',
            'residency_status' => 'Citizen',
            'day_school_name' => 'XYZ',
            'day_school_year' => $c->day_school_year,
        ])->all();

        $children[] = [
            'first_name' => 'Added',
            'last_name' => 'Later',
            'gender' => 'Female',
            'date_of_birth' => '2017-01-01',
            'residency_status' => 'Citizen',
            'day_school_name' => 'XYZ',
            'day_school_year' => 'Grade 1',
        ];

        return $this->post('/registration/update/tok', [
            'parent1_first_name' => 'Pat',
            'parent1_last_name' => 'Parent',
            'parent1_email' => $parent->parent1_email,
            'parent1_phone' => '0400000000',
            'emergency_contact_name' => 'Em',
            'emergency_contact_phone' => '0400000001',
            'relationship_to_family' => 'Aunt',
            'guidelines_accepted' => true,
            'children' => $children,
        ]);
    }

    private function added(): Child
    {
        return Child::query()->where('first_name', 'Added')->firstOrFail();
    }

    public function test_a_family_on_the_single_rate_is_charged_the_difference_for_an_added_child(): void
    {
        $parent = $this->paidFamily(1, 100);

        $this->addChild($parent)->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_fake');

        $this->assertSame(5000, FakeStripeHttpClient::$lastParams['line_items'][0]['price_data']['unit_amount']); // $50
        $this->assertFalse(Child::query()->paid()->whereKey($this->added()->id)->exists(), 'not on the roster before paying');
        $this->assertTrue(Child::query()->unpaid()->whereKey($this->added()->id)->exists());

        // Stripe returns.
        $token = $parent->fresh()->payment_token;
        $this->get("/registration/success/{$parent->id}?token={$token}")->assertOk();

        $this->assertDatabaseHas('payments', ['parent_id' => $parent->id, 'amount_paid' => 50, 'school_year' => SchoolYear::current()]);
        $this->assertSame(2, Child::query()->paid()->count());
        $this->assertSame('Class A', $this->added()->allocated_dhamma_class); // Grade 1 → Class A by the rule
        $first = $parent->children()->where('first_name', '!=', 'Added')->first();
        $this->assertSame('Class A', $first->allocated_dhamma_class, 'existing child keeps its class');
        $this->assertNull($parent->fresh()->payment_amount);
    }

    public function test_a_family_on_the_family_rate_adds_a_child_at_no_cost(): void
    {
        $parent = $this->paidFamily(2, 150);

        $this->addChild($parent)->assertSessionHas('status', fn ($m) => str_contains($m, 'no extra cost'));

        $this->assertNull(FakeStripeHttpClient::$lastParams, 'no Checkout session');
        $this->assertTrue(Child::query()->paid()->whereKey($this->added()->id)->exists());
        $this->assertSame(1, Enrolment::query()->where('child_id', $this->added()->id)->count());
    }

    public function test_a_waived_family_adds_a_child_at_no_cost(): void
    {
        $parent = $this->paidFamily(1, 0, PaymentOverride::METHOD_WAIVED);

        $this->addChild($parent)->assertSessionHas('status');

        $this->assertNull(FakeStripeHttpClient::$lastParams);
        $this->assertTrue(Child::query()->paid()->whereKey($this->added()->id)->exists());
    }

    public function test_a_child_put_straight_into_the_database_is_not_paid(): void
    {
        $parent = $this->paidFamily(1, 100);
        $sneaked = Child::factory()->create(['parent_id' => $parent->id]);

        $this->assertFalse(Child::query()->paid()->whereKey($sneaked->id)->exists());
        $this->assertSame(1, Child::query()->paid()->count());
    }

    public function test_admin_mark_paid_defaults_to_the_difference_and_enrols_only_the_added_child(): void
    {
        $this->actingAs(User::factory()->create());
        $parent = $this->paidFamily(1, 100);
        $sneaked = Child::factory()->create(['parent_id' => $parent->id, 'day_school_year' => 'Grade 1']);

        $this->post('/admin/payment-override', [
            'parent_id' => $parent->id,
            'action' => PaymentOverride::ACTION_MARKED_PAID,
            'method' => PaymentOverride::METHOD_CASH,
        ])->assertSessionHas('status');

        $this->assertDatabaseHas('payments', ['parent_id' => $parent->id, 'method' => 'cash', 'amount_paid' => 50]);
        $this->assertTrue(Child::query()->paid()->whereKey($sneaked->id)->exists());
        $first = $parent->children()->whereKeyNot($sneaked->id)->first();
        $this->assertSame('Class A', $first->allocated_dhamma_class);
    }

    public function test_a_first_payment_charges_the_family_rate_and_enrols_everyone(): void
    {
        $parent = ParentModel::factory()->create(['registration_status' => ParentModel::STATUS_PENDING]);
        Child::factory()->count(2)->create(['parent_id' => $parent->id, 'day_school_year' => 'Grade 3']);
        // A payment from last year must not count towards this year's fee.
        Payment::create(['parent_id' => $parent->id, 'amount_paid' => 150, 'paid_date' => now()->subYear(), 'school_year' => SchoolYear::current() - 1]);

        $session = app(RegistrationController::class)
            ->createStripeSession($parent, app(RegistrationFee::class)->dueFor($parent));
        $this->assertNotNull($session);
        $this->assertSame(15000, FakeStripeHttpClient::$lastParams['line_items'][0]['price_data']['unit_amount']);

        $this->get("/registration/success/{$parent->id}?token={$parent->fresh()->payment_token}")->assertOk();

        $this->assertSame(2, Child::query()->paid()->count());
        $this->assertDatabaseHas('payments', ['parent_id' => $parent->id, 'amount_paid' => 150, 'school_year' => SchoolYear::current()]);
    }
}
