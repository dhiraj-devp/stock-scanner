<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_instruments', function (Blueprint $table) {
            $table->id();
            $table->string('exchange', 10)->default('NSE')->index();
            $table->string('segment', 20)->index(); // 'CASH', 'FNO'
            $table->string('trading_symbol', 100)->index();
            $table->string('groww_symbol', 100)->nullable()->index();
            $table->string('instrument_type', 30)->nullable()->index(); // 'EQUITY', 'FUTIDX', 'FUTSTK', 'OPTIDX', 'OPTSTK', 'CE', 'PE'
            $table->string('series', 10)->nullable();
            $table->string('underlying_symbol', 50)->nullable()->index();
            $table->date('expiry_date')->nullable()->index();
            $table->decimal('strike_price', 12, 2)->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->index(['exchange', 'segment', 'underlying_symbol']);
            $table->index(['exchange', 'segment', 'trading_symbol']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_instruments');
    }
};
