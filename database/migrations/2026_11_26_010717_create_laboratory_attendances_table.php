<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('laboratory_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('laboratory_id')->constrained()->restrictOnDelete();
            $table->string('identification_type', 20);
            $table->string('person_id_number', 120)->nullable()->index();
            $table->string('full_name');
            $table->string('course_or_program')->nullable();
            $table->string('year_level', 40)->nullable();
            $table->string('section', 80)->nullable();
            $table->string('person_department')->nullable();
            $table->string('contact_number', 40)->nullable();
            $table->string('organization')->nullable();
            $table->string('person_to_visit')->nullable();
            $table->string('purpose', 500);
            $table->timestamp('entered_at')->index();
            $table->timestamp('exited_at')->nullable();
            $table->unsignedInteger('duration_minutes')->nullable();
            $table->string('status', 20)->default('inside');
            $table->timestamps();
            $table->index(['laboratory_id', 'status', 'entered_at'], 'lab_attendance_workspace_status_idx');
            $table->index(['laboratory_id', 'identification_type', 'entered_at'], 'lab_attendance_workspace_type_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('laboratory_attendances');
    }
};
