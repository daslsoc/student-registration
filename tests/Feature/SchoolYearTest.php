<?php

namespace Tests\Feature;

use App\Models\ParentModel;
use App\Models\Setting;
use App\Support\SchoolYear;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The school year comes from the settings table, then SCHOOL_YEAR, then the
 * calendar year. These tests pin that order and check the screens show it.
 */
class SchoolYearTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Start every test from "nothing configured" so the outcome comes from
        // the test itself, not from whatever SCHOOL_YEAR the machine has.
        config(['custom.school.year' => null]);
    }

    public function test_falls_back_to_the_calendar_year_when_nothing_is_set(): void
    {
        $this->travelTo(Carbon::parse('2031-06-01'));

        $this->assertSame(2031, SchoolYear::current());
    }

    public function test_uses_the_configured_year_when_no_setting_is_stored(): void
    {
        config(['custom.school.year' => '2029']);

        $this->assertSame(2029, SchoolYear::current());
    }

    public function test_a_stored_setting_beats_the_configured_year(): void
    {
        config(['custom.school.year' => '2029']);
        SchoolYear::set(2030);

        $this->assertSame(2030, SchoolYear::current());
    }

    public function test_set_updates_the_single_row_rather_than_adding_another(): void
    {
        SchoolYear::set(2030);
        SchoolYear::set(2031);

        $this->assertSame(2031, SchoolYear::current());
        $this->assertDatabaseCount('settings', 1);
        $this->assertSame('2031', Setting::query()->where('key', 'school_year')->value('value'));
    }

    public function test_the_registration_form_shows_the_stored_school_year(): void
    {
        SchoolYear::set(2035);

        $this->get('/registration')
            ->assertOk()
            ->assertSee('Current School Grade in 2035');
    }

    public function test_the_home_page_shows_the_stored_school_year(): void
    {
        SchoolYear::set(2035);

        $this->get('/')->assertOk()->assertSee('proceed with 2035', false);
    }

    public function test_an_expired_update_link_redirects_to_the_retrieve_page(): void
    {
        // The regression this guards: redirect('registration.retrieve') was a
        // literal path, so every expired link landed on a 404.
        ParentModel::factory()->create([
            'update_token' => 'expiredtoken',
            'token_expires_at' => Carbon::now()->subHour(),
        ]);

        $this->get('/registration/update/expiredtoken')
            ->assertRedirect(route('registration.retrieve'))
            ->assertSessionHasErrors('msg');
    }

    public function test_an_expired_update_submission_redirects_to_the_retrieve_page(): void
    {
        ParentModel::factory()->create([
            'update_token' => 'expiredtoken',
            'token_expires_at' => Carbon::now()->subHour(),
        ]);

        $this->post('/registration/update/expiredtoken', [
            'parent1_first_name' => 'Anu',
            'parent1_last_name' => 'Jayamanne',
            'parent1_email' => 'anu@example.org',
            'parent1_phone' => '0412345678',
            'emergency_contact_name' => 'Dinuk',
            'emergency_contact_phone' => '0412999888',
            'relationship_to_family' => 'Aunt',
            'guidelines_accepted' => true,
            'children' => [[
                'first_name' => 'Kid',
                'last_name' => 'Jayamanne',
                'gender' => 'Male',
                'date_of_birth' => '2015-05-05',
                'residency_status' => 'Citizen',
                'day_school_name' => 'XYZ School',
                'day_school_year' => 'Grade 2',
            ]],
        ])->assertRedirect(route('registration.retrieve'))
            ->assertSessionHasErrors('msg');
    }
}
