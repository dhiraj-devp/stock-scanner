<?php

use App\Models\ScanSetting;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $settings = [
            [
                'key' => 'intraday_strategy1_combined_formula',
                'value' => 'PENDING_CONFIRMATION',
                'group' => 'intraday',
                'description' => 'Strategy 1 combined 2.5% movement formula: PENDING_CONFIRMATION, NET_C1_OPEN_TO_C2_CLOSE, or SUM_OF_CANDLE_MOVES',
            ],
            [
                'key' => 'intraday_market_direction_mode',
                'value' => 'SYNC_SCHEDULED_SCANS_LOCK_0930',
                'group' => 'intraday',
                'description' => 'Intraday direction mode: SYNC_SCHEDULED_SCANS_LOCK_0930, FIXED_FIRST_SCAN_0920, or REFRESH_EVERY_5_MIN',
            ],
            [
                'key' => 'intraday_strategy1_max_combined_move_pct',
                'value' => '2.5',
                'group' => 'intraday',
                'description' => 'Strategy 1 maximum combined open-to-close percentage movement across first two candles',
            ],
            [
                'key' => 'intraday_strategy1_max_second_candle_move_pct',
                'value' => '1.0',
                'group' => 'intraday',
                'description' => 'Strategy 1 maximum second candle open-to-close percentage movement',
            ],
            [
                'key' => 'intraday_session_cutoff_time',
                'value' => '11:00',
                'group' => 'intraday',
                'description' => 'Intraday signal cutoff time in Asia/Kolkata',
            ],
        ];

        foreach ($settings as $item) {
            ScanSetting::firstOrCreate(
                ['key' => $item['key']],
                [
                    'value' => $item['value'],
                    'group' => $item['group'],
                    'description' => $item['description'],
                ]
            );
        }
    }

    public function down(): void
    {
        ScanSetting::whereIn('key', [
            'intraday_strategy1_combined_formula',
            'intraday_market_direction_mode',
            'intraday_strategy1_max_combined_move_pct',
            'intraday_strategy1_max_second_candle_move_pct',
            'intraday_session_cutoff_time',
        ])->delete();
    }
};
