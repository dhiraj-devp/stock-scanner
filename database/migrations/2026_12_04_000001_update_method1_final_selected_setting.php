<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Allow Method 1 to select all eligible stocks from the Top 5 OI-ranked candidates
     * instead of capping selections at 2.
     */
    public function up(): void
    {
        DB::table('scan_settings')
            ->where('key', 'method_1_final_selected')
            ->where('value', '2')
            ->update([
                'value' => '5',
                'description' => 'Maximum final selected stocks for Method 1 (default: all eligible from Top 5)',
                'updated_at' => now(),
            ]);
    }

    /**
     * Reverse the migration.
     */
    public function down(): void
    {
        DB::table('scan_settings')
            ->where('key', 'method_1_final_selected')
            ->where('value', '5')
            ->update([
                'value' => '2',
                'description' => 'Maximum final selected stocks for Method 1',
                'updated_at' => now(),
            ]);
    }
};
