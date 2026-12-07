<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cron_execution_logs', function (Blueprint $table) {
            $table->id();
            $table->date('execution_date')->index();
            $table->timestamp('trigger_time')->index();
            $table->string('status', 30)->index(); // 'SUCCESS', 'SKIPPED', 'FAILED'
            $table->string('skip_reason')->nullable();
            $table->foreignId('stock_scan_id')->nullable()->constrained('stock_scans')->nullOnDelete();
            $table->json('response_payload')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cron_execution_logs');
    }
};
