<?php

namespace Database\Factories;

use App\Models\Gate;
use App\Models\ScannerTerminal;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScannerTerminal>
 */
class ScannerTerminalFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'device_id' => fake()->unique()->uuid(),
            'actor_id' => User::factory(),
            'gate_id' => Gate::factory(),
            'last_seen_at' => now(),
            'pending_scan_count' => 0,
            'last_synced_at' => now(),
        ];
    }
}
