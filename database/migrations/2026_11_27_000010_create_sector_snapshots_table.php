<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sector_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_scan_id')->constrained('stock_scans')->cascadeOnDelete();
            $table->foreignId('sector_id')->constrained('sectors')->cascadeOnDelete();
            $table->string('index_symbol', 100);
            $table->decimal('last_price', 12, 2)->nullable();
            $table->decimal('day_change', 12, 2)->nullable();
            $table->decimal('change_percentage', 8, 4)->nullable();
            $table->integer('ranking')->nullable();
            $table->boolean('is_selected')->default(false)->index();
            $table->timestamp('retrieved_at')->nullable();
            $table->timestamps();

            $table->index(['stock_scan_id', 'is_selected']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sector_snapshots');
    }
};
