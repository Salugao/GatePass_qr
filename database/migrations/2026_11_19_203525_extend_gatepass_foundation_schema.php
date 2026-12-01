<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('status')->default('active')->index();
            $table->unsignedSmallInteger('failed_attempts')->default(0);
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('last_login_at')->nullable();
        });
        DB::table('users')
            ->where('is_active', false)
            ->update(['status' => 'disabled']);

        Schema::create('members', function (Blueprint $table) {
            $table->id();
            $table->string('type')->index();
            $table->string('institutional_id')->unique();
            $table->string('name');
            $table->string('department')->nullable()->index();
            $table->text('photo_url')->nullable();
            $table->string('enrollment_status')->default('active')->index();
            $table->timestamps();
            $table->index(['type', 'enrollment_status']);
        });

        Schema::table('digital_ids', function (Blueprint $table) {
            $table->foreignId('member_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->text('secret_encrypted')->nullable();
            $table->unsignedSmallInteger('key_version')->default(1);
            $table->foreignId('user_id')->nullable()->change();
        });

        Schema::create('gates', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('location')->nullable();
            $table->string('status')->default('active')->index();
            $table->timestamps();
        });

        Schema::create('laboratories', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('building')->nullable();
            $table->string('room')->nullable();
            $table->string('status')->default('active')->index();
            $table->timestamps();
        });

        Schema::create('offices', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('building')->nullable();
            $table->string('room')->nullable();
            $table->string('status')->default('active')->index();
            $table->timestamps();
        });

        Schema::create('visitors', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('contact_number', 40)->nullable();
            $table->string('id_type')->nullable();
            $table->string('id_number')->nullable();
            $table->timestamps();
            $table->index(['id_type', 'id_number']);
        });

        Schema::table('visitor_registrations', function (Blueprint $table) {
            $table->foreignId('visitor_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('destination_office_id')->nullable()->constrained('offices')->nullOnDelete();
            $table->text('decision_reason')->nullable();
        });

        Schema::table('gate_passes', function (Blueprint $table) {
            $table->string('usage')->default('single');
            $table->foreignId('allowed_gate_id')->nullable()->constrained('gates')->nullOnDelete();
        });

        Schema::create('gate_transactions', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type');
            $table->unsignedBigInteger('subject_id');
            $table->string('direction');
            $table->foreignId('gate_id')->constrained()->restrictOnDelete();
            $table->timestamp('at')->index();
            $table->json('flags')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['subject_type', 'subject_id', 'at']);
            $table->index(['gate_id', 'at']);
        });

        Schema::create('lab_access_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained()->restrictOnDelete();
            $table->foreignId('laboratory_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('accessed_at')->index();
            $table->string('result');
            $table->json('flags')->nullable();
            $table->timestamps();
            $table->index(['laboratory_id', 'accessed_at']);
            $table->index(['member_id', 'accessed_at']);
        });

        Schema::create('office_access_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained()->restrictOnDelete();
            $table->foreignId('office_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('accessed_at')->index();
            $table->string('result');
            $table->json('flags')->nullable();
            $table->timestamps();
            $table->index(['office_id', 'accessed_at']);
            $table->index(['member_id', 'accessed_at']);
        });

        Schema::create('blacklists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('visitor_id')->nullable()->constrained()->nullOnDelete();
            $table->text('reason');
            $table->boolean('is_active')->default(true);
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['member_id', 'is_active']);
            $table->index(['visitor_id', 'is_active']);
        });

        Schema::create('lab_permits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained()->cascadeOnDelete();
            $table->foreignId('laboratory_id')->constrained()->cascadeOnDelete();
            $table->string('status')->default('pending')->index();
            $table->timestamp('valid_from')->nullable();
            $table->timestamp('valid_until')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('decision_reason')->nullable();
            $table->timestamps();
            $table->index(['member_id', 'laboratory_id', 'status']);
        });

        Schema::create('backup_records', function (Blueprint $table) {
            $table->id();
            $table->string('type');
            $table->text('file');
            $table->string('checksum', 128);
            $table->string('schema_version');
            $table->string('status')->index();
            $table->timestamp('at')->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['type', 'at']);
        });
    }

    public function down(): void
    {
        if (DB::table('digital_ids')->whereNull('user_id')->exists()) {
            throw new RuntimeException('Cannot restore digital_ids.user_id as required while member-owned digital IDs have no user.');
        }

        Schema::dropIfExists('backup_records');
        Schema::dropIfExists('lab_permits');
        Schema::dropIfExists('blacklists');
        Schema::dropIfExists('office_access_logs');
        Schema::dropIfExists('lab_access_logs');
        Schema::dropIfExists('gate_transactions');

        Schema::table('gate_passes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('allowed_gate_id');
            $table->dropColumn('usage');
        });

        Schema::table('visitor_registrations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('destination_office_id');
            $table->dropConstrainedForeignId('visitor_id');
            $table->dropColumn('decision_reason');
        });

        Schema::dropIfExists('visitors');
        Schema::dropIfExists('offices');
        Schema::dropIfExists('laboratories');
        Schema::dropIfExists('gates');

        Schema::table('digital_ids', function (Blueprint $table) {
            $table->dropConstrainedForeignId('member_id');
            $table->dropColumn(['secret_encrypted', 'key_version']);
            $table->foreignId('user_id')->nullable(false)->change();
        });

        Schema::dropIfExists('members');

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropColumn(['status', 'failed_attempts', 'locked_until', 'last_login_at']);
        });
    }
};
