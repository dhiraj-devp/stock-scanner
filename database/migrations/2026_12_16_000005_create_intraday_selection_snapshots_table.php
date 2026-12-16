<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intraday_selection_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('intraday_session_id')->nullable()->constrained('intraday_trading_sessions')->cascadeOnDelete();
            $table->date('trading_date')->unique();
            $table->foreignId('stock_scan_id')->constrained('stock_scans')->cascadeOnDelete();
            $table->string('scheduled_slot', 10)->default('09:30');
            $table->string('market_direction', 20)->nullable();
            $table->boolean('is_immutable')->default(true);
            $table->timestamp('locked_at');
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('intraday_selection_snapshot_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('snapshot_id')->constrained('intraday_selection_snapshots')->cascadeOnDelete();
            $table->foreignId('stock_id')->nullable()->constrained('stocks')->nullOnDelete();
            $table->string('symbol', 30)->index();
            $table->string('company_name', 150)->nullable();
            $table->unsignedTinyInteger('method_number')->index(); // 1, 2, 3
            $table->foreignId('sector_id')->nullable()->constrained('sectors')->nullOnDelete();
            $table->string('sector_name', 100)->nullable();
            $table->integer('ranking')->default(0);
            $table->decimal('price_change_percentage', 8, 4)->nullable();
            $table->decimal('oi_change_percentage', 8, 4)->nullable();
            $table->timestamps();

            $table->unique(['snapshot_id', 'symbol', 'method_number'], 'uniq_snapshot_symbol_method');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intraday_selection_snapshot_items');
        Schema::dropIfExists('intraday_selection_snapshots');
    }
};
