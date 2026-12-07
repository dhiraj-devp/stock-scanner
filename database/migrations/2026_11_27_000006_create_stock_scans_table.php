<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_scans', function (Blueprint $table) {
            $table->id();
            $table->string('scan_reference', 64)->unique()->index();
            $table->date('scan_date')->index();
            $table->string('scan_type', 20)->default('manual')->index(); // 'manual', 'cron'
            $table->string('scan_status', 30)->default('pending')->index(); // 'pending', 'running', 'completed', 'failed', 'blocked'
            $table->string('market_direction', 20)->nullable()->index(); // 'BULLISH', 'BEARISH', 'NEUTRAL', 'INVALID'
            $table->integer('nifty_advances')->default(0);
            $table->integer('nifty_declines')->default(0);
            $table->integer('nifty_unchanged')->default(0);
            $table->decimal('nifty_advance_percentage', 8, 4)->default(0);
            $table->decimal('nifty_decline_percentage', 8, 4)->default(0);
            $table->string('nifty_direction', 20)->nullable();
            $table->string('nifty_condition_status', 20)->nullable();
            $table->integer('fno_advances')->default(0);
            $table->integer('fno_declines')->default(0);
            $table->integer('fno_unchanged')->default(0);
            $table->decimal('fno_advance_percentage', 8, 4)->default(0);
            $table->decimal('fno_decline_percentage', 8, 4)->default(0);
            $table->string('fno_direction', 20)->nullable();
            $table->string('fno_condition_status', 20)->nullable();
            $table->text('final_market_reason')->nullable();
            $table->decimal('data_coverage_percentage', 8, 4)->default(0);
            $table->string('provider_name', 50)->default('Groww');
            $table->timestamp('data_retrieved_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_scans');
    }
};
