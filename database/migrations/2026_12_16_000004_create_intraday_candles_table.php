<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intraday_candles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('intraday_session_id')->nullable()->constrained('intraday_trading_sessions')->cascadeOnDelete();
            $table->date('trading_date')->index();
            $table->foreignId('stock_id')->nullable()->constrained('stocks')->nullOnDelete();
            $table->string('symbol', 30)->index();
            $table->string('stock_name', 150)->nullable();
            $table->timestamp('candle_start_at')->index();
            $table->timestamp('candle_end_at')->index();
            $table->unsignedSmallInteger('interval_minutes')->default(5);
            $table->decimal('open', 14, 4);
            $table->decimal('high', 14, 4);
            $table->decimal('low', 14, 4);
            $table->decimal('close', 14, 4);
            $table->unsignedBigInteger('volume');
            $table->boolean('is_complete')->default(true)->index();
            $table->string('source', 50)->default('GROWW_HISTORICAL_5MIN');
            $table->timestamps();

            $table->unique(['trading_date', 'symbol', 'candle_start_at'], 'uniq_intraday_candle_date_symbol_start');
            $table->index(['trading_date', 'candle_start_at'], 'idx_intraday_candles_date_start');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intraday_candles');
    }
};
