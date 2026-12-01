<?php

namespace Database\Factories;

use App\Models\OccupancyState;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OccupancyState>
 */
class OccupancyStateFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'id' => 1,
            'current_count' => 0,
            'last_reset_at' => null,
        ];
    }
}
