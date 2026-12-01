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
        Schema::create('digital_id_token_uses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('digital_id_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('time_step');
            $table->string('device_id', 100);
            $table->timestamp('used_at');
            $table->unique(['digital_id_id', 'time_step']);
            $table->index('used_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('digital_id_token_uses');
    }
};
