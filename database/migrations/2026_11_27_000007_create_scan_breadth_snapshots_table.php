<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scan_breadth_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_scan_id')->constrained('stock_scans')->cascadeOnDelete();
            $table->string('universe_type', 30)->index(); // 'NIFTY50', 'FNO'
            $table->foreignId('stock_id')->nullable()->constrained('stocks')->nullOnDelete();
            $table->string('symbol', 30)->index();
            $table->decimal('last_price', 12, 2)->nullable();
            $table->decimal('day_change', 12, 2)->nullable();
            $table->decimal('change_percentage', 8, 4)->nullable();
            $table->string('direction', 20)->index(); // 'ADVANCE', 'DECLINE', 'UNCHANGED', 'INVALID'
            $table->timestamp('retrieved_at')->nullable();
            $table->timestamps();

            $table->index(['stock_scan_id', 'universe_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scan_breadth_snapshots');
    }
};
