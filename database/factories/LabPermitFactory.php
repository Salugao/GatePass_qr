<?php

namespace Database\Factories;

use App\Models\Laboratory;
use App\Models\LabPermit;
use App\Models\Member;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LabPermit>
 */
class LabPermitFactory extends Factory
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
            'status' => 'pending',
            'valid_from' => now(),
            'valid_until' => now()->addMonth(),
        ];
    }
}
