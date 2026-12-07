<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('sectors', function (Blueprint $table) {
            $table->string('provider_exchange', 20)->default('NSE')->after('provider_index_symbol');
            $table->string('provider_segment', 20)->default('CASH')->after('provider_exchange');
            $table->string('provider_exchange_token', 50)->nullable()->after('provider_segment');
            $table->string('mapping_status', 30)->default('PENDING')->after('provider_exchange_token');
            $table->timestamp('last_verification_at')->nullable()->after('mapping_status');
            $table->timestamp('last_successful_quote_at')->nullable()->after('last_verification_at');
            $table->decimal('last_quote_price', 14, 2)->nullable()->after('last_successful_quote_at');
            $table->decimal('last_quote_change_perc', 8, 4)->nullable()->after('last_quote_price');
            $table->text('last_error')->nullable()->after('last_quote_change_perc');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sectors', function (Blueprint $table) {
            $table->dropColumn([
                'provider_exchange',
                'provider_segment',
                'provider_exchange_token',
                'mapping_status',
                'last_verification_at',
                'last_successful_quote_at',
                'last_quote_price',
                'last_quote_change_perc',
                'last_error',
            ]);
        });
    }
};
