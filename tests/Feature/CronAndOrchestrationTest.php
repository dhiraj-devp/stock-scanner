<?php

namespace Tests\Feature;

use App\Models\MarketUniverse;
use App\Models\ScanLock;
use App\Models\ScanSetting;
use App\Models\Stock;
use App\Models\StockScan;
use App\Services\StockScanner\StockScanOrchestrator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CronAndOrchestrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\SectorSeeder::class);
        $this->seed(\Database\Seeders\ScanSettingSeeder::class);
        $this->seed(\Database\Seeders\Nifty50Seeder::class);

        // Populate a small FNO universe for testing
        $fnoStocks = ['DLF', 'ITC', 'SBIN', 'HDFCBANK', 'RELIANCE', 'TCS', 'INFY'];
        foreach ($fnoStocks as $sym) {
            $st = Stock::where('symbol', $sym)->first();
            MarketUniverse::updateOrCreate(
                ['universe_type' => 'FNO', 'symbol' => $sym],
                ['stock_id' => $st ? $st->id : null, 'is_active' => true, 'source' => 'GROWW_INSTRUMENTS']
            );
        }
    }

    /**
     * Test 9: Concurrent scans: Only one execution allowed
     */
    public function test_case_9_concurrent_scans_prevented(): void
    {
        // Manually acquire lock
        $acquired = ScanLock::acquire('stock_scanner_scan', 'PRE_ACQUIRED_LOCK', 300);
        $this->assertTrue($acquired);

        $orchestrator = new StockScanOrchestrator();
        $scan = $orchestrator->execute('manual');

        $this->assertEquals('blocked', $scan->scan_status);
        $this->assertStringContainsString('Concurrent scan blocked', $scan->final_market_reason);

        // Release the pre-acquired lock
        ScanLock::release('stock_scanner_scan', 'PRE_ACQUIRED_LOCK');
    }

    /**
     * Test 10: Duplicate cron for same trading date prevented
     */
    public function test_case_10_duplicate_cron_prevented_for_same_date(): void
    {
        // Pin to a weekday (Wednesday) so the weekend check does not intercept
        Carbon::setTestNow(Carbon::parse('2026-11-25 09:30:00', 'Asia/Kolkata'));
        $today = Carbon::today('Asia/Kolkata')->toDateString();

        // Create an existing completed cron scan
        StockScan::create([
            'scan_reference' => 'SCAN-CRON-EXISTING',
            'scan_date' => $today,
            'scan_type' => 'cron',
            'scan_status' => 'completed',
            'market_direction' => 'BULLISH',
        ]);

        // Trigger cron endpoint
        config(['services.scanner.cron_token' => 'test_cron_secret']);

        $response = $this->postJson('/api/cron/stock-scanner', [], [
            'X-Cron-Token' => 'test_cron_secret',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'status' => 'SKIPPED',
            'scan_reference' => 'SCAN-CRON-EXISTING',
            'market_direction' => 'BULLISH',
            'scan_status' => 'completed',
        ]);
        $this->assertStringContainsString('Duplicate scheduled scan prevented', $response->json('message'));

        Carbon::setTestNow();
    }

    /**
     * Test Cron unauthorized with invalid token
     */
    public function test_cron_endpoint_unauthorized_with_invalid_token(): void
    {
        config(['services.scanner.cron_token' => 'valid_secret']);

        $response = $this->postJson('/api/cron/stock-scanner', [], [
            'X-Cron-Token' => 'wrong_token',
        ]);

        $response->assertStatus(401);
        $response->assertJson(['status' => 'UNAUTHORIZED']);
    }

    /**
     * Test complete Orchestrator execution in Bullish market
     */
    public function test_orchestrator_complete_execution_bullish(): void
    {
        $niftySymbols = MarketUniverse::where('universe_type', 'NIFTY50')->pluck('symbol')->all();
        $fnoSymbols = MarketUniverse::where('universe_type', 'FNO')->pluck('symbol')->all();

        // Create mock quotes where > 60% are advances
        $mockQuotes = [];
        foreach ($niftySymbols as $idx => $sym) {
            // 70% advances (> 0), 30% declines (< 0)
            $isAdv = ($idx % 10) < 7;
            $pChange = $isAdv ? 2.5 : -1.5;
            $mockQuotes[$sym] = ['data' => ['day_change_perc' => $pChange, 'last_price' => 500.0, 'day_change' => 10.0]];
        }

        foreach ($fnoSymbols as $idx => $sym) {
            $isAdv = ($idx % 10) < 7;
            $pChange = $isAdv ? 3.0 : -2.0;
            $mockQuotes[$sym] = ['data' => ['day_change_perc' => $pChange, 'last_price' => 750.0, 'day_change' => 15.0]];
        }

        $sectorQuotes = [
            'NIFTY REALTY' => ['data' => ['day_change_perc' => 3.5, 'last_price' => 1000.0]],
            'NIFTY FMCG' => ['data' => ['day_change_perc' => 2.8, 'last_price' => 2000.0]],
        ];

        $mockContractOi = [
            ['underlying_symbol' => 'DLF', 'oi_day_change' => 5000, 'previous_open_interest' => 50000, 'expiry_date' => Carbon::tomorrow()->toDateString()],
            ['underlying_symbol' => 'ITC', 'oi_day_change' => 3000, 'previous_open_interest' => 40000, 'expiry_date' => Carbon::tomorrow()->toDateString()],
        ];

        $orchestrator = new StockScanOrchestrator();
        $scan = $orchestrator->execute('manual', $mockQuotes, $sectorQuotes, $mockContractOi);

        $this->assertEquals('completed', $scan->scan_status);
        $this->assertEquals('BULLISH', $scan->market_direction);
        $this->assertTrue($scan->nifty_advance_percentage >= 60.0);
        $this->assertTrue($scan->fno_advance_percentage >= 60.0);

        // Method results must be completed
        $this->assertCount(3, $scan->methodResults);
        foreach ($scan->methodResults as $mRes) {
            $this->assertEquals('COMPLETED', $mRes->status);
        }

        // Candidates must be saved
        $this->assertTrue($scan->candidates()->count() > 0);
    }

    /**
     * Test global gate blocks stock selection when market is Neutral
     */
    public function test_global_gate_blocks_selection_when_neutral(): void
    {
        $niftySymbols = MarketUniverse::where('universe_type', 'NIFTY50')->pluck('symbol')->all();
        $fnoSymbols = MarketUniverse::where('universe_type', 'FNO')->pluck('symbol')->all();

        // 50% advances, 50% declines (Neutral)
        $mockQuotes = [];
        foreach ($niftySymbols as $idx => $sym) {
            $isAdv = ($idx % 2 === 0);
            $mockQuotes[$sym] = ['data' => ['day_change_perc' => $isAdv ? 1.0 : -1.0, 'last_price' => 500.0]];
        }
        foreach ($fnoSymbols as $idx => $sym) {
            $isAdv = ($idx % 2 === 0);
            $mockQuotes[$sym] = ['data' => ['day_change_perc' => $isAdv ? 1.0 : -1.0, 'last_price' => 500.0]];
        }

        $orchestrator = new StockScanOrchestrator();
        $scan = $orchestrator->execute('manual', $mockQuotes, [], []);

        $this->assertEquals('completed', $scan->scan_status);
        $this->assertEquals('NEUTRAL', $scan->market_direction);

        // Methods must be BLOCKED
        $this->assertCount(3, $scan->methodResults);
        foreach ($scan->methodResults as $mRes) {
            $this->assertEquals('BLOCKED', $mRes->status);
        }

        // Candidates must NOT be populated
        $this->assertEquals(0, $scan->candidates()->count());
    }
}
