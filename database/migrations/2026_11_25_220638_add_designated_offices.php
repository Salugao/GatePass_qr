<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $now = now();

        DB::table('offices')->insertOrIgnore([
            [
                'code' => 'ALUMNI',
                'name' => 'Alumni Office',
                'building' => 'Administration Hall',
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'DEAN',
                'name' => "Dean's Office",
                'building' => 'Administration Hall',
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'GUIDE',
                'name' => 'Guidance Office',
                'building' => 'Administration Hall',
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'OSAS',
                'name' => 'Office of Student Affairs and Services',
                'building' => 'Administration Hall',
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'EXEC',
                'name' => 'Office of the Executive Director',
                'building' => 'Administration Hall',
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'RESEARCH',
                'name' => 'Research Office',
                'building' => 'Administration Hall',
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Office records may already be referenced by visitor and access history.
    }
};
