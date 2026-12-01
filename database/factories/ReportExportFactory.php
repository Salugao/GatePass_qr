<?php

namespace Database\Factories;

use App\Models\ReportExport;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReportExport>
 */
class ReportExportFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'report_type' => 'occupancy',
            'format' => 'csv',
            'filters' => [
                'from' => today()->toDateString(),
                'to' => today()->toDateString(),
            ],
            'status' => 'queued',
            'row_count' => 0,
        ];
    }
}
