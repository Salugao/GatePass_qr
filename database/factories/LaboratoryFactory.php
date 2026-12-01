<?php

namespace Database\Factories;

use App\Models\Department;
use App\Models\Laboratory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Laboratory>
 */
class LaboratoryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'department_id' => Department::factory(),
            'code' => fake()->unique()->bothify('LAB-###'),
            'name' => fake()->randomElement(['Chemistry Lab', 'Physics Lab', 'Computer Lab']),
            'building' => fake()->randomElement(['North Wing', 'Science Hall']),
            'room' => 'Room '.fake()->numberBetween(100, 399),
            'status' => 'active',
            'capacity' => 24,
            'safety_checklist' => ['lab_coat', 'safety_goggles'],
            'password_hash' => null,
            'must_change_password' => true,
        ];
    }
}
