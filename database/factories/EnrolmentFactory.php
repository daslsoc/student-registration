<?php

namespace Database\Factories;

use App\Models\Child;
use App\Models\Enrolment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Enrolment>
 */
class EnrolmentFactory extends Factory
{
    protected $model = Enrolment::class;

    public function definition(): array
    {
        return [
            'child_id' => Child::factory(),
            'school_year' => 2025,
            'day_school_year' => null,
            'allocated_dhamma_class' => null,
            'allocated_sinhala_class' => null,
            'paid_at' => null,
            'estimated' => false,
        ];
    }
}
