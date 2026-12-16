<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intraday_trading_sessions', function (Blueprint $table) {
            $table->id();
            $table->date('trading_date')->unique();
            $table->string('session_status', 30)->default('WAITING')->index(); // WAITING, RUNNING, COMPLETED, FAILED, SKIPPED
            $table->string('market_direction', 20)->nullable()->index(); // BULLISH, BEARISH, NEUTRAL, INVALID
            $table->string('direction_mode', 50)->default('SYNC_SCHEDULED_SCANS_LOCK_0930');
            $table->foreignId('direction_source_scan_id')->nullable()->constrained('stock_scans')->nullOnDelete();
            $table->string('candle_collection_status', 30)->default('WAITING');
            $table->string('latest_candle_status', 50)->nullable();
            $table->timestamp('last_processed_candle_at')->nullable();
            $table->string('strategy_1_status', 40)->default('WAITING');
            $table->string('strategy_2_status', 40)->default('WAITING');
            $table->string('strategy_3_status', 40)->default('WAITING');
            $table->string('matching_status', 40)->default('WAITING');
            $table->text('status_reason')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finalized_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intraday_trading_sessions');
    }
};
