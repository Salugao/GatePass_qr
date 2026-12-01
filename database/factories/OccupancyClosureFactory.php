<?php

namespace Database\Factories;

use App\Models\OccupancyClosure;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OccupancyClosure>
 */
class OccupancyClosureFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'campus_date' => today()->toDateString(),
            'checked_at' => now(),
            'reset_at' => null,
            'pending_count' => 0,
            'occupants' => [],
        ];
    }
}
