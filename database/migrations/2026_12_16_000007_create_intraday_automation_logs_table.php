<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intraday_automation_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('intraday_session_id')->nullable()->constrained('intraday_trading_sessions')->nullOnDelete();
            $table->foreignId('stock_scan_id')->nullable()->constrained('stock_scans')->nullOnDelete();
            $table->date('trading_date')->index();
            $table->string('job_type', 60)->index();
            $table->string('scheduled_slot', 20)->nullable()->index();
            $table->timestamp('scheduled_time')->nullable();
            $table->timestamp('actual_start_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('status', 30)->default('PENDING')->index(); // PENDING, RUNNING, COMPLETED, FAILED, SKIPPED, RETRYING
            $table->unsignedSmallInteger('retry_count')->default(0);
            $table->text('error_message')->nullable();
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->index(['trading_date', 'job_type', 'scheduled_slot'], 'idx_automation_date_job_slot');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intraday_automation_logs');
    }
};
