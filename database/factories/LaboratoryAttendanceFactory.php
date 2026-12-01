<?php

namespace Database\Factories;

use App\Models\Laboratory;
use App\Models\LaboratoryAttendance;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LaboratoryAttendance> */
class LaboratoryAttendanceFactory extends Factory
{
    public function definition(): array
    {
        return [
            'laboratory_id' => Laboratory::factory(),
            'identification_type' => fake()->randomElement(['student', 'faculty', 'staff', 'visitor']),
            'person_id_number' => fake()->unique()->bothify('ID-#####'),
            'full_name' => fake()->name(),
            'purpose' => fake()->sentence(),
            'entered_at' => now()->subMinutes(25),
            'exited_at' => null,
            'duration_minutes' => null,
            'status' => 'inside',
        ];
    }
}
