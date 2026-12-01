<?php

namespace Database\Seeders;

use App\Models\Office;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class OfficeAccessSeeder extends Seeder
{
    public function run(): void
    {
        foreach (config('office_access.offices', []) as $code => $officeConfig) {
            $initialPassword = config('office_access.initial_passwords.'.$code);

            if (! is_string($initialPassword) || $initialPassword === '') {
                continue;
            }

            Office::query()
                ->where('code', $code)
                ->whereNull('password_hash')
                ->update(['password_hash' => Hash::make($initialPassword)]);
        }
    }
}
