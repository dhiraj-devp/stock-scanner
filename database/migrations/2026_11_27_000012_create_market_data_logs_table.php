<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_data_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_scan_id')->nullable()->constrained('stock_scans')->nullOnDelete();
            $table->string('endpoint', 255);
            $table->string('request_method', 10)->default('GET');
            $table->integer('status_code')->nullable();
            $table->integer('duration_ms')->nullable();
            $table->integer('symbols_requested')->default(1);
            $table->boolean('is_success')->default(true);
            $table->text('error_message')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['endpoint', 'status_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_data_logs');
    }
};
