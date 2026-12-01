<?php

namespace Database\Seeders;

use App\Models\Gate;
use Illuminate\Database\Seeder;

class GateSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $gates = [
            ['code' => 'MAIN', 'name' => 'Main Gate', 'location' => 'Campus Entrance'],
            ['code' => 'EAST', 'name' => 'East Gate', 'location' => 'East Entrance'],
        ];

        foreach ($gates as $gate) {
            Gate::query()->firstOrCreate(
                ['code' => $gate['code']],
                [
                    'name' => $gate['name'],
                    'location' => $gate['location'],
                    'status' => 'active',
                ],
            );
        }
    }
}
