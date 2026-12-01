<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

it('creates the tables required for campus access workflows', function () {
    expect(Schema::hasColumns('users', ['role', 'id_number', 'is_active']))->toBeTrue()
        ->and(Schema::hasColumns('users', ['status', 'failed_attempts', 'locked_until', 'must_change_password', 'last_login_at']))->toBeTrue()
        ->and(Schema::hasColumns('members', ['type', 'institutional_id', 'name', 'department', 'photo_url', 'enrollment_status']))->toBeTrue()
        ->and(Schema::hasTable('digital_ids'))->toBeTrue()
        ->and(Schema::hasColumns('digital_ids', ['member_id', 'secret_encrypted', 'key_version']))->toBeTrue()
        ->and(Schema::hasTable('visitor_registrations'))->toBeTrue()
        ->and(Schema::hasColumns('visitor_registrations', ['visitor_id', 'destination_office_id', 'decision_reason']))->toBeTrue()
        ->and(Schema::hasTable('gate_passes'))->toBeTrue()
        ->and(Schema::hasColumns('gate_passes', ['usage', 'allowed_gate_id']))->toBeTrue()
        ->and(Schema::hasColumns('gate_transactions', ['subject_type', 'subject_id', 'direction', 'gate_id', 'at', 'flags']))->toBeTrue()
        ->and(Schema::hasTable('visitors'))->toBeTrue()
        ->and(Schema::hasTable('lab_access_logs'))->toBeTrue()
        ->and(Schema::hasTable('office_access_logs'))->toBeTrue()
        ->and(Schema::hasTable('blacklists'))->toBeTrue()
        ->and(Schema::hasTable('gates'))->toBeTrue()
        ->and(Schema::hasTable('laboratories'))->toBeTrue()
        ->and(Schema::hasTable('offices'))->toBeTrue()
        ->and(Schema::hasTable('lab_permits'))->toBeTrue()
        ->and(Schema::hasTable('access_events'))->toBeTrue()
        ->and(Schema::hasTable('audit_logs'))->toBeTrue()
        ->and(Schema::hasTable('backup_records'))->toBeTrue();
});
