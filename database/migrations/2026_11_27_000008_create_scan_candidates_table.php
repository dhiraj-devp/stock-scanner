<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scan_candidates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_scan_id')->constrained('stock_scans')->cascadeOnDelete();
            $table->unsignedTinyInteger('method_number')->index(); // 1, 2, 3
            $table->foreignId('stock_id')->constrained('stocks')->cascadeOnDelete();
            $table->foreignId('sector_id')->nullable()->constrained('sectors')->nullOnDelete();
            $table->integer('ranking')->default(0);
            $table->decimal('price_change_percentage', 8, 4)->nullable();
            $table->decimal('oi_change_percentage', 8, 4)->nullable();
            $table->string('eligibility_status', 30)->default('ELIGIBLE')->index(); // 'ELIGIBLE', 'REJECTED'
            $table->string('rejection_reason')->nullable();
            $table->boolean('selected')->default(false)->index();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['stock_scan_id', 'method_number']);
            $table->index(['stock_scan_id', 'selected']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scan_candidates');
    }
};
