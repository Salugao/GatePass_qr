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
        Schema::table('gate_transactions', function (Blueprint $table): void {
            $table->uuid('scan_uuid')->nullable()->unique();
        });

        Schema::create('occupancy_states', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedInteger('current_count')->default(0);
            $table->timestamp('last_reset_at')->nullable();
            $table->timestamps();
        });

        DB::table('occupancy_states')->insert([
            'id' => 1,
            'current_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::create('occupancy_presences', function (Blueprint $table): void {
            $table->id();
            $table->string('subject_type');
            $table->unsignedBigInteger('subject_id');
            $table->string('direction');
            $table->foreignId('gate_id')->constrained()->restrictOnDelete();
            $table->foreignId('last_transaction_id')->constrained('gate_transactions')->restrictOnDelete();
            $table->timestamp('last_at')->index();
            $table->timestamps();
            $table->unique(['subject_type', 'subject_id']);
            $table->index(['direction', 'last_at']);
        });

        Schema::create('occupancy_closures', function (Blueprint $table): void {
            $table->id();
            $table->date('campus_date')->unique();
            $table->timestamp('checked_at');
            $table->timestamp('reset_at')->nullable();
            $table->unsignedInteger('pending_count')->default(0);
            $table->json('occupants')->nullable();
            $table->timestamps();
        });

        Schema::create('gate_alerts', function (Blueprint $table): void {
            $table->id();
            $table->string('type')->index();
            $table->string('priority')->default('normal');
            $table->text('message');
            $table->json('metadata')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['resolved_at', 'created_at']);
        });

        Schema::create('scanner_terminals', function (Blueprint $table): void {
            $table->id();
            $table->uuid('device_id')->unique();
            $table->foreignId('actor_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('gate_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('last_seen_at')->index();
            $table->unsignedSmallInteger('pending_scan_count')->default(0);
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
            $table->index(['pending_scan_count', 'last_seen_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('scanner_terminals');
        Schema::dropIfExists('gate_alerts');
        Schema::dropIfExists('occupancy_closures');
        Schema::dropIfExists('occupancy_presences');
        Schema::dropIfExists('occupancy_states');

        Schema::table('gate_transactions', function (Blueprint $table): void {
            $table->dropUnique(['scan_uuid']);
            $table->dropColumn('scan_uuid');
        });
    }
};
