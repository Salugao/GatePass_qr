<?php

namespace Database\Factories;

use App\Models\LabAccessLog;
use App\Models\Laboratory;
use App\Models\Member;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LabAccessLog>
 */
class LabAccessLogFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'member_id' => Member::factory(),
            'laboratory_id' => Laboratory::factory(),
            'accessed_at' => now(),
            'result' => 'allowed',
            'direction' => 'entry',
            'flags' => [],
        ];
    }
}
