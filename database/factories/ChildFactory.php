<?php

namespace Database\Factories;

use App\Models\Child;
use App\Models\Enrolment;
use App\Models\ParentModel;
use App\Support\SchoolYear;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Class ChildFactory
 *
 * Generates fake child data for testing.
 */
class ChildFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     *
     * @var string
     */
    protected $model = Child::class;

    /**
     * Define the model's default state.
     *
     * @return array
     */
    public function definition()
    {
        return [
            'parent_id' => ParentModel::factory(), // By default, create a parent if not specified
            'first_name' => $this->faker->firstName,
            'last_name' => $this->faker->lastName,
            'gender' => $this->faker->randomElement(['Male', 'Female']),
            'age_at_april' => $this->faker->numberBetween(4, 17),
            'age_reference_year' => SchoolYear::current(),
            'residency_status' => $this->faker->randomElement(['Temporary Resident', 'Permanent Resident', 'Citizen']),
            'day_school_name' => $this->faker->company,
            'day_school_year' => $this->faker->numberBetween(1, 12),
            'allergies' => $this->faker->boolean ? $this->faker->word : null,
            'special_needs' => $this->faker->boolean ? $this->faker->sentence : null,
            'student_number' => $this->faker->unique()->numberBetween(1000, 9999),
            'year_of_first_registration' => Carbon::now()->year,
        ];
    }

    /**
     * Paid for the current school year: the per-child half of Child::scopePaid
     * (the family must also be `completed`).
     */
    public function enrolledThisYear(): static
    {
        return $this->afterCreating(fn (Child $child) => Enrolment::query()->create([
            'child_id' => $child->id,
            'school_year' => SchoolYear::current(),
            'day_school_year' => $child->day_school_year,
            'paid_at' => now(),
            'estimated' => false,
        ]));
    }
}
