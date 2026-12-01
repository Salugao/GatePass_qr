<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\Department;
use App\Models\Laboratory;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

class LaboratoryAccessSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $departments = [
            'CCS' => [
                'name' => 'College of Computer Studies',
                'laboratories' => [
                    ['room1', 'Room 1'], ['room2', 'Room 2'], ['room3', 'Room 3'],
                    ['room4', 'Room 4'], ['room6', 'Room 6'],
                ],
            ],
            'CCJ' => [
                'name' => 'College of Criminal Justice',
                'laboratories' => [
                    ['crimlab1', 'Crimlab 1'], ['crimlab2', 'Crimlab 2'], ['crimlab3', 'Crimlab 3'],
                ],
            ],
            'CBMA' => [
                'name' => 'College of Business Management and Accountancy',
                'laboratories' => [['smartroom', 'Smartroom']],
            ],
            'COF' => [
                'name' => 'College of Fisheries',
                'laboratories' => [
                    ['caplab-gf', 'Caplab-GF'], ['caplab-sea', 'Caplab-SEA'], ['caplab-oceano', 'Caplab-OCEANO'],
                    ['aqualab01', 'Aqualab 01'], ['aqualab02', 'Aqualab 02'],
                ],
            ],
        ];
        foreach ($departments as $departmentCode => $departmentData) {
            $department = Department::query()->updateOrCreate(
                ['code' => $departmentCode],
                ['name' => $departmentData['name']],
            );

            foreach ($departmentData['laboratories'] as [$code, $name]) {
                $laboratory = Laboratory::query()->updateOrCreate(
                    ['code' => $code],
                    [
                        'department_id' => $department->id,
                        'name' => $name,
                        'building' => $departmentCode,
                        'room' => $name,
                        'status' => 'active',
                        'must_change_password' => false,
                    ],
                );

                if (! $laboratory->password_hash) {
                    $initialPassword = config('lab_access.initial_passwords.'.$code);
                    if (! is_string($initialPassword) || $initialPassword === '') {
                        throw new RuntimeException('Set the initial password environment variable for laboratory '.$code.' before seeding.');
                    }

                    $laboratory->forceFill([
                        'password_hash' => Hash::make($initialPassword),
                    ])->save();
                }

                $account = User::query()->firstOrNew(['laboratory_id' => $laboratory->id]);
                if (! $account->exists) {
                    $account->forceFill([
                        'name' => $name.' Laboratory Account',
                        'email' => $code.'@laboratory.gatepassqr.local',
                        'password' => Hash::make(Str::random(64)),
                        'role' => UserRole::Lab->value,
                        'is_active' => true,
                        'status' => 'active',
                    ])->save();
                }
            }
        }

        $mainAccount = config('lab_access.main_account');
        if (! is_string($mainAccount['email'] ?? null) || $mainAccount['email'] === '' || ! is_string($mainAccount['password'] ?? null) || $mainAccount['password'] === '') {
            throw new RuntimeException('Set LABORATORY_MAIN_EMAIL and LABORATORY_MAIN_PASSWORD before seeding laboratory access.');
        }

        $user = User::query()->firstOrNew(['email' => $mainAccount['email']]);
        $user->forceFill([
            'name' => 'Laboratory Main Account',
            'password' => Hash::make($mainAccount['password']),
            'role' => UserRole::Lab->value,
            'laboratory_id' => null,
            'is_active' => true,
            'status' => 'active',
            'must_change_password' => false,
        ])->save();

        User::query()->where('role', UserRole::Lab->value)->whereNull('laboratory_id')->where('id', '!=', $user->id)->update([
            'is_active' => false,
            'status' => 'disabled',
        ]);
    }
}
