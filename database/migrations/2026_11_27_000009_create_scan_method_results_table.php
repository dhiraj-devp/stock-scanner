<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scan_method_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_scan_id')->constrained('stock_scans')->cascadeOnDelete();
            $table->unsignedTinyInteger('method_number')->index(); // 1, 2, 3
            $table->string('status', 30)->default('COMPLETED')->index(); // 'COMPLETED', 'BLOCKED', 'EMPTY', 'DATA_INCOMPLETE'
            $table->integer('selected_count')->default(0);
            $table->integer('candidate_count')->default(0);
            $table->integer('rejection_count')->default(0);
            $table->text('explanation')->nullable();
            $table->timestamps();

            $table->unique(['stock_scan_id', 'method_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scan_method_results');
    }
};
