<?php

namespace Database\Factories;

use App\Enums\EnrollmentStatus;
use App\Enums\MemberType;
use App\Models\Member;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Member>
 */
class MemberFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => fake()->randomElement(MemberType::cases()),
            'institutional_id' => fake()->unique()->bothify('ID-#####'),
            'name' => fake()->name(),
            'department' => fake()->randomElement(['Science', 'Engineering', 'Administration']),
            'photo_url' => null,
            'enrollment_status' => EnrollmentStatus::Active,
        ];
    }
}
