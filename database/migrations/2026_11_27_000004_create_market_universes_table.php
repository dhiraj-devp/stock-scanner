<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_universes', function (Blueprint $table) {
            $table->id();
            $table->string('universe_type', 30)->index(); // 'NIFTY50', 'FNO'
            $table->foreignId('stock_id')->nullable()->constrained('stocks')->nullOnDelete();
            $table->string('symbol', 30)->index();
            $table->date('effective_date')->nullable();
            $table->string('source', 50)->nullable(); // 'NIFTY_INDICES_CSV', 'GROWW_INSTRUMENTS'
            $table->boolean('is_active')->default(true)->index();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['universe_type', 'symbol']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_universes');
    }
};
