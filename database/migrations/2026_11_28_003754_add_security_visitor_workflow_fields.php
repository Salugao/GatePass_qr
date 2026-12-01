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
        Schema::table('visitor_registrations', function (Blueprint $table): void {
            $table->string('gate_status')->default('pending')->index();
            $table->string('office_status')->default('pending')->index();
            $table->timestamp('office_arrived_at')->nullable();
            $table->timestamp('office_completed_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('visitor_registrations', function (Blueprint $table): void {
            $table->dropIndex(['gate_status']);
            $table->dropIndex(['office_status']);
            $table->dropColumn(['gate_status', 'office_status', 'office_arrived_at', 'office_completed_at']);
        });
    }
};
