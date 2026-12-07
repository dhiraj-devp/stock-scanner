<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_scans', function (Blueprint $table) {
            $table->string('execution_stage', 50)->default('STAGE_1_INITIALIZATION')->after('scan_status')->index();
            $table->integer('current_batch')->default(0)->after('execution_stage');
            $table->integer('total_batches')->default(0)->after('current_batch');
            $table->integer('processed_symbols_count')->default(0)->after('total_batches');
            $table->integer('total_symbols_count')->default(0)->after('processed_symbols_count');
            $table->json('stage_details')->nullable()->after('total_symbols_count');
            $table->integer('retry_count')->default(0)->after('stage_details');
            $table->timestamp('resumed_at')->nullable()->after('retry_count');
        });
    }

    public function down(): void
    {
        Schema::table('stock_scans', function (Blueprint $table) {
            $table->dropColumn([
                'execution_stage',
                'current_batch',
                'total_batches',
                'processed_symbols_count',
                'total_symbols_count',
                'stage_details',
                'retry_count',
                'resumed_at',
            ]);
        });
    }
};
