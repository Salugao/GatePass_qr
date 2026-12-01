<?php

namespace Database\Seeders;

use App\Models\Office;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class RepairSelectedOfficePasswordsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        foreach (['GUIDE', 'ALUMNI', 'EXEC'] as $officeCode) {
            $initialPassword = config('office_access.initial_passwords.'.$officeCode);

            if (! is_string($initialPassword) || $initialPassword === '') {
                throw new RuntimeException('Configure the initial password for office '.$officeCode.' before running this repair.');
            }

            $office = Office::query()->where('code', $officeCode)->firstOrFail();
            $office->forceFill(['password_hash' => Hash::make($initialPassword)])->save();
        }
    }
}
