<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scanner_execution_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('scan_id')->nullable()->index();
            $table->string('execution_stage', 50)->default('INITIALIZATION')->index();
            $table->string('log_level', 20)->default('INFO')->index();
            $table->string('log_category', 50)->default('SYSTEM')->index();
            $table->text('message');
            $table->string('endpoint', 255)->nullable();
            $table->string('http_method', 10)->nullable();
            $table->json('request_parameters')->nullable();
            $table->json('request_payload')->nullable();
            $table->integer('response_status')->nullable();
            $table->longText('response_payload')->nullable();
            $table->json('processing_summary')->nullable();
            $table->integer('duration_ms')->nullable();
            $table->string('symbol', 50)->nullable()->index();
            $table->integer('batch_number')->nullable();
            $table->string('exception_class', 255)->nullable();
            $table->text('exception_message')->nullable();
            $table->mediumText('stack_trace')->nullable();
            $table->timestamps();

            $table->index('created_at');
            $table->foreign('scan_id')->references('id')->on('stock_scans')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scanner_execution_logs');
    }
};
