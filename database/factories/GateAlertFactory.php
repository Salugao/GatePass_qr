<?php

namespace Database\Factories;

use App\Models\GateAlert;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GateAlert>
 */
class GateAlertFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => 'capacity',
            'priority' => 'high',
            'message' => 'Campus occupancy reached its configured threshold.',
            'metadata' => [],
            'created_by' => null,
            'resolved_at' => null,
        ];
    }
}
