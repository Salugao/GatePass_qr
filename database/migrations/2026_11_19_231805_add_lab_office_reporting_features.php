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
        Schema::table('laboratories', function (Blueprint $table): void {
            $table->unsignedSmallInteger('capacity')->nullable();
            $table->json('safety_checklist')->nullable();
        });

        Schema::table('offices', function (Blueprint $table): void {
            $table->boolean('is_confidential')->default(false);
            $table->json('restricted_roles')->nullable();
        });

        Schema::table('lab_access_logs', function (Blueprint $table): void {
            $table->string('direction')->nullable();
            $table->index(['laboratory_id', 'member_id', 'id']);
        });

        Schema::table('office_access_logs', function (Blueprint $table): void {
            $table->foreignId('member_id')->nullable()->change();
            $table->foreignId('visitor_registration_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('gate_pass_id')->nullable()->constrained()->nullOnDelete();
            $table->string('direction')->nullable();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->json('dashboard_widget_order')->nullable();
        });

        Schema::table('access_events', function (Blueprint $table): void {
            $table->index(['zone', 'result', 'scanned_at']);
            $table->index(['zone', 'location', 'scanned_at']);
        });

        Schema::create('lab_class_schedules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('member_id')->constrained()->cascadeOnDelete();
            $table->foreignId('laboratory_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('day_of_week');
            $table->time('starts_at');
            $table->time('ends_at');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['member_id', 'laboratory_id', 'day_of_week', 'is_active'], 'lab_schedule_member_day_active_idx');
        });

        Schema::create('report_exports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('report_type');
            $table->string('format');
            $table->json('filters');
            $table->string('status')->default('queued');
            $table->string('file_path')->nullable();
            $table->text('failure_reason')->nullable();
            $table->unsignedBigInteger('row_count')->default(0);
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'status', 'created_at']);
            $table->index(['status', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('office_access_logs')->whereNull('member_id')->exists()) {
            throw new RuntimeException('Cannot make office_access_logs.member_id required while visitor access logs exist.');
        }

        Schema::dropIfExists('report_exports');
        Schema::dropIfExists('lab_class_schedules');

        Schema::table('access_events', function (Blueprint $table): void {
            $table->dropIndex(['zone', 'result', 'scanned_at']);
            $table->dropIndex(['zone', 'location', 'scanned_at']);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('dashboard_widget_order');
        });

        Schema::table('office_access_logs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('visitor_registration_id');
            $table->dropConstrainedForeignId('gate_pass_id');
            $table->dropColumn('direction');
            $table->foreignId('member_id')->nullable(false)->change();
        });

        Schema::table('lab_access_logs', function (Blueprint $table): void {
            $table->dropIndex(['laboratory_id', 'member_id', 'id']);
            $table->dropColumn('direction');
        });

        Schema::table('offices', function (Blueprint $table): void {
            $table->dropColumn(['is_confidential', 'restricted_roles']);
        });

        Schema::table('laboratories', function (Blueprint $table): void {
            $table->dropColumn(['capacity', 'safety_checklist']);
        });
    }
};
