<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intraday_signals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('intraday_session_id')->constrained('intraday_trading_sessions')->cascadeOnDelete();
            $table->date('trading_date')->index();
            $table->foreignId('stock_id')->nullable()->constrained('stocks')->nullOnDelete();
            $table->string('symbol', 30)->index();
            $table->string('stock_name', 150);
            $table->string('strategy_code', 30)->index(); // STRATEGY_1, STRATEGY_2, STRATEGY_3
            $table->string('market_direction', 20)->index(); // BULLISH, BEARISH
            $table->timestamp('confirmation_candle_start_at')->index();
            $table->timestamp('confirmation_candle_end_at')->index();
            $table->decimal('confirmation_high', 14, 4);
            $table->decimal('confirmation_low', 14, 4);
            $table->unsignedBigInteger('confirmation_volume')->nullable();
            $table->unsignedBigInteger('previous_candle_volume')->nullable();
            $table->unsignedBigInteger('historical_min_volume')->nullable();
            $table->boolean('is_matched')->default(false)->index();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(
                ['trading_date', 'symbol', 'strategy_code', 'confirmation_candle_start_at'],
                'uniq_intraday_signal_occurrence'
            );
            $table->index(['trading_date', 'strategy_code']);
        });

        Schema::create('intraday_signal_matches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('intraday_signal_id')->constrained('intraday_signals')->cascadeOnDelete();
            $table->foreignId('snapshot_id')->constrained('intraday_selection_snapshots')->cascadeOnDelete();
            $table->foreignId('snapshot_item_id')->constrained('intraday_selection_snapshot_items')->cascadeOnDelete();
            $table->foreignId('stock_scan_id')->constrained('stock_scans')->cascadeOnDelete();
            $table->unsignedTinyInteger('method_number')->index(); // 1, 2, 3
            $table->string('symbol', 30)->index();
            $table->timestamps();

            $table->unique(['intraday_signal_id', 'method_number'], 'uniq_signal_method_match');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intraday_signal_matches');
        Schema::dropIfExists('intraday_signals');
    }
};
