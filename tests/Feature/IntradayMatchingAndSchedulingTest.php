<?php

namespace Tests\Feature;

use App\Jobs\Intraday\FinalizeIntradaySessionJob;
use App\Jobs\Intraday\InitializeIntradaySessionJob;
use App\Jobs\Intraday\ProcessIntradayCandlesAndStrategiesJob;
use App\Jobs\Intraday\RunScheduledStockScanJob;
use App\Models\IntradayCandle;
use App\Models\IntradayPreviousDayLevel;
use App\Models\IntradaySelectionSnapshot;
use App\Models\IntradaySelectionSnapshotItem;
use App\Models\IntradaySignal;
use App\Models\IntradaySignalMatch;
use App\Models\IntradayTradingSession;
use App\Models\MarketHoliday;
use App\Models\MarketInstrument;
use App\Models\MarketUniverse;
use App\Models\ScanCandidate;
use App\Models\ScanLock;
use App\Models\ScanSetting;
use App\Models\Stock;
use App\Models\StockScan;
use App\Services\Intraday\IntradayMarketDataProvider;
use App\Services\Intraday\IntradaySessionFinalizer;
use App\Services\Intraday\IntradaySessionManager;
use App\Services\Intraday\IntradaySignalProcessor;
use App\Services\Intraday\IntradayStockMatchingService;
use App\Services\StockScanner\StockScanOrchestrator;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IntradayMatchingAndSchedulingTest extends TestCase
{
    use RefreshDatabase;

    protected string $tradingDate = '2026-12-16'; // Wednesday

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\SectorSeeder::class);
        $this->seed(\Database\Seeders\ScanSettingSeeder::class);
        $this->seed(\Database\Seeders\Nifty50Seeder::class);

        foreach (['DLF', 'ITC', 'SBIN', 'HDFCBANK', 'RELIANCE', 'TCS', 'INFY'] as $sym) {
            $st = Stock::where('symbol', $sym)->first();
            MarketUniverse::updateOrCreate(
                ['universe_type' => 'FNO', 'symbol' => $sym],
                ['stock_id' => $st?->id, 'is_active' => true, 'source' => 'GROWW_INSTRUMENTS']
            );
            MarketInstrument::updateOrCreate(
                ['exchange' => 'NSE', 'segment' => 'CASH', 'trading_symbol' => $sym],
                ['groww_symbol' => "NSE-{$sym}", 'instrument_type' => 'EQ', 'is_active' => true]
            );
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function buildBullishMockInputs(): array
    {
        $niftySymbols = MarketUniverse::where('universe_type', 'NIFTY50')->pluck('symbol')->all();
        $fnoSymbols = MarketUniverse::where('universe_type', 'FNO')->pluck('symbol')->all();

        $mockQuotes = [];
        foreach ($niftySymbols as $idx => $sym) {
            $isAdv = ($idx % 10) < 7;
            $mockQuotes[$sym] = ['data' => ['day_change_perc' => $isAdv ? 2.1 : -1.2, 'last_price' => 500.0, 'day_change' => 10.0]];
        }
        foreach ($fnoSymbols as $idx => $sym) {
            $isAdv = ($idx % 10) < 7;
            $mockQuotes[$sym] = ['data' => ['day_change_perc' => $isAdv ? 2.4 : -1.1, 'last_price' => 750.0, 'day_change' => 12.0]];
        }

        $sectorQuotes = [
            'NIFTY REALTY' => ['data' => ['day_change_perc' => 3.5, 'last_price' => 1000.0]],
            'NIFTY FMCG' => ['data' => ['day_change_perc' => 2.8, 'last_price' => 2000.0]],
        ];

        $mockContractOi = [
            ['underlying_symbol' => 'DLF', 'oi_day_change' => 5000, 'previous_open_interest' => 50000, 'expiry_date' => Carbon::tomorrow()->toDateString()],
            ['underlying_symbol' => 'ITC', 'oi_day_change' => 3000, 'previous_open_interest' => 40000, 'expiry_date' => Carbon::tomorrow()->toDateString()],
        ];

        return [$mockQuotes, $sectorQuotes, $mockContractOi];
    }

    public function test_three_daily_scheduled_scans_0920_0925_0930_and_immutable_snapshot(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:20:00", 'Asia/Kolkata'));
        [$mockQuotes, $sectorQuotes, $mockContractOi] = $this->buildBullishMockInputs();

        // Mock Groww 1day historical request BEFORE resolving services (GrowwMarketDataProvider reads token in constructor)
        ScanSetting::setEncrypted('groww_access_token', 'test_token');
        ScanSetting::set('groww_last_token_update', Carbon::now('Asia/Kolkata')->toDateTimeString());
        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => [['2026-12-15T00:00:00', 980, 1000, 975, 995, 100000]]],
            ], 200),
        ]);

        $manager = app(IntradaySessionManager::class);
        $orchestrator = new StockScanOrchestrator();

        // Initialize session & previous-day levels explicitly under initialization ownership
        $manager->initializeSession($this->tradingDate);

        // Run 1: 09:20
        $r1 = $manager->runScheduledStockSelection('09:20', $this->tradingDate, $orchestrator, $mockQuotes, $sectorQuotes, $mockContractOi);
        $this->assertEquals('COMPLETED', $r1['status']);
        $this->assertNull($r1['snapshot']);

        // Run 2: 09:25
        $r2 = $manager->runScheduledStockSelection('09:25', $this->tradingDate, $orchestrator, $mockQuotes, $sectorQuotes, $mockContractOi);
        $this->assertEquals('COMPLETED', $r2['status']);
        $this->assertNull($r2['snapshot']);

        // Run 3: 09:30 -> creates immutable snapshot
        $r3 = $manager->runScheduledStockSelection('09:30', $this->tradingDate, $orchestrator, $mockQuotes, $sectorQuotes, $mockContractOi);
        $this->assertEquals('COMPLETED', $r3['status']);
        $this->assertNotNull($r3['snapshot']);

        // Three distinct StockScan records preserved
        $scans = StockScan::whereDate('scan_date', $this->tradingDate)->where('scan_type', 'cron')->get();
        $this->assertCount(3, $scans);
        $this->assertEquals(['09:20', '09:25', '09:30'], $scans->pluck('scheduled_slot')->sort()->values()->all());

        // Duplicate 09:30 call does NOT create a 4th scan or overwrite snapshot
        $r3Dup = $manager->runScheduledStockSelection('09:30', $this->tradingDate, $orchestrator, $mockQuotes, $sectorQuotes, $mockContractOi);
        $this->assertEquals('ALREADY_COMPLETED', $r3Dup['status']);
        $this->assertCount(3, StockScan::whereDate('scan_date', $this->tradingDate)->where('scan_type', 'cron')->get());

        // Even if another StockScan exists later, ensureImmutableFinalSnapshot keeps original 09:30 snapshot immutable
        $anotherScan = StockScan::create([
            'scan_reference' => 'SCAN-LATER-MANUAL',
            'scan_date' => $this->tradingDate,
            'scan_type' => 'manual',
            'scan_status' => 'completed',
            'market_direction' => 'BEARISH',
        ]);
        $lockedSnap = $manager->ensureImmutableFinalSnapshot($this->tradingDate, $anotherScan);
        $this->assertEquals($r3['stock_scan']->id, $lockedSnap->stock_scan_id);

        Carbon::setTestNow();
    }

    public function test_matching_engine_preserves_multiple_methods_and_multiple_strategies_and_separates_other_qualifying(): void
    {
        $session = IntradayTradingSession::create([
            'trading_date' => $this->tradingDate,
            'session_status' => 'RUNNING',
            'market_direction' => 'BULLISH',
        ]);

        $scan0930 = StockScan::create([
            'scan_reference' => 'SCAN-0930',
            'scan_date' => $this->tradingDate,
            'scan_type' => 'cron',
            'scheduled_slot' => '09:30',
            'scan_status' => 'completed',
            'market_direction' => 'BULLISH',
        ]);

        $dlf = Stock::where('symbol', 'DLF')->first();
        $itc = Stock::where('symbol', 'ITC')->first();
        $sbin = Stock::where('symbol', 'SBIN')->first();
        $tcs = Stock::where('symbol', 'TCS')->first();

        $snapshot = IntradaySelectionSnapshot::create([
            'intraday_session_id' => $session->id,
            'trading_date' => $this->tradingDate,
            'stock_scan_id' => $scan0930->id,
            'scheduled_slot' => '09:30',
            'market_direction' => 'BULLISH',
            'is_immutable' => true,
            'locked_at' => Carbon::parse("{$this->tradingDate} 09:30:05", 'Asia/Kolkata'),
        ]);

        // DLF in Method 1 & Method 3; ITC in Method 2; SBIN in Method 1 (method-only, no intraday signal)
        IntradaySelectionSnapshotItem::create(['snapshot_id' => $snapshot->id, 'stock_id' => $dlf->id, 'symbol' => 'DLF', 'company_name' => 'DLF', 'method_number' => 1]);
        IntradaySelectionSnapshotItem::create(['snapshot_id' => $snapshot->id, 'stock_id' => $dlf->id, 'symbol' => 'DLF', 'company_name' => 'DLF', 'method_number' => 3]);
        IntradaySelectionSnapshotItem::create(['snapshot_id' => $snapshot->id, 'stock_id' => $itc->id, 'symbol' => 'ITC', 'company_name' => 'ITC', 'method_number' => 2]);
        IntradaySelectionSnapshotItem::create(['snapshot_id' => $snapshot->id, 'stock_id' => $sbin->id, 'symbol' => 'SBIN', 'company_name' => 'SBIN', 'method_number' => 1]);

        // DLF qualifies in Strategy 1 & Strategy 2; ITC qualifies in Strategy 3; TCS qualifies in Strategy 2 only (unmatched)
        $sDlf1 = IntradaySignal::create([
            'intraday_session_id' => $session->id,
            'trading_date' => $this->tradingDate,
            'stock_id' => $dlf->id,
            'symbol' => 'DLF',
            'stock_name' => 'DLF Limited',
            'strategy_code' => IntradaySignal::STRATEGY_1,
            'market_direction' => 'BULLISH',
            'confirmation_candle_start_at' => Carbon::parse("{$this->tradingDate} 09:20:00", 'Asia/Kolkata'),
            'confirmation_candle_end_at' => Carbon::parse("{$this->tradingDate} 09:25:00", 'Asia/Kolkata'),
            'confirmation_high' => 810,
            'confirmation_low' => 802,
            'confirmation_volume' => 12000,
        ]);
        $sDlf2 = IntradaySignal::create([
            'intraday_session_id' => $session->id,
            'trading_date' => $this->tradingDate,
            'stock_id' => $dlf->id,
            'symbol' => 'DLF',
            'stock_name' => 'DLF Limited',
            'strategy_code' => IntradaySignal::STRATEGY_2,
            'market_direction' => 'BULLISH',
            'confirmation_candle_start_at' => Carbon::parse("{$this->tradingDate} 09:40:00", 'Asia/Kolkata'),
            'confirmation_candle_end_at' => Carbon::parse("{$this->tradingDate} 09:45:00", 'Asia/Kolkata'),
            'confirmation_high' => 815,
            'confirmation_low' => 808,
            'confirmation_volume' => 4500,
        ]);
        $sItc3 = IntradaySignal::create([
            'intraday_session_id' => $session->id,
            'trading_date' => $this->tradingDate,
            'stock_id' => $itc->id,
            'symbol' => 'ITC',
            'stock_name' => 'ITC Limited',
            'strategy_code' => IntradaySignal::STRATEGY_3,
            'market_direction' => 'BULLISH',
            'confirmation_candle_start_at' => Carbon::parse("{$this->tradingDate} 09:50:00", 'Asia/Kolkata'),
            'confirmation_candle_end_at' => Carbon::parse("{$this->tradingDate} 09:55:00", 'Asia/Kolkata'),
            'confirmation_high' => 455,
            'confirmation_low' => 450,
            'confirmation_volume' => 2100,
        ]);
        $sTcs2 = IntradaySignal::create([
            'intraday_session_id' => $session->id,
            'trading_date' => $this->tradingDate,
            'stock_id' => $tcs->id,
            'symbol' => 'TCS',
            'stock_name' => 'TCS Limited',
            'strategy_code' => IntradaySignal::STRATEGY_2,
            'market_direction' => 'BULLISH',
            'confirmation_candle_start_at' => Carbon::parse("{$this->tradingDate} 09:35:00", 'Asia/Kolkata'),
            'confirmation_candle_end_at' => Carbon::parse("{$this->tradingDate} 09:40:00", 'Asia/Kolkata'),
            'confirmation_high' => 3900,
            'confirmation_low' => 3880,
            'confirmation_volume' => 3100,
        ]);

        $matcher = new IntradayStockMatchingService();
        $res = $matcher->matchSession($session);

        $this->assertEquals('COMPLETED', $res['status']);
        $this->assertEquals(3, $res['matched_signals']); // DLF S1, DLF S2, ITC S3

        $this->assertEquals([1, 3], $sDlf1->fresh()->matches->pluck('method_number')->sort()->values()->all());
        $this->assertEquals([1, 3], $sDlf2->fresh()->matches->pluck('method_number')->sort()->values()->all());
        $this->assertEquals([2], $sItc3->fresh()->matches->pluck('method_number')->all());
        $this->assertFalse($sTcs2->fresh()->is_matched);
        $this->assertEquals(0, IntradaySignalMatch::where('symbol', 'SBIN')->count());
    }

    public function test_groww_historical_5min_and_1day_endpoint_rejects_incomplete_candles(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 08:00:00", 'Asia/Kolkata'));

        try {
            ScanSetting::setEncrypted('groww_access_token', 'test_token');
            ScanSetting::set('groww_last_token_update', Carbon::parse("{$this->tradingDate} 07:00:00", 'Asia/Kolkata')->toDateTimeString());

            Http::fake([
                'api.groww.in/v1/historical/candles*candle_interval=1day*' => Http::response([
                    'status' => 'SUCCESS',
                    'payload' => [
                        'candles' => [
                            ['2026-12-15T00:00:00', 980, 1000, 975, 995, 100000],
                        ],
                    ],
                ], 200),
                'api.groww.in/v1/historical/candles*candle_interval=5minute*' => Http::response([
                    'status' => 'SUCCESS',
                    'payload' => [
                        'candles' => [
                            ['2026-12-16T09:15:00', 1001, 1010, 1000.5, 1008, 5000],
                            // 09:20 candle ends at 09:25, which is > asOf (09:23) -> incomplete, MUST be skipped!
                            ['2026-12-16T09:20:00', 1008, 1012, 1007, 1011, 1200],
                        ],
                    ],
                ], 200),
            ]);

            $manager = app(IntradaySessionManager::class);
            $session = $manager->initializeSession($this->tradingDate);
            $this->assertEquals(1000.0, IntradayPreviousDayLevel::where('symbol', 'RELIANCE')->first()->previous_high);

            $processor = app(IntradaySignalProcessor::class);
            $res = $processor->processCycle($session, Carbon::parse("{$this->tradingDate} 09:23:00", 'Asia/Kolkata'));

            $this->assertEquals(1, IntradayCandle::where('symbol', 'RELIANCE')->count());
            $this->assertGreaterThanOrEqual(1, $res['candles']['skipped_incomplete']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_holiday_and_weekend_skip_scheduled_runs_and_sessions(): void
    {
        $holidayDate = '2026-12-25'; // Friday Christmas
        MarketHoliday::updateOrCreate(['holiday_date' => $holidayDate], ['description' => 'Christmas', 'is_trading_holiday' => true]);

        $manager = app(IntradaySessionManager::class);
        $session = $manager->initializeSession($holidayDate);
        $this->assertEquals('SKIPPED', $session->session_status);

        $scanRes = $manager->runScheduledStockSelection('09:20', $holidayDate);
        $this->assertEquals('SKIPPED', $scanRes['status']);
        $this->assertEquals(0, StockScan::whereDate('scan_date', $holidayDate)->count());
    }

    public function test_lock_contention_raises_timeout_for_queue_retry_instead_of_silently_skipping(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:25:00", 'Asia/Kolkata'));
        ScanLock::acquire('stock_scanner_scan', 'RUNNING_0920_SCAN', 600);

        $manager = app(IntradaySessionManager::class);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Timed out waiting for active ScanLock');

        try {
            $manager->runScheduledStockSelection('09:25', $this->tradingDate, null, null, null, null, 0);
        } finally {
            ScanLock::release('stock_scanner_scan', 'RUNNING_0920_SCAN');
            Carbon::setTestNow();
        }
    }

    public function test_scheduler_registers_exact_three_stock_selection_slots_and_1100_cutoff(): void
    {
        $schedule = app(Schedule::class);
        $events = collect($schedule->events())->map(fn ($e) => [
            'description' => $e->description,
            'expression' => $e->expression,
            'timezone' => $e->timezone,
        ]);

        $stockSelectionEvents = $events->filter(fn ($e) => str_starts_with((string) $e['description'], 'stock-selection-scan-'));
        $this->assertCount(3, $stockSelectionEvents);
        $this->assertEquals(
            ['stock-selection-scan-0920', 'stock-selection-scan-0925', 'stock-selection-scan-0930'],
            $stockSelectionEvents->pluck('description')->sort()->values()->all()
        );
        $this->assertTrue($events->contains(fn ($e) => $e['description'] === 'intraday-finalize-session-1100'));
        $this->assertTrue($events->contains(fn ($e) => $e['description'] === 'intraday-init-session-0915'));

        // Verify serialized WithoutOverlapping middleware on RunScheduledStockScanJob
        $job = new RunScheduledStockScanJob('09:25', $this->tradingDate);
        $this->assertEquals('stock-selection', $job->queue);
        $this->assertNotEmpty(array_filter($job->middleware(), fn ($m) => $m instanceof WithoutOverlapping));
    }

    public function test_session_finalizer_stops_at_1100_cutoff_and_recovery_preserves_completed_runs(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 11:05:00", 'Asia/Kolkata'));
        $session = IntradayTradingSession::create([
            'trading_date' => $this->tradingDate,
            'session_status' => 'RUNNING',
            'market_direction' => 'BULLISH',
        ]);

        foreach (['DLF', 'ITC', 'SBIN', 'HDFCBANK', 'RELIANCE', 'TCS', 'INFY'] as $sym) {
            $st = Stock::where('symbol', $sym)->first();
            IntradayPreviousDayLevel::create([
                'intraday_session_id' => $session->id,
                'trading_date' => $this->tradingDate,
                'stock_id' => $st?->id,
                'symbol' => $sym,
                'previous_trading_date' => '2026-12-15',
                'previous_high' => 1000.0,
                'previous_low' => 980.0,
            ]);
        }

        // Candle at 11:00-11:05 MUST NOT be processed by finalizer
        $injectedCandles = [
            'RELIANCE' => [
                ['2026-12-16T09:15:00', 1001, 1012, 1000.5, 1010, 9000],
                ['2026-12-16T09:20:00', 1010, 1011, 1004, 1005, 7000],
                ['2026-12-16T09:25:00', 1005, 1015, 1004, 1014, 8000],
                ['2026-12-16T11:00:00', 1014, 1015, 1009, 1010, 100], // post-11:00 cutoff -> ignored!
            ],
        ];

        $finalizer = app(IntradaySessionFinalizer::class);
        $res = $finalizer->finalize($session, $injectedCandles);

        $this->assertEquals('COMPLETED', $res['status']);
        $this->assertEquals('COMPLETED', $session->fresh()->session_status);
        $this->assertEquals(0, IntradayCandle::where('symbol', 'RELIANCE')->where('candle_start_at', '>=', Carbon::parse("{$this->tradingDate} 11:00:00", 'Asia/Kolkata')->timezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i:s'))->count());

        Carbon::setTestNow();
    }

    public function test_intraday_recover_command_preserves_completed_slots_and_creates_missing_snapshot(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 11:10:00", 'Asia/Kolkata'));
        ScanSetting::setEncrypted('groww_access_token', 'test_token');
        ScanSetting::set('groww_last_token_update', Carbon::parse("{$this->tradingDate} 07:00:00", 'Asia/Kolkata')->toDateTimeString());
        Http::fake([
            'api.groww.in/v1/historical/candles*candle_interval=1day*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => [['2026-12-15T00:00:00', 980, 1000, 975, 995, 100000]]],
            ], 200),
            'api.groww.in/v1/historical/candles*' => Http::response(['status' => 'SUCCESS', 'payload' => ['candles' => []]], 200),
        ]);

        foreach (['09:20', '09:25', '09:30'] as $slot) {
            StockScan::create([
                'scan_reference' => "SCAN-{$slot}",
                'scan_date' => $this->tradingDate,
                'scan_type' => 'cron',
                'scheduled_slot' => $slot,
                'scan_status' => 'completed',
                'market_direction' => 'BULLISH',
            ]);
        }

        $this->artisan("intraday:recover --date={$this->tradingDate}")
            ->expectsOutputToContain('Slot 09:20: already completed (preserved).')
            ->expectsOutputToContain('Slot 09:25: already completed (preserved).')
            ->expectsOutputToContain('Slot 09:30: already completed (preserved).')
            ->assertExitCode(0);

        $this->assertCount(3, StockScan::whereDate('scan_date', $this->tradingDate)->where('scan_type', 'cron')->get());
        $this->assertNotNull(IntradaySelectionSnapshot::where('trading_date', $this->tradingDate)->first());
        $this->assertEquals('COMPLETED', IntradayTradingSession::where('trading_date', $this->tradingDate)->first()->session_status);

        Carbon::setTestNow();
    }

    public function test_app_timezone_config_respects_app_timezone_env_variable(): void
    {
        $configPath = base_path('config/app.php');
        $previousEnv = getenv('APP_TIMEZONE');
        $previousPhpTz = date_default_timezone_get();

        try {
            putenv('APP_TIMEZONE=Asia/Kolkata');
            $_ENV['APP_TIMEZONE'] = 'Asia/Kolkata';
            $_SERVER['APP_TIMEZONE'] = 'Asia/Kolkata';

            $loadedConfig = require $configPath;
            $this->assertSame('Asia/Kolkata', $loadedConfig['timezone']);

            // Verify intraday candle persistence & retrieval remain consistent under Asia/Kolkata
            config(['app.timezone' => 'Asia/Kolkata']);
            date_default_timezone_set('Asia/Kolkata');

            $session = IntradayTradingSession::create([
                'trading_date' => $this->tradingDate,
                'session_status' => 'RUNNING',
                'market_direction' => 'BULLISH',
            ]);
            $stock = Stock::where('symbol', 'RELIANCE')->first();
            $startIst = Carbon::parse("{$this->tradingDate} 09:35:00", 'Asia/Kolkata');
            $candle = IntradayCandle::create([
                'intraday_session_id' => $session->id,
                'trading_date' => $this->tradingDate,
                'stock_id' => $stock->id,
                'symbol' => 'RELIANCE',
                'stock_name' => 'Reliance Industries Limited',
                'candle_start_at' => $startIst,
                'candle_end_at' => $startIst->copy()->addMinutes(5),
                'interval_minutes' => 5,
                'open' => 1000,
                'high' => 1010,
                'low' => 999,
                'close' => 1005,
                'volume' => 2500,
                'is_complete' => true,
            ]);

            $reloaded = $candle->fresh();
            $this->assertSame('09:35', $reloaded->candle_start_at->copy()->timezone('Asia/Kolkata')->format('H:i'));
            $this->assertSame('09:40', $reloaded->candle_end_at->copy()->timezone('Asia/Kolkata')->format('H:i'));
        } finally {
            date_default_timezone_set($previousPhpTz);
            if ($previousEnv === false) {
                putenv('APP_TIMEZONE');
                unset($_ENV['APP_TIMEZONE'], $_SERVER['APP_TIMEZONE']);
            } else {
                putenv("APP_TIMEZONE={$previousEnv}");
                $_ENV['APP_TIMEZONE'] = $previousEnv;
                $_SERVER['APP_TIMEZONE'] = $previousEnv;
            }
        }
    }

    public function test_scheduler_registers_proactive_0905_token_refresh_and_preserves_existing_schedules(): void
    {
        $schedule = app(Schedule::class);
        $events = collect($schedule->events())->map(fn ($e) => [
            'description' => $e->description,
            'expression' => $e->expression,
            'timezone' => $e->timezone,
        ]);

        $refreshEvent = $events->firstWhere('description', 'groww-refresh-token-0905');
        $this->assertNotNull($refreshEvent);
        $this->assertSame('5 9 * * 1-5', $refreshEvent['expression']);
        $this->assertSame('Asia/Kolkata', $refreshEvent['timezone']);

        // Confirm all 10 existing intraday and stock-selection schedules remain untouched
        $expectedExisting = [
            'intraday-init-session-0915' => '15 9 * * 1-5',
            'stock-selection-scan-0920' => '20 9 * * 1-5',
            'intraday-candles-strategies-0920' => '20 9 * * 1-5',
            'stock-selection-scan-0925' => '25 9 * * 1-5',
            'intraday-candles-strategies-0925' => '25 9 * * 1-5',
            'stock-selection-scan-0930' => '30 9 * * 1-5',
            'intraday-candles-strategies-0930' => '30 9 * * 1-5',
            'intraday-candles-strategies-0935-0955' => '35,40,45,50,55 9 * * 1-5',
            'intraday-candles-strategies-1000-1055' => '0,5,10,15,20,25,30,35,40,45,50,55 10 * * 1-5',
            'intraday-finalize-session-1100' => '0 11 * * 1-5',
        ];

        foreach ($expectedExisting as $name => $cron) {
            $match = $events->firstWhere('description', $name);
            $this->assertNotNull($match, "Missing expected schedule event: {$name}");
            $this->assertSame($cron, $match['expression']);
            $this->assertSame('Asia/Kolkata', $match['timezone']);
        }
    }
}
