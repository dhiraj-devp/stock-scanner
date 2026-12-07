<?php

namespace Database\Seeders;

use App\Models\ScanSetting;
use Illuminate\Database\Seeder;

class ScanSettingSeeder extends Seeder
{
    public function run(): void
    {
        $settings = [
            // A. Market Direction Gate
            ['key' => 'advance_threshold_percentage', 'value' => '60', 'group' => 'market_direction', 'description' => 'Advance threshold percentage for bullish signal'],
            ['key' => 'decline_threshold_percentage', 'value' => '60', 'group' => 'market_direction', 'description' => 'Decline threshold percentage for bearish signal'],
            ['key' => 'exclude_unchanged', 'value' => '1', 'group' => 'market_direction', 'description' => 'Exclude unchanged stocks from ratio denominator'],
            ['key' => 'unchanged_tolerance_percentage', 'value' => '0', 'group' => 'market_direction', 'description' => 'Tolerance percentage around zero considered unchanged'],
            ['key' => 'both_universes_must_agree', 'value' => '1', 'group' => 'market_direction', 'description' => 'Both Nifty 50 and F&O must agree for valid market direction'],
            ['key' => 'min_data_coverage_percentage', 'value' => '100', 'group' => 'market_direction', 'description' => 'Minimum market data coverage percentage required to proceed'],
            ['key' => 'max_data_age_minutes', 'value' => '15', 'group' => 'market_direction', 'description' => 'Maximum allowed data age in minutes'],
            ['key' => 'max_collection_duration_seconds', 'value' => '60', 'group' => 'market_direction', 'description' => 'Maximum duration allowed for market data collection'],
            ['key' => 'api_request_timeout_seconds', 'value' => '10', 'group' => 'market_direction', 'description' => 'HTTP timeout for API requests in seconds'],
            ['key' => 'api_retry_count', 'value' => '2', 'group' => 'market_direction', 'description' => 'Maximum retries on transient errors'],

            // B. Method 1 - OI Spurts
            ['key' => 'method_1_enabled', 'value' => '1', 'group' => 'method_1', 'description' => 'Enable Method 1 (OI Spurts)'],
            ['key' => 'method_1_initial_candidates', 'value' => '5', 'group' => 'method_1', 'description' => 'Number of initial top OI candidates before filter'],
            ['key' => 'method_1_final_selected', 'value' => '5', 'group' => 'method_1', 'description' => 'Maximum final selected stocks for Method 1 (default: all eligible from Top 5)'],
            ['key' => 'method_1_max_price_movement', 'value' => '5.0', 'group' => 'method_1', 'description' => 'Maximum absolute daily price movement percentage'],
            ['key' => 'method_1_oi_categories', 'value' => 'all', 'group' => 'method_1', 'description' => 'Derivative categories included (Futures, Calls, Puts)'],
            ['key' => 'method_1_universe', 'value' => '13_sectors', 'group' => 'method_1', 'description' => 'Stock universe for OI spurts: 13 sectors'],
            ['key' => 'method_1_replace_rejected', 'value' => '0', 'group' => 'method_1', 'description' => 'Do not replace rejected top candidates with rank 6+'],

            // C. Method 2 - F&O Gainers and Losers
            ['key' => 'method_2_enabled', 'value' => '1', 'group' => 'method_2', 'description' => 'Enable Method 2 (F&O Gainers and Losers)'],
            ['key' => 'method_2_final_selected', 'value' => '5', 'group' => 'method_2', 'description' => 'Final stock selection count for Method 2'],
            ['key' => 'method_2_max_price_movement', 'value' => '5.0', 'group' => 'method_2', 'description' => 'Maximum absolute daily price movement percentage'],
            ['key' => 'method_2_universe', 'value' => 'all_fno', 'group' => 'method_2', 'description' => 'Universe for Method 2: all eligible F&O underlying stocks'],

            // D. Method 3 - Sector Heatmap
            ['key' => 'method_3_enabled', 'value' => '1', 'group' => 'method_3', 'description' => 'Enable Method 3 (Sector Heatmap)'],
            ['key' => 'method_3_sectors_to_select', 'value' => '2', 'group' => 'method_3', 'description' => 'Number of top performing sectors to select'],
            ['key' => 'method_3_stocks_per_sector', 'value' => '5', 'group' => 'method_3', 'description' => 'Maximum stocks to select per chosen sector'],
            ['key' => 'method_3_max_price_movement', 'value' => '5.0', 'group' => 'method_3', 'description' => 'Maximum absolute daily price movement percentage'],

            // E. Common Stocks
            ['key' => 'common_stocks_min_overlap', 'value' => '2', 'group' => 'common_stocks', 'description' => 'Minimum methods overlap for common stocks (any 2)'],
            ['key' => 'common_stocks_all_overlap', 'value' => '3', 'group' => 'common_stocks', 'description' => 'All methods overlap (all 3)'],
            ['key' => 'common_stocks_deduplicate', 'value' => '1', 'group' => 'common_stocks', 'description' => 'Deduplicate symbols across multi-sector hits'],

            // F. Schedule
            ['key' => 'schedule_auto_scan_enabled', 'value' => '1', 'group' => 'schedule', 'description' => 'Enable automatic scheduled scan'],
            ['key' => 'schedule_time', 'value' => '09:30', 'group' => 'schedule', 'description' => 'Scan time in IST'],
            ['key' => 'schedule_timezone', 'value' => 'Asia/Kolkata', 'group' => 'schedule', 'description' => 'Scheduler timezone'],
            ['key' => 'schedule_trading_days', 'value' => 'Monday,Tuesday,Wednesday,Thursday,Friday', 'group' => 'schedule', 'description' => 'Permitted trading weekdays'],
            ['key' => 'manual_scan_enabled', 'value' => '1', 'group' => 'schedule', 'description' => 'Allow administrator manual scans'],

            // G. Market Data / Groww
            ['key' => 'groww_access_token', 'value' => null, 'group' => 'market_data', 'description' => 'Encrypted Groww API access token'],
            ['key' => 'groww_api_rate_limit_per_sec', 'value' => '10', 'group' => 'market_data', 'description' => 'Groww rate limit per second'],
            ['key' => 'groww_api_rate_limit_per_min', 'value' => '300', 'group' => 'market_data', 'description' => 'Groww rate limit per minute'],
            ['key' => 'groww_last_connection_status', 'value' => 'DISCONNECTED', 'group' => 'market_data', 'description' => 'Connection status: CONNECTED, DISCONNECTED, AUTH_REQUIRED, ERROR'],
            ['key' => 'groww_last_successful_connection', 'value' => null, 'group' => 'market_data', 'description' => 'Timestamp of last successful Groww API call'],
            ['key' => 'groww_last_token_update', 'value' => null, 'group' => 'market_data', 'description' => 'Timestamp of last token update'],
            ['key' => 'groww_last_api_error', 'value' => null, 'group' => 'market_data', 'description' => 'Last reported API error message'],
            ['key' => 'groww_last_master_sync', 'value' => null, 'group' => 'market_data', 'description' => 'Timestamp of last instrument master CSV sync'],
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
}
