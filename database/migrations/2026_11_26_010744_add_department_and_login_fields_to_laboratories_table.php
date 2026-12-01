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
        Schema::table('laboratories', function (Blueprint $table) {
            $table->foreignId('department_id')->nullable()->after('id')->constrained()->restrictOnDelete();
            $table->string('password_hash')->nullable();
            $table->boolean('must_change_password')->default(true);
            $table->index(['department_id', 'status'], 'laboratory_department_status_idx');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('laboratory_id')->nullable()->after('role')->constrained()->nullOnDelete()->unique();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('laboratories', function (Blueprint $table) {
            $table->dropIndex('laboratory_department_status_idx');
            $table->dropConstrainedForeignId('department_id');
            $table->dropColumn(['password_hash', 'must_change_password']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['laboratory_id']);
            $table->dropConstrainedForeignId('laboratory_id');
        });
    }
};
