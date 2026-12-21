<?php

namespace Database\Seeders;

use App\Models\IntradayPreviousDayLevel;
use App\Models\IntradayTradingSession;
use App\Models\MarketHoliday;
use App\Models\MarketInstrument;
use App\Models\MarketUniverse;
use App\Models\ScanSetting;
use App\Models\Stock;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

/**
 * Documented minimal local MariaDB / SQLite test dataset seeder.
 * Seeds anonymized sample F&O stocks, verified Groww CASH instruments, market holidays,
 * safe scan settings (never real API credentials or passwords), and sample session levels.
 */
class LocalTestDatasetSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            ScanSettingSeeder::class,
        ]);

        // Ensure rate limits and strategy defaults are populated without touching real credentials
        ScanSetting::firstOrCreate(
            ['key' => 'intraday_strategy1_combined_formula'],
            ['value' => 'PENDING_CONFIRMATION', 'group' => 'intraday', 'description' => 'Strategy 1 combined formula']
        );
        ScanSetting::firstOrCreate(
            ['key' => 'max_data_age_minutes'],
            ['value' => '15', 'group' => 'market_direction', 'description' => 'Maximum allowed quote age in minutes']
        );

        $sampleSymbols = [
            'TESTEQ01' => 'Test Sample Equity 01',
            'TESTEQ02' => 'Test Sample Equity 02',
            'TESTEQ03' => 'Test Sample Equity 03',
            'TESTEQ04' => 'Test Sample Equity 04',
            'TESTEQ05' => 'Test Sample Equity 05',
        ];

        $tradingDate = '2026-12-21';
        $previousTradingDate = '2026-12-18';

        MarketHoliday::firstOrCreate(
            ['holiday_date' => '2026-12-25'],
            ['description' => 'Christmas Sample Holiday', 'is_trading_holiday' => true]
        );

        $session = IntradayTradingSession::updateOrCreate(
            ['trading_date' => $tradingDate],
            [
                'session_status' => IntradayTradingSession::STATUS_RUNNING,
                'market_direction' => 'BULLISH',
                'direction_mode' => 'SYNC_SCHEDULED_SCANS_LOCK_0930',
                'started_at' => Carbon::parse("{$tradingDate} 09:15:00", 'Asia/Kolkata'),
            ]
        );

        foreach ($sampleSymbols as $symbol => $companyName) {
            $stock = Stock::firstOrCreate(
                ['symbol' => $symbol],
                ['company_name' => $companyName, 'is_active' => true]
            );

            MarketInstrument::updateOrCreate(
                ['exchange' => 'NSE', 'segment' => 'CASH', 'trading_symbol' => $symbol],
                [
                    'groww_symbol' => "NSE-{$symbol}",
                    'instrument_type' => 'EQ',
                    'series' => 'EQ',
                    'is_active' => true,
                    'last_synced_at' => Carbon::now('Asia/Kolkata'),
                ]
            );

            MarketUniverse::updateOrCreate(
                ['universe_type' => 'FNO', 'symbol' => $symbol],
                [
                    'stock_id' => $stock->id,
                    'effective_date' => $tradingDate,
                    'source' => 'LOCAL_TEST_SEEDER',
                    'is_active' => true,
                ]
            );

            IntradayPreviousDayLevel::updateOrCreate(
                ['trading_date' => $tradingDate, 'symbol' => $symbol],
                [
                    'intraday_session_id' => $session->id,
                    'stock_id' => $stock->id,
                    'previous_trading_date' => $previousTradingDate,
                    'previous_high' => 1000.00,
                    'previous_low' => 980.00,
                    'source' => 'GROWW_HISTORICAL_1DAY',
                    'retrieved_at' => Carbon::parse("{$tradingDate} 09:15:10", 'Asia/Kolkata'),
                ]
            );
        }
    }
}
