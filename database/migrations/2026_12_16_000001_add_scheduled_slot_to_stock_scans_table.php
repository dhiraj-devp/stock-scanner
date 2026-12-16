<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_scans', function (Blueprint $table) {
            $table->string('scheduled_slot', 10)->nullable()->after('scan_type')->index();
            $table->timestamp('scheduled_at')->nullable()->after('scheduled_slot');

            $table->index(['scan_date', 'scan_type', 'scheduled_slot'], 'idx_stock_scans_date_type_slot');
        });
    }

    public function down(): void
    {
        Schema::table('stock_scans', function (Blueprint $table) {
            $table->dropIndex('idx_stock_scans_date_type_slot');
            $table->dropColumn(['scheduled_slot', 'scheduled_at']);
        });
    }
};
