<?php

namespace Tests\Feature;

use App\Models\IntradaySelectionSnapshot;
use App\Models\IntradaySelectionSnapshotItem;
use App\Models\IntradaySignal;
use App\Models\IntradaySignalMatch;
use App\Models\IntradayTradingSession;
use App\Models\Stock;
use App\Models\StockScan;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IntradayDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_intraday_dashboard_requires_admin_and_displays_matched_and_other_sections_with_filters(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $date = '2026-12-16';

        $this->get('/intraday')->assertRedirect('/login');

        $scan = StockScan::create([
            'scan_reference' => 'SCAN-0930-UI',
            'scan_date' => $date,
            'scan_type' => 'cron',
            'scheduled_slot' => '09:30',
            'scan_status' => 'completed',
            'market_direction' => 'BULLISH',
        ]);

        $session = IntradayTradingSession::create([
            'trading_date' => $date,
            'session_status' => 'RUNNING',
            'market_direction' => 'BULLISH',
            'strategy_1_status' => 'COMPLETED',
            'strategy_2_status' => 'RUNNING',
            'strategy_3_status' => 'RUNNING',
            'candle_collection_status' => 'COMPLETED',
            'latest_candle_status' => 'Collected through 09:45 IST',
        ]);

        $dlf = Stock::create(['symbol' => 'DLF', 'company_name' => 'DLF Limited']);
        $tcs = Stock::create(['symbol' => 'TCS', 'company_name' => 'TCS Limited']);

        $snapshot = IntradaySelectionSnapshot::create([
            'intraday_session_id' => $session->id,
            'trading_date' => $date,
            'stock_scan_id' => $scan->id,
            'scheduled_slot' => '09:30',
            'market_direction' => 'BULLISH',
            'is_immutable' => true,
            'locked_at' => Carbon::parse("{$date} 09:30:05", 'Asia/Kolkata'),
        ]);

        $item1 = IntradaySelectionSnapshotItem::create([
            'snapshot_id' => $snapshot->id,
            'stock_id' => $dlf->id,
            'symbol' => 'DLF',
            'company_name' => 'DLF Limited',
            'method_number' => 1,
        ]);
        $item3 = IntradaySelectionSnapshotItem::create([
            'snapshot_id' => $snapshot->id,
            'stock_id' => $dlf->id,
            'symbol' => 'DLF',
            'company_name' => 'DLF Limited',
            'method_number' => 3,
        ]);

        $matchedSig = IntradaySignal::create([
            'intraday_session_id' => $session->id,
            'trading_date' => $date,
            'stock_id' => $dlf->id,
            'symbol' => 'DLF',
            'stock_name' => 'DLF Limited',
            'strategy_code' => IntradaySignal::STRATEGY_2,
            'market_direction' => 'BULLISH',
            'confirmation_candle_start_at' => Carbon::parse("{$date} 09:35:00", 'Asia/Kolkata'),
            'confirmation_candle_end_at' => Carbon::parse("{$date} 09:40:00", 'Asia/Kolkata'),
            'confirmation_high' => 812.50,
            'confirmation_low' => 804.00,
            'confirmation_volume' => 4500,
            'is_matched' => true,
        ]);

        IntradaySignalMatch::create([
            'intraday_signal_id' => $matchedSig->id,
            'snapshot_id' => $snapshot->id,
            'snapshot_item_id' => $item1->id,
            'stock_scan_id' => $scan->id,
            'method_number' => 1,
            'symbol' => 'DLF',
        ]);
        IntradaySignalMatch::create([
            'intraday_signal_id' => $matchedSig->id,
            'snapshot_id' => $snapshot->id,
            'snapshot_item_id' => $item3->id,
            'stock_scan_id' => $scan->id,
            'method_number' => 3,
            'symbol' => 'DLF',
        ]);

        IntradaySignal::create([
            'intraday_session_id' => $session->id,
            'trading_date' => $date,
            'stock_id' => $tcs->id,
            'symbol' => 'TCS',
            'stock_name' => 'TCS Limited',
            'strategy_code' => IntradaySignal::STRATEGY_3,
            'market_direction' => 'BULLISH',
            'confirmation_candle_start_at' => Carbon::parse("{$date} 09:40:00", 'Asia/Kolkata'),
            'confirmation_candle_end_at' => Carbon::parse("{$date} 09:45:00", 'Asia/Kolkata'),
            'confirmation_high' => 3910.00,
            'confirmation_low' => 3890.00,
            'confirmation_volume' => 1900,
            'is_matched' => false,
        ]);

        $response = $this->actingAs($admin)->get("/intraday?date={$date}");
        $response->assertOk();
        $response->assertSee('A. Matched Stocks');
        $response->assertSee('B. Other Qualifying Stocks');
        $response->assertSee('DLF Limited');
        $response->assertSee('Method 1 (OI Spurts)');
        $response->assertSee('Method 3 (Sector Heatmap)');
        $response->assertSee('TCS Limited');

        // Filter by method=3 should keep DLF in matched and exclude TCS
        $filtered = $this->actingAs($admin)->get("/intraday?date={$date}&method=3");
        $filtered->assertOk();
        $filtered->assertSee('DLF Limited');
        $filtered->assertDontSee('TCS Limited');

        // Filter by confirmation_time in IST (09:35) under Asia/Kolkata app timezone
        config(['app.timezone' => 'Asia/Kolkata']);
        $timeFiltered = $this->actingAs($admin)->get("/intraday?date={$date}&confirmation_time=09:35");
        $timeFiltered->assertOk();
        $timeFiltered->assertSee('DLF Limited');
        $timeFiltered->assertDontSee('TCS Limited');

        // JSON status endpoint
        $jsonResp = $this->actingAs($admin)->getJson("/intraday/status?date={$date}");
        $jsonResp->assertOk();
        $jsonResp->assertJson([
            'success' => true,
            'counts' => [
                'qualifying_stocks' => 2,
                'matched_stocks' => 1,
            ],
        ]);
    }

    public function test_confirmation_time_sql_filter_matches_start_and_end_time_and_dropdown_order(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $date = '2026-12-16';

        $session = IntradayTradingSession::create([
            'trading_date' => $date,
            'session_status' => 'RUNNING',
            'market_direction' => 'BULLISH',
        ]);

        $dlf = Stock::create(['symbol' => 'DLF', 'company_name' => 'DLF Limited']);
        $tcs = Stock::create(['symbol' => 'TCS', 'company_name' => 'TCS Limited']);
        $itc = Stock::create(['symbol' => 'ITC', 'company_name' => 'ITC Limited']);

        // DLF: 09:35 - 09:40 IST (BEARISH)
        IntradaySignal::create([
            'intraday_session_id' => $session->id,
            'trading_date' => $date,
            'stock_id' => $dlf->id,
            'symbol' => 'DLF',
            'stock_name' => 'DLF Limited',
            'strategy_code' => IntradaySignal::STRATEGY_2,
            'market_direction' => 'BEARISH',
            'confirmation_candle_start_at' => Carbon::parse("{$date} 09:35:00", 'Asia/Kolkata'),
            'confirmation_candle_end_at' => Carbon::parse("{$date} 09:40:00", 'Asia/Kolkata'),
            'confirmation_high' => 812.50,
            'confirmation_low' => 804.00,
            'confirmation_volume' => 4500,
            'is_matched' => false,
        ]);

        // TCS & ITC share 09:40 - 09:45 IST (BULLISH) to test distinct dropdown deduplication + ascending order
        IntradaySignal::create([
            'intraday_session_id' => $session->id,
            'trading_date' => $date,
            'stock_id' => $tcs->id,
            'symbol' => 'TCS',
            'stock_name' => 'TCS Limited',
            'strategy_code' => IntradaySignal::STRATEGY_3,
            'market_direction' => 'BULLISH',
            'confirmation_candle_start_at' => Carbon::parse("{$date} 09:40:00", 'Asia/Kolkata'),
            'confirmation_candle_end_at' => Carbon::parse("{$date} 09:45:00", 'Asia/Kolkata'),
            'confirmation_high' => 3910.00,
            'confirmation_low' => 3890.00,
            'confirmation_volume' => 1900,
            'is_matched' => false,
        ]);
        IntradaySignal::create([
            'intraday_session_id' => $session->id,
            'trading_date' => $date,
            'stock_id' => $itc->id,
            'symbol' => 'ITC',
            'stock_name' => 'ITC Limited',
            'strategy_code' => IntradaySignal::STRATEGY_2,
            'market_direction' => 'BULLISH',
            'confirmation_candle_start_at' => Carbon::parse("{$date} 09:40:00", 'Asia/Kolkata'),
            'confirmation_candle_end_at' => Carbon::parse("{$date} 09:45:00", 'Asia/Kolkata'),
            'confirmation_high' => 455.00,
            'confirmation_low' => 451.00,
            'confirmation_volume' => 3100,
            'is_matched' => false,
        ]);

        // 1. Dropdown values are distinct, in IST, and ordered ascending
        $baseResp = $this->actingAs($admin)->get("/intraday?date={$date}");
        $baseResp->assertOk();
        $baseResp->assertViewHas('confirmationTimes', function ($times) {
            return $times->all() === ['09:35', '09:40'];
        });

        // 2. Filtering 09:35 matches candle_start_at (DLF only)
        $r0935 = $this->actingAs($admin)->get("/intraday?date={$date}&confirmation_time=09:35");
        $r0935->assertOk()->assertSee('DLF Limited')->assertDontSee('TCS Limited')->assertDontSee('ITC Limited');

        // 3. Filtering 09:40 matches DLF (end_at=09:40) AND TCS/ITC (start_at=09:40)
        $r0940 = $this->actingAs($admin)->get("/intraday?date={$date}&confirmation_time=09:40");
        $r0940->assertOk()->assertSee('DLF Limited')->assertSee('TCS Limited')->assertSee('ITC Limited');

        // 4. Filtering 09:45 matches candle_end_at (TCS & ITC only)
        $r0945 = $this->actingAs($admin)->get("/intraday?date={$date}&confirmation_time=09:45");
        $r0945->assertOk()->assertDontSee('DLF Limited')->assertSee('TCS Limited')->assertSee('ITC Limited');

        // 5. Strategy & Direction filters
        $this->actingAs($admin)->get("/intraday?date={$date}&strategy=STRATEGY_3")
            ->assertOk()->assertSee('TCS Limited')->assertDontSee('DLF Limited')->assertDontSee('ITC Limited');
        $this->actingAs($admin)->get("/intraday?date={$date}&direction=BEARISH")
            ->assertOk()->assertSee('DLF Limited')->assertDontSee('TCS Limited')->assertDontSee('ITC Limited');
    }

    public function test_invalid_date_input_returns_controlled_validation_response(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $webResp = $this->actingAs($admin)->from('/intraday')->get('/intraday?date=not-a-valid-date');
        $webResp->assertRedirect('/intraday');
        $webResp->assertSessionHasErrors('date');

        $jsonResp = $this->actingAs($admin)->getJson('/intraday/status?date=2026-99-99');
        $jsonResp->assertStatus(422);
        $jsonResp->assertJsonValidationErrors('date');
    }
}
