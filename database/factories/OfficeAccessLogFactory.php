<?php

namespace Database\Factories;

use App\Models\Member;
use App\Models\Office;
use App\Models\OfficeAccessLog;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OfficeAccessLog>
 */
class OfficeAccessLogFactory extends Factory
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
            'office_id' => Office::factory(),
            'accessed_at' => now(),
            'result' => 'allowed',
            'direction' => 'entry',
            'flags' => [],
        ];
    }
}
