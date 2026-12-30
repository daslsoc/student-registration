<?php

namespace Tests\Feature;

use App\Mail\RegistrationConfirmation;
use App\Models\Child;
use App\Models\Enrolment;
use App\Models\ParentModel;
use App\Models\RosterAvailability;
use App\Support\GradeLevels;
use App\Support\SchoolYear;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FakeStripeHttpClient;
use Tests\Support\PaysWithStripe;
use Tests\TestCase;

/**
 * Enrolling (2027 proposal): 1 details, 2 tea-roster availability, 3 review
 * and pay. Tea-roster dates come from tea-roster's enrolment API.
 */
class EnrolmentWizardTest extends TestCase
{
    use PaysWithStripe;
    use RefreshDatabase;

    private const TOKEN = 'wizard-token';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();
        SchoolYear::set(2027);
        Carbon::setTestNow('2027-01-10 10:00:00');
        config(['services.tea_roster.url' => 'http://tea-roster.test', 'services.tea_roster.enrolment_token' => 'enrol']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fakeTeaRoster(int $minimum = 2): void
    {
        Http::fake(['tea-roster.test/api/enrolment/roster-dates*' => Http::response([
            'year' => 2027, 'terms' => [1, 2], 'min_available' => $minimum,
            'dates' => [
                ['date' => '2027-02-06', 'term' => 1, 'required_families' => 3, 'allocated' => 0, 'open' => true],
                ['date' => '2027-02-13', 'term' => 1, 'required_families' => 3, 'allocated' => 3, 'open' => false],
                ['date' => '2027-03-06', 'term' => 1, 'required_families' => 3, 'allocated' => 1, 'open' => true],
                ['date' => '2027-05-01', 'term' => 2, 'required_families' => 3, 'allocated' => 0, 'open' => true],
            ],
        ])]);
    }

    private function pendingFamily(): ParentModel
    {
        $parent = ParentModel::factory()->create([
            'registration_status' => ParentModel::STATUS_PENDING,
            'update_token' => self::TOKEN,
            'token_expires_at' => now()->addHour(),
        ]);
        Child::factory()->create(['parent_id' => $parent->id]);

        return $parent;
    }

    public function test_the_tea_roster_step_lists_the_dates(): void
    {
        $this->fakeTeaRoster();
        $this->pendingFamily();

        $this->get(route('enrol.tea_roster', self::TOKEN))
            ->assertOk()
            ->assertSee('Saturday 6 February 2027')
            ->assertSee('Full')
            ->assertSee('choose at least <strong>2</strong>', false);
    }

    public function test_answers_are_saved_and_shown_on_the_review(): void
    {
        $this->fakeTeaRoster();
        $parent = $this->pendingFamily();

        $this->post(route('enrol.tea_roster.save', self::TOKEN), ['answers' => [
            '2027-02-06' => 'yes', '2027-03-06' => 'no', '2027-05-01' => 'yes',
        ]])->assertRedirect(route('enrol.review', self::TOKEN));

        $this->assertSame(3, RosterAvailability::where('parent_id', $parent->id)->count());
        $this->get(route('enrol.review', self::TOKEN))
            ->assertOk()
            ->assertSee('Saturday 6 February 2027')
            ->assertSee('Saturday 1 May 2027')
            ->assertDontSee('Saturday 6 March 2027')
            ->assertSee('$100.00');
    }

    public function test_every_open_date_must_be_answered_with_enough_yes(): void
    {
        $this->fakeTeaRoster(minimum: 2);
        $this->pendingFamily();

        $this->post(route('enrol.tea_roster.save', self::TOKEN), ['answers' => ['2027-02-06' => 'yes']])
            ->assertSessionHasErrors('answers');

        $this->post(route('enrol.tea_roster.save', self::TOKEN), ['answers' => [
            '2027-02-06' => 'yes', '2027-03-06' => 'no', '2027-05-01' => 'no',
        ]])->assertSessionHasErrors('answers');

        $this->assertSame(0, RosterAvailability::count());
    }

    public function test_none_of_these_work_needs_a_reason(): void
    {
        $this->fakeTeaRoster();
        $parent = $this->pendingFamily();

        $this->post(route('enrol.tea_roster.save', self::TOKEN), ['none_work' => 1])
            ->assertSessionHasErrors('note');

        $this->post(route('enrol.tea_roster.save', self::TOKEN), ['none_work' => 1, 'note' => 'We both work Saturdays'])
            ->assertRedirect(route('enrol.review', self::TOKEN));

        $this->assertSame('We both work Saturdays', $parent->fresh()->roster_note);
    }

    public function test_without_tea_roster_the_step_is_skipped(): void
    {
        config(['services.tea_roster.url' => null]);
        $this->pendingFamily();

        $this->get(route('enrol.tea_roster', self::TOKEN))->assertRedirect(route('enrol.review', self::TOKEN));
    }

    public function test_tea_roster_down_uses_the_last_good_dates(): void
    {
        $this->fakeTeaRoster();
        $this->pendingFamily();
        $this->get(route('enrol.tea_roster', self::TOKEN))->assertOk();

        Cache::forget('tea-roster:dates:2027'); // the hour is up
        Http::fake(['*' => Http::response('down', 503)]);

        $this->get(route('enrol.tea_roster', self::TOKEN))->assertOk()->assertSee('Saturday 6 February 2027');
    }

    public function test_a_new_registration_goes_to_the_tea_roster_step(): void
    {
        $this->fakeTeaRoster();

        $response = $this->post('/registration', [
            'parent1_first_name' => 'New', 'parent1_last_name' => 'Family',
            'parent1_email' => 'new.family@example.org', 'parent1_phone' => '0400000000',
            'emergency_contact_name' => 'Someone', 'emergency_contact_phone' => '0400000001',
            'relationship_to_family' => 'Friend', 'postcode' => '2600', 'guidelines_accepted' => 1,
            'children' => [[
                'first_name' => 'Kid', 'last_name' => 'Family', 'gender' => 'Female', 'age_at_april' => 7,
                'residency_status' => 'Citizen', 'day_school_name' => 'XYZ', 'day_school_year' => 'Grade 2',
            ]],
        ]);

        $parent = ParentModel::where('parent1_email', 'new.family@example.org')->firstOrFail();
        $response->assertRedirect(route('enrol.tea_roster', $parent->update_token));
        $this->assertSame(ParentModel::STATUS_PENDING, $parent->registration_status);
    }

    public function test_pay_starts_checkout_for_what_is_due(): void
    {
        $this->pendingFamily();
        $this->fakeStripe();

        $this->post(route('enrol.pay', self::TOKEN))->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_fake');
        $this->assertSame(10000, FakeStripeHttpClient::$lastParams['line_items'][0]['price_data']['unit_amount']);
    }

    public function test_a_paid_family_does_not_see_the_wizard(): void
    {
        $parent = $this->pendingFamily();
        $parent->update(['registration_status' => ParentModel::STATUS_COMPLETED]);

        $this->get(route('enrol.review', self::TOKEN))->assertRedirect(route('registration.update', self::TOKEN));
        $this->post(route('enrol.pay', self::TOKEN))->assertRedirect(route('registration.update', self::TOKEN));
    }

    public function test_an_expired_link_goes_back_to_retrieve(): void
    {
        $this->pendingFamily()->update(['token_expires_at' => now()->subMinute()]);

        $this->get(route('enrol.review', self::TOKEN))->assertRedirect(route('registration.retrieve'));
    }

    public function test_the_grade_moves_up_a_year_on_re_enrolment(): void
    {
        $parent = $this->pendingFamily();
        $child = $parent->children->first();
        $child->update(['day_school_year' => 'Grade 3', 'grade_confirmed_year' => 2026]);
        Enrolment::create(['child_id' => $child->id, 'school_year' => 2026]);

        $this->assertSame('Grade 4', $child->fresh()->suggestedGrade());
        $this->assertSame('Grade 12', GradeLevels::advance('Grade 12', 1));
        $this->get(route('registration.update', self::TOKEN))->assertOk()->assertSee('step');
    }

    public function test_the_confirmation_email_lists_the_chosen_dates(): void
    {
        $parent = $this->pendingFamily();
        foreach (['2027-02-06' => 'yes', '2027-03-06' => 'no'] as $date => $response) {
            RosterAvailability::create(['parent_id' => $parent->id, 'school_year' => 2027,
                'roster_date' => $date, 'response' => $response, 'responded_at' => now()]);
        }

        $html = (new RegistrationConfirmation($parent->fresh()))->render();

        $this->assertStringContainsString('Saturday 6 February 2027', $html);
        $this->assertStringNotContainsString('Saturday 6 March 2027', $html);
        $this->assertStringContainsString('only be rostered on one', $html);
    }
}
