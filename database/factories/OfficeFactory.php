<?php

namespace Database\Factories;

use App\Models\Office;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Office>
 */
class OfficeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->bothify('OFF-###'),
            'name' => fake()->randomElement(['Registrar', 'Finance', 'Admissions']),
            'building' => fake()->randomElement(['Administration Hall', 'Main Building']),
            'room' => 'Room '.fake()->numberBetween(100, 399),
            'status' => 'active',
            'is_confidential' => false,
            'restricted_roles' => [],
        ];
    }
}
