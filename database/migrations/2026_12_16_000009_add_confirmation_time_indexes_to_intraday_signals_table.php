<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intraday_signals', function (Blueprint $table) {
            $table->index(['trading_date', 'confirmation_candle_start_at'], 'idx_signals_date_start');
            $table->index(['trading_date', 'confirmation_candle_end_at'], 'idx_signals_date_end');
        });
    }

    public function down(): void
    {
        Schema::table('intraday_signals', function (Blueprint $table) {
            $table->dropIndex('idx_signals_date_start');
            $table->dropIndex('idx_signals_date_end');
        });
    }
};
