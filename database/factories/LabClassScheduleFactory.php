<?php

namespace Database\Factories;

use App\Models\LabClassSchedule;
use App\Models\Laboratory;
use App\Models\Member;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LabClassSchedule>
 */
class LabClassScheduleFactory extends Factory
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
            'day_of_week' => now()->dayOfWeekIso,
            'starts_at' => now()->subHour()->format('H:i:s'),
            'ends_at' => now()->addHour()->format('H:i:s'),
            'is_active' => true,
        ];
    }
}
