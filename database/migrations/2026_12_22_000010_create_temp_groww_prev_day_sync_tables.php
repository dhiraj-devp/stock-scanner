<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('temp_groww_prev_day_sync_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid('run_uuid')->unique();
            $table->string('trigger_source', 24);
            $table->foreignId('triggered_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('trading_date')->index();
            $table->date('previous_trading_date')->nullable();
            $table->string('status', 24)->default('QUEUED')->index();
            $table->string('batch_id', 64)->nullable()->index();
            $table->unsignedInteger('total_symbols')->default(0);
            $table->unsignedInteger('success_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->unsignedInteger('pending_count')->default(0);
            $table->unsignedInteger('committed_count')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('temp_groww_prev_day_sync_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sync_run_id')
                ->constrained('temp_groww_prev_day_sync_runs')
                ->cascadeOnDelete();
            $table->date('trading_date')->index();
            $table->foreignId('stock_id')->nullable()->constrained('stocks')->nullOnDelete();
            $table->string('symbol', 30)->index();
            $table->date('previous_trading_date')->nullable();
            $table->decimal('previous_open', 14, 4)->nullable();
            $table->decimal('previous_high', 14, 4)->nullable();
            $table->decimal('previous_low', 14, 4)->nullable();
            $table->decimal('previous_close', 14, 4)->nullable();
            $table->unsignedBigInteger('previous_volume')->nullable();
            $table->string('source', 50)->nullable();
            $table->string('status', 20)->default('PENDING')->index();
            $table->text('error_reason')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('retrieved_at')->nullable();
            $table->timestamps();

            $table->unique(['sync_run_id', 'symbol'], 'uniq_temp_groww_sync_run_symbol');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('temp_groww_prev_day_sync_items');
        Schema::dropIfExists('temp_groww_prev_day_sync_runs');
    }
};
