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
        Schema::table('access_events', function (Blueprint $table): void {
            $table->foreignId('digital_id_id')->nullable()->after('gate_pass_id')->constrained('digital_ids')->nullOnDelete();
            $table->string('device_id', 100)->nullable()->after('actor_id');
            $table->uuid('scan_uuid')->nullable()->unique()->after('device_id');
            $table->boolean('offline_verified')->default(false)->after('scan_uuid');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('access_events', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('digital_id_id');
            $table->dropUnique(['scan_uuid']);
            $table->dropColumn(['device_id', 'scan_uuid', 'offline_verified']);
        });
    }
};
