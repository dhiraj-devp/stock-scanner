<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intraday_previous_day_levels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('intraday_session_id')->nullable()->constrained('intraday_trading_sessions')->cascadeOnDelete();
            $table->date('trading_date')->index();
            $table->foreignId('stock_id')->nullable()->constrained('stocks')->nullOnDelete();
            $table->string('symbol', 30)->index();
            $table->date('previous_trading_date')->nullable();
            $table->decimal('previous_high', 14, 4);
            $table->decimal('previous_low', 14, 4);
            $table->string('source', 50)->default('GROWW_HISTORICAL_1DAY');
            $table->timestamp('retrieved_at')->nullable();
            $table->timestamps();

            $table->unique(['trading_date', 'symbol'], 'uniq_prev_day_levels_date_symbol');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intraday_previous_day_levels');
    }
};
