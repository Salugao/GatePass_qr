<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('occupancy_states', function (Blueprint $table): void {
            $table->unsignedInteger('student_capacity')->default(3000);
            $table->unsignedInteger('faculty_capacity')->default(100);
            $table->unsignedInteger('staff_capacity')->default(50);
            $table->unsignedInteger('visitor_daily_capacity')->default(200);
        });

        DB::table('occupancy_states')->where('id', 1)->update([
            'student_capacity' => 3000,
            'faculty_capacity' => 100,
            'staff_capacity' => 50,
            'visitor_daily_capacity' => 200,
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('occupancy_states', function (Blueprint $table): void {
            $table->dropColumn([
                'student_capacity',
                'faculty_capacity',
                'staff_capacity',
                'visitor_daily_capacity',
            ]);
        });
    }
};
