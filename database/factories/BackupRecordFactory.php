<?php

namespace Database\Factories;

use App\Enums\BackupRecordStatus;
use App\Enums\BackupRecordType;
use App\Models\BackupRecord;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BackupRecord>
 */
class BackupRecordFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => BackupRecordType::Database,
            'file' => 'backups/'.fake()->uuid().'.json',
            'checksum' => fake()->sha256(),
            'schema_version' => '1',
            'status' => BackupRecordStatus::Completed,
            'at' => now(),
        ];
    }
}
