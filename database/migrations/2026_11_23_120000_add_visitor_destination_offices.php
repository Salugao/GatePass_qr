<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $offices = [
            ['code' => 'EXEC', 'name' => 'Office of the Executive Director', 'building' => 'Administration Hall'],
            ['code' => 'REG', 'name' => 'Office of the Registrar', 'building' => 'Administration Hall'],
            ['code' => 'GUIDE', 'name' => 'Guidance Services Office', 'building' => 'Administration Hall'],
            ['code' => 'OSAS', 'name' => 'Office of Student Affairs and Services', 'building' => 'Administration Hall'],
            ['code' => 'LIB', 'name' => 'Library', 'building' => 'Library'],
            ['code' => 'DEAN', 'name' => "Dean's Office", 'building' => 'Administration Hall'],
            ['code' => 'ALUMNI', 'name' => 'Alumni Office', 'building' => 'Administration Hall'],
            ['code' => 'LABS', 'name' => 'Laboratories', 'building' => 'Laboratory Building'],
        ];

        foreach ($offices as $office) {
            DB::table('offices')->insertOrIgnore($office + [
                'room' => null,
                'status' => 'active',
                'is_confidential' => false,
                'restricted_roles' => json_encode([]),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        DB::table('offices')->where('code', 'REG')->update([
            'name' => 'Office of the Registrar',
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        // Office records may already be referenced by visitor registrations.
    }
};
