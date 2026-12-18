<?php

namespace Tests\Feature;

use App\Console\Commands\IntradayRecover;
use App\Jobs\Intraday\FinalizeIntradaySessionJob;
use App\Jobs\Intraday\InitializeIntradaySessionJob;
use App\Jobs\Intraday\ProcessIntradayCandlesAndStrategiesJob;
use App\Jobs\Intraday\RunScheduledStockScanJob;
use App\Models\IntradayAutomationLog;
use App\Models\IntradayCandle;
use App\Models\IntradayPreviousDayLevel;
use App\Models\IntradaySelectionSnapshot;
use App\Models\IntradaySignal;
use App\Models\IntradaySignalMatch;
use App\Models\IntradayTradingSession;
use App\Models\MarketDataLog;
use App\Models\MarketInstrument;
use App\Models\MarketUniverse;
use App\Models\ScanLock;
use App\Models\ScanSetting;
use App\Models\ScannerExecutionLog;
use App\Models\Stock;
use App\Models\StockScan;
use App\Services\Intraday\IncompleteInitializationException;
use App\Services\Intraday\IntradayCandleService;
use App\Services\Intraday\IntradaySessionFinalizer;
use App\Services\Intraday\IntradaySessionManager;
use App\Services\Intraday\IntradaySignalProcessor;
use App\Services\Intraday\PreviousTradingDayLevelService;
use App\Services\Intraday\RecoveryLockException;
use App\Services\Intraday\RenewableLock;
use App\Services\MarketData\GrowwMarketDataProvider;
use App\Services\MarketData\GrowwRateLimiter;
use App\Services\StockScanner\StockScanOrchestrator;
use Carbon\Carbon;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\CacheLock;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class IntradayQueueReliabilityTest extends TestCase
{
    use RefreshDatabase;

    protected string $tradingDate = '2026-12-16';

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

    protected function seedCompletePreviousDayLevels(string $tradingDate, ?IntradayTradingSession $session = null): IntradayTradingSession
    {
        $session ??= IntradayTradingSession::firstOrCreate(
            ['trading_date' => $tradingDate],
            ['session_status' => IntradayTradingSession::STATUS_RUNNING, 'started_at' => Carbon::now('Asia/Kolkata')]
        );
        if ($session->session_status !== IntradayTradingSession::STATUS_COMPLETED) {
            $session->update(['session_status' => IntradayTradingSession::STATUS_RUNNING]);
        }

        foreach (MarketUniverse::where('universe_type', 'FNO')->where('is_active', true)->get() as $u) {
            IntradayPreviousDayLevel::updateOrCreate(
                ['trading_date' => $tradingDate, 'symbol' => $u->symbol],
                [
                    'intraday_session_id' => $session->id,
                    'stock_id' => $u->stock_id,
                    'previous_trading_date' => Carbon::parse($tradingDate, 'Asia/Kolkata')->subDay()->toDateString(),
                    'previous_high' => 1000.0,
                    'previous_low' => 980.0,
                ]
            );
        }

        return $session->fresh();
    }

    protected function mockStrictSyncOnce(): PreviousTradingDayLevelService
    {
        $mock = $this->createMock(PreviousTradingDayLevelService::class);
        $mock->expects($this->once())
            ->method('syncForSession')
            ->willReturnCallback(function (IntradayTradingSession $session) {
                $this->seedCompletePreviousDayLevels(Carbon::parse($session->trading_date, 'Asia/Kolkata')->toDateString(), $session);
                return ['total' => 7, 'stored' => 7, 'missing' => [], 'errors' => []];
            });

        return $mock;
    }

    public function test_all_four_timeout_expiry_safety_margins_and_queue_retry_after_fallback(): void
    {
        // Verify fallback of 420s when DB_QUEUE_RETRY_AFTER is unset
        $prevRetryEnv = getenv('DB_QUEUE_RETRY_AFTER');
        try {
            putenv('DB_QUEUE_RETRY_AFTER');
            unset($_ENV['DB_QUEUE_RETRY_AFTER'], $_SERVER['DB_QUEUE_RETRY_AFTER']);
            $queueConfig = require base_path('config/queue.php');
            $fallbackRetryAfter = (int) $queueConfig['connections']['database']['retry_after'];
            $this->assertSame(420, $fallbackRetryAfter);
        } finally {
            if ($prevRetryEnv !== false) {
                putenv("DB_QUEUE_RETRY_AFTER={$prevRetryEnv}");
                $_ENV['DB_QUEUE_RETRY_AFTER'] = $prevRetryEnv;
                $_SERVER['DB_QUEUE_RETRY_AFTER'] = $prevRetryEnv;
            }
        }

        $retryAfter = (int) config('queue.connections.database.retry_after');
        $this->assertSame(420, $retryAfter);

        $jobs = [
            [new InitializeIntradaySessionJob($this->tradingDate), 180, 210],
            [new RunScheduledStockScanJob('09:20', $this->tradingDate), 300, 330],
            [new ProcessIntradayCandlesAndStrategiesJob($this->tradingDate, "{$this->tradingDate} 09:35:00"), 240, 270],
            [new FinalizeIntradaySessionJob($this->tradingDate), 240, 270],
        ];

        foreach ($jobs as [$job, $expectedTimeout, $expectedExpiry]) {
            $this->assertSame($expectedTimeout, $job->timeout);
            /** @var WithoutOverlapping $mw */
            $mw = $job->middleware()[0];
            $this->assertSame($expectedExpiry, $mw->expiresAfter);
            $this->assertGreaterThan($job->timeout, $mw->expiresAfter);
            $this->assertLessThan($retryAfter, $mw->expiresAfter);
            $this->assertTrue($mw->shareKey);
            $this->assertGreaterThan(now()->timestamp, $job->retryUntil()->getTimestamp());
        }
    }

    public function test_scheduled_scan_lock_ttl_is_330s_and_manual_scan_lock_ttl_is_600s(): void
    {
        $now = Carbon::parse("{$this->tradingDate} 09:20:00", 'Asia/Kolkata');
        Carbon::setTestNow($now);

        // Manual scan -> 600s TTL
        $orch = new StockScanOrchestrator();
        $manualScan = $orch->startScan('manual');
        $manualLock = ScanLock::where('lock_key', 'stock_scanner_scan')->first();
        $this->assertNotNull($manualLock);
        $this->assertEquals(600, $now->diffInSeconds($manualLock->expires_at));
        ScanLock::release('stock_scanner_scan', $manualScan->scan_reference);

        // Scheduled cron scan via IntradaySessionManager -> 330s TTL
        ScanSetting::setEncrypted('groww_access_token', 'test_token');
        ScanSetting::set('groww_last_token_update', $now->toDateTimeString());
        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => [['2026-12-15T00:00:00', 980, 1000, 975, 995, 100000]]],
            ], 200),
        ]);

        $capturedTtl = null;
        $spyOrch = $this->getMockBuilder(StockScanOrchestrator::class)
            ->onlyMethods(['execute'])
            ->getMock();
        $spyOrch->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function ($scanType, $q, $s, $c, $lockTtl) use (&$capturedTtl) {
                $capturedTtl = $lockTtl;
                $real = new StockScanOrchestrator();
                $scan = $real->startScan($scanType, $lockTtl);
                $lock = ScanLock::where('lock_key', 'stock_scanner_scan')->first();
                $this->assertNotNull($lock);
                $this->assertEquals(330, Carbon::now('Asia/Kolkata')->diffInSeconds($lock->expires_at));
                ScanLock::release('stock_scanner_scan', $scan->scan_reference);
                $scan->update(['scan_status' => 'completed', 'market_direction' => 'BULLISH']);
                return $scan;
            });

        app(IntradaySessionManager::class)->initializeSession($this->tradingDate);
        app(IntradaySessionManager::class)->runScheduledStockSelection('09:20', $this->tradingDate, $spyOrch);
        $this->assertSame(330, $capturedTtl);

        Carbon::setTestNow();
    }

    public function test_second_job_waiting_for_overlap_lock_survives_more_than_old_retry_allowance(): void
    {
        config(['queue.default' => 'database', 'cache.default' => 'database']);

        StockScan::create([
            'scan_reference' => 'SCAN-0925-PRE',
            'scan_date' => $this->tradingDate,
            'scan_type' => 'cron',
            'scheduled_slot' => '09:25',
            'scan_status' => 'completed',
            'market_direction' => 'BULLISH',
        ]);

        $jobInstance = new RunScheduledStockScanJob('09:25', $this->tradingDate);
        /** @var WithoutOverlapping $mw */
        $mw = $jobInstance->middleware()[0];
        $lock = Cache::store('database')->lock($mw->getLockKey($jobInstance), 330);
        $this->assertTrue($lock->get());

        dispatch($jobInstance);

        $worker = app('queue.worker');
        $options = new WorkerOptions(maxTries: 1, timeout: 300);

        for ($i = 0; $i < 7; $i++) {
            DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
            $worker->runNextJob('database', 'stock-selection', $options);
        }

        $this->assertEquals(0, DB::table('failed_jobs')->count());
        $this->assertEquals(1, DB::table('jobs')->count());
        $this->assertEquals(7, DB::table('jobs')->first()->attempts);

        $lock->release();
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        $worker->runNextJob('database', 'stock-selection', $options);

        $this->assertEquals(0, DB::table('failed_jobs')->count());
        $this->assertEquals(0, DB::table('jobs')->count());
    }

    public function test_retry_until_expiration_and_max_exceptions_enforcement(): void
    {
        config(['queue.default' => 'database', 'cache.default' => 'database']);
        $baseNow = Carbon::parse("{$this->tradingDate} 09:25:00", 'Asia/Kolkata');
        Carbon::setTestNow($baseNow);

        // 1. retryUntil expiration stops lock-wait retries once 20-minute window passes
        $scanJob = new RunScheduledStockScanJob('09:25', $this->tradingDate);
        /** @var WithoutOverlapping $mw */
        $mw = $scanJob->middleware()[0];
        $lock = Cache::store('database')->lock($mw->getLockKey($scanJob), 1800);
        $this->assertTrue($lock->get());

        dispatch($scanJob);

        Carbon::setTestNow($baseNow->copy()->addMinutes(21));
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'stock-selection',
            '--once' => true,
            '--tries' => 0,
            '--timeout' => 300,
        ])->assertSuccessful();

        $this->assertEquals(1, DB::table('failed_jobs')->count());
        $this->assertEquals(0, DB::table('jobs')->count());
        $lock->release();

        // 2. maxExceptions fails job after 3 genuine uncaught exceptions even within retryUntil
        DB::table('failed_jobs')->truncate();
        Carbon::setTestNow($baseNow);

        ScanSetting::setEncrypted('groww_access_token', 'test_token');
        ScanSetting::set('groww_last_token_update', $baseNow->toDateTimeString());
        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => [['2026-12-15T00:00:00', 980, 1000, 975, 995, 100000]]],
            ], 200),
        ]);

        $failingProcessor = $this->createMock(IntradaySignalProcessor::class);
        $failingProcessor->expects($this->exactly(3))
            ->method('processCycle')
            ->willThrowException(new RuntimeException('Simulated candle processor error'));
        $this->app->instance(IntradaySignalProcessor::class, $failingProcessor);
        $this->seedCompletePreviousDayLevels($this->tradingDate);

        dispatch(new ProcessIntradayCandlesAndStrategiesJob($this->tradingDate, "{$this->tradingDate} 09:35:00"));

        for ($i = 0; $i < 3; $i++) {
            DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
            $this->artisan('queue:work', [
                'connection' => 'database',
                '--queue' => 'intraday',
                '--once' => true,
                '--tries' => 0,
                '--timeout' => 240,
            ])->assertSuccessful();
        }

        $this->assertEquals(1, DB::table('failed_jobs')->count());
        $this->assertEquals(0, DB::table('jobs')->count());

        Carbon::setTestNow();
    }

    public function test_shared_overlap_lock_between_candle_processing_and_finalization_jobs(): void
    {
        config(['queue.default' => 'database', 'cache.default' => 'database']);
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 11:00:00", 'Asia/Kolkata'));

        ScanSetting::setEncrypted('groww_access_token', 'test_token');
        ScanSetting::set('groww_last_token_update', Carbon::now('Asia/Kolkata')->toDateTimeString());
        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => [['2026-12-15T00:00:00', 980, 1000, 975, 995, 100000]]],
            ], 200),
        ]);
        app(IntradaySessionManager::class)->initializeSession($this->tradingDate);

        $cycleJob = new ProcessIntradayCandlesAndStrategiesJob($this->tradingDate, "{$this->tradingDate} 10:55:00");
        $finalizeJob = new FinalizeIntradaySessionJob($this->tradingDate);
        /** @var WithoutOverlapping $cycleMw */
        $cycleMw = $cycleJob->middleware()[0];

        // Hold ProcessIntradayCandlesAndStrategiesJob overlap lock
        $cycleLock = Cache::store('database')->lock($cycleMw->getLockKey($cycleJob), 270);
        $this->assertTrue($cycleLock->get());

        dispatch($finalizeJob);

        $worker = app('queue.worker');
        $options = new WorkerOptions(maxTries: 0, timeout: 240);

        // Finalize job must release back to queue while candle cycle lock is held
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        $worker->runNextJob('database', 'intraday', $options);

        $this->assertEquals(0, DB::table('failed_jobs')->count());
        $this->assertEquals(1, DB::table('jobs')->count());

        // Release lock -> Finalize job executes and completes session
        $cycleLock->release();
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        $worker->runNextJob('database', 'intraday', $options);

        $this->assertEquals(0, DB::table('failed_jobs')->count());
        $this->assertEquals(0, DB::table('jobs')->count());
        $this->assertEquals('COMPLETED', IntradayTradingSession::where('trading_date', $this->tradingDate)->first()->session_status);

        Carbon::setTestNow();
    }

    public function test_recovery_excludes_concurrent_recovery_and_allows_different_trading_dates(): void
    {
        config(['cache.default' => 'database']);
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:16:00", 'Asia/Kolkata'));

        $recoverLock = Cache::store('database')->lock("intraday_recover_{$this->tradingDate}", 360);
        $this->assertTrue($recoverLock->get());

        // Same date must fail clearly
        $this->artisan("intraday:recover --date={$this->tradingDate}")
            ->expectsOutputToContain('Recovery conflict: another intraday:recover process is already running')
            ->assertExitCode(1);

        // Different trading date (2026-12-17 Thursday) is NOT blocked (skipped/handled independently)
        ScanSetting::setEncrypted('groww_access_token', 'test_token');
        ScanSetting::set('groww_last_token_update', Carbon::now('Asia/Kolkata')->toDateTimeString());
        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => [['2026-12-15T00:00:00', 980, 1000, 975, 995, 100000]]],
            ], 200),
        ]);

        $this->artisan('intraday:recover --date=2026-12-17')
            ->assertExitCode(0);

        $recoverLock->release();
        Carbon::setTestNow();
    }

    public function test_recovery_excludes_active_candle_processing_finalization_and_stock_selection_jobs(): void
    {
        config(['cache.default' => 'database']);
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:40:00", 'Asia/Kolkata'));

        ScanSetting::setEncrypted('groww_access_token', 'test_token');
        ScanSetting::set('groww_last_token_update', Carbon::now('Asia/Kolkata')->toDateTimeString());
        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => [['2026-12-15T00:00:00', 980, 1000, 975, 995, 100000]]],
            ], 200),
        ]);

        // Pre-complete 09:20, 09:25, 09:30 when testing candle/finalization locks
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

        // 1. Active ProcessIntradayCandlesAndStrategiesJob lock blocks recovery cycle
        $cycleJob = new ProcessIntradayCandlesAndStrategiesJob($this->tradingDate, "{$this->tradingDate} 09:35:00");
        $cycleKey = $cycleJob->middleware()[0]->getLockKey($cycleJob);
        $cycleLock = Cache::store('database')->lock($cycleKey, 270);
        $this->assertTrue($cycleLock->get());

        $processorSpy = $this->createMock(IntradaySignalProcessor::class);
        $processorSpy->expects($this->never())->method('processCycle');
        $this->app->instance(IntradaySignalProcessor::class, $processorSpy);

        $this->artisan("intraday:recover --date={$this->tradingDate}")
            ->expectsOutputToContain('Recovery blocked: intraday cycle/finalization lock')
            ->assertExitCode(1);
        $cycleLock->release();

        // 2. Active FinalizeIntradaySessionJob lock blocks recovery finalization past 11:00
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 11:05:00", 'Asia/Kolkata'));
        $finalizeJob = new FinalizeIntradaySessionJob($this->tradingDate);
        $finalizeKey = $finalizeJob->middleware()[0]->getLockKey($finalizeJob);
        $finalizeLock = Cache::store('database')->lock($finalizeKey, 270);
        $this->assertTrue($finalizeLock->get());

        $finalizerSpy = $this->createMock(IntradaySessionFinalizer::class);
        $finalizerSpy->expects($this->never())->method('finalize');
        $this->app->instance(IntradaySessionFinalizer::class, $finalizerSpy);

        $this->artisan("intraday:recover --date={$this->tradingDate}")
            ->expectsOutputToContain('Recovery blocked: intraday cycle/finalization lock')
            ->assertExitCode(1);
        $finalizeLock->release();

        // 3. Active RunScheduledStockScanJob lock blocks recovery of a missed slot
        StockScan::where('scheduled_slot', '09:30')->delete();
        $scanJob = new RunScheduledStockScanJob('09:30', $this->tradingDate);
        $scanKey = $scanJob->middleware()[0]->getLockKey($scanJob);
        $scanLock = Cache::store('database')->lock($scanKey, 330);
        $this->assertTrue($scanLock->get());

        $orchSpy = $this->createMock(StockScanOrchestrator::class);
        $orchSpy->expects($this->never())->method('execute');
        $this->app->instance(StockScanOrchestrator::class, $orchSpy);

        $this->artisan("intraday:recover --date={$this->tradingDate}")
            ->expectsOutputToContain('Recovery blocked for slot 09:30: stock-selection runner lock')
            ->assertExitCode(1);
        $scanLock->release();

        Carbon::setTestNow();
    }

    public function test_recovery_releases_all_locks_on_completion_and_on_exception(): void
    {
        config(['cache.default' => 'database']);
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:40:00", 'Asia/Kolkata'));

        ScanSetting::setEncrypted('groww_access_token', 'test_token');
        ScanSetting::set('groww_last_token_update', Carbon::now('Asia/Kolkata')->toDateTimeString());
        Http::fake([
            'api.groww.in/v1/historical/candles*candle_interval=1day*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => [['2026-12-15T00:00:00', 980, 1000, 975, 995, 100000]]],
            ], 200),
            'api.groww.in/v1/historical/candles*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => []],
            ], 200),
        ]);

        foreach (['09:20', '09:25', '09:30'] as $slot) {
            StockScan::create([
                'scan_reference' => "SCAN-REL-{$slot}",
                'scan_date' => $this->tradingDate,
                'scan_type' => 'cron',
                'scheduled_slot' => $slot,
                'scan_status' => 'completed',
                'market_direction' => 'BULLISH',
            ]);
        }

        // 1. Normal completion releases all locks
        $this->artisan("intraday:recover --date={$this->tradingDate}")->assertExitCode(0);

        $recoverLock = Cache::store('database')->lock("intraday_recover_{$this->tradingDate}", 360);
        $cycleLock = Cache::store('database')->lock("laravel-queue-overlap:intraday_cycle_{$this->tradingDate}", 270);
        $stockLock = Cache::store('database')->lock('laravel-queue-overlap:stock-selection-serialized-runner', 330);

        $this->assertTrue($recoverLock->get());
        $this->assertTrue($cycleLock->get());
        $this->assertTrue($stockLock->get());
        $recoverLock->release();
        $cycleLock->release();
        $stockLock->release();

        // 2. Exception thrown during processCycle still releases all locks via finally blocks
        $failingProcessor = $this->createMock(IntradaySignalProcessor::class);
        $failingProcessor->expects($this->once())
            ->method('processCycle')
            ->willThrowException(new RuntimeException('Simulated recovery failure'));
        $this->app->instance(IntradaySignalProcessor::class, $failingProcessor);

        try {
            $this->artisan("intraday:recover --date={$this->tradingDate}");
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated recovery failure', $e->getMessage());
        }

        $this->assertTrue($recoverLock->get());
        $this->assertTrue($cycleLock->get());
        $this->assertTrue($stockLock->get());
        $recoverLock->release();
        $cycleLock->release();
        $stockLock->release();

        Carbon::setTestNow();
    }

    public function test_scan_lock_expiry_and_killed_worker_retry_succeeds_without_collision(): void
    {
        config(['queue.default' => 'database', 'cache.default' => 'database']);
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:20:00", 'Asia/Kolkata'));

        StockScan::create([
            'scan_reference' => 'SCAN-KILLED-0920',
            'scan_date' => $this->tradingDate,
            'scan_type' => 'cron',
            'scan_status' => 'running',
            'market_direction' => null,
        ]);
        ScanLock::acquire('stock_scanner_scan', 'SCAN-KILLED-0920', 330);

        // At t = +420s (DB_QUEUE_RETRY_AFTER), the 330s ScanLock has expired cleanly with 90s margin
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:20:00", 'Asia/Kolkata')->addSeconds(420));

        $mockOrch = $this->createMock(StockScanOrchestrator::class);
        $mockOrch->expects($this->once())
            ->method('execute')
            ->with('cron', null, null, null, 330)
            ->willReturnCallback(function () {
                $this->assertTrue(ScanLock::acquire('stock_scanner_scan', 'SCAN-RETRY-0920', 330));
                ScanLock::release('stock_scanner_scan', 'SCAN-RETRY-0920');

                return StockScan::create([
                    'scan_reference' => 'SCAN-RETRY-0920',
                    'scan_date' => $this->tradingDate,
                    'scan_type' => 'cron',
                    'scan_status' => 'completed',
                    'market_direction' => 'BULLISH',
                ]);
            });
        $this->app->instance(StockScanOrchestrator::class, $mockOrch);

        ScanSetting::setEncrypted('groww_access_token', 'test_token');
        ScanSetting::set('groww_last_token_update', Carbon::now('Asia/Kolkata')->toDateTimeString());
        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => [['2026-12-15T00:00:00', 980, 1000, 975, 995, 100000]]],
            ], 200),
        ]);
        $this->seedCompletePreviousDayLevels($this->tradingDate);

        dispatch(new RunScheduledStockScanJob('09:20', $this->tradingDate));
        app('queue.worker')->runNextJob('database', 'stock-selection', new WorkerOptions(maxTries: 0, timeout: 300));

        $this->assertEquals(0, DB::table('failed_jobs')->count());
        $this->assertEquals(1, StockScan::whereDate('scan_date', $this->tradingDate)->where('scheduled_slot', '09:20')->where('scan_status', 'completed')->count());

        Carbon::setTestNow();
    }

    public function test_active_manual_scan_lock_releases_queued_job_without_burning_exceptions(): void
    {
        config(['queue.default' => 'database', 'cache.default' => 'database']);
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:20:00", 'Asia/Kolkata'));

        ScanLock::acquire('stock_scanner_scan', 'MANUAL_SCAN_RUNNING', 600);

        dispatch(new RunScheduledStockScanJob('09:20', $this->tradingDate));
        $worker = app('queue.worker');
        $options = new WorkerOptions(maxTries: 1, timeout: 300);

        for ($i = 0; $i < 6; $i++) {
            DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
            $worker->runNextJob('database', 'stock-selection', $options);
        }

        $this->assertEquals(0, DB::table('failed_jobs')->count());
        $this->assertEquals(1, DB::table('jobs')->count());

        ScanLock::release('stock_scanner_scan', 'MANUAL_SCAN_RUNNING');
        Carbon::setTestNow();
    }

    public function test_partial_processing_followed_by_retry_produces_no_duplicate_candles_signals_or_matches(): void
    {
        $session = $this->seedCompletePreviousDayLevels($this->tradingDate);
        $session->update(['market_direction' => 'BULLISH']);

        $scan0930 = StockScan::create([
            'scan_reference' => 'SCAN-0930-PARTIAL',
            'scan_date' => $this->tradingDate,
            'scan_type' => 'cron',
            'scheduled_slot' => '09:30',
            'scan_status' => 'completed',
            'market_direction' => 'BULLISH',
        ]);
        $snap = IntradaySelectionSnapshot::create([
            'intraday_session_id' => $session->id,
            'trading_date' => $this->tradingDate,
            'stock_scan_id' => $scan0930->id,
            'scheduled_slot' => '09:30',
            'market_direction' => 'BULLISH',
            'is_immutable' => true,
            'locked_at' => Carbon::parse("{$this->tradingDate} 09:30:05", 'Asia/Kolkata'),
        ]);
        $stock = Stock::where('symbol', 'RELIANCE')->first();
        $snap->items()->create([
            'stock_id' => $stock->id,
            'symbol' => 'RELIANCE',
            'company_name' => 'Reliance Industries Limited',
            'method_number' => 1,
        ]);

        $injectedCandles = [
            'RELIANCE' => [
                ['2026-12-16T09:15:00', 998, 1015, 997, 1012, 10000],
                ['2026-12-16T09:20:00', 1011, 1014, 1001, 1006, 7000],
            ],
        ];

        $processor = app(IntradaySignalProcessor::class);
        $asOf0925 = Carbon::parse("{$this->tradingDate} 09:25:00", 'Asia/Kolkata');

        $processor->processCycle($session, $asOf0925, $injectedCandles);
        $this->assertEquals(2, IntradayCandle::where('trading_date', $this->tradingDate)->count());
        $this->assertEquals(1, IntradaySignal::where('trading_date', $this->tradingDate)->count());
        $this->assertEquals(1, IntradaySignalMatch::count());

        $processor->processCycle($session->fresh(), $asOf0925, $injectedCandles);
        $this->assertEquals(2, IntradayCandle::where('trading_date', $this->tradingDate)->count());
        $this->assertEquals(1, IntradaySignal::where('trading_date', $this->tradingDate)->count());
        $this->assertEquals(1, IntradaySignalMatch::count());
    }

    public function test_recovery_of_missed_0920_0925_0930_slots_preserves_completed_and_immutable_0930_snapshot(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:40:00", 'Asia/Kolkata'));

        ScanSetting::setEncrypted('groww_access_token', 'test_token');
        ScanSetting::set('groww_last_token_update', Carbon::now('Asia/Kolkata')->toDateTimeString());
        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => [['2026-12-15T00:00:00', 980, 1000, 975, 995, 100000]]],
            ], 200),
        ]);

        $completed0920 = StockScan::create([
            'scan_reference' => 'SCAN-0920-DONE',
            'scan_date' => $this->tradingDate,
            'scan_type' => 'cron',
            'scheduled_slot' => '09:20',
            'scan_status' => 'completed',
            'market_direction' => 'BULLISH',
        ]);

        $executedSlots = 0;
        $mockOrch = $this->createMock(StockScanOrchestrator::class);
        $mockOrch->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function () use (&$executedSlots) {
                $executedSlots++;
                return StockScan::create([
                    'scan_reference' => 'SCAN-RECOVERED-' . $executedSlots,
                    'scan_date' => $this->tradingDate,
                    'scan_type' => 'cron',
                    'scan_status' => 'completed',
                    'market_direction' => 'BULLISH',
                ]);
            });
        $this->app->instance(StockScanOrchestrator::class, $mockOrch);

        $this->artisan("intraday:recover --date={$this->tradingDate}")
            ->expectsOutputToContain('Slot 09:20: already completed (preserved).')
            ->assertExitCode(0);

        $this->assertEquals('SCAN-0920-DONE', StockScan::find($completed0920->id)->scan_reference);
        $this->assertCount(3, StockScan::whereDate('scan_date', $this->tradingDate)->where('scan_type', 'cron')->where('scan_status', 'completed')->get());

        $snapshot = IntradaySelectionSnapshot::where('trading_date', $this->tradingDate)->first();
        $this->assertNotNull($snapshot);
        $originalScanId = $snapshot->stock_scan_id;

        $otherScan = StockScan::create([
            'scan_reference' => 'SCAN-LATER-OVERRIDE-ATTEMPT',
            'scan_date' => $this->tradingDate,
            'scan_type' => 'manual',
            'scan_status' => 'completed',
            'market_direction' => 'BEARISH',
        ]);
        $locked = app(IntradaySessionManager::class)->ensureImmutableFinalSnapshot($this->tradingDate, $otherScan);
        $this->assertEquals($originalScanId, $locked->stock_scan_id);

        Carbon::setTestNow();
    }

    public function test_recovery_lasting_longer_than_360s_renews_lock_and_blocks_second_recovery(): void
    {
        config(['cache.default' => 'database']);
        $start = Carbon::parse("{$this->tradingDate} 09:40:00", 'Asia/Kolkata');
        Carbon::setTestNow($start);

        ScanSetting::setEncrypted('groww_access_token', 'test_token');
        ScanSetting::set('groww_last_token_update', $start->toDateTimeString());
        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => [['2026-12-15T00:00:00', 980, 1000, 975, 995, 100000]]],
            ], 200),
        ]);

        // Seed previous levels for all test symbols so Step A is instant
        $session = IntradayTradingSession::create([
            'trading_date' => $this->tradingDate,
            'session_status' => 'RUNNING',
        ]);
        foreach (['DLF', 'ITC', 'SBIN', 'HDFCBANK', 'RELIANCE', 'TCS', 'INFY'] as $sym) {
            IntradayPreviousDayLevel::create([
                'intraday_session_id' => $session->id,
                'trading_date' => $this->tradingDate,
                'symbol' => $sym,
                'previous_trading_date' => '2026-12-15',
                'previous_high' => 1000.0,
                'previous_low' => 980.0,
            ]);
        }

        $slotCall = 0;
        $secondRecoveryWasBlockedAt400s = false;
        $mockOrch = $this->createMock(StockScanOrchestrator::class);
        $mockOrch->expects($this->exactly(3))
            ->method('execute')
            ->willReturnCallback(function ($scanType, $q, $s, $c, $ttl, $heartbeat) use (&$slotCall, &$secondRecoveryWasBlockedAt400s) {
                $slotCall++;
                // Advance +200s per slot (600s total across 3 slots > 360s original recovery TTL)
                Carbon::setTestNow(Carbon::now('Asia/Kolkata')->addSeconds(200));
                if ($heartbeat !== null) {
                    $heartbeat();
                }

                if ($slotCall === 2) {
                    // At t = +400s, a second recovery process must still be blocked by the renewed lock
                    $secondRecoverLock = Cache::store('database')->lock("intraday_recover_{$this->tradingDate}", 360);
                    $secondRecoveryWasBlockedAt400s = !$secondRecoverLock->get();
                    if (!$secondRecoveryWasBlockedAt400s) {
                        $secondRecoverLock->release();
                    }
                }

                return StockScan::create([
                    'scan_reference' => 'SCAN-LONG-' . $slotCall,
                    'scan_date' => $this->tradingDate,
                    'scan_type' => 'cron',
                    'scan_status' => 'completed',
                    'market_direction' => 'BULLISH',
                ]);
            });
        $this->app->instance(StockScanOrchestrator::class, $mockOrch);

        $this->artisan("intraday:recover --date={$this->tradingDate}")->assertExitCode(0);
        $this->assertTrue($secondRecoveryWasBlockedAt400s);

        // Once recovery finishes, the lock is cleanly released
        $afterLock = Cache::store('database')->lock("intraday_recover_{$this->tradingDate}", 360);
        $this->assertTrue($afterLock->get());
        $afterLock->release();

        Carbon::setTestNow();
    }

    public function test_recovery_and_initialize_session_job_mutually_exclude_same_date(): void
    {
        config(['queue.default' => 'database', 'cache.default' => 'database']);
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:16:00", 'Asia/Kolkata'));

        // 1. Active InitializeIntradaySessionJob overlap lock blocks recovery before initializeSession runs
        $initJob = new InitializeIntradaySessionJob($this->tradingDate);
        $initKey = $initJob->middleware()[0]->getLockKey($initJob);
        $this->assertSame("laravel-queue-overlap:intraday_init_{$this->tradingDate}", $initKey);

        $heldInitLock = Cache::store('database')->lock($initKey, 210);
        $this->assertTrue($heldInitLock->get());

        $levelSpy = $this->createMock(PreviousTradingDayLevelService::class);
        $levelSpy->expects($this->never())->method('syncForSession');
        $this->app->instance(PreviousTradingDayLevelService::class, $levelSpy);

        $this->artisan("intraday:recover --date={$this->tradingDate}")
            ->expectsOutputToContain("Recovery blocked: session initialization lock ({$initKey})")
            ->assertExitCode(1);
        $heldInitLock->release();

        // 2. Conversely, while IntradayRecover holds intraday_init_{$date}, queued InitializeIntradaySessionJob releases safely
        $jobReleasedDuringRecovery = false;
        $levelMock = $this->createMock(PreviousTradingDayLevelService::class);
        $levelMock->expects($this->once())
            ->method('syncForSession')
            ->willReturnCallback(function (IntradayTradingSession $session) use (&$jobReleasedDuringRecovery) {
                if (!$jobReleasedDuringRecovery) {
                    dispatch(new InitializeIntradaySessionJob($this->tradingDate));
                    DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
                    app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 180));

                    $job = DB::table('jobs')->first();
                    $jobReleasedDuringRecovery = ($job !== null && $job->attempts === 1 && DB::table('failed_jobs')->count() === 0);
                }
                $this->seedCompletePreviousDayLevels($this->tradingDate, $session);
                return ['total' => 7, 'stored' => 7, 'missing' => [], 'errors' => []];
            });
        $this->app->instance(PreviousTradingDayLevelService::class, $levelMock);

        $processorMock = $this->createMock(IntradaySignalProcessor::class);
        $processorMock->expects($this->once())->method('processCycle')->willReturn(['status' => 'PROCESSED']);
        $this->app->instance(IntradaySignalProcessor::class, $processorMock);

        $this->artisan("intraday:recover --date={$this->tradingDate}")->assertExitCode(0);
        $this->assertTrue($jobReleasedDuringRecovery);

        Carbon::setTestNow();
    }

    public function test_different_trading_dates_remain_independent_during_recovery(): void
    {
        config(['cache.default' => 'database']);
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:16:00", 'Asia/Kolkata'));

        $otherDate = '2026-12-15';
        $otherRecover = Cache::store('database')->lock("intraday_recover_{$otherDate}", 360);
        $otherInit = Cache::store('database')->lock("laravel-queue-overlap:intraday_init_{$otherDate}", 210);
        $otherCycle = Cache::store('database')->lock("laravel-queue-overlap:intraday_cycle_{$otherDate}", 270);
        $this->assertTrue($otherRecover->get());
        $this->assertTrue($otherInit->get());
        $this->assertTrue($otherCycle->get());

        $this->app->instance(PreviousTradingDayLevelService::class, $this->mockStrictSyncOnce());

        $processorMock = $this->createMock(IntradaySignalProcessor::class);
        $processorMock->expects($this->once())->method('processCycle')->willReturn(['status' => 'PROCESSED']);
        $this->app->instance(IntradaySignalProcessor::class, $processorMock);

        $this->artisan("intraday:recover --date={$this->tradingDate}")->assertExitCode(0);

        $otherRecover->release();
        $otherInit->release();
        $otherCycle->release();
        Carbon::setTestNow();
    }

    public function test_initialization_lock_is_released_before_stock_selection_begins(): void
    {
        config(['cache.default' => 'database']);
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:22:00", 'Asia/Kolkata'));

        $this->app->instance(PreviousTradingDayLevelService::class, $this->mockStrictSyncOnce());

        $initWasFreeDuringStockSelection = false;
        $mockOrch = $this->createMock(StockScanOrchestrator::class);
        $mockOrch->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function () use (&$initWasFreeDuringStockSelection) {
                $initLock = Cache::store('database')->lock("laravel-queue-overlap:intraday_init_{$this->tradingDate}", 210);
                $initWasFreeDuringStockSelection = $initLock->get();
                if ($initWasFreeDuringStockSelection) {
                    $initLock->release();
                }

                return StockScan::create([
                    'scan_reference' => 'SCAN-INIT-FREE',
                    'scan_date' => $this->tradingDate,
                    'scan_type' => 'cron',
                    'scan_status' => 'completed',
                    'market_direction' => 'BULLISH',
                ]);
            });
        $this->app->instance(StockScanOrchestrator::class, $mockOrch);

        $processorMock = $this->createMock(IntradaySignalProcessor::class);
        $processorMock->expects($this->once())->method('processCycle')->willReturn(['status' => 'PROCESSED']);
        $this->app->instance(IntradaySignalProcessor::class, $processorMock);

        $this->artisan("intraday:recover --date={$this->tradingDate}")->assertExitCode(0);
        $this->assertTrue($initWasFreeDuringStockSelection);

        Carbon::setTestNow();
    }

    public function test_active_manual_scan_lock_causes_immediate_controlled_failure_without_wait(): void
    {
        config(['cache.default' => 'database']);
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:22:00", 'Asia/Kolkata'));

        ScanLock::acquire('stock_scanner_scan', 'MANUAL-ACTIVE-SCAN', 600);

        $syncMock = $this->createMock(PreviousTradingDayLevelService::class);
        $syncMock->expects($this->exactly(2))
            ->method('syncForSession')
            ->willReturnCallback(function (IntradayTradingSession $session) {
                $this->seedCompletePreviousDayLevels(Carbon::parse($session->trading_date, 'Asia/Kolkata')->toDateString(), $session);
                return ['total' => 7, 'stored' => 7, 'missing' => [], 'errors' => []];
            });
        $this->app->instance(PreviousTradingDayLevelService::class, $syncMock);

        $orchNeverCalled = $this->createMock(StockScanOrchestrator::class);
        $orchNeverCalled->expects($this->never())->method('execute');
        $this->app->instance(StockScanOrchestrator::class, $orchNeverCalled);

        $t0 = microtime(true);
        $this->artisan("intraday:recover --date={$this->tradingDate}")
            ->expectsOutputToContain('active ScanLock is currently held')
            ->assertExitCode(1);
        $elapsed = microtime(true) - $t0;

        $this->assertLessThan(5.0, $elapsed, 'Recovery must not sleep 120s when ScanLock is active.');

        // Slot 09:20 remains recoverable once ScanLock clears
        ScanLock::release('stock_scanner_scan', 'MANUAL-ACTIVE-SCAN');
        $this->assertEquals(0, StockScan::whereDate('scan_date', $this->tradingDate)->where('scheduled_slot', '09:20')->where('scan_status', 'completed')->count());

        $orchMock = $this->createMock(StockScanOrchestrator::class);
        $orchMock->expects($this->once())->method('execute')->willReturnCallback(function () {
            return StockScan::create([
                'scan_reference' => 'SCAN-0920-RECOVERED',
                'scan_date' => $this->tradingDate,
                'scan_type' => 'cron',
                'scan_status' => 'completed',
                'market_direction' => 'BULLISH',
            ]);
        });
        $this->app->instance(StockScanOrchestrator::class, $orchMock);

        $processorMock = $this->createMock(IntradaySignalProcessor::class);
        $processorMock->expects($this->once())->method('processCycle')->willReturn(['status' => 'PROCESSED']);
        $this->app->instance(IntradaySignalProcessor::class, $processorMock);

        $this->artisan("intraday:recover --date={$this->tradingDate}")->assertExitCode(0);
        $this->assertEquals(1, StockScan::whereDate('scan_date', $this->tradingDate)->where('scheduled_slot', '09:20')->where('scan_status', 'completed')->count());

        Carbon::setTestNow();
    }

    public function test_recovery_lock_renewal_failure_stops_execution_safely(): void
    {
        config(['cache.default' => 'database']);
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:22:00", 'Asia/Kolkata'));

        $this->app->instance(PreviousTradingDayLevelService::class, $this->mockStrictSyncOnce());

        $cachePrefix = Cache::store('database')->getPrefix();
        $recoverDbKey = $cachePrefix . "intraday_recover_{$this->tradingDate}";

        // Simulate ownership loss mid-slot (e.g., lock stolen after expiry) before heartbeat fires
        $mockOrch = $this->createMock(StockScanOrchestrator::class);
        $mockOrch->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function ($scanType, $q, $s, $c, $ttl, $heartbeat) use ($recoverDbKey) {
                Carbon::setTestNow(Carbon::now('Asia/Kolkata')->addSeconds(10));
                $updated = DB::table('cache_locks')
                    ->where('key', $recoverDbKey)
                    ->update(['owner' => 'HIJACKED_OWNER']);
                $this->assertEquals(1, $updated);

                if ($heartbeat !== null) {
                    $heartbeat(); // Must throw RecoveryLockException and stop immediately
                }

                $this->fail('Heartbeat should have aborted execution on ownership loss.');
            });
        $this->app->instance(StockScanOrchestrator::class, $mockOrch);

        // Cycle processor must never run once lock ownership fails in Step B
        $processorNever = $this->createMock(IntradaySignalProcessor::class);
        $processorNever->expects($this->never())->method('processCycle');
        $this->app->instance(IntradaySignalProcessor::class, $processorNever);

        $this->artisan("intraday:recover --date={$this->tradingDate}")
            ->expectsOutputToContain('Lost ownership or failed to renew lock')
            ->assertExitCode(1);

        // Hijacked owner's lock must remain intact (release() did not delete another owner's row)
        $row = DB::table('cache_locks')->where('key', $recoverDbKey)->first();
        $this->assertNotNull($row);
        $this->assertSame('HIJACKED_OWNER', $row->owner);

        DB::table('cache_locks')->where('key', $recoverDbKey)->delete();
        Carbon::setTestNow();
    }

    public function test_stock_selection_and_cycle_locks_renew_during_long_processing(): void
    {
        config(['cache.default' => 'database']);
        $baseNow = Carbon::parse("{$this->tradingDate} 09:22:00", 'Asia/Kolkata');
        Carbon::setTestNow($baseNow);

        $this->app->instance(PreviousTradingDayLevelService::class, $this->mockStrictSyncOnce());

        $stockLockRenewedPast330s = false;
        $scanLockRenewedPast330s = false;
        $cycleLockRenewedPast270s = false;
        $cachePrefix = Cache::store('database')->getPrefix();
        $stockDbKey = $cachePrefix . IntradayRecover::STOCK_SELECTION_OVERLAP_KEY;
        $cycleDbKey = $cachePrefix . IntradayRecover::INTRADAY_CYCLE_OVERLAP_KEY_PREFIX . $this->tradingDate;

        // Exercise real StockScanOrchestrator ScanLock + stock-selection overlap renewal across slow Stage 4 loop
        $realOrch = $this->getMockBuilder(StockScanOrchestrator::class)
            ->onlyMethods(['execute'])
            ->getMock();
        $realOrch->expects($this->once())
            ->method('execute')
            ->willReturnCallback(function ($scanType, $q, $s, $c, $lockTtl, $heartbeat) use (&$stockLockRenewedPast330s, &$scanLockRenewedPast330s, $stockDbKey) {
                $scan = (new StockScanOrchestrator())->startScan($scanType, $lockTtl);
                $initialStockExpiry = (int) DB::table('cache_locks')->where('key', $stockDbKey)->value('expiration');
                $initialScanExpiry = ScanLock::where('lock_key', 'stock_scanner_scan')->value('expires_at');
                $this->assertGreaterThan(0, $initialStockExpiry);

                Carbon::setTestNow(Carbon::now('Asia/Kolkata')->addSeconds(220));
                if ($heartbeat !== null) {
                    $heartbeat();
                }
                $this->assertTrue(ScanLock::renew('stock_scanner_scan', $scan->scan_reference, $lockTtl));

                Carbon::setTestNow(Carbon::now('Asia/Kolkata')->addSeconds(220)); // +440s > 330s original TTL!
                if ($heartbeat !== null) {
                    $heartbeat();
                }
                $this->assertTrue(ScanLock::renew('stock_scanner_scan', $scan->scan_reference, $lockTtl));

                $renewedStockExpiry = (int) DB::table('cache_locks')->where('key', $stockDbKey)->value('expiration');
                $renewedScanExpiry = ScanLock::where('lock_key', 'stock_scanner_scan')->value('expires_at');

                $stockLockRenewedPast330s = $renewedStockExpiry > $initialStockExpiry && $renewedStockExpiry > Carbon::now()->getTimestamp();
                $scanLockRenewedPast330s = Carbon::parse($renewedScanExpiry)->gt(Carbon::parse($initialScanExpiry));

                ScanLock::release('stock_scanner_scan', $scan->scan_reference);
                $scan->update(['scan_status' => 'completed', 'market_direction' => 'BULLISH']);
                return $scan;
            });
        $this->app->instance(StockScanOrchestrator::class, $realOrch);

        // Exercise real IntradayCandleService loop calling heartbeat across symbols past 270s
        Http::fake([
            'api.groww.in/v1/historical/candles*' => function () {
                Carbon::setTestNow(Carbon::now('Asia/Kolkata')->addSeconds(60));
                return Http::response([
                    'status' => 'SUCCESS',
                    'payload' => ['candles' => [['2026-12-16T09:15:00', 100, 102, 99, 101, 5000]]],
                ], 200);
            },
        ]);
        ScanSetting::setEncrypted('groww_access_token', 'test_token');
        ScanSetting::set('groww_last_token_update', $baseNow->toDateTimeString());

        $candleSpy = new class($cycleLockRenewedPast270s, $cycleDbKey) extends IntradayCandleService {
            public bool $flag;
            public string $cycleDbKey;
            public function __construct(bool &$flag, string $cycleDbKey) {
                parent::__construct();
                $this->flag = &$flag;
                $this->cycleDbKey = $cycleDbKey;
            }
            public function collectCompletedCandles(IntradayTradingSession $session, ?Carbon $asOfIst = null, ?array $injectedCandles = null, ?callable $heartbeat = null): array {
                $initialCycleExpiry = (int) DB::table('cache_locks')->where('key', $this->cycleDbKey)->value('expiration');
                $res = parent::collectCompletedCandles($session, $asOfIst, $injectedCandles, $heartbeat);
                $renewedCycleExpiry = (int) DB::table('cache_locks')->where('key', $this->cycleDbKey)->value('expiration');
                $this->flag = ($initialCycleExpiry > 0 && $renewedCycleExpiry > $initialCycleExpiry && $renewedCycleExpiry > Carbon::now()->getTimestamp());
                return $res;
            }
        };
        $this->app->instance(IntradayCandleService::class, $candleSpy);
        $this->app->instance(IntradaySignalProcessor::class, new IntradaySignalProcessor());

        $this->artisan("intraday:recover --date={$this->tradingDate}")->assertExitCode(0);

        $this->assertTrue($stockLockRenewedPast330s);
        $this->assertTrue($scanLockRenewedPast330s);
        $this->assertTrue($cycleLockRenewedPast270s);

        Carbon::setTestNow();
    }

    public function test_owner_mismatch_prevents_releasing_another_process_lock(): void
    {
        config(['cache.default' => 'database']);
        $base = Carbon::parse("{$this->tradingDate} 09:20:00", 'Asia/Kolkata');
        Carbon::setTestNow($base);

        // 1. DatabaseLock owner mismatch check
        $key = "intraday_recover_{$this->tradingDate}";
        $lockA = Cache::store('database')->lock($key, 10, 'OWNER_A');
        $this->assertTrue($lockA->get());

        // Advance past expiration; Owner B reclaims the expired lock
        Carbon::setTestNow($base->copy()->addSeconds(15));
        $lockB = Cache::store('database')->lock($key, 360, 'OWNER_B');
        $this->assertTrue($lockB->get());

        // Stale Owner A's finally-block release() must not delete Owner B's lock
        $this->assertFalse($lockA->release());

        $lockC = Cache::store('database')->lock($key, 360, 'OWNER_C');
        $this->assertFalse($lockC->get());
        $this->assertTrue($lockB->release());

        // 2. ScanLock owner mismatch on renew() and release()
        $this->assertTrue(ScanLock::acquire('stock_scanner_scan', 'SCAN-A', 10));
        Carbon::setTestNow($base->copy()->addSeconds(30));
        $this->assertTrue(ScanLock::acquire('stock_scanner_scan', 'SCAN-B', 330));

        $this->assertFalse(ScanLock::renew('stock_scanner_scan', 'SCAN-A', 330));
        $this->assertFalse(ScanLock::release('stock_scanner_scan', 'SCAN-A'));
        $this->assertTrue(ScanLock::renew('stock_scanner_scan', 'SCAN-B', 330));
        $this->assertTrue(ScanLock::release('stock_scanner_scan', 'SCAN-B'));

        Carbon::setTestNow();
    }

    public function test_expired_abandoned_locks_are_reclaimable(): void
    {
        config(['cache.default' => 'database']);
        $base = Carbon::parse("{$this->tradingDate} 09:16:00", 'Asia/Kolkata');
        Carbon::setTestNow($base);

        // Simulate abandoned locks from SIGKILLed recovery & workers
        Cache::store('database')->lock("intraday_recover_{$this->tradingDate}", 360)->get();
        Cache::store('database')->lock("laravel-queue-overlap:intraday_init_{$this->tradingDate}", 210)->get();
        Cache::store('database')->lock(IntradayRecover::STOCK_SELECTION_OVERLAP_KEY, 330)->get();
        Cache::store('database')->lock("laravel-queue-overlap:intraday_cycle_{$this->tradingDate}", 270)->get();
        ScanLock::acquire('stock_scanner_scan', 'KILLED-SCAN', 330);

        // Advance past longest abandoned lock TTL (360s) -> at +365s all are expired and reclaimable
        Carbon::setTestNow($base->copy()->addSeconds(365));

        $this->app->instance(PreviousTradingDayLevelService::class, $this->mockStrictSyncOnce());

        $orchMock = $this->createMock(StockScanOrchestrator::class);
        $orchMock->expects($this->once())->method('execute')->willReturnCallback(function () {
            $this->assertTrue(ScanLock::acquire('stock_scanner_scan', 'RECLAIMED-SCAN', 330));
            ScanLock::release('stock_scanner_scan', 'RECLAIMED-SCAN');
            return StockScan::create([
                'scan_reference' => 'RECLAIMED-SCAN',
                'scan_date' => $this->tradingDate,
                'scan_type' => 'cron',
                'scan_status' => 'completed',
                'market_direction' => 'BULLISH',
            ]);
        });
        $this->app->instance(StockScanOrchestrator::class, $orchMock);

        $processorMock = $this->createMock(IntradaySignalProcessor::class);
        $processorMock->expects($this->once())->method('processCycle')->willReturn(['status' => 'PROCESSED']);
        $this->app->instance(IntradaySignalProcessor::class, $processorMock);

        $this->artisan("intraday:recover --date={$this->tradingDate}")->assertExitCode(0);

        Carbon::setTestNow();
    }

    public function test_unsupported_cache_drivers_fail_safely(): void
    {
        // 1. Register a custom store returning generic CacheLock (whose Lock::refresh() throws RuntimeException)
        Cache::extend('unrenewable_test_driver', function ($app) {
            $store = new class extends ArrayStore implements LockProvider {
                public function lock($name, $seconds = 0, $owner = null): CacheLock {
                    return new CacheLock($this, $name, $seconds, $owner);
                }
            };
            return new CacheRepository($store);
        });
        config(['cache.stores.unrenewable_test_driver' => ['driver' => 'unrenewable_test_driver']]);
        config(['cache.default' => 'unrenewable_test_driver']);

        $levelNever = $this->createMock(PreviousTradingDayLevelService::class);
        $levelNever->expects($this->never())->method('syncForSession');
        $this->app->instance(PreviousTradingDayLevelService::class, $levelNever);

        $this->artisan("intraday:recover --date={$this->tradingDate}")
            ->expectsOutputToContain('does not support owner-verified lock renewal')
            ->assertExitCode(1);

        // 2. Null cache driver (NoLock) also fails safely rather than running without mutual exclusion
        config(['cache.default' => 'null']);
        $this->artisan("intraday:recover --date={$this->tradingDate}")
            ->expectsOutputToContain('does not support owner-verified lock renewal')
            ->assertExitCode(1);
    }

    public function test_missing_previous_day_levels_prevent_stock_selection_and_strategy_processing(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:35:00", 'Asia/Kolkata'));

        // Never allow silent syncForSession() calls during stock selection or strategy processing
        $levelNever = $this->createMock(PreviousTradingDayLevelService::class);
        $levelNever->expects($this->never())->method('syncForSession');
        $this->app->instance(PreviousTradingDayLevelService::class, $levelNever);

        $manager = app(IntradaySessionManager::class);
        $processor = app(IntradaySignalProcessor::class);
        $finalizer = app(IntradaySessionFinalizer::class);

        // 1. Completely missing session & levels blocks stock selection cleanly
        try {
            $manager->runScheduledStockSelection('09:20', $this->tradingDate);
            $this->fail('Expected IncompleteInitializationException for uninitialized session.');
        } catch (IncompleteInitializationException $e) {
            $this->assertStringContainsString('missing previous trading-day levels', $e->getMessage());
        }
        $this->assertEquals(0, StockScan::whereDate('scan_date', $this->tradingDate)->count());
        $this->assertEquals('FAILED', IntradayAutomationLog::where('job_type', 'STOCK_SELECTION_SCAN')->latest('id')->value('status'));

        // 2. Partial previous-day levels (only RELIANCE out of 7 F&O stocks) blocks processCycle & finalize
        $session = IntradayTradingSession::create([
            'trading_date' => $this->tradingDate,
            'session_status' => IntradayTradingSession::STATUS_RUNNING,
            'market_direction' => 'BULLISH',
        ]);
        $reliance = Stock::where('symbol', 'RELIANCE')->first();
        IntradayPreviousDayLevel::create([
            'intraday_session_id' => $session->id,
            'trading_date' => $this->tradingDate,
            'stock_id' => $reliance->id,
            'symbol' => 'RELIANCE',
            'previous_trading_date' => '2026-12-15',
            'previous_high' => 1000.0,
            'previous_low' => 980.0,
        ]);

        try {
            $processor->processCycle($session, Carbon::now('Asia/Kolkata'));
            $this->fail('Expected IncompleteInitializationException for partial levels.');
        } catch (IncompleteInitializationException $e) {
            $this->assertStringContainsString('6 F&O symbol(s)', $e->getMessage());
        }

        // Finalizer must NOT mark incomplete session COMPLETED
        try {
            $finalizer->finalize($session);
            $this->fail('Expected IncompleteInitializationException in finalizer.');
        } catch (IncompleteInitializationException) {
            // Expected
        }
        $this->assertNotEquals(IntradayTradingSession::STATUS_COMPLETED, $session->fresh()->session_status);

        Carbon::setTestNow();
    }

    public function test_no_hidden_sync_for_session_calls_from_step_b_or_step_c(): void
    {
        config(['cache.default' => 'database']);
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:36:00", 'Asia/Kolkata'));

        // syncForSession may ONLY execute once (inside Step A under intraday_init_{$date}); never in Step B or Step C
        $this->app->instance(PreviousTradingDayLevelService::class, $this->mockStrictSyncOnce());

        $slotRuns = 0;
        $orchMock = $this->createMock(StockScanOrchestrator::class);
        $orchMock->expects($this->exactly(3))
            ->method('execute')
            ->willReturnCallback(function () use (&$slotRuns) {
                $slotRuns++;
                return StockScan::create([
                    'scan_reference' => 'SCAN-NO-HIDDEN-' . $slotRuns,
                    'scan_date' => $this->tradingDate,
                    'scan_type' => 'cron',
                    'scan_status' => 'completed',
                    'market_direction' => 'BULLISH',
                ]);
            });
        $this->app->instance(StockScanOrchestrator::class, $orchMock);

        $processorMock = $this->createMock(IntradaySignalProcessor::class);
        $processorMock->expects($this->once())->method('processCycle')->willReturn(['status' => 'PROCESSED']);
        $this->app->instance(IntradaySignalProcessor::class, $processorMock);

        $this->artisan("intraday:recover --date={$this->tradingDate}")->assertExitCode(0);

        Carbon::setTestNow();
    }

    public function test_recovery_retries_incomplete_initialization_safely(): void
    {
        config(['cache.default' => 'database']);
        $now = Carbon::parse("{$this->tradingDate} 09:22:00", 'Asia/Kolkata');
        Carbon::setTestNow($now);

        ScanSetting::setEncrypted('groww_access_token', 'test_token');
        ScanSetting::set('groww_last_token_update', $now->toDateTimeString());
        ScanSetting::set('api_retry_count', 0);

        $growwRecovered = false;
        $fetchedOnRetry = [];

        Http::fake(function ($request) use (&$growwRecovered, &$fetchedOnRetry) {
            $sym = $request['groww_symbol'] ?? '';
            $interval = $request['candle_interval'] ?? '';

            if (!$growwRecovered) {
                if (in_array($sym, ['NSE-DLF', 'NSE-ITC', 'NSE-SBIN'], true)) {
                    return Http::response([
                        'status' => 'SUCCESS',
                        'payload' => ['candles' => [['2026-12-15T00:00:00', 980, 1000, 975, 995, 100000]]],
                    ], 200);
                }
                return Http::response(['status' => 'ERROR'], 500);
            }

            if ($interval === '1day') {
                $fetchedOnRetry[] = $sym;
                return Http::response([
                    'status' => 'SUCCESS',
                    'payload' => ['candles' => [['2026-12-15T00:00:00', 980, 1000, 975, 995, 100000]]],
                ], 200);
            }

            return Http::response(['status' => 'SUCCESS', 'payload' => ['candles' => []]], 200);
        });

        $orchNever = $this->createMock(StockScanOrchestrator::class);
        $orchNever->expects($this->never())->method('execute');
        $this->app->instance(StockScanOrchestrator::class, $orchNever);

        $this->artisan("intraday:recover --date={$this->tradingDate}")
            ->expectsOutputToContain('missing previous trading-day levels for 4 F&O symbol(s)')
            ->assertExitCode(1);

        $session = IntradayTradingSession::where('trading_date', $this->tradingDate)->first();
        $this->assertNotNull($session);
        $this->assertSame(IntradayTradingSession::STATUS_FAILED, $session->session_status);
        $this->assertEquals(3, IntradayPreviousDayLevel::where('trading_date', $this->tradingDate)->count());

        // Attempt 2: Groww recovers; retry skips the 3 existing symbols cleanly and finishes only the missing 4
        $growwRecovered = true;

        $orchMock = $this->createMock(StockScanOrchestrator::class);
        $orchMock->expects($this->once())->method('execute')->willReturnCallback(function () {
            return StockScan::create([
                'scan_reference' => 'SCAN-RECOVERED-AFTER-INIT',
                'scan_date' => $this->tradingDate,
                'scan_type' => 'cron',
                'scan_status' => 'completed',
                'market_direction' => 'BULLISH',
            ]);
        });
        $this->app->instance(StockScanOrchestrator::class, $orchMock);

        $processorMock = $this->createMock(IntradaySignalProcessor::class);
        $processorMock->expects($this->once())->method('processCycle')->willReturn(['status' => 'PROCESSED']);
        $this->app->instance(IntradaySignalProcessor::class, $processorMock);

        $this->artisan("intraday:recover --date={$this->tradingDate}")->assertExitCode(0);

        $this->assertSame(IntradayTradingSession::STATUS_RUNNING, $session->fresh()->session_status);
        $this->assertEquals(7, IntradayPreviousDayLevel::where('trading_date', $this->tradingDate)->count());
        $this->assertCount(4, array_unique($fetchedOnRetry));
        $this->assertNotContains('NSE-DLF', $fetchedOnRetry);
        $this->assertNotContains('NSE-ITC', $fetchedOnRetry);
        $this->assertNotContains('NSE-SBIN', $fetchedOnRetry);

        Carbon::setTestNow();
    }

    public function test_same_owner_renewal_after_lease_expiration_fails(): void
    {
        config(['cache.default' => 'database']);
        $base = Carbon::parse("{$this->tradingDate} 09:20:00", 'Asia/Kolkata');
        Carbon::setTestNow($base);

        // 1. DatabaseLock via RenewableLock: same owner, expired (not overwritten by anyone else)
        $key = "intraday_recover_{$this->tradingDate}";
        $lease = new RenewableLock(Cache::store('database')->lock($key, 10, 'SAME_OWNER'), $key, 10);
        $this->assertTrue($lease->acquire());

        // Advance past 10s lease expiration without any competing process modifying owner
        Carbon::setTestNow($base->copy()->addSeconds(15));

        $thrown = false;
        try {
            $lease->renewOrFail();
        } catch (RecoveryLockException $e) {
            $thrown = true;
            $this->assertStringContainsString('Lost ownership or failed to renew lock', $e->getMessage());
        }
        $this->assertTrue($thrown, 'Same-owner renewal after lease expiration must fail.');
        $lease->release();

        // 2. ScanLock::renew must fail after expiration and must not resurrect expired lock
        $this->assertTrue(ScanLock::acquire('stock_scanner_scan', 'SCAN-SAME-EXP', 10));
        Carbon::setTestNow(Carbon::now('Asia/Kolkata')->addSeconds(15));
        $this->assertFalse(ScanLock::renew('stock_scanner_scan', 'SCAN-SAME-EXP', 300));
        $this->assertTrue(ScanLock::acquire('stock_scanner_scan', 'SCAN-NEW-OWNER', 300));
        ScanLock::release('stock_scanner_scan', 'SCAN-NEW-OWNER');

        Carbon::setTestNow();
    }

    public function test_heartbeat_failure_prevents_provider_diagnostic_and_status_writes(): void
    {
        ScanSetting::setEncrypted('groww_access_token', 'test_token');
        ScanSetting::set('groww_last_token_update', Carbon::now('Asia/Kolkata')->toDateTimeString());
        ScanSetting::set('groww_last_connection_status', 'UNSET');
        ScanSetting::set('groww_last_api_error', 'NONE');
        MarketDataLog::query()->delete();
        ScannerExecutionLog::query()->delete();

        $provider = new GrowwMarketDataProvider();

        // 1. Quote HTTP 401/200 response followed by heartbeat failure -> abort BEFORE DB logs/settings writes
        Http::fake([
            'api.groww.in/v1/live-data/quote*' => Http::response(['status' => 'FAILURE'], 401),
        ]);

        try {
            $provider->getQuote('RELIANCE', 'CASH', 'NSE', null, function (): void {
                throw new RecoveryLockException('Lock lost after quote response');
            });
            $this->fail('Expected RecoveryLockException.');
        } catch (RecoveryLockException $e) {
            $this->assertSame('Lock lost after quote response', $e->getMessage());
        }

        $this->assertEquals(0, MarketDataLog::count());
        $this->assertEquals(0, ScannerExecutionLog::count());
        $this->assertSame('UNSET', ScanSetting::get('groww_last_connection_status'));
        $this->assertSame('NONE', ScanSetting::get('groww_last_api_error'));

        // 2. Historical candles HTTP response followed by heartbeat failure -> abort BEFORE DB logs/settings writes
        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::response(['status' => 'FAILURE'], 500),
        ]);

        try {
            $provider->getHistoricalCandles('NSE-RELIANCE', '2026-12-16 09:15:00', '2026-12-16 09:20:00', '5minute', 'CASH', 'NSE', null, function (): void {
                throw new RecoveryLockException('Lock lost after candle response');
            });
            $this->fail('Expected RecoveryLockException.');
        } catch (RecoveryLockException $e) {
            $this->assertSame('Lock lost after candle response', $e->getMessage());
        }

        $this->assertEquals(0, MarketDataLog::count());
        $this->assertEquals(0, ScannerExecutionLog::count());
        $this->assertSame('UNSET', ScanSetting::get('groww_last_connection_status'));
        $this->assertSame('NONE', ScanSetting::get('groww_last_api_error'));
    }

    public function test_no_final_retry_backoff_sleep_after_last_attempt(): void
    {
        ScanSetting::setEncrypted('groww_access_token', 'test_token');
        ScanSetting::set('groww_last_token_update', Carbon::now('Asia/Kolkata')->toDateTimeString());
        ScanSetting::set('api_retry_count', 0); // Single attempt only -> before fix slept 200ms after last attempt!

        Http::fake([
            'api.groww.in/v1/live-data/quote*' => Http::response(['status' => 'ERROR'], 500),
            'api.groww.in/v1/historical/candles*' => Http::response(['status' => 'ERROR'], 429),
        ]);

        $provider = new GrowwMarketDataProvider();

        $t0 = microtime(true);
        $qRes = $provider->getQuote('RELIANCE');
        $qElapsed = microtime(true) - $t0;
        $this->assertFalse($qRes['success']);
        $this->assertLessThan(0.15, $qElapsed, 'getQuote slept after final retry attempt.');

        $t1 = microtime(true);
        $cRes = $provider->getHistoricalCandles('NSE-RELIANCE', '2026-12-16 09:15:00', '2026-12-16 09:20:00');
        $cElapsed = microtime(true) - $t1;
        $this->assertFalse($cRes['success']);
        $this->assertLessThan(0.15, $cElapsed, 'getHistoricalCandles slept after final retry attempt.');
    }

    public function test_strategy_processing_stops_after_heartbeat_failure_without_signal_or_status_writes(): void
    {
        $session = $this->seedCompletePreviousDayLevels($this->tradingDate);
        $session->update([
            'market_direction' => 'BULLISH',
            'strategy_2_status' => 'WAITING',
        ]);

        // Populate qualifying Strategy 2 inside candles for two stocks (DLF and ITC)
        foreach (['DLF', 'ITC'] as $sym) {
            $st = Stock::where('symbol', $sym)->first();
            $c1Start = Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata');
            $c2Start = Carbon::parse("{$this->tradingDate} 09:20:00", 'Asia/Kolkata');
            $c3Start = Carbon::parse("{$this->tradingDate} 09:25:00", 'Asia/Kolkata');

            IntradayCandle::create([
                'intraday_session_id' => $session->id, 'trading_date' => $this->tradingDate, 'stock_id' => $st->id,
                'symbol' => $sym, 'stock_name' => $sym, 'candle_start_at' => $c1Start, 'candle_end_at' => $c1Start->copy()->addMinutes(5),
                'interval_minutes' => 5, 'open' => 995, 'high' => 1012, 'low' => 994, 'close' => 1010, 'volume' => 15000, 'is_complete' => true,
            ]);
            IntradayCandle::create([
                'intraday_session_id' => $session->id, 'trading_date' => $this->tradingDate, 'stock_id' => $st->id,
                'symbol' => $sym, 'stock_name' => $sym, 'candle_start_at' => $c2Start, 'candle_end_at' => $c2Start->copy()->addMinutes(5),
                'interval_minutes' => 5, 'open' => 1010, 'high' => 1020, 'low' => 1005, 'close' => 1018, 'volume' => 12000, 'is_complete' => true,
            ]);
            IntradayCandle::create([
                'intraday_session_id' => $session->id, 'trading_date' => $this->tradingDate, 'stock_id' => $st->id,
                'symbol' => $sym, 'stock_name' => $sym, 'candle_start_at' => $c3Start, 'candle_end_at' => $c3Start->copy()->addMinutes(5),
                'interval_minutes' => 5, 'open' => 1017, 'high' => 1019, 'low' => 1006, 'close' => 1008, 'volume' => 6000, 'is_complete' => true,
            ]);
        }

        $strategy2 = app(\App\Services\Intraday\IntradayStrategy2InsideCandle::class);
        $asOf = Carbon::parse("{$this->tradingDate} 09:30:00", 'Asia/Kolkata');

        // Allow entry + first symbol + first signal write, then fail heartbeat before second symbol's signal/status write
        $calls = 0;
        try {
            $strategy2->evaluateSession($session, $asOf, function () use (&$calls): void {
                $calls++;
                if ($calls >= 4) {
                    throw new RecoveryLockException('Ownership lost mid-strategy loop');
                }
            });
            $this->fail('Expected RecoveryLockException during Strategy 2 loop.');
        } catch (RecoveryLockException $e) {
            $this->assertSame('Ownership lost mid-strategy loop', $e->getMessage());
        }

        $this->assertEquals(1, IntradaySignal::where('trading_date', $this->tradingDate)->count());
        $this->assertSame('WAITING', $session->fresh()->strategy_2_status);
    }

    public function test_delayed_active_initialization_releases_downstream_jobs_without_burning_max_exceptions(): void
    {
        config(['queue.default' => 'database', 'cache.default' => 'database']);
        $baseNow = Carbon::parse("{$this->tradingDate} 09:20:00", 'Asia/Kolkata');
        Carbon::setTestNow($baseNow);

        // Initialization is actively running (holds intraday_init_{$date})
        $initKey = IntradayRecover::INIT_OVERLAP_KEY_PREFIX . $this->tradingDate;
        $initLock = Cache::store('database')->lock($initKey, 210);
        $this->assertTrue($initLock->get());

        $processorNever = $this->createMock(IntradaySignalProcessor::class);
        $processorNever->expects($this->never())->method('processCycle');
        $this->app->instance(IntradaySignalProcessor::class, $processorNever);

        dispatch(new ProcessIntradayCandlesAndStrategiesJob($this->tradingDate, "{$this->tradingDate} 09:20:00"));
        dispatch(new FinalizeIntradaySessionJob($this->tradingDate));

        $worker = app('queue.worker');
        $options = new WorkerOptions(maxTries: 0, timeout: 240);

        // Run 6 releases (> maxExceptions = 3) while init lock is held -> 0 failed_jobs, both remain queued
        for ($i = 0; $i < 6; $i++) {
            DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
            $worker->runNextJob('database', 'intraday', $options);
        }

        $this->assertEquals(0, DB::table('failed_jobs')->count());
        $this->assertEquals(2, DB::table('jobs')->count());

        // Initialization completes and releases lock -> downstream jobs execute cleanly
        $initLock->release();
        $session = $this->seedCompletePreviousDayLevels($this->tradingDate);
        $session->update(['market_direction' => 'BULLISH']);

        $realProcessor = $this->createMock(IntradaySignalProcessor::class);
        $realProcessor->expects($this->exactly(2))->method('processCycle')->willReturn(['status' => 'PROCESSED']);
        $this->app->instance(IntradaySignalProcessor::class, $realProcessor);

        for ($i = 0; $i < 2; $i++) {
            DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
            $worker->runNextJob('database', 'intraday', $options);
        }

        $this->assertEquals(0, DB::table('failed_jobs')->count());
        $this->assertEquals(0, DB::table('jobs')->count());

        Carbon::setTestNow();
    }

    public function test_genuinely_failed_initialization_stops_retrying_safely_after_max_exceptions(): void
    {
        config(['queue.default' => 'database', 'cache.default' => 'database']);
        $baseNow = Carbon::parse("{$this->tradingDate} 09:25:00", 'Asia/Kolkata');
        Carbon::setTestNow($baseNow);

        // Initialization lock is NOT held, and levels are missing -> genuine init failure
        dispatch(new ProcessIntradayCandlesAndStrategiesJob($this->tradingDate, "{$this->tradingDate} 09:25:00"));

        for ($i = 0; $i < 3; $i++) {
            DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
            $this->artisan('queue:work', [
                'connection' => 'database',
                '--queue' => 'intraday',
                '--once' => true,
                '--tries' => 0,
                '--timeout' => 240,
            ])->assertSuccessful();
        }

        $this->assertEquals(1, DB::table('failed_jobs')->count());
        $this->assertEquals(0, DB::table('jobs')->count());

        Carbon::setTestNow();
    }

    public function test_initialize_intraday_session_job_renews_overlap_lease_during_sync(): void
    {
        config(['queue.default' => 'database', 'cache.default' => 'database']);
        $baseNow = Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata');
        Carbon::setTestNow($baseNow);

        $chunkKey = "laravel-queue-overlap:intraday_init_chunk_{$this->tradingDate}_0";
        $chunkDbKey = Cache::store('database')->getPrefix() . $chunkKey;
        $blockedPast260s = false;
        $expiryExtended = false;

        $levelMock = $this->createMock(PreviousTradingDayLevelService::class);
        $levelMock->expects($this->once())
            ->method('syncSymbolsForSession')
            ->willReturnCallback(function (IntradayTradingSession $session, array $symbols, $injected, $heartbeat) use (&$blockedPast260s, &$expiryExtended, $chunkKey, $chunkDbKey) {
                $this->assertNotNull($heartbeat, 'SyncPreviousDayLevelsChunkJob must pass a renewable heartbeat.');
                $initialExpiry = (int) DB::table('cache_locks')->where('key', $chunkDbKey)->value('expiration');

                // Advance +180s -> renew, then +120s (+300s > original 260s expiry!) -> renew again
                Carbon::setTestNow(Carbon::now('Asia/Kolkata')->addSeconds(180));
                $heartbeat();
                Carbon::setTestNow(Carbon::now('Asia/Kolkata')->addSeconds(120));
                $heartbeat();

                $renewedExpiry = (int) DB::table('cache_locks')->where('key', $chunkDbKey)->value('expiration');
                $expiryExtended = $renewedExpiry > $initialExpiry && $renewedExpiry > Carbon::now()->getTimestamp();

                // Second acquisition attempt at +300s must still be blocked
                $probe = Cache::store('database')->lock($chunkKey, 260);
                $blockedPast260s = !$probe->get();
                if (!$blockedPast260s) {
                    $probe->release();
                }

                $this->seedCompletePreviousDayLevels($this->tradingDate, $session);
                return [
                    'completed' => true,
                    'stop_reason' => null,
                    'cooldown_remaining_seconds' => 0.0,
                    'total' => 7,
                    'stored' => 7,
                    'skipped_existing' => 0,
                    'missing' => [],
                    'errors' => [],
                ];
            });
        $this->app->instance(PreviousTradingDayLevelService::class, $levelMock);

        dispatch(new InitializeIntradaySessionJob($this->tradingDate));
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 180));

        // Drain the queued chunk job
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 240));

        $this->assertTrue($expiryExtended);
        $this->assertTrue($blockedPast260s);
        $this->assertEquals(0, DB::table('jobs')->count());
        $this->assertEquals(0, DB::table('failed_jobs')->count());

        Carbon::setTestNow();
    }

    public function test_shared_cross_worker_groww_rate_limiter_enforces_global_budget_and_post_wait_heartbeat(): void
    {
        config(['cache.default' => 'database']);

        $stockWorkerLimiter = new GrowwRateLimiter(10, 300, 'database');
        $intradayWorkerLimiter = new GrowwRateLimiter(10, 300, 'database');
        $stockWorkerLimiter->reset();

        $t0 = 1765857600.0;
        // Worker A takes 6, Worker B takes 4 -> 10/sec global budget exhausted across processes
        for ($i = 0; $i < 6; $i++) {
            $this->assertTrue($stockWorkerLimiter->tryAcquireSlot($t0 + ($i * 0.01))['allowed']);
        }
        for ($i = 0; $i < 4; $i++) {
            $this->assertTrue($intradayWorkerLimiter->tryAcquireSlot($t0 + 0.1 + ($i * 0.01))['allowed']);
        }

        // 11th request from Worker A inside same 1-second window must be blocked
        $blockedSec = $stockWorkerLimiter->tryAcquireSlot($t0 + 0.2);
        $this->assertFalse($blockedSec['allowed']);
        $this->assertGreaterThan(500_000, $blockedSec['wait_micros']);

        // Also enforce shared 300/min ceiling across workers spread over > 30s (at <= 10/sec each)
        $stockWorkerLimiter->reset();
        for ($i = 0; $i < 300; $i++) {
            $ts = $t0 + ($i * 0.15); // 45s window, ~6.6 req/s (< 10/s)
            $limiter = ($i % 2 === 0) ? $stockWorkerLimiter : $intradayWorkerLimiter;
            $this->assertTrue($limiter->tryAcquireSlot($ts)['allowed'], "Failed at request {$i}");
        }
        $blockedMin = $intradayWorkerLimiter->tryAcquireSlot($t0 + 45.1);
        $this->assertFalse($blockedMin['allowed']);
        $this->assertGreaterThan(14_000_000, $blockedMin['wait_micros']);

        // Heartbeat executes immediately after real rate-limit sleep and before HTTP call
        $smallLimiter = new GrowwRateLimiter(2, 100, 'database');
        $smallLimiter->reset();
        $smallLimiter->throttle();
        $smallLimiter->throttle();

        $postWaitHeartbeatRan = false;
        $smallLimiter->throttle(function () use (&$postWaitHeartbeatRan): void {
            $postWaitHeartbeatRan = true;
        });
        $this->assertTrue($postWaitHeartbeatRan);

        // If heartbeat fails after waiting, exception aborts before HTTP call proceeds
        $smallLimiter->reset();
        $smallLimiter->throttle();
        $smallLimiter->throttle();
        Http::fake(['*' => Http::response(['status' => 'SUCCESS'], 200)]);
        ScanSetting::setEncrypted('groww_access_token', 'test_token');
        ScanSetting::set('groww_last_token_update', Carbon::now('Asia/Kolkata')->toDateTimeString());
        $provider = new GrowwMarketDataProvider(null, $smallLimiter);
        try {
            $provider->getQuote('RELIANCE', 'CASH', 'NSE', null, function (): void {
                throw new RecoveryLockException('Abort right after rate-limit wait');
            });
            $this->fail('Expected RecoveryLockException.');
        } catch (RecoveryLockException $e) {
            $this->assertSame('Abort right after rate-limit wait', $e->getMessage());
        }
        Http::assertNothingSent();

        // Unsupported cache drivers fail safely when outside testing environment (no silent process-local fallback)
        $prevEnv = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            config(['cache.default' => 'array']);
            try {
                (new GrowwRateLimiter(10, 300, 'array'))->tryAcquireSlot();
                $this->fail('Expected RuntimeException for ArrayStore in production.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('atomic cross-process cache store', $e->getMessage());
            }

            config(['cache.default' => 'null']);
            try {
                (new GrowwRateLimiter(10, 300, 'null'))->tryAcquireSlot();
                $this->fail('Expected RuntimeException for NullStore in production.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('atomic cross-process cache store', $e->getMessage());
            }
        } finally {
            $this->app['env'] = $prevEnv;
        }
    }

    public function test_scan_lock_timestamps_are_consistent_under_utc_and_asia_kolkata_timezones(): void
    {
        $prevAppTz = config('app.timezone');
        $prevPhpTz = date_default_timezone_get();

        try {
            foreach (['Asia/Kolkata', 'UTC'] as $tz) {
                config(['app.timezone' => $tz]);
                date_default_timezone_set($tz);

                DB::table('scan_locks')->delete();
                $t0 = Carbon::parse("{$this->tradingDate} 09:20:00", 'Asia/Kolkata');
                Carbon::setTestNow($t0);

                $this->assertTrue(ScanLock::acquire('stock_scanner_scan', "OWNER-{$tz}", 330));
                $this->assertTrue(ScanLock::isActive('stock_scanner_scan'));

                $lock = ScanLock::where('lock_key', 'stock_scanner_scan')->first();
                $this->assertEquals(330, Carbon::now()->diffInSeconds($lock->expires_at));

                // Renew at +200s -> expires_at becomes +530s from t0
                Carbon::setTestNow($t0->copy()->addSeconds(200));
                $this->assertTrue(ScanLock::isActive('stock_scanner_scan'));
                $this->assertTrue(ScanLock::renew('stock_scanner_scan', "OWNER-{$tz}", 330));

                $renewed = ScanLock::where('lock_key', 'stock_scanner_scan')->first();
                $this->assertEquals(330, Carbon::now()->diffInSeconds($renewed->expires_at));

                // Expire past +530s -> inactive, cannot renew/resurrect, release cleans up cleanly
                Carbon::setTestNow($t0->copy()->addSeconds(535));
                $this->assertFalse(ScanLock::isActive('stock_scanner_scan'));
                $this->assertFalse(ScanLock::renew('stock_scanner_scan', "OWNER-{$tz}", 330));

                $this->assertTrue(ScanLock::acquire('stock_scanner_scan', "NEW-OWNER-{$tz}", 600));
                $this->assertTrue(ScanLock::release('stock_scanner_scan', "NEW-OWNER-{$tz}"));
                $this->assertFalse(ScanLock::isActive('stock_scanner_scan'));
            }
        } finally {
            Carbon::setTestNow();
            config(['app.timezone' => $prevAppTz]);
            date_default_timezone_set($prevPhpTz);
        }
    }

    public function test_groww_provider_validates_and_clamps_timeout_and_retry_configuration(): void
    {
        ScannerExecutionLog::query()->delete();

        // 1. Valid defaults stay intact and within shortest 210s lease
        ScanSetting::set('api_request_timeout_seconds', '10');
        ScanSetting::set('api_retry_count', '2');
        $validProvider = new GrowwMarketDataProvider();
        $this->assertSame(10, $validProvider->getTimeout());
        $this->assertSame(2, $validProvider->getRetryCount());
        $this->assertLessThanOrEqual(
            GrowwMarketDataProvider::SHORTEST_LEASE_SECONDS,
            GrowwMarketDataProvider::calculateWorstCaseBlockingSeconds($validProvider->getTimeout(), $validProvider->getRetryCount())
        );

        // 2. Excessive DB settings are safely clamped + logged so worst-case never exceeds 210s
        ScanSetting::set('api_request_timeout_seconds', '180');
        ScanSetting::set('api_retry_count', '12');
        $clampedProvider = new GrowwMarketDataProvider();
        $this->assertSame(GrowwMarketDataProvider::MAX_TIMEOUT_SECONDS, $clampedProvider->getTimeout());
        $this->assertSame(GrowwMarketDataProvider::MAX_RETRY_COUNT, $clampedProvider->getRetryCount());
        $this->assertLessThanOrEqual(
            GrowwMarketDataProvider::SHORTEST_LEASE_SECONDS,
            GrowwMarketDataProvider::calculateWorstCaseBlockingSeconds($clampedProvider->getTimeout(), $clampedProvider->getRetryCount())
        );
        $this->assertGreaterThanOrEqual(2, ScannerExecutionLog::where('log_category', 'CONFIG')->count());

        // 3. Invalid non-numeric and sub-minimum values are safely clamped/defaulted + logged
        ScannerExecutionLog::query()->delete();
        ScanSetting::set('api_request_timeout_seconds', 'invalid_sec');
        ScanSetting::set('api_retry_count', '-5');
        $invalidProvider = new GrowwMarketDataProvider();
        $this->assertSame(GrowwMarketDataProvider::DEFAULT_TIMEOUT_SECONDS, $invalidProvider->getTimeout());
        $this->assertSame(GrowwMarketDataProvider::MIN_RETRY_COUNT, $invalidProvider->getRetryCount());
        $this->assertGreaterThanOrEqual(2, ScannerExecutionLog::where('log_category', 'CONFIG')->count());
    }

    public function test_manual_cli_commands_coordinate_with_queue_worker_overlap_locks(): void
    {
        config(['cache.default' => 'database']);
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:35:00", 'Asia/Kolkata'));
        $session = $this->seedCompletePreviousDayLevels($this->tradingDate);
        $session->update(['market_direction' => 'BULLISH']);

        // 1. Active RunScheduledStockScanJob overlap lock blocks manual intraday:run-scheduled-scan
        $stockLock = Cache::store('database')->lock(IntradayRecover::STOCK_SELECTION_OVERLAP_KEY, 330);
        $this->assertTrue($stockLock->get());

        $orchNever = $this->createMock(StockScanOrchestrator::class);
        $orchNever->expects($this->never())->method('execute');
        $this->app->instance(StockScanOrchestrator::class, $orchNever);

        $this->artisan("intraday:run-scheduled-scan 09:20 --date={$this->tradingDate}")
            ->expectsOutputToContain('stock-selection runner lock')
            ->assertExitCode(1);
        $stockLock->release();

        // 2. Active ScanLock also blocks manual intraday:run-scheduled-scan immediately
        ScanLock::acquire('stock_scanner_scan', 'QUEUE_SCAN_ACTIVE', 330);
        $this->artisan("intraday:run-scheduled-scan 09:20 --date={$this->tradingDate}")
            ->expectsOutputToContain('active ScanLock')
            ->assertExitCode(1);
        ScanLock::release('stock_scanner_scan', 'QUEUE_SCAN_ACTIVE');

        // 3. Active cycle overlap lock blocks manual intraday:process-candles and intraday:finalize-session
        $cycleLockKey = IntradayRecover::INTRADAY_CYCLE_OVERLAP_KEY_PREFIX . $this->tradingDate;
        $cycleLock = Cache::store('database')->lock($cycleLockKey, 270);
        $this->assertTrue($cycleLock->get());

        $procNever = $this->createMock(IntradaySignalProcessor::class);
        $procNever->expects($this->never())->method('processCycle');
        $this->app->instance(IntradaySignalProcessor::class, $procNever);

        $finNever = $this->createMock(IntradaySessionFinalizer::class);
        $finNever->expects($this->never())->method('finalize');
        $this->app->instance(IntradaySessionFinalizer::class, $finNever);

        $this->artisan("intraday:process-candles --date={$this->tradingDate}")
            ->expectsOutputToContain('intraday cycle/finalization lock')
            ->assertExitCode(1);
        $this->artisan("intraday:finalize-session --date={$this->tradingDate}")
            ->expectsOutputToContain('intraday cycle/finalization lock')
            ->assertExitCode(1);
        $cycleLock->release();

        // 4. After locks clear, manual CLI commands execute and release locks cleanly (no self-deadlock)
        $procOnce = $this->createMock(IntradaySignalProcessor::class);
        $procOnce->expects($this->once())->method('processCycle')->willReturn(['status' => 'PROCESSED']);
        $this->app->instance(IntradaySignalProcessor::class, $procOnce);

        $this->artisan("intraday:process-candles --date={$this->tradingDate}")->assertExitCode(0);

        $probeCycle = Cache::store('database')->lock($cycleLockKey, 270);
        $this->assertTrue($probeCycle->get());
        $probeCycle->release();

        Carbon::setTestNow();
    }

    public function test_cycle_and_finalize_jobs_renew_overlap_lease_past_270s(): void
    {
        config(['queue.default' => 'database', 'cache.default' => 'database']);
        $baseNow = Carbon::parse("{$this->tradingDate} 10:55:00", 'Asia/Kolkata');
        Carbon::setTestNow($baseNow);

        $session = $this->seedCompletePreviousDayLevels($this->tradingDate);
        $session->update(['market_direction' => 'BULLISH']);

        $cycleKey = IntradayRecover::INTRADAY_CYCLE_OVERLAP_KEY_PREFIX . $this->tradingDate;
        $cycleDbKey = Cache::store('database')->getPrefix() . $cycleKey;
        $processRenewedPast270 = false;
        $finalizeRenewedPast270 = false;

        $procMock = $this->createMock(IntradaySignalProcessor::class);
        $procMock->expects($this->once())
            ->method('processCycle')
            ->willReturnCallback(function ($sess, $asOf, $c, $d, $heartbeat) use (&$processRenewedPast270, $cycleKey, $cycleDbKey) {
                $this->assertNotNull($heartbeat, 'ProcessIntradayCandlesAndStrategiesJob must forward a renewable heartbeat.');
                $initial = (int) DB::table('cache_locks')->where('key', $cycleDbKey)->value('expiration');

                Carbon::setTestNow(Carbon::now('Asia/Kolkata')->addSeconds(180));
                $heartbeat();
                Carbon::setTestNow(Carbon::now('Asia/Kolkata')->addSeconds(150)); // +330s > 270s TTL
                $heartbeat();

                $renewed = (int) DB::table('cache_locks')->where('key', $cycleDbKey)->value('expiration');
                $probe = Cache::store('database')->lock($cycleKey, 270);
                $blocked = !$probe->get();
                if (!$blocked) {
                    $probe->release();
                }

                $processRenewedPast270 = $renewed > $initial && $blocked;
                return ['status' => 'PROCESSED'];
            });
        $this->app->instance(IntradaySignalProcessor::class, $procMock);

        dispatch(new ProcessIntradayCandlesAndStrategiesJob($this->tradingDate, "{$this->tradingDate} 10:55:00"));
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 240));
        $this->assertTrue($processRenewedPast270);

        $finMock = $this->createMock(IntradaySessionFinalizer::class);
        $finMock->expects($this->once())
            ->method('finalize')
            ->willReturnCallback(function ($sess, $c, $d, $heartbeat) use (&$finalizeRenewedPast270, $cycleKey, $cycleDbKey) {
                $this->assertNotNull($heartbeat, 'FinalizeIntradaySessionJob must forward a renewable heartbeat.');
                $initial = (int) DB::table('cache_locks')->where('key', $cycleDbKey)->value('expiration');

                Carbon::setTestNow(Carbon::now('Asia/Kolkata')->addSeconds(180));
                $heartbeat();
                Carbon::setTestNow(Carbon::now('Asia/Kolkata')->addSeconds(150));
                $heartbeat();

                $renewed = (int) DB::table('cache_locks')->where('key', $cycleDbKey)->value('expiration');
                $probe = Cache::store('database')->lock($cycleKey, 270);
                $blocked = !$probe->get();
                if (!$blocked) {
                    $probe->release();
                }

                $finalizeRenewedPast270 = $renewed > $initial && $blocked;
                return ['status' => 'COMPLETED'];
            });
        $this->app->instance(IntradaySessionFinalizer::class, $finMock);

        dispatch(new FinalizeIntradaySessionJob($this->tradingDate));
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 240));
        $this->assertTrue($finalizeRenewedPast270);

        Carbon::setTestNow();
    }
}
