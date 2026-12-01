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
            $table->unsignedSmallInteger('party_size')->default(1);
            $table->boolean('blacklist_flagged')->default(false)->index();
            $table->foreignId('host_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('physical_id_failure_reason')->nullable();
            $table->index(['host_user_id', 'status', 'created_at'], 'visitor_registrations_host_status_created_index');
        });

        Schema::table('gate_passes', function (Blueprint $table): void {
            $table->string('pass_code', 16)->nullable()->unique();
            $table->unsignedSmallInteger('group_size')->default(1);
            $table->string('delivery_status')->default('pending')->index();
            $table->text('validity_reason')->nullable();
            $table->text('cancellation_reason')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('gate_passes', function (Blueprint $table): void {
            $table->dropUnique(['pass_code']);
            $table->dropIndex(['delivery_status']);
            $table->dropColumn([
                'pass_code',
                'group_size',
                'delivery_status',
                'validity_reason',
                'cancellation_reason',
            ]);
        });

        Schema::table('visitor_registrations', function (Blueprint $table): void {
            $table->dropIndex('visitor_registrations_host_status_created_index');
            $table->dropIndex(['blacklist_flagged']);
            $table->dropConstrainedForeignId('host_user_id');
            $table->dropColumn(['party_size', 'blacklist_flagged', 'physical_id_failure_reason']);
        });
    }
};
