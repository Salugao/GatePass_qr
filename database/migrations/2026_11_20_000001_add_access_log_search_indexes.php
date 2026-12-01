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
        Schema::table('users', function (Blueprint $table): void {
            $table->index('id_number');
        });

        Schema::table('visitor_registrations', function (Blueprint $table): void {
            $table->index('id_number');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('visitor_registrations', function (Blueprint $table): void {
            $table->dropIndex(['id_number']);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['id_number']);
        });
    }
};
