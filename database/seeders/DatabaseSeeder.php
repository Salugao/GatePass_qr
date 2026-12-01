<?php

namespace Database\Seeders;

use App\Enums\MemberType;
use App\Enums\UserRole;
use App\Models\Member;
use App\Models\Office;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        $accounts = [
            ['name' => 'System Administrator', 'email' => 'admin@gatepassqr.local', 'role' => UserRole::Admin->value],
            ['name' => 'Administrator Two', 'email' => 'admin.two@gatepassqr.local', 'role' => UserRole::Admin->value],
            ['name' => 'Administrator Three', 'email' => 'admin.three@gatepassqr.local', 'role' => UserRole::Admin->value],
            ['name' => 'Campus Security', 'email' => 'security@gatepassqr.local', 'role' => UserRole::Security->value],
            ['name' => 'Security Two', 'email' => 'security.two@gatepassqr.local', 'role' => UserRole::Security->value],
            ['name' => 'Security Three', 'email' => 'security.three@gatepassqr.local', 'role' => UserRole::Security->value],
            ['name' => 'Laboratory Personnel', 'email' => 'laboratory@gatepassqr.local', 'role' => UserRole::Lab->value],
            ['name' => 'Laboratory Personnel Two', 'email' => 'laboratory.two@gatepassqr.local', 'role' => UserRole::Lab->value],
            ['name' => 'Laboratory Personnel Three', 'email' => 'laboratory.three@gatepassqr.local', 'role' => UserRole::Lab->value],
            ['name' => 'Office Personnel', 'email' => 'office@gatepassqr.local', 'role' => UserRole::Office->value],
            ['name' => 'Office Personnel Two', 'email' => 'office.two@gatepassqr.local', 'role' => UserRole::Office->value],
            ['name' => 'Office Personnel Three', 'email' => 'office.three@gatepassqr.local', 'role' => UserRole::Office->value],
        ];

        foreach ($accounts as $account) {
            User::updateOrCreate(['email' => $account['email']], $account + [
                'password' => Hash::make('GatePass!2026'),
                'must_change_password' => true,
                'is_active' => true,
            ]);
        }

        $memberTypes = MemberType::cases();
        $departments = ['Science', 'Engineering', 'Business', 'Arts and Humanities', 'Administration'];

        for ($number = 1; $number <= 50; $number++) {
            Member::firstOrCreate(
                ['institutional_id' => 'GP-2026-'.str_pad((string) $number, 3, '0', STR_PAD_LEFT)],
                [
                    'type' => $memberTypes[($number - 1) % count($memberTypes)],
                    'name' => 'Campus Member '.str_pad((string) $number, 3, '0', STR_PAD_LEFT),
                    'department' => $departments[($number - 1) % count($departments)],
                    'enrollment_status' => 'active',
                ],
            );
        }

        $this->call(GateSeeder::class);

        $this->call(LaboratoryAccessSeeder::class);

        foreach ([
            ['code' => 'EXEC', 'name' => 'Office of the Executive Director', 'building' => 'Administration Hall', 'room' => null, 'is_confidential' => false, 'restricted_roles' => []],
            ['code' => 'REG', 'name' => 'Office of the Registrar', 'building' => 'Administration Hall', 'room' => '101', 'is_confidential' => false, 'restricted_roles' => []],
            ['code' => 'GUIDE', 'name' => 'Guidance Services Office', 'building' => 'Administration Hall', 'room' => null, 'is_confidential' => false, 'restricted_roles' => []],
            ['code' => 'OSAS', 'name' => 'Office of Student Affairs and Services', 'building' => 'Administration Hall', 'room' => null, 'is_confidential' => false, 'restricted_roles' => []],
            ['code' => 'LIB', 'name' => 'Library', 'building' => 'Library', 'room' => null, 'is_confidential' => false, 'restricted_roles' => []],
            ['code' => 'DEAN', 'name' => "Dean's Office", 'building' => 'Administration Hall', 'room' => null, 'is_confidential' => false, 'restricted_roles' => []],
            ['code' => 'ALUMNI', 'name' => 'Alumni Office', 'building' => 'Administration Hall', 'room' => null, 'is_confidential' => false, 'restricted_roles' => []],
            ['code' => 'LABS', 'name' => 'Laboratories', 'building' => 'Laboratory Building', 'room' => null, 'is_confidential' => false, 'restricted_roles' => []],
        ] as $office) {
            Office::updateOrCreate(['code' => $office['code']], $office + ['status' => 'active']);
        }

        $this->call(OfficeAccessSeeder::class);
        $this->call(CampusAccountSeeder::class);
        $this->call(SecurityPersonnelSeeder::class);
    }
}
