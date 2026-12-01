<?php

use App\Support\AuditLogImmutability;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        AuditLogImmutability::install();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        AuditLogImmutability::uninstall();

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS prevent_audit_log_mutation()');
        }
    }
};
