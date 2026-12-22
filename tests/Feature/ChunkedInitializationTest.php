<?php

namespace Tests\Feature;

use App\Jobs\Intraday\FinalizeIntradaySessionJob;
use App\Jobs\Intraday\InitializeIntradaySessionJob;
use App\Jobs\Intraday\ProcessIntradayCandlesAndStrategiesJob;
use App\Jobs\Intraday\RunScheduledStockScanJob;
use App\Jobs\Intraday\SyncPreviousDayLevelsChunkJob;
use App\Models\IntradayAutomationLog;
use App\Models\IntradayPreviousDayLevel;
use App\Models\IntradayTradingSession;
use App\Models\MarketHoliday;
use App\Models\MarketInstrument;
use App\Models\MarketUniverse;
use App\Models\ScanSetting;
use App\Models\Stock;
use App\Models\StockScan;
use App\Services\Intraday\IncompleteInitializationException;
use App\Services\Intraday\IntradayMarketDataProvider;
use App\Services\Intraday\IntradaySessionManager;
use App\Services\Intraday\IntradaySignalProcessor;
use App\Services\Intraday\PreviousTradingDayLevelService;
use App\Services\MarketData\GrowwMarketDataProvider;
use App\Services\MarketData\GrowwRateLimiter;
use App\Services\StockScanner\StockScanOrchestrator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ChunkedInitializationTest extends TestCase
{
    use RefreshDatabase;

    protected string $tradingDate = '2026-12-16'; // Wednesday

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\ScanSettingSeeder::class);

        config([
            'queue.default' => 'database',
            'cache.default' => 'database',
            'queue.connections.database.retry_after' => 420,
        ]);

        ScanSetting::setEncrypted('groww_access_token', 'test_token');
        ScanSetting::set('groww_last_token_update', "{$this->tradingDate} 07:00:00");
        ScanSetting::set('api_request_timeout_seconds', 10);
        ScanSetting::set('api_retry_count', 2);

        (new GrowwRateLimiter(10, 300, 'database'))->reset();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return array<int, string>
     */
    protected function seedFnoUniverse(int $count): array
    {
        $symbols = [];
        for ($i = 1; $i <= $count; $i++) {
            $sym = sprintf('FNOSYM%03d', $i);
            $symbols[] = $sym;
            $stock = Stock::create([
                'symbol' => $sym,
                'company_name' => "{$sym} Ltd",
                'is_active' => true,
            ]);
            MarketUniverse::create([
                'universe_type' => 'FNO',
                'stock_id' => $stock->id,
                'symbol' => $sym,
                'is_active' => true,
                'source' => 'GROWW_INSTRUMENTS',
            ]);
            MarketInstrument::create([
                'exchange' => 'NSE',
                'segment' => 'CASH',
                'trading_symbol' => $sym,
                'groww_symbol' => "NSE-{$sym}",
                'instrument_type' => 'EQ',
                'is_active' => true,
            ]);
        }

        return $symbols;
    }

    /**
     * Bind a virtual-clock GrowwMarketDataProvider & rate limiter so 218+ API calls execute without real sleeps.
     */
    protected function bindFastVirtualProvider(float &$virtualClock): GrowwRateLimiter
    {
        $limiter = new class($virtualClock, 1000, 100000) extends GrowwRateLimiter {
            private float $clockRef;

            public function __construct(float &$clock, int $maxSec, int $maxMin)
            {
                parent::__construct($maxSec, $maxMin, 'database');
                $this->clockRef = &$clock;
            }

            protected function currentMicroTime(): float
            {
                return $this->clockRef;
            }

            protected function sleepMicros(int $micros): void
            {
                $this->clockRef += $micros / 1_000_000.0;
            }
        };

        $provider = new class($virtualClock, $limiter) extends GrowwMarketDataProvider {
            private float $clockRef;

            public function __construct(float &$clock, GrowwRateLimiter $limiter)
            {
                $this->clockRef = &$clock;
                parent::__construct('test_token', $limiter);
            }

            protected function currentClockTimestamp(): float
            {
                return $this->clockRef;
            }

            protected function randomJitterSeconds(float $maxJitterSeconds): float
            {
                return 0.05;
            }

            protected function sleepMicros(int $micros): void
            {
                $this->clockRef += $micros / 1_000_000.0;
            }
        };

        $intradayProvider = new IntradayMarketDataProvider($provider);
        $this->app->instance(GrowwMarketDataProvider::class, $provider);
        $this->app->instance(IntradayMarketDataProvider::class, $intradayProvider);
        $this->app->forgetInstance(PreviousTradingDayLevelService::class);
        $this->app->forgetInstance(IntradaySessionManager::class);

        return $limiter;
    }

    public function test_218_symbols_split_into_9_chunks_and_complete_to_running_session(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata'));
        $clock = 1765856700.0;
        $this->bindFastVirtualProvider($clock);

        $symbols = $this->seedFnoUniverse(218);

        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'candles' => [['2026-12-15T00:00:00', 500.0, 515.0, 495.0, 510.0, 100000]],
                ],
            ], 200),
        ]);

        dispatch(new InitializeIntradaySessionJob($this->tradingDate));
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);

        // Run coordinator -> must split 218 symbols into ceil(218 / 25) = 9 chunk jobs in job_batches
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 180));

        $batchRow = DB::table('job_batches')->first();
        $this->assertNotNull($batchRow);
        $this->assertSame(9, (int) $batchRow->total_jobs);
        $this->assertSame(9, (int) $batchRow->pending_jobs);
        $this->assertSame(9, DB::table('jobs')->where('queue', 'intraday')->count());

        // Drain all 9 chunk jobs in a single --stop-when-empty worker invocation
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'intraday',
            '--stop-when-empty' => true,
            '--tries' => 0,
            '--timeout' => 240,
        ])->assertSuccessful();

        $this->assertSame(218, IntradayPreviousDayLevel::where('trading_date', $this->tradingDate)->count());
        $this->assertEqualsCanonicalizing(
            $symbols,
            IntradayPreviousDayLevel::where('trading_date', $this->tradingDate)->pluck('symbol')->all()
        );

        $session = IntradayTradingSession::where('trading_date', $this->tradingDate)->first();
        $this->assertNotNull($session);
        $this->assertSame(IntradayTradingSession::STATUS_RUNNING, $session->session_status);
        $this->assertNull($session->error_message);

        $log = IntradayAutomationLog::where('trading_date', $this->tradingDate)
            ->where('job_type', 'INTRADAY_SESSION_INIT')
            ->latest('id')
            ->first();
        $this->assertNotNull($log);
        $this->assertSame('COMPLETED', $log->status);
        $this->assertSame(9, $log->payload['total_chunks'] ?? null);

        $finishedBatch = DB::table('job_batches')->where('id', $batchRow->id)->first();
        $this->assertNotNull($finishedBatch->finished_at);
        $this->assertSame(0, (int) $finishedBatch->failed_jobs);
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertFalse(IntradaySessionManager::isInitializationLockHeld($this->tradingDate));
    }

    public function test_existing_symbols_are_skipped_on_coordinator_and_chunk_retry(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata'));
        $clock = 1765856700.0;
        $this->bindFastVirtualProvider($clock);

        $symbols = $this->seedFnoUniverse(30);
        $session = IntradayTradingSession::create([
            'trading_date' => $this->tradingDate,
            'session_status' => IntradayTradingSession::STATUS_WAITING,
        ]);

        // Pre-seed first 5 symbols before coordinator runs
        foreach (array_slice($symbols, 0, 5) as $sym) {
            IntradayPreviousDayLevel::create([
                'intraday_session_id' => $session->id,
                'trading_date' => $this->tradingDate,
                'symbol' => $sym,
                'previous_trading_date' => '2026-12-15',
                'previous_high' => 100.0,
                'previous_low' => 95.0,
            ]);
        }

        // Also verify direct chunk call skips already-seeded subset inside a 25-symbol chunk
        foreach (array_slice($symbols, 5, 10) as $sym) {
            IntradayPreviousDayLevel::create([
                'intraday_session_id' => $session->id,
                'trading_date' => $this->tradingDate,
                'symbol' => $sym,
                'previous_trading_date' => '2026-12-15',
                'previous_high' => 100.0,
                'previous_low' => 95.0,
            ]);
        }

        $requestedSymbols = [];
        Http::fake(function ($request) use (&$requestedSymbols) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
            $requestedSymbols[] = $q['groww_symbol'] ?? '';
            return Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'candles' => [['2026-12-15T00:00:00', 200.0, 210.0, 195.0, 205.0, 50000]],
                ],
            ], 200);
        });

        dispatch(new InitializeIntradaySessionJob($this->tradingDate));
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 180));

        // 30 total - 15 existing = 15 missing -> 1 chunk of 15
        $this->assertSame(1, (int) DB::table('job_batches')->value('total_jobs'));

        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 240));

        $this->assertCount(15, $requestedSymbols);
        $this->assertSame(30, IntradayPreviousDayLevel::where('trading_date', $this->tradingDate)->count());
        $this->assertSame(IntradayTradingSession::STATUS_RUNNING, $session->fresh()->session_status);
    }

    public function test_partial_chunk_completion_survives_error_and_resumes_safely(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata'));
        $clock = 1765856700.0;
        $this->bindFastVirtualProvider($clock);

        $symbols = $this->seedFnoUniverse(5);
        $failSym3Once = true;
        $callsBySymbol = [];

        Http::fake(function ($request) use (&$failSym3Once, &$callsBySymbol) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
            $gs = (string) ($q['groww_symbol'] ?? '');
            $callsBySymbol[$gs] = ($callsBySymbol[$gs] ?? 0) + 1;

            if ($gs === 'NSE-FNOSYM003' && $failSym3Once) {
                if ($callsBySymbol[$gs] <= 3) { // Exhaust 1 initial + 2 provider retries inside attempt 1
                    return Http::response(['status' => 'ERROR'], 500);
                }
            }

            return Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'candles' => [['2026-12-15T00:00:00', 300.0, 312.0, 295.0, 308.0, 40000]],
                ],
            ], 200);
        });

        dispatch(new InitializeIntradaySessionJob($this->tradingDate));
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 180));

        // Attempt 1 of chunk 0: SYM001, SYM002, SYM004, SYM005 persist immediately; SYM003 fails and triggers retry
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 240));

        $this->assertSame(4, IntradayPreviousDayLevel::where('trading_date', $this->tradingDate)->count());
        $this->assertFalse(IntradayPreviousDayLevel::where('symbol', 'FNOSYM003')->exists());
        $this->assertSame(1, DB::table('jobs')->count());

        // Attempt 2: already-persisted 4 symbols are skipped; ONLY SYM003 is fetched
        $failSym3Once = false;
        $callsBeforeRetry = $callsBySymbol;
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 240));

        $this->assertSame(1, $callsBySymbol['NSE-FNOSYM001'] - 0);
        $this->assertSame($callsBeforeRetry['NSE-FNOSYM001'], $callsBySymbol['NSE-FNOSYM001']);
        $this->assertSame($callsBeforeRetry['NSE-FNOSYM005'], $callsBySymbol['NSE-FNOSYM005']);
        $this->assertSame(4, $callsBySymbol['NSE-FNOSYM003']); // 3 failed + 1 retry success
        $this->assertSame(5, IntradayPreviousDayLevel::where('trading_date', $this->tradingDate)->count());
        $this->assertSame(IntradayTradingSession::STATUS_RUNNING, IntradayTradingSession::where('trading_date', $this->tradingDate)->value('session_status'));
    }

    public function test_soft_budget_and_hard_margin_release_without_burning_exceptions(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata'));
        $clock = 1765856700.0;
        $this->bindFastVirtualProvider($clock);

        $symbols = $this->seedFnoUniverse(5);
        $session = IntradayTradingSession::create([
            'trading_date' => $this->tradingDate,
            'session_status' => IntradayTradingSession::STATUS_WAITING,
        ]);

        // 1. Direct soft-budget boundary: after 2 symbols, elapsed hits 60s -> stops BEFORE symbol 3
        Http::fake(function () use (&$clock) {
            $clock += 30.5;
            return Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => [['2026-12-15T00:00:00', 100, 110, 95, 105, 10000]]],
            ], 200);
        });

        $levelService = app(PreviousTradingDayLevelService::class);
        $resSoft = $levelService->syncSymbolsForSession(
            $session,
            $symbols,
            null,
            null,
            60.0,
            230.0,
            15.0,
            static function () use (&$clock): float {
                return $clock;
            }
        );

        $this->assertFalse($resSoft['completed']);
        $this->assertSame('SOFT_BUDGET_EXCEEDED', $resSoft['stop_reason']);
        $this->assertSame(2, $resSoft['stored']);
        Http::assertSentCount(2);

        // 2. Hard-timeout margin guard: maxSingleBlocking=146s + margin=15s = 161s; if hard=180s and elapsed=20s (160s remaining), stops BEFORE next symbol
        $clock = 1765856800.0;
        Http::fake(function () use (&$clock) {
            $clock += 20.0; // after 1 symbol, remaining hard (180 - 20 = 160) < 161
            return Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => [['2026-12-15T00:00:00', 100, 110, 95, 105, 10000]]],
            ], 200);
        });

        $resMargin = $levelService->syncSymbolsForSession(
            $session,
            array_slice($symbols, 2),
            null,
            null,
            60.0,
            180.0,
            15.0,
            static function () use (&$clock): float {
                return $clock;
            }
        );

        $this->assertFalse($resMargin['completed']);
        $this->assertSame('INSUFFICIENT_TIME_MARGIN', $resMargin['stop_reason']);
        $this->assertSame(1, $resMargin['stored']);

        // 3. Explicit rejection when hard timeout cannot fit single worst-case call + margin even at t=0
        $threwUnsafe = false;
        try {
            $levelService->syncSymbolsForSession($session, ['FNOSYM004'], null, null, 60.0, 150.0, 15.0);
        } catch (IncompleteInitializationException $e) {
            $threwUnsafe = true;
            $this->assertStringContainsString('below Groww worst-case request blocking', $e->getMessage());
        }
        $this->assertTrue($threwUnsafe);

        // 4. Queued chunk releasing on SOFT_BUDGET_EXCEEDED does NOT consume maxExceptions or fail
        $softServiceMock = $this->createMock(PreviousTradingDayLevelService::class);
        $callNum = 0;
        $softServiceMock->expects($this->exactly(7))
            ->method('syncSymbolsForSession')
            ->willReturnCallback(function () use (&$callNum, $session) {
                $callNum++;
                if ($callNum <= 6) { // > maxExceptions (5)
                    return [
                        'completed' => false,
                        'stop_reason' => 'SOFT_BUDGET_EXCEEDED',
                        'cooldown_remaining_seconds' => 0.0,
                        'total' => 5,
                        'stored' => 0,
                        'skipped_existing' => 3,
                        'missing' => [],
                        'errors' => [],
                    ];
                }

                foreach (['FNOSYM004', 'FNOSYM005'] as $s) {
                    IntradayPreviousDayLevel::updateOrCreate(
                        ['trading_date' => $this->tradingDate, 'symbol' => $s],
                        ['intraday_session_id' => $session->id, 'previous_trading_date' => '2026-12-15', 'previous_high' => 110, 'previous_low' => 95]
                    );
                }

                return [
                    'completed' => true,
                    'stop_reason' => null,
                    'cooldown_remaining_seconds' => 0.0,
                    'total' => 5,
                    'stored' => 2,
                    'skipped_existing' => 3,
                    'missing' => [],
                    'errors' => [],
                ];
            });
        $this->app->instance(PreviousTradingDayLevelService::class, $softServiceMock);

        $chunkJob = new SyncPreviousDayLevelsChunkJob($this->tradingDate, $symbols, 0);
        Bus::batch([$chunkJob])
            ->name("soft_budget_test")
            ->onQueue('intraday')
            ->allowFailures()
            ->finally(static function ($batch): void {
                app(IntradaySessionManager::class)->completeBatchInitialization('2026-12-16', $batch);
            })
            ->dispatch();

        for ($i = 0; $i < 7; $i++) {
            DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
            app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 240));
        }

        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(IntradayTradingSession::STATUS_RUNNING, $session->fresh()->session_status);
    }

    public function test_active_429_cooldown_releases_chunk_without_exhausting_max_exceptions(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata'));
        $limiter = new GrowwRateLimiter(10, 300, 'database');
        $limiter->reset();

        $symbols = $this->seedFnoUniverse(4);
        $httpHits = 0;

        Http::fake(function () use (&$httpHits) {
            $httpHits++;
            if ($httpHits === 1) {
                return Http::response(['status' => 'FAILURE'], 429, ['Retry-After' => '30']);
            }
            return Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => [['2026-12-15T00:00:00', 400, 410, 390, 405, 25000]]],
            ], 200);
        });

        dispatch(new InitializeIntradaySessionJob($this->tradingDate));
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 180));

        // Attempt 1 hits 429 Retry-After: 30 -> stops immediately, registers 30s cooldown, releases with delay >= 25s
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 240));

        $this->assertSame(1, $httpHits);
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());

        $queuedJob = DB::table('jobs')->first();
        $this->assertGreaterThan(now()->timestamp + 20, (int) $queuedJob->available_at);

        // Force 6 premature wakeups while 30s cooldown is still active (> maxExceptions = 5): 0 HTTP hits, 0 failed_jobs!
        for ($i = 0; $i < 6; $i++) {
            DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
            app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 240));
        }
        $this->assertSame(1, $httpHits, 'Chunk must not send Groww requests while shared 429 cooldown is active.');
        $this->assertSame(0, DB::table('failed_jobs')->count());

        // Reset shared cooldown (simulating 31s expiry) -> next run finishes all 4 symbols cleanly!
        $limiter->reset();
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 240));

        $this->assertSame(5, $httpHits);
        $this->assertSame(4, IntradayPreviousDayLevel::where('trading_date', $this->tradingDate)->count());
        $this->assertSame(IntradayTradingSession::STATUS_RUNNING, IntradayTradingSession::where('trading_date', $this->tradingDate)->value('session_status'));
    }

    public function test_duplicate_coordinator_dispatch_is_blocked_while_batch_active(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata'));
        $this->seedFnoUniverse(30);

        // First coordinator dispatches 2 chunks
        (new InitializeIntradaySessionJob($this->tradingDate))->handle(app(IntradaySessionManager::class));

        $this->assertSame(1, DB::table('job_batches')->count());
        $this->assertSame(2, DB::table('jobs')->where('queue', 'intraday')->count());
        $this->assertSame(1, IntradayAutomationLog::where('trading_date', $this->tradingDate)->count());
        $this->assertTrue(IntradaySessionManager::hasActiveInitializationBatch($this->tradingDate));

        // Second coordinator runs concurrently/subsequently while first batch is active -> no competing batch created
        (new InitializeIntradaySessionJob($this->tradingDate))->handle(app(IntradaySessionManager::class));

        $this->assertSame(1, DB::table('job_batches')->count());
        $this->assertSame(2, DB::table('jobs')->where('queue', 'intraday')->count());
        $this->assertSame(1, IntradayAutomationLog::where('trading_date', $this->tradingDate)->count());
    }

    public function test_duplicate_chunk_execution_blocked_by_overlap_lock_and_db_uniqueness(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata'));
        $clock = 1765856700.0;
        $this->bindFastVirtualProvider($clock);

        $symbols = $this->seedFnoUniverse(3);

        Http::fake([
            '*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => [['2026-12-15T00:00:00', 150, 155, 148, 152, 10000]]],
            ], 200),
        ]);

        // Hold overlap lock for chunk 0 -> queued duplicate chunk must release without executing
        $chunkLock = Cache::store('database')->lock("laravel-queue-overlap:intraday_init_chunk_{$this->tradingDate}_0", 260);
        $this->assertTrue($chunkLock->get());

        $dupChunk = new SyncPreviousDayLevelsChunkJob($this->tradingDate, $symbols, 0);
        dispatch($dupChunk);
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 240));

        Http::assertNothingSent();
        $this->assertSame(1, DB::table('jobs')->count());
        $chunkLock->release();

        // Now let chunk execute, then run same symbols a second time -> zero duplicate DB rows
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        $session = IntradayTradingSession::create(['trading_date' => $this->tradingDate, 'session_status' => 'WAITING']);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 240));

        $this->assertSame(3, IntradayPreviousDayLevel::where('trading_date', $this->tradingDate)->count());

        $secondRun = app(PreviousTradingDayLevelService::class)->syncSymbolsForSession($session, $symbols);
        $this->assertTrue($secondRun['completed']);
        $this->assertSame(0, $secondRun['stored']);
        $this->assertSame(3, $secondRun['skipped_existing']);
        $this->assertSame(3, IntradayPreviousDayLevel::where('trading_date', $this->tradingDate)->count());
    }

    public function test_failed_chunk_prevents_successful_initialization_even_with_allow_failures(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata'));
        $clock = 1765856700.0;
        $this->bindFastVirtualProvider($clock);

        // 28 symbols -> chunk 0 (25 symbols) & chunk 1 (3 symbols)
        $this->seedFnoUniverse(28);

        // FNOSYM001 permanently returns HTTP 500 across all attempts; all other 27 symbols succeed
        Http::fake(function ($request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
            if (($q['groww_symbol'] ?? '') === 'NSE-FNOSYM001') {
                return Http::response(['status' => 'ERROR', 'message' => 'Permanent 500'], 500);
            }
            return Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => [['2026-12-15T00:00:00', 100, 105, 98, 102, 5000]]],
            ], 200);
        });

        dispatch(new InitializeIntradaySessionJob($this->tradingDate));
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 180));

        // Drain chunks & retries via queue:work (which wires cache for maxExceptions tracking)
        $guard = 0;
        while (DB::table('jobs')->count() > 0 && $guard < 10) {
            $guard++;
            DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
            $this->artisan('queue:work', [
                'connection' => 'database',
                '--queue' => 'intraday',
                '--once' => true,
                '--tries' => 0,
                '--timeout' => 240,
            ])->assertSuccessful();
        }

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('failed_jobs')->count());

        // Other 27 valid symbols still survived and saved cleanly
        $this->assertSame(27, IntradayPreviousDayLevel::where('trading_date', $this->tradingDate)->count());

        $batchRow = DB::table('job_batches')->first();
        // Laravel leaves finished_at null when a batch has failed jobs, while pending_jobs == failed_jobs triggers finally()
        $this->assertSame(1, (int) $batchRow->pending_jobs);
        $this->assertSame(1, (int) $batchRow->failed_jobs);

        $session = IntradayTradingSession::where('trading_date', $this->tradingDate)->first();
        $this->assertSame(IntradayTradingSession::STATUS_FAILED, $session->session_status);
        $this->assertStringContainsString('FNOSYM001', (string) $session->error_message);

        $log = IntradayAutomationLog::where('trading_date', $this->tradingDate)
            ->where('job_type', 'INTRADAY_SESSION_INIT')
            ->latest('id')
            ->first();
        $this->assertSame('FAILED', $log->status);
        $this->assertStringContainsString('FNOSYM001', (string) $log->error_message);
        $this->assertFalse(IntradaySessionManager::isInitializationLockHeld($this->tradingDate));

        // Even if FNOSYM001 level is inserted separately later, calling completeBatchInitialization on a failed batch refuses RUNNING
        IntradayPreviousDayLevel::create([
            'intraday_session_id' => $session->id,
            'trading_date' => $this->tradingDate,
            'symbol' => 'FNOSYM001',
            'previous_trading_date' => '2026-12-15',
            'previous_high' => 105,
            'previous_low' => 98,
        ]);
        $realBatch = Bus::findBatch($batchRow->id);
        app(IntradaySessionManager::class)->completeBatchInitialization($this->tradingDate, $realBatch, $log->id);
        $this->assertSame(IntradayTradingSession::STATUS_FAILED, $session->fresh()->session_status);
    }

    public function test_downstream_jobs_wait_during_active_batch_and_stale_marker_self_heals(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:20:00", 'Asia/Kolkata'));
        $clock = 1765857000.0;
        $this->bindFastVirtualProvider($clock);

        $this->seedFnoUniverse(30);

        // Run coordinator -> releases coordinator overlap lock immediately, leaving active Bus::batch marker
        dispatch(new InitializeIntradaySessionJob($this->tradingDate));
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 180));

        $this->assertTrue(IntradaySessionManager::isInitializationLockHeld($this->tradingDate));

        $scanNever = $this->createMock(StockScanOrchestrator::class);
        $scanNever->expects($this->never())->method('execute');
        $this->app->instance(StockScanOrchestrator::class, $scanNever);

        $procNever = $this->createMock(IntradaySignalProcessor::class);
        $procNever->expects($this->never())->method('processCycle');
        $this->app->instance(IntradaySignalProcessor::class, $procNever);

        // Dispatch 09:20 stock scan + candle cycle + finalize jobs while chunks remain queued
        dispatch(new RunScheduledStockScanJob('09:20', $this->tradingDate));
        dispatch(new ProcessIntradayCandlesAndStrategiesJob($this->tradingDate, "{$this->tradingDate} 09:20:00"));
        dispatch(new FinalizeIntradaySessionJob($this->tradingDate));

        // Drain downstream jobs on stock-selection & intraday queues while init chunks remain scheduled (+120s)
        DB::table('jobs')
            ->where('payload', 'like', '%SyncPreviousDayLevelsChunkJob%')
            ->update(['available_at' => now()->addSeconds(120)->timestamp]);

        for ($i = 0; $i < 3; $i++) {
            DB::table('jobs')
                ->where('queue', 'stock-selection')
                ->update(['available_at' => now()->subSecond()->timestamp]);
            app('queue.worker')->runNextJob('database', 'stock-selection', new WorkerOptions(maxTries: 0, timeout: 300));
        }

        for ($i = 0; $i < 4; $i++) {
            DB::table('jobs')
                ->where('queue', 'intraday')
                ->where('payload', 'not like', '%SyncPreviousDayLevelsChunkJob%')
                ->update(['available_at' => now()->subSecond()->timestamp]);
            app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 240));
        }

        $this->assertSame(4, DB::table('jobs')->where('queue', 'intraday')->count()); // 2 init chunks + 1 Process + 1 Finalize
        $this->assertSame(1, DB::table('jobs')->where('queue', 'stock-selection')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());

        // Ready, unreserved jobs with valid retryUntil remain active even past 600s when periodic worker hasn't run;
        // once retryUntil (+60m) genuinely expires without completion, the abandoned batch cancels cleanly for recovery.
        Carbon::setTestNow(Carbon::now('Asia/Kolkata')->addSeconds(610));
        $this->assertTrue(IntradaySessionManager::hasActiveInitializationBatch($this->tradingDate));

        Carbon::setTestNow(Carbon::now('Asia/Kolkata')->addMinutes(65));
        $this->assertFalse(IntradaySessionManager::hasActiveInitializationBatch($this->tradingDate));
        $this->assertFalse(IntradaySessionManager::isInitializationLockHeld($this->tradingDate));
        $this->assertSame(
            'FAILED',
            IntradayAutomationLog::where('trading_date', $this->tradingDate)->where('job_type', 'INTRADAY_SESSION_INIT')->value('status')
        );
    }

    public function test_chunk_job_timeout_worker_timeout_overlap_expiry_and_retry_after_invariants(): void
    {
        $chunkJob = new SyncPreviousDayLevelsChunkJob($this->tradingDate, ['FNOSYM001'], 0);
        $mw = $chunkJob->middleware()[0];
        $workerTimeout = 240; // deployment/supervisor-stockscanner.conf --queue=intraday,default --timeout=240
        $retryAfter = (int) config('queue.connections.database.retry_after');

        $this->assertSame(230, $chunkJob->timeout);
        $this->assertLessThan($workerTimeout, $chunkJob->timeout);
        $this->assertLessThan($retryAfter, $workerTimeout);
        $this->assertSame(260, $mw->expiresAfter);
        $this->assertGreaterThan($chunkJob->timeout, $mw->expiresAfter);
        $this->assertLessThan($retryAfter, $mw->expiresAfter);

        $providerMax = app(GrowwMarketDataProvider::class)->getMaxSingleRequestBlockingSeconds();
        $this->assertLessThanOrEqual(
            $chunkJob->timeout,
            SyncPreviousDayLevelsChunkJob::SOFT_BUDGET_SECONDS + $providerMax + SyncPreviousDayLevelsChunkJob::SAFETY_MARGIN_SECONDS
        );
    }

    public function test_cli_init_and_recover_do_not_race_active_batch_and_resume_missing_symbols_only(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:22:00", 'Asia/Kolkata'));
        $clock = 1765857120.0;
        $this->bindFastVirtualProvider($clock);

        $symbols = $this->seedFnoUniverse(10);

        Http::fake(function () {
            return Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => [['2026-12-15T00:00:00', 100, 108, 97, 104, 15000]]],
            ], 200);
        });

        // 1. Coordinator dispatches active batch -> CLI init & recover MUST refuse to race
        dispatch(new InitializeIntradaySessionJob($this->tradingDate));
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 180));

        $this->artisan("intraday:init-session --date={$this->tradingDate}")
            ->expectsOutputToContain('chunked initialization batch is currently active')
            ->assertExitCode(1);

        $this->artisan("intraday:recover --date={$this->tradingDate}")
            ->expectsOutputToContain('chunked initialization batch is currently active')
            ->assertExitCode(1);
        Http::assertNothingSent();

        // 2. Simulate failed batch leaving 7 of 10 symbols persisted, marker cleared, 3 symbols still missing
        $session = IntradayTradingSession::where('trading_date', $this->tradingDate)->first();
        foreach (array_slice($symbols, 0, 7) as $sym) {
            IntradayPreviousDayLevel::create([
                'intraday_session_id' => $session->id,
                'trading_date' => $this->tradingDate,
                'symbol' => $sym,
                'previous_trading_date' => '2026-12-15',
                'previous_high' => 108,
                'previous_low' => 97,
            ]);
        }
        $batchRow = DB::table('job_batches')->first();
        DB::table('job_batches')->where('id', $batchRow->id)->update(['failed_jobs' => (int) $batchRow->pending_jobs]);
        IntradaySessionManager::clearInitializationBatchMarker($this->tradingDate, $batchRow->id);
        DB::table('jobs')->delete();
        $session->update(['session_status' => IntradayTradingSession::STATUS_FAILED]);

        // Recovery must call Groww ONLY for the 3 missing symbols, complete levels, run 09:20 scan + cycle cleanly
        $orchMock = $this->createMock(StockScanOrchestrator::class);
        $orchMock->expects($this->once())->method('execute')->willReturnCallback(function () {
            return StockScan::create([
                'scan_reference' => 'SCAN-RECOVERED-0920',
                'scan_date' => $this->tradingDate,
                'scan_type' => 'cron',
                'scan_status' => 'completed',
                'market_direction' => 'BULLISH',
            ]);
        });
        $this->app->instance(StockScanOrchestrator::class, $orchMock);

        $procMock = $this->createMock(IntradaySignalProcessor::class);
        $procMock->expects($this->once())->method('processCycle')->willReturn(['status' => 'PROCESSED']);
        $this->app->instance(IntradaySignalProcessor::class, $procMock);

        $this->artisan("intraday:recover --date={$this->tradingDate}")->assertExitCode(0);

        Http::assertSentCount(3);
        $this->assertSame(10, IntradayPreviousDayLevel::where('trading_date', $this->tradingDate)->count());
        $this->assertSame(IntradayTradingSession::STATUS_RUNNING, $session->fresh()->session_status);
    }

    public function test_n_plus_one_query_optimization_preloads_instruments_and_holidays(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata'));
        $clock = 1765856700.0;
        $this->bindFastVirtualProvider($clock);

        $symbols = $this->seedFnoUniverse(25);
        MarketHoliday::create([
            'holiday_date' => '2026-12-15',
            'description' => 'Previous Holiday',
            'is_trading_holiday' => true,
        ]);

        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'candles' => [
                        ['2026-12-15T00:00:00', 100, 105, 95, 102, 5000], // skipped holiday
                        ['2026-12-14T00:00:00', 98, 104, 96, 100, 6000],  // Monday
                        ['2026-12-11T00:00:00', 95, 101, 94, 99, 7000],
                    ],
                ],
            ], 200),
        ]);

        $session = IntradayTradingSession::create([
            'trading_date' => $this->tradingDate,
            'session_status' => IntradayTradingSession::STATUS_WAITING,
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $res = app(PreviousTradingDayLevelService::class)->syncSymbolsForSession($session, $symbols);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertTrue($res['completed']);
        $this->assertSame(25, $res['stored']);
        $this->assertSame('2026-12-14', IntradayPreviousDayLevel::where('symbol', 'FNOSYM001')->value('previous_trading_date'));

        $instrumentSelects = array_filter($queries, fn ($q) => str_contains($q['query'], 'market_instruments'));
        $holidaySelects = array_filter($queries, fn ($q) => str_contains($q['query'], 'market_holidays'));

        $this->assertCount(1, $instrumentSelects, 'Expected single preloaded MarketInstrument query across 25 symbols.');
        $this->assertCount(1, $holidaySelects, 'Expected single preloaded MarketHoliday query across 25x3 candles.');
    }

    public function test_expired_cache_marker_keeps_database_batch_authoritative_blocking_duplicates_cli_and_downstream(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata'));
        $this->seedFnoUniverse(30);

        // Run coordinator -> dispatches 2 chunks in job_batches and sets active marker
        (new InitializeIntradaySessionJob($this->tradingDate))->handle(app(IntradaySessionManager::class));

        $batchId = (string) DB::table('job_batches')->value('id');
        $this->assertNotEmpty($batchId);

        // Forcibly delete cache marker (simulating cache eviction or expiry) while DB batch still has pending jobs
        Cache::forget(IntradaySessionManager::activeBatchCacheKey($this->tradingDate));
        $this->assertNull(Cache::get(IntradaySessionManager::activeBatchCacheKey($this->tradingDate)));

        // Database batch remains authoritative: blocks duplicate coordinator, CLI init/recover, and keeps downstream releasing
        $this->assertTrue(IntradaySessionManager::hasActiveInitializationBatch($this->tradingDate));
        $this->assertTrue(IntradaySessionManager::isInitializationLockHeld($this->tradingDate));

        (new InitializeIntradaySessionJob($this->tradingDate))->handle(app(IntradaySessionManager::class));
        $this->assertSame(1, DB::table('job_batches')->count());

        $this->artisan("intraday:init-session --date={$this->tradingDate}")->assertExitCode(1);
        $this->artisan("intraday:recover --date={$this->tradingDate}")->assertExitCode(1);

        // Downstream jobs release without consuming maxExceptions even with empty cache marker
        dispatch(new RunScheduledStockScanJob('09:20', $this->tradingDate));
        for ($i = 0; $i < 4; $i++) {
            DB::table('jobs')->where('queue', 'stock-selection')->update(['available_at' => now()->subSecond()->timestamp]);
            app('queue.worker')->runNextJob('database', 'stock-selection', new WorkerOptions(maxTries: 0, timeout: 300));
        }
        $this->assertSame(1, DB::table('jobs')->where('queue', 'stock-selection')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_delayed_chunk_survives_beyond_25_minutes_within_60_minute_retry_window(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata'));
        $clock = 1765856700.0;
        $this->bindFastVirtualProvider($clock);

        $symbols = $this->seedFnoUniverse(3);
        Http::fake([
            '*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => [['2026-12-15T00:00:00', 100, 108, 97, 105, 12000]]],
            ], 200),
        ]);

        // Verify 60-minute retryUntil window on chunk job
        $sampleChunk = new SyncPreviousDayLevelsChunkJob($this->tradingDate, $symbols, 0);
        $this->assertGreaterThanOrEqual(59, Carbon::now('Asia/Kolkata')->diffInMinutes($sampleChunk->retryUntil()));

        dispatch(new InitializeIntradaySessionJob($this->tradingDate));
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 180));

        // Simulate delayed/rescheduled chunk waiting +35 minutes (beyond old 25m window, within new 60m window)
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:50:00", 'Asia/Kolkata'));
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);

        // Never falsely cancelled while delayed within active retry window
        $this->assertTrue(IntradaySessionManager::hasActiveInitializationBatch($this->tradingDate));

        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'intraday',
            '--once' => true,
            '--tries' => 0,
            '--timeout' => 240,
        ])->assertSuccessful();

        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(3, IntradayPreviousDayLevel::where('trading_date', $this->tradingDate)->count());
        $this->assertSame(IntradayTradingSession::STATUS_RUNNING, IntradayTradingSession::where('trading_date', $this->tradingDate)->value('session_status'));
    }

    public function test_genuinely_abandoned_batch_cancels_cleanly_marks_log_failed_and_unblocks_recovery(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata'));
        $clock = 1765856700.0;
        $this->bindFastVirtualProvider($clock);

        $this->seedFnoUniverse(4);
        Http::fake([
            '*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => [['2026-12-15T00:00:00', 100, 108, 97, 105, 12000]]],
            ], 200),
        ]);

        dispatch(new InitializeIntradaySessionJob($this->tradingDate));
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 180));

        $batchId = (string) DB::table('job_batches')->value('id');
        $initLogId = IntradayAutomationLog::where('trading_date', $this->tradingDate)->value('id');

        // Simulate a crashed worker leaving chunk reserved past retry_after (420s) + 180s recovery window
        DB::table('jobs')->update(['reserved_at' => Carbon::now('Asia/Kolkata')->getTimestamp()]);
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:26:00", 'Asia/Kolkata')); // +660s > 600s
        $this->assertFalse(IntradaySessionManager::hasActiveInitializationBatch($this->tradingDate));

        $cancelledBatch = Bus::findBatch($batchId);
        $this->assertTrue($cancelledBatch->cancelled());

        $failedLog = IntradayAutomationLog::find($initLogId);
        $this->assertSame('FAILED', $failedLog->status);
        $this->assertStringContainsString('cancelled for recovery', (string) $failedLog->error_message);
        $this->assertSame(IntradayTradingSession::STATUS_FAILED, IntradayTradingSession::where('trading_date', $this->tradingDate)->value('session_status'));

        // Recovery now runs safely without being blocked by the abandoned batch
        $this->artisan("intraday:init-session --date={$this->tradingDate}")->assertExitCode(0);
        $this->assertSame(4, IntradayPreviousDayLevel::where('trading_date', $this->tradingDate)->count());
        $this->assertSame(IntradayTradingSession::STATUS_RUNNING, IntradayTradingSession::where('trading_date', $this->tradingDate)->value('session_status'));
    }

    public function test_cancelled_and_finished_batches_do_not_block_future_initialization(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata'));
        $this->seedFnoUniverse(3);

        (new InitializeIntradaySessionJob($this->tradingDate))->handle(app(IntradaySessionManager::class));
        $batch1 = Bus::findBatch((string) DB::table('job_batches')->value('id'));
        $batch1->cancel();
        DB::table('jobs')->delete();

        $this->assertFalse(IntradaySessionManager::hasActiveInitializationBatch($this->tradingDate));

        // Second coordinator creates a fresh active batch cleanly when prior batch was cancelled
        (new InitializeIntradaySessionJob($this->tradingDate))->handle(app(IntradaySessionManager::class));
        $this->assertSame(2, DB::table('job_batches')->count());
        $this->assertTrue(IntradaySessionManager::hasActiveInitializationBatch($this->tradingDate));

        // Simulate finished batch -> does not block future init/recovery
        $batch2 = Bus::findBatch((string) DB::table('job_batches')->orderByDesc('id')->value('id'));
        DB::table('job_batches')->where('id', $batch2->id)->update(['pending_jobs' => 0, 'finished_at' => now()->timestamp]);
        $this->assertFalse(IntradaySessionManager::hasActiveInitializationBatch($this->tradingDate));
    }

    public function test_exception_path_refreshes_active_batch_marker_to_900_seconds(): void
    {
        $baseNow = Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata');
        Carbon::setTestNow($baseNow);
        $clock = 1765856700.0;
        $this->bindFastVirtualProvider($clock);

        $this->seedFnoUniverse(3);
        Http::fake([
            '*' => Http::response(['status' => 'ERROR'], 500),
        ]);

        dispatch(new InitializeIntradaySessionJob($this->tradingDate));
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 180));

        // Advance clock by 200s and clear old marker before chunk throws
        $exceptionTime = $baseNow->copy()->addSeconds(200);
        Carbon::setTestNow($exceptionTime);
        Cache::forget(IntradaySessionManager::activeBatchCacheKey($this->tradingDate));

        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 240));

        $marker = Cache::get(IntradaySessionManager::activeBatchCacheKey($this->tradingDate));
        $this->assertIsArray($marker);
        $this->assertSame($exceptionTime->getTimestamp(), (int) ($marker['heartbeat_at'] ?? 0));

        $cacheDbKey = Cache::store('database')->getPrefix() . IntradaySessionManager::activeBatchCacheKey($this->tradingDate);
        $expiration = (int) DB::table('cache')->where('key', $cacheDbKey)->value('expiration');
        $this->assertGreaterThanOrEqual($exceptionTime->getTimestamp() + 890, $expiration);
    }

    public function test_preload_and_setup_time_count_toward_soft_budget_before_first_request(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata'));
        $clock = 1765856700.0;
        $this->bindFastVirtualProvider($clock);

        $symbols = $this->seedFnoUniverse(3);
        $session = IntradayTradingSession::create([
            'trading_date' => $this->tradingDate,
            'session_status' => IntradayTradingSession::STATUS_WAITING,
        ]);

        Http::fake([
            '*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => [['2026-12-15T00:00:00', 100, 108, 97, 105, 12000]]],
            ], 200),
        ]);

        // Simulate job started 61s earlier (e.g., setup + preload queries took 61s before loop check)
        $jobStartedAt = $clock - 61.0;

        $res = app(PreviousTradingDayLevelService::class)->syncSymbolsForSession(
            $session,
            $symbols,
            null,
            null,
            60.0,
            230.0,
            15.0,
            static function () use (&$clock): float {
                return $clock;
            },
            $jobStartedAt
        );

        $this->assertFalse($res['completed']);
        $this->assertSame('SOFT_BUDGET_EXCEEDED', $res['stop_reason']);
        $this->assertSame(0, $res['stored']);
        Http::assertNothingSent();

        // Also confirm SyncPreviousDayLevelsChunkJob passes its handle-start timestamp to syncSymbolsForSession()
        $capturedStart = null;
        $spy = $this->createMock(PreviousTradingDayLevelService::class);
        $spy->expects($this->once())
            ->method('syncSymbolsForSession')
            ->willReturnCallback(function ($s, $syms, $inj, $hb, $soft, $hard, $margin, $clk, $startedAt) use (&$capturedStart) {
                $capturedStart = $startedAt;
                return [
                    'completed' => false,
                    'stop_reason' => 'SOFT_BUDGET_EXCEEDED',
                    'cooldown_remaining_seconds' => 0.0,
                    'total' => 3,
                    'stored' => 0,
                    'skipped_existing' => 0,
                    'missing' => [],
                    'errors' => [],
                ];
            });
        $this->app->instance(PreviousTradingDayLevelService::class, $spy);

        $chunkJob = new SyncPreviousDayLevelsChunkJob($this->tradingDate, $symbols, 0);
        $beforeHandle = microtime(true);
        try {
            $chunkJob->handle(app(IntradaySessionManager::class), $spy);
        } catch (IncompleteInitializationException) {
            // Expected when invoked directly without a queued $job instance to release
        }
        $afterHandle = microtime(true);

        $this->assertIsFloat($capturedStart);
        $this->assertGreaterThanOrEqual($beforeHandle - 0.1, $capturedStart);
        $this->assertLessThanOrEqual($afterHandle + 0.1, $capturedStart);
    }

    public function test_ready_unreserved_jobs_remain_active_after_61_and_601_seconds_with_read_only_lock_checks(): void
    {
        $baseNow = Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata');
        Carbon::setTestNow($baseNow);
        $this->seedFnoUniverse(218); // 9 chunks

        (new InitializeIntradaySessionJob($this->tradingDate))->handle(app(IntradaySessionManager::class));
        $batchId = (string) DB::table('job_batches')->value('id');

        // All 9 ready, unreserved jobs exist in jobs table with NO worker running (no chunk overlap lock)
        $this->assertSame(9, DB::table('jobs')->where('queue', 'intraday')->whereNull('reserved_at')->count());

        // > 60 seconds pass (61s) with missing cache marker -> batch MUST remain active
        Cache::forget(IntradaySessionManager::activeBatchCacheKey($this->tradingDate));
        Carbon::setTestNow($baseNow->copy()->addSeconds(61));
        $this->assertTrue(IntradaySessionManager::hasActiveInitializationBatch($this->tradingDate));
        $this->assertFalse(Bus::findBatch($batchId)->cancelled());

        // > 600 seconds pass (601s) with periodic worker still not started -> MUST remain active and produce zero cache_locks writes!
        Carbon::setTestNow($baseNow->copy()->addSeconds(601));
        DB::flushQueryLog();
        DB::enableQueryLog();
        $stillActive = IntradaySessionManager::hasActiveInitializationBatch($this->tradingDate);
        $lockActive = IntradaySessionManager::isInitializationLockHeld($this->tradingDate);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertTrue($stillActive);
        $this->assertTrue($lockActive);
        $this->assertFalse(Bus::findBatch($batchId)->cancelled());

        $lockWrites = array_filter($queries, function ($q) {
            $sql = strtolower($q['query']);
            return str_contains($sql, 'cache_locks') && (str_contains($sql, 'insert') || str_contains($sql, 'delete') || str_contains($sql, 'update'));
        });
        $this->assertCount(0, $lockWrites, 'hasActiveInitializationBatch/isInitializationLockHeld must inspect cache_locks read-only.');
    }

    public function test_reserved_jobs_respect_retry_after_window_before_abandonment(): void
    {
        $baseNow = Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata');
        Carbon::setTestNow($baseNow);
        config(['queue.connections.database.retry_after' => 700]); // Window becomes 700 + 180 = 880s
        $this->seedFnoUniverse(3);

        (new InitializeIntradaySessionJob($this->tradingDate))->handle(app(IntradaySessionManager::class));
        $batchId = (string) DB::table('job_batches')->value('id');

        DB::table('jobs')->update(['reserved_at' => $baseNow->getTimestamp()]);

        // Within configured retry_after + 180s recovery window (+800s <= 880s) -> stays active
        Carbon::setTestNow($baseNow->copy()->addSeconds(800));
        $this->assertTrue(IntradaySessionManager::hasActiveInitializationBatch($this->tradingDate));
        $this->assertFalse(Bus::findBatch($batchId)->cancelled());

        // Past retry_after + 180s (+885s > 880s) with no active overlap lock -> identified as abandoned
        Carbon::setTestNow($baseNow->copy()->addSeconds(885));
        $this->assertFalse(IntradaySessionManager::hasActiveInitializationBatch($this->tradingDate));
        $this->assertTrue(Bus::findBatch($batchId)->cancelled());
    }

    public function test_expired_retry_until_payload_cancels_while_missing_retry_until_fails_safe(): void
    {
        $baseNow = Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata');
        Carbon::setTestNow($baseNow);
        $this->seedFnoUniverse(3);

        (new InitializeIntradaySessionJob($this->tradingDate))->handle(app(IntradaySessionManager::class));
        $batchId = (string) DB::table('job_batches')->value('id');

        // Confirm actual Laravel payload stores integer retryUntil matching +60m
        $rawPayload = (string) DB::table('jobs')->value('payload');
        $decoded = json_decode($rawPayload, true);
        $this->assertIsInt($decoded['retryUntil'] ?? null);
        $this->assertSame($baseNow->copy()->addMinutes(60)->getTimestamp(), $decoded['retryUntil']);

        // 1. If payload omits retryUntil (cannot determine reliably), batch stays active rather than guessing deadline
        $withoutDeadline = $decoded;
        unset($withoutDeadline['retryUntil']);
        DB::table('jobs')->update(['payload' => json_encode($withoutDeadline)]);
        Carbon::setTestNow($baseNow->copy()->addMinutes(120));
        $this->assertTrue(IntradaySessionManager::hasActiveInitializationBatch($this->tradingDate));

        // 2. Restore actual Laravel payload with retryUntil -> once now > retryUntil, batch cancels & becomes recoverable
        DB::table('jobs')->update(['payload' => $rawPayload]);
        $this->assertFalse(IntradaySessionManager::hasActiveInitializationBatch($this->tradingDate));
        $this->assertTrue(Bus::findBatch($batchId)->cancelled());
    }

    public function test_no_matching_queue_rows_respects_dispatch_grace_then_recovers(): void
    {
        $baseNow = Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata');
        Carbon::setTestNow($baseNow);
        $this->seedFnoUniverse(3);

        (new InitializeIntradaySessionJob($this->tradingDate))->handle(app(IntradaySessionManager::class));
        $batchId = (string) DB::table('job_batches')->value('id');
        DB::table('jobs')->delete();

        // Within <= 60s dispatch grace -> remains active
        Carbon::setTestNow($baseNow->copy()->addSeconds(30));
        $this->assertTrue(IntradaySessionManager::hasActiveInitializationBatch($this->tradingDate));
        $this->assertFalse(Bus::findBatch($batchId)->cancelled());

        // Past > 60s with no queue rows and no chunk lock -> cancelled cleanly for recovery
        Carbon::setTestNow($baseNow->copy()->addSeconds(65));
        $this->assertFalse(IntradaySessionManager::hasActiveInitializationBatch($this->tradingDate));
        $this->assertTrue(Bus::findBatch($batchId)->cancelled());
    }

    public function test_custom_database_queue_connection_table_and_inspection_failure_safety(): void
    {
        $baseNow = Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata');
        Carbon::setTestNow($baseNow);
        $this->seedFnoUniverse(3);

        // 1. Custom queue table and explicit DB connection
        \Illuminate\Support\Facades\Schema::create('custom_intraday_jobs', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        $origQueueConfig = config('queue.connections.database');
        $queueManager = app('queue');
        $connProp = new \ReflectionProperty($queueManager, 'connections');
        $connProp->setAccessible(true);

        try {
            config([
                'queue.connections.database.connection' => config('database.default'),
                'queue.connections.database.table' => 'custom_intraday_jobs',
            ]);
            $connProp->setValue($queueManager, []);

            (new InitializeIntradaySessionJob($this->tradingDate))->handle(app(IntradaySessionManager::class));
            $batchId = (string) DB::table('job_batches')->value('id');

            $this->assertSame(1, DB::table('custom_intraday_jobs')->count());
            $this->assertSame(0, DB::table('jobs')->count());

            // Remove cache marker & advance > 65s -> must find job in custom_intraday_jobs (NOT fail on empty default 'jobs')
            Cache::forget(IntradaySessionManager::activeBatchCacheKey($this->tradingDate));
            Carbon::setTestNow($baseNow->copy()->addSeconds(90));
            $this->assertTrue(IntradaySessionManager::hasActiveInitializationBatch($this->tradingDate));
            $this->assertFalse(Bus::findBatch($batchId)->cancelled());

            // 2. If configured queue table fails to inspect, must fail safely (return true, never cancel)
            config(['queue.connections.database.table' => 'missing_queue_table_xyz']);
            $this->assertTrue(IntradaySessionManager::hasActiveInitializationBatch($this->tradingDate));
            $this->assertFalse(Bus::findBatch($batchId)->cancelled());
        } finally {
            config(['queue.connections.database' => $origQueueConfig]);
            $connProp->setValue($queueManager, []);
            \Illuminate\Support\Facades\Schema::dropIfExists('custom_intraday_jobs');
        }
    }

    public function test_custom_batch_database_connection_and_custom_batch_table(): void
    {
        $baseNow = Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata');
        Carbon::setTestNow($baseNow);
        $this->seedFnoUniverse(3);

        $origBatchConfig = config('queue.batching');
        $origConnConfig = config('database.connections.custom_batch_conn');

        try {
            config([
                'database.connections.custom_batch_conn' => [
                    'driver' => 'sqlite',
                    'database' => ':memory:',
                    'prefix' => '',
                    'foreign_key_constraints' => true,
                ],
                'queue.batching.database' => 'custom_batch_conn',
                'queue.batching.table' => 'custom_job_batches',
            ]);

            \Illuminate\Support\Facades\Schema::connection('custom_batch_conn')->create('custom_job_batches', function (\Illuminate\Database\Schema\Blueprint $table) {
                $table->string('id')->primary();
                $table->string('name');
                $table->integer('total_jobs');
                $table->integer('pending_jobs');
                $table->integer('failed_jobs');
                $table->longText('failed_job_ids');
                $table->mediumText('options')->nullable();
                $table->integer('cancelled_at')->nullable();
                $table->integer('created_at');
                $table->integer('finished_at')->nullable();
            });

            app()->forgetInstance(\Illuminate\Bus\DatabaseBatchRepository::class);
            app()->forgetInstance(\Illuminate\Bus\BatchRepository::class);

            (new InitializeIntradaySessionJob($this->tradingDate))->handle(app(IntradaySessionManager::class));

            $this->assertSame(1, DB::connection('custom_batch_conn')->table('custom_job_batches')->count());
            $this->assertSame(0, DB::table('job_batches')->count());

            $batchId = (string) DB::connection('custom_batch_conn')->table('custom_job_batches')->value('id');

            // Force fallback lookup directly against the configured batch connection & table
            Cache::forget(IntradaySessionManager::activeBatchCacheKey($this->tradingDate));
            Carbon::setTestNow($baseNow->copy()->addSeconds(90));

            $this->assertTrue(IntradaySessionManager::hasActiveInitializationBatch($this->tradingDate));
            $this->assertFalse(Bus::findBatch($batchId)->cancelled());
        } finally {
            config([
                'queue.batching' => $origBatchConfig,
                'database.connections.custom_batch_conn' => $origConnConfig,
            ]);
            DB::purge('custom_batch_conn');
            app()->forgetInstance(\Illuminate\Bus\DatabaseBatchRepository::class);
            app()->forgetInstance(\Illuminate\Bus\BatchRepository::class);
            Carbon::setTestNow();
        }
    }

    public function test_batch_repository_inspection_failure_preserves_active_batch(): void
    {
        $baseNow = Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata');
        Carbon::setTestNow($baseNow);
        $this->seedFnoUniverse(3);

        $origBatchConfig = config('queue.batching');
        $originalRepo = app(\Illuminate\Bus\BatchRepository::class);

        try {
            (new InitializeIntradaySessionJob($this->tradingDate))->handle(app(IntradaySessionManager::class));
            $batchId = (string) DB::table('job_batches')->value('id');

            // 1. Missing marker forces DB table lookup; missing batch table must preserve active batch
            Cache::forget(IntradaySessionManager::activeBatchCacheKey($this->tradingDate));
            Carbon::setTestNow($baseNow->copy()->addSeconds(65));
            config(['queue.batching.table' => 'nonexistent_job_batches_xyz']);

            $this->assertTrue(IntradaySessionManager::hasActiveInitializationBatch($this->tradingDate));

            // 2. Restore table & verify BatchRepository exception during Bus::findBatch() preserves active batch
            config(['queue.batching' => $origBatchConfig]);
            Cache::put(IntradaySessionManager::activeBatchCacheKey($this->tradingDate), [
                'batch_id' => $batchId,
                'heartbeat_at' => $baseNow->getTimestamp(),
            ], now()->addSeconds(900));

            $throwingRepo = \Mockery::mock(\Illuminate\Bus\BatchRepository::class);
            $throwingRepo->shouldReceive('find')
                ->once()
                ->with($batchId)
                ->andThrow(new \RuntimeException('Simulated batch repository failure'));
            app()->instance(\Illuminate\Bus\BatchRepository::class, $throwingRepo);

            $this->assertTrue(IntradaySessionManager::hasActiveInitializationBatch($this->tradingDate));

            app()->instance(\Illuminate\Bus\BatchRepository::class, $originalRepo);
            $this->assertFalse(Bus::findBatch($batchId)->cancelled());
        } finally {
            app()->instance(\Illuminate\Bus\BatchRepository::class, $originalRepo);
            config(['queue.batching' => $origBatchConfig]);
            Carbon::setTestNow();
        }
    }

    public function test_redis_lock_inspection_uses_lock_connection_not_cache_connection(): void
    {
        $baseNow = Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata');
        Carbon::setTestNow($baseNow);

        $cacheConn = new class {
            public array $existsCalls = [];
            public array $presentKeys = [];

            public function get(string $key): mixed
            {
                return null;
            }

            public function del(string ...$keys): int
            {
                return 0;
            }

            public function exists(string $key): int
            {
                $this->existsCalls[] = $key;
                return in_array($key, $this->presentKeys, true) ? 1 : 0;
            }
        };

        $lockConn = new class {
            public array $existsCalls = [];
            public array $presentKeys = [];

            public function get(string $key): mixed
            {
                return null;
            }

            public function del(string ...$keys): int
            {
                return 0;
            }

            public function exists(string $key): int
            {
                $this->existsCalls[] = $key;
                return in_array($key, $this->presentKeys, true) ? 1 : 0;
            }
        };

        $redisFactory = new class($cacheConn, $lockConn) implements \Illuminate\Contracts\Redis\Factory {
            public function __construct(
                private object $cacheConn,
                private object $lockConn
            ) {}

            public function connection($name = null)
            {
                return $name === 'default' ? $this->lockConn : $this->cacheConn;
            }

            public function resolve($name = null)
            {
                return $this->connection($name);
            }
        };

        $redisStore = new \Illuminate\Cache\RedisStore($redisFactory, 'test_prefix:', 'cache');
        $redisStore->setLockConnection('default');

        $expectedPrefixedKey = 'test_prefix:' . \App\Console\Commands\IntradayRecover::INIT_OVERLAP_KEY_PREFIX . $this->tradingDate;
        $origCacheDefault = config('cache.default');
        $origTestStore = config('cache.stores.test_redis_split');

        try {
            Cache::extend('test_redis_split', fn () => Cache::repository($redisStore));
            config([
                'cache.default' => 'test_redis_split',
                'cache.stores.test_redis_split' => ['driver' => 'test_redis_split'],
            ]);
            Cache::forgetDriver('test_redis_split');

            // Key exists ONLY on the cache connection -> lock inspection must NOT query cacheConn and returns false
            $cacheConn->presentKeys = [$expectedPrefixedKey];
            $lockConn->presentKeys = [];
            $this->assertFalse(IntradaySessionManager::isInitializationLockHeld($this->tradingDate));
            $this->assertSame([], $cacheConn->existsCalls);
            $this->assertSame([$expectedPrefixedKey], $lockConn->existsCalls);

            // Key exists on the lock connection -> returns true and still never queries cacheConn
            $lockConn->presentKeys = [$expectedPrefixedKey];
            $this->assertTrue(IntradaySessionManager::isInitializationLockHeld($this->tradingDate));
            $this->assertSame([], $cacheConn->existsCalls);
            $this->assertSame([$expectedPrefixedKey, $expectedPrefixedKey], $lockConn->existsCalls);
        } finally {
            config([
                'cache.default' => $origCacheDefault,
                'cache.stores.test_redis_split' => $origTestStore,
            ]);
            Cache::forgetDriver('test_redis_split');
            Carbon::setTestNow();
        }
    }

    public function test_unsupported_queue_driver_fails_safe_and_preserves_active_batch(): void
    {
        $baseNow = Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata');
        Carbon::setTestNow($baseNow);
        $this->seedFnoUniverse(3);

        $origQueueDefault = config('queue.default');
        $origSyncDriver = config('queue.connections.sync.driver');

        try {
            (new InitializeIntradaySessionJob($this->tradingDate))->handle(app(IntradaySessionManager::class));
            $batchId = (string) DB::table('job_batches')->value('id');

            // Switch to an unsupported/non-database queue driver and advance well past stale threshold
            config([
                'queue.default' => 'sync',
                'queue.connections.sync.driver' => 'sync',
            ]);
            Cache::forget(IntradaySessionManager::activeBatchCacheKey($this->tradingDate));
            Carbon::setTestNow($baseNow->copy()->addSeconds(900));

            $this->assertTrue(IntradaySessionManager::hasActiveInitializationBatch($this->tradingDate));
            $this->assertFalse(Bus::findBatch($batchId)->cancelled());
        } finally {
            config([
                'queue.default' => $origQueueDefault,
                'queue.connections.sync.driver' => $origSyncDriver,
            ]);
            Carbon::setTestNow();
        }
    }

    public function test_coordinator_holds_overlap_lock_blocks_concurrent_coordinator_and_releases_on_success_and_failure(): void
    {
        $date = '2026-12-18';
        $baseNow = Carbon::parse("{$date} 09:15:00", 'Asia/Kolkata');
        Carbon::setTestNow($baseNow);

        $this->seedFnoUniverse(3);
        $realUniverse = app(\App\Services\MarketData\UniverseManager::class);

        $lockKey = "laravel-queue-overlap:intraday_init_{$date}";
        $dbLockKey = Cache::store('database')->getPrefix() . $lockKey;
        $lockHeldDuringExecution = false;
        $concurrentBlockedDuringExecution = false;

        $probingUniverse = new class($realUniverse, $date, $dbLockKey, $lockHeldDuringExecution, $concurrentBlockedDuringExecution) extends \App\Services\MarketData\UniverseManager {
            public bool $probed = false;

            public function __construct(
                private \App\Services\MarketData\UniverseManager $inner,
                private string $date,
                private string $dbLockKey,
                private bool &$lockHeldDuringExecution,
                private bool &$concurrentBlockedDuringExecution
            ) {}

            public function getFnoConstituents(): \Illuminate\Support\Collection
            {
                if (!$this->probed) {
                    $this->probed = true;
                    $this->lockHeldDuringExecution = DB::table('cache_locks')
                        ->where('key', $this->dbLockKey)
                        ->where('expiration', '>', Carbon::now()->getTimestamp())
                        ->exists();

                    $secondJob = (new InitializeIntradaySessionJob($this->date))->withFakeQueueInteractions();

                    $secondRan = false;
                    $middleware = $secondJob->middleware()[0];
                    $middleware->handle($secondJob, function () use (&$secondRan) {
                        $secondRan = true;
                    });

                    $this->concurrentBlockedDuringExecution = !$secondRan && $secondJob->job->isReleased();
                }

                return $this->inner->getFnoConstituents();
            }
        };

        $this->app->instance(\App\Services\MarketData\UniverseManager::class, $probingUniverse);
        $this->app->forgetInstance(IntradaySessionManager::class);

        try {
            // 1. Success path: executes holding lock, blocks concurrent coordinator, releases on completion
            dispatch(new InitializeIntradaySessionJob($date));
            DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
            app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 180));

            $this->assertTrue($lockHeldDuringExecution, 'Coordinator overlap lock must be held while executing.');
            $this->assertTrue($concurrentBlockedDuringExecution, 'Concurrent coordinator must be blocked and released back to queue.');
            $this->assertFalse(
                DB::table('cache_locks')->where('key', $dbLockKey)->exists(),
                'Coordinator overlap lock must be released after successful execution.'
            );
            $this->assertSame(0, DB::table('failed_jobs')->count());
            $this->assertSame(1, DB::table('job_batches')->count());

            // 2. Failure path: missing F&O universe throws IncompleteInitializationException; middleware still releases lock
            DB::table('jobs')->delete();
            DB::table('job_batches')->delete();
            MarketUniverse::query()->delete();

            dispatch(new InitializeIntradaySessionJob($date));
            DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
            app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 180));

            $this->assertFalse(
                DB::table('cache_locks')->where('key', $dbLockKey)->exists(),
                'Coordinator overlap lock must be released even when handle() fails.'
            );
            $this->assertDatabaseHas('intraday_automation_logs', [
                'trading_date' => $date,
                'job_type' => 'INTRADAY_SESSION_INIT',
                'status' => 'FAILED',
            ]);
        } finally {
            $this->app->forgetInstance(\App\Services\MarketData\UniverseManager::class);
            $this->app->forgetInstance(IntradaySessionManager::class);
            Carbon::setTestNow();
        }
    }

    public function test_mysql_same_second_heartbeat_and_chunk_renewal_preserve_ownership_and_extend_ttl(): void
    {
        $date = '2026-12-18';
        $baseNow = Carbon::parse("{$date} 09:15:00", 'Asia/Kolkata');
        Carbon::setTestNow($baseNow);
        $this->seedFnoUniverse(3);

        $origCacheDefault = config('cache.default');
        $origStoreConfig = config('cache.stores.mysql_strict_db');

        // Custom DatabaseStore subclass whose DatabaseLock::refresh() simulates MySQL PDO's
        // 0-affected-rows behavior when updated expiration equals the existing column value.
        Cache::extend('mysql_strict_db', function ($app) {
            $connection = $app['db']->connection(config('cache.stores.database.connection'));
            $store = new class($connection, 'cache', '', 'cache_locks', [2, 100]) extends \Illuminate\Cache\DatabaseStore {
                public function lock($name, $seconds = 0, $owner = null): \Illuminate\Contracts\Cache\Lock
                {
                    $owner ??= \Illuminate\Support\Str::random();
                    $lockConn = $this->getLockConnection() ?? $this->getConnection();
                    return new class($lockConn, $this->lockTable, $this->prefix . $name, $seconds, $owner, $this->lockLottery) extends \Illuminate\Cache\DatabaseLock {
                        public function refresh($seconds = null)
                        {
                            $seconds ??= $this->seconds;
                            $targetExpiration = $this->expiresAt($seconds);
                            $existingExpiration = $this->connection->table($this->table)
                                ->where('key', $this->name)
                                ->where('owner', $this->owner)
                                ->where('expiration', '>', $this->currentTime())
                                ->value('expiration');

                            if ($existingExpiration === null || (int) $existingExpiration === (int) $targetExpiration) {
                                return false;
                            }

                            return parent::refresh($seconds);
                        }
                    };
                }
            };

            return Cache::repository($store);
        });

        config([
            'cache.stores.mysql_strict_db' => ['driver' => 'mysql_strict_db'],
            'cache.default' => 'mysql_strict_db',
        ]);
        Cache::forgetDriver('mysql_strict_db');

        try {
            // 1. Coordinator must succeed in the same Unix second without triggering a failing refresh()
            dispatch(new InitializeIntradaySessionJob($date));
            DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
            app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 180));
            $this->assertSame(0, DB::table('failed_jobs')->count());
            $this->assertSame(1, DB::table('jobs')->count());

            // 2. Chunk job executes immediate same-second heartbeat cleanly, then renews TTL after +180s
            $chunkKey = "laravel-queue-overlap:intraday_init_chunk_{$date}_0";
            $sameSecondOk = false;
            $renewedPastInitial = false;
            $concurrentChunkBlocked = false;

            $levelMock = $this->createMock(PreviousTradingDayLevelService::class);
            $levelMock->expects($this->once())
                ->method('syncSymbolsForSession')
                ->willReturnCallback(function (IntradayTradingSession $session, array $symbols, $injected, $heartbeat) use (&$sameSecondOk, &$renewedPastInitial, &$concurrentChunkBlocked, $chunkKey, $baseNow) {
                    // Already at frozen $baseNow (same Unix second as middleware lock acquisition)
                    $initialExp = (int) DB::table('cache_locks')->where('key', $chunkKey)->value('expiration');
                    $heartbeat();
                    $sameSecondOk = true;

                    $probe = Cache::lock($chunkKey, 260);
                    $concurrentChunkBlocked = !$probe->get();
                    if (!$concurrentChunkBlocked) {
                        $probe->release();
                    }

                    // Advance +180s -> refresh() must update expiration to base + 180 + 260 (> initial)
                    Carbon::setTestNow($baseNow->copy()->addSeconds(180));
                    $heartbeat();
                    $updatedExp = (int) DB::table('cache_locks')->where('key', $chunkKey)->value('expiration');
                    $renewedPastInitial = $updatedExp > $initialExp;

                    foreach ($symbols as $sym) {
                        IntradayPreviousDayLevel::updateOrCreate(
                            ['trading_date' => $session->trading_date, 'symbol' => $sym],
                            [
                                'intraday_session_id' => $session->id,
                                'previous_trading_date' => '2026-12-17',
                                'previous_high' => 1010.0,
                                'previous_low' => 990.0,
                                'previous_close' => 1000.0,
                            ]
                        );
                    }

                    return [
                        'completed' => true,
                        'stop_reason' => null,
                        'cooldown_remaining_seconds' => 0.0,
                        'total' => count($symbols),
                        'stored' => count($symbols),
                        'skipped_existing' => 0,
                        'missing' => [],
                        'errors' => [],
                    ];
                });
            $this->app->instance(PreviousTradingDayLevelService::class, $levelMock);

            DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
            app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 240));

            $this->assertTrue($sameSecondOk);
            $this->assertTrue($concurrentChunkBlocked);
            $this->assertTrue($renewedPastInitial);
            $this->assertSame(0, DB::table('failed_jobs')->count());
            $this->assertSame(0, DB::table('jobs')->count());
            $this->assertFalse(DB::table('cache_locks')->where('key', $chunkKey)->exists());
            $this->assertDatabaseHas('intraday_trading_sessions', [
                'trading_date' => $date,
                'session_status' => IntradayTradingSession::STATUS_RUNNING,
            ]);
        } finally {
            config([
                'cache.default' => $origCacheDefault,
                'cache.stores.mysql_strict_db' => $origStoreConfig,
            ]);
            Cache::forgetDriver('mysql_strict_db');
            Carbon::setTestNow();
        }
    }

    public function test_monday_december_21_resolves_friday_or_pre_holiday_trading_day_across_chunks(): void
    {
        $mondayDate = '2026-12-21';
        Carbon::setTestNow(Carbon::parse("{$mondayDate} 09:15:00", 'Asia/Kolkata'));
        ScanSetting::set('groww_last_token_update', "{$mondayDate} 07:00:00");

        $clock = 1797824700.0;
        $this->bindFastVirtualProvider($clock);

        $this->seedFnoUniverse(2);

        Http::fake([
            'api.groww.in/v1/historical/candles*candle_interval=1day*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'candles' => [
                        ['2026-12-17T00:00:00', 940.0, 960.0, 930.0, 955.0, 120000],
                        ['2026-12-18T00:00:00', 955.0, 990.0, 950.0, 985.0, 150000], // Friday
                        ['2026-12-19T00:00:00', 985.0, 999.0, 980.0, 995.0, 10],     // Saturday -> excluded
                        ['2026-12-20T00:00:00', 995.0, 1010.0, 990.0, 1005.0, 10],   // Sunday -> excluded
                    ],
                ],
            ], 200),
        ]);

        dispatch(new InitializeIntradaySessionJob($mondayDate));
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 240));
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 240));

        $this->assertDatabaseHas('intraday_trading_sessions', [
            'trading_date' => $mondayDate,
            'session_status' => IntradayTradingSession::STATUS_RUNNING,
        ]);
        $this->assertDatabaseHas('intraday_previous_day_levels', [
            'trading_date' => $mondayDate,
            'symbol' => 'FNOSYM001',
            'previous_trading_date' => '2026-12-18',
            'previous_high' => 990.0,
            'previous_low' => 950.0,
        ]);

        // Holiday Friday 2026-12-18 must fall back to Thursday 2026-12-17 cleanly
        IntradayPreviousDayLevel::where('trading_date', $mondayDate)->delete();
        MarketHoliday::create([
            'holiday_date' => '2026-12-18',
            'description' => 'Special Holiday',
            'is_trading_holiday' => true,
        ]);
        $session = IntradayTradingSession::where('trading_date', $mondayDate)->first();
        $resHoliday = app(PreviousTradingDayLevelService::class)->syncSymbolsForSession($session, ['FNOSYM001']);

        $this->assertTrue($resHoliday['completed']);
        $this->assertDatabaseHas('intraday_previous_day_levels', [
            'trading_date' => $mondayDate,
            'symbol' => 'FNOSYM001',
            'previous_trading_date' => '2026-12-17',
            'previous_high' => 960.0,
            'previous_low' => 930.0,
        ]);
    }

    public function test_chunk_job_fails_fast_via_max_exceptions_on_auth_required_and_missing_instrument(): void
    {
        $mondayDate = '2026-12-21';
        Carbon::setTestNow(Carbon::parse("{$mondayDate} 09:15:00", 'Asia/Kolkata'));
        ScanSetting::set('groww_last_token_update', "{$mondayDate} 07:00:00");

        $clock = 1797824700.0;
        $this->bindFastVirtualProvider($clock);

        $this->seedFnoUniverse(2);

        // First symbol succeeds; second symbol triggers 401 AUTH_REQUIRED -> chunk must throw (NOT release every 2s)
        $callCount = 0;
        Http::fake([
            'api.groww.in/v1/historical/candles*candle_interval=1day*' => function () use (&$callCount) {
                $callCount++;
                if ($callCount === 1) {
                    return Http::response([
                        'status' => 'SUCCESS',
                        'payload' => [
                            'candles' => [
                                ['2026-12-18T00:00:00', 955.0, 990.0, 950.0, 985.0, 150000],
                            ],
                        ],
                    ], 200);
                }

                return Http::response(['status' => 'FAILURE', 'message' => 'Unauthorized token'], 401);
            },
        ]);

        dispatch(new InitializeIntradaySessionJob($mondayDate));
        // 1. Run coordinator
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 240));

        // 2. Run chunk through 5 exceptions -> must land in failed_jobs (not loop endlessly) while keeping FNOSYM001 saved
        $attemptsRun = 0;
        while (DB::table('jobs')->where('queue', 'intraday')->count() > 0 && $attemptsRun < 10) {
            DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
            $this->artisan('queue:work', [
                'connection' => 'database',
                '--queue' => 'intraday',
                '--once' => true,
                '--tries' => 0,
                '--timeout' => 240,
            ])->assertSuccessful();
            $attemptsRun++;
        }

        $this->assertSame(5, $attemptsRun, 'AUTH_REQUIRED must consume maxExceptions=5 instead of spinning via release(2).');
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertDatabaseHas('intraday_previous_day_levels', [
            'trading_date' => $mondayDate,
            'symbol' => 'FNOSYM001',
        ]);
        $this->assertDatabaseHas('intraday_trading_sessions', [
            'trading_date' => $mondayDate,
            'session_status' => IntradayTradingSession::STATUS_FAILED,
        ]);

        // Missing MarketInstrument row must also reject without fabricating NSE-FNOSYM002
        MarketInstrument::where('trading_symbol', 'FNOSYM002')->update(['is_active' => false]);
        $session = IntradayTradingSession::where('trading_date', $mondayDate)->first();
        $resMissing = app(PreviousTradingDayLevelService::class)->syncSymbolsForSession($session, ['FNOSYM002']);

        $this->assertTrue($resMissing['completed']);
        $this->assertSame(['FNOSYM002'], $resMissing['missing']);
        $this->assertSame(['FNOSYM002'], $resMissing['missing_instruments']);
        $this->assertStringContainsString('Missing active Groww instrument mapping', $resMissing['errors']['FNOSYM002'] ?? '');
    }

    public function test_http_429_retry_and_repeated_429_never_marks_symbols_permanently_missing(): void
    {
        $mondayDate = '2026-12-21';
        Carbon::setTestNow(Carbon::parse("{$mondayDate} 09:17:00", 'Asia/Kolkata'));
        ScanSetting::set('groww_last_token_update', "{$mondayDate} 07:00:00");

        $clock = 1797824820.0;
        $this->bindFastVirtualProvider($clock);
        $this->seedFnoUniverse(2);

        $session = IntradayTradingSession::create([
            'trading_date' => $mondayDate,
            'session_status' => IntradayTradingSession::STATUS_WAITING,
        ]);

        // 1. HTTP 429 on attempt 1 followed by 200 success -> level persisted, missing empty
        Http::fake([
            'api.groww.in/v1/historical/candles*NSE-FNOSYM001*' => Http::sequence()
                ->push(['status' => 'FAILURE', 'message' => 'Too many requests'], 429, ['Retry-After' => '2'])
                ->push([
                    'status' => 'SUCCESS',
                    'payload' => [
                        'candles' => [
                            ['2026-12-18T00:00:00', 1000.0, 1025.0, 995.0, 1015.0, 120000],
                        ],
                    ],
                ], 200),
            // 2. Repeated HTTP 429 (all 3 attempts) on FNOSYM002 -> must return stop_reason=RATE_LIMITED even when budgetMode=false!
            'api.groww.in/v1/historical/candles*NSE-FNOSYM002*' => Http::response(
                ['status' => 'FAILURE', 'message' => 'Rate limit exceeded'],
                429,
                ['Retry-After' => '2']
            ),
        ]);

        // Call syncSymbolsForSession WITHOUT budget args (budgetMode = false, as in syncForSession / recovery)
        $res = app(PreviousTradingDayLevelService::class)->syncSymbolsForSession($session, ['FNOSYM001', 'FNOSYM002']);

        $this->assertFalse($res['completed']);
        $this->assertSame('RATE_LIMITED', $res['stop_reason']);
        $this->assertSame([], $res['missing'], 'Repeated HTTP 429 must never populate missing historical data.');
        $this->assertSame(1, $res['stored']);
        $this->assertDatabaseHas('intraday_previous_day_levels', [
            'trading_date' => $mondayDate,
            'symbol' => 'FNOSYM001',
            'previous_high' => 1025.0,
        ]);
        $this->assertDatabaseMissing('intraday_previous_day_levels', [
            'trading_date' => $mondayDate,
            'symbol' => 'FNOSYM002',
        ]);
    }

    public function test_http_5xx_timeout_401_403_and_empty_or_malformed_payload_classification(): void
    {
        $mondayDate = '2026-12-21';
        Carbon::setTestNow(Carbon::parse("{$mondayDate} 09:18:00", 'Asia/Kolkata'));
        ScanSetting::set('groww_last_token_update', "{$mondayDate} 07:00:00");

        $clock = 1797824880.0;
        $this->bindFastVirtualProvider($clock);
        $this->seedFnoUniverse(6);

        $session = IntradayTradingSession::create([
            'trading_date' => $mondayDate,
            'session_status' => IntradayTradingSession::STATUS_WAITING,
        ]);

        $phase = 'mixed';
        $timeoutCalls = 1;
        $sym1Calls = 0;
        Http::fake(function ($request) use (&$phase, &$sym1Calls, &$timeoutCalls) {
            if ($phase === 'empty') {
                return Http::response(['status' => 'SUCCESS', 'payload' => ['candles' => []]], 200);
            }
            if ($phase === 'forbidden') {
                return Http::response(['message' => 'Forbidden'], 403);
            }

            $sym = $request->data()['groww_symbol'] ?? '';
            if ($sym === 'NSE-FNOSYM001') {
                return (++$sym1Calls === 1)
                    ? Http::response(['message' => 'Service unavailable'], 503)
                    : Http::response(['status' => 'SUCCESS', 'payload' => ['candles' => [['2026-12-18T00:00:00', 100.0, 110.0, 95.0, 108.0, 5000]]]], 200);
            }
            if ($sym === 'NSE-FNOSYM002') {
                if ($timeoutCalls === 1) {
                    $timeoutCalls++;
                    throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out');
                }
                return Http::response(['status' => 'SUCCESS', 'payload' => ['candles' => [['2026-12-18T00:00:00', 200.0, 215.0, 198.0, 212.0, 6000]]]], 200);
            }
            if ($sym === 'NSE-FNOSYM003') {
                return Http::response(['message' => 'Bad Gateway'], 502);
            }
            if ($sym === 'NSE-FNOSYM004') {
                return Http::response(['status' => 'SUCCESS', 'payload' => ['candles' => []]], 200);
            }
            if ($sym === 'NSE-FNOSYM005') {
                return Http::response(['status' => 'FAILURE', 'error' => ['errorMessage' => 'Upstream failure'], 'payload' => ['candles' => []]], 200);
            }
            return Http::response(['status' => 'SUCCESS', 'payload' => ['candles' => [['2026-12-20T00:00:00', 300.0, 310.0, 295.0, 305.0, 100]]]], 200);
        });

        $res = app(PreviousTradingDayLevelService::class)->syncSymbolsForSession(
            $session,
            ['FNOSYM001', 'FNOSYM002', 'FNOSYM003', 'FNOSYM004', 'FNOSYM005', 'FNOSYM006']
        );

        $this->assertTrue($res['completed']);
        $this->assertSame(2, $res['stored'], '503+200 and Timeout+200 must persist cleanly.');
        $this->assertArrayHasKey('FNOSYM003', $res['transient_errors']);
        $this->assertSame(['FNOSYM004'], $res['empty_candle_symbols']);
        $this->assertArrayHasKey('FNOSYM005', $res['payload_errors']);
        $this->assertSame(['FNOSYM006'], $res['no_data_symbols']);

        // Existing valid levels (FNOSYM001, FNOSYM002) are NEVER overwritten by subsequent empty/error responses
        $phase = 'empty';
        $recheck = app(PreviousTradingDayLevelService::class)->syncSymbolsForSession($session, ['FNOSYM001', 'FNOSYM002']);
        $this->assertTrue($recheck['completed']);
        $this->assertSame(2, $recheck['skipped_existing']);
        $this->assertDatabaseHas('intraday_previous_day_levels', [
            'trading_date' => $mondayDate,
            'symbol' => 'FNOSYM001',
            'previous_high' => 110.0,
        ]);

        // HTTP 403 authentication failure reported cleanly as AUTH_REQUIRED (never added to missing/no_data_symbols)
        $phase = 'forbidden';
        $authRes = app(PreviousTradingDayLevelService::class)->syncSymbolsForSession($session, ['FNOSYM003']);
        $this->assertFalse($authRes['completed']);
        $this->assertSame('AUTH_REQUIRED', $authRes['stop_reason']);
        $this->assertSame([], $authRes['missing']);
        $this->assertSame([], $authRes['no_data_symbols']);
        $this->assertArrayHasKey('FNOSYM003', $authRes['errors']);
    }

    public function test_partial_chunk_resumes_safely_on_429_respecting_shared_cooldown_and_requiring_all_levels(): void
    {
        $mondayDate = '2026-12-21';
        Carbon::setTestNow(Carbon::parse("{$mondayDate} 09:15:00", 'Asia/Kolkata'));
        ScanSetting::set('groww_last_token_update', "{$mondayDate} 07:00:00");

        $clock = 1797824700.0;
        $limiter = $this->bindFastVirtualProvider($clock);
        $this->seedFnoUniverse(3);

        // 1. Active shared cooldown prevents any HTTP call during its active period
        $limiter->registerCooldown(18.0, $clock);
        $sym2Calls = 0;
        $calledSymbols = [];
        Http::fake(function ($request) use (&$sym2Calls, &$calledSymbols) {
            $sym = $request->data()['groww_symbol'] ?? '';
            $calledSymbols[] = $sym;

            if ($sym === 'NSE-FNOSYM001') {
                return Http::response(['status' => 'SUCCESS', 'payload' => ['candles' => [['2026-12-18T00:00:00', 100.0, 105.0, 99.0, 104.0, 1000]]]], 200);
            }

            if ($sym === 'NSE-FNOSYM002') {
                $sym2Calls++;
                if ($sym2Calls <= 3) {
                    return Http::response(['message' => 'Too many requests'], 429);
                }
                return Http::response(['status' => 'SUCCESS', 'payload' => ['candles' => [['2026-12-18T00:00:00', 200.0, 210.0, 195.0, 205.0, 2000]]]], 200);
            }

            return Http::response(['status' => 'SUCCESS', 'payload' => ['candles' => [['2026-12-18T00:00:00', 300.0, 310.0, 295.0, 308.0, 3000]]]], 200);
        });

        $session = IntradayTradingSession::create([
            'trading_date' => $mondayDate,
            'session_status' => IntradayTradingSession::STATUS_WAITING,
        ]);
        $blockedByCooldown = app(PreviousTradingDayLevelService::class)->syncSymbolsForSession(
            $session,
            ['FNOSYM001', 'FNOSYM002', 'FNOSYM003'],
            null,
            null,
            60.0,
            230.0,
            15.0,
            fn () => $clock,
            $clock
        );
        $this->assertFalse($blockedByCooldown['completed']);
        $this->assertSame('RATE_LIMITED', $blockedByCooldown['stop_reason']);
        $this->assertSame([], $calledSymbols, 'No HTTP request should be sent while shared cooldown is active.');

        // Advance clock past cooldown
        $clock += 20.0;
        $limiter->reset();

        // Remove temporary session so coordinator runs cleanly from start
        $session->delete();
        dispatch(new InitializeIntradaySessionJob($mondayDate));

        // Run coordinator
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 240));

        // First chunk attempt: FNOSYM001 saved, FNOSYM002 hits 429 x3 -> released back to queue
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'intraday',
            '--once' => true,
            '--tries' => 0,
            '--timeout' => 240,
        ])->assertSuccessful();

        $this->assertDatabaseHas('intraday_previous_day_levels', ['trading_date' => $mondayDate, 'symbol' => 'FNOSYM001']);
        $this->assertDatabaseMissing('intraday_previous_day_levels', ['trading_date' => $mondayDate, 'symbol' => 'FNOSYM002']);
        $this->assertSame(1, DB::table('jobs')->where('queue', 'intraday')->count(), 'Chunk paused on 429 must be released back to queue.');
        $this->assertSame(0, DB::table('failed_jobs')->count());

        // Initialization must NOT be RUNNING while only 1/3 levels exist
        $this->assertDatabaseMissing('intraday_trading_sessions', [
            'trading_date' => $mondayDate,
            'session_status' => IntradayTradingSession::STATUS_RUNNING,
        ]);

        // Advance clock past cooldown, clear history, and resume chunk
        $clock += 20.0;
        $limiter->reset();
        $calledSymbols = [];

        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'intraday',
            '--once' => true,
            '--tries' => 0,
            '--timeout' => 240,
        ])->assertSuccessful();

        $this->assertNotContains('NSE-FNOSYM001', $calledSymbols, 'Already persisted symbol must not be re-fetched on chunk resume.');
        $this->assertContains('NSE-FNOSYM002', $calledSymbols);
        $this->assertContains('NSE-FNOSYM003', $calledSymbols);
        $this->assertSame(3, IntradayPreviousDayLevel::where('trading_date', $mondayDate)->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertDatabaseHas('intraday_trading_sessions', [
            'trading_date' => $mondayDate,
            'session_status' => IntradayTradingSession::STATUS_RUNNING,
        ]);
    }

    public function test_direct_initialize_session_partial_429_does_not_mark_running_and_recovers_preserving_valid_rows(): void
    {
        $tradingDate = '2026-12-21';
        Carbon::setTestNow(Carbon::parse("{$tradingDate} 09:15:00", 'Asia/Kolkata'));
        ScanSetting::set('groww_last_token_update', "{$tradingDate} 07:00:00");

        try {
            $clock = 1797824700.0;
            $this->bindFastVirtualProvider($clock);
            $this->seedFnoUniverse(4);

            $phase = 'partial_429';
            $calledByPhase = [];

            Http::fake(function ($request) use (&$phase, &$calledByPhase) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
                $sym = (string) ($q['groww_symbol'] ?? '');
                $calledByPhase[$phase][] = $sym;

                if ($phase === 'partial_429') {
                    if ($sym === 'NSE-FNOSYM001') {
                        return Http::response([
                            'status' => 'SUCCESS',
                            'payload' => ['candles' => [['2026-12-18T00:00:00', 500.0, 515.0, 495.0, 510.0, 100000]]],
                        ], 200);
                    }
                    if ($sym === 'NSE-FNOSYM002') {
                        return Http::response([
                            'status' => 'SUCCESS',
                            'payload' => ['candles' => [['2026-12-18T00:00:00', 600.0, 615.0, 595.0, 610.0, 100000]]],
                        ], 200);
                    }

                    return Http::response(['status' => 'FAILURE', 'message' => 'Rate limit'], 429, ['Retry-After' => '3']);
                }

                return Http::response([
                    'status' => 'SUCCESS',
                    'payload' => ['candles' => [['2026-12-18T00:00:00', 700.0, 715.0, 695.0, 710.0, 100000]]],
                ], 200);
            });

            $manager = app(IntradaySessionManager::class);
            try {
                $manager->initializeSession($tradingDate);
                $this->fail('Expected IncompleteInitializationException when HTTP 429 leaves missing previous-day levels.');
            } catch (\App\Services\Intraday\IncompleteInitializationException $e) {
                $this->assertStringContainsString('Groww API rate-limited', $e->getMessage());
            }

            $firstSession = IntradayTradingSession::where('trading_date', $tradingDate)->firstOrFail();
            $this->assertSame(IntradayTradingSession::STATUS_FAILED, $firstSession->session_status);
            $this->assertNotSame(IntradayTradingSession::STATUS_RUNNING, $firstSession->session_status);

            $prereqBefore = $manager->checkInitializationPrerequisite($tradingDate, $firstSession, false);
            $this->assertFalse($prereqBefore['levels_ready']);
            $this->assertFalse($prereqBefore['ready']);
            $this->assertSame(2, $prereqBefore['present_count']);
            $this->assertEqualsCanonicalizing(['FNOSYM003', 'FNOSYM004'], $prereqBefore['missing_symbols']);

            $this->assertDatabaseHas('intraday_previous_day_levels', [
                'trading_date' => $tradingDate,
                'symbol' => 'FNOSYM001',
                'previous_high' => 515.0,
                'previous_low' => 495.0,
            ]);
            $this->assertDatabaseHas('intraday_previous_day_levels', [
                'trading_date' => $tradingDate,
                'symbol' => 'FNOSYM002',
                'previous_high' => 615.0,
                'previous_low' => 595.0,
            ]);

            $clock += 10.0;
            Carbon::setTestNow(Carbon::parse("{$tradingDate} 09:15:10", 'Asia/Kolkata'));
            $phase = 'recovery';

            $recoveredSession = $manager->initializeSession($tradingDate);

            $this->assertSame(IntradayTradingSession::STATUS_RUNNING, $recoveredSession->session_status);
            $this->assertNotContains('NSE-FNOSYM001', $calledByPhase['recovery'] ?? []);
            $this->assertNotContains('NSE-FNOSYM002', $calledByPhase['recovery'] ?? []);
            $this->assertEqualsCanonicalizing(['NSE-FNOSYM003', 'NSE-FNOSYM004'], $calledByPhase['recovery'] ?? []);
            $this->assertSame(4, IntradayPreviousDayLevel::where('trading_date', $tradingDate)->count());
            $this->assertDatabaseHas('intraday_previous_day_levels', [
                'trading_date' => $tradingDate,
                'symbol' => 'FNOSYM001',
                'previous_high' => 515.0,
                'previous_low' => 495.0,
            ]);
            $this->assertDatabaseHas('intraday_previous_day_levels', [
                'trading_date' => $tradingDate,
                'symbol' => 'FNOSYM002',
                'previous_high' => 615.0,
                'previous_low' => 595.0,
            ]);
            $this->assertTrue($manager->checkInitializationPrerequisite($tradingDate, $recoveredSession, true)['ready']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_chunk_queue_work_recovers_from_5xx_and_connection_exception(): void
    {
        $tradingDate = '2026-12-21';
        Carbon::setTestNow(Carbon::parse("{$tradingDate} 09:15:00", 'Asia/Kolkata'));
        ScanSetting::set('groww_last_token_update', "{$tradingDate} 07:00:00");

        try {
            $clock = 1797824700.0;
            $this->bindFastVirtualProvider($clock);
            $this->seedFnoUniverse(3);

            $phase = 'transient_failures';
            $calledByPhase = [];

            Http::fake(function ($request) use (&$phase, &$calledByPhase) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
                $sym = (string) ($q['groww_symbol'] ?? '');
                $calledByPhase[$phase][] = $sym;

                if ($phase === 'transient_failures') {
                    if ($sym === 'NSE-FNOSYM001') {
                        return Http::response([
                            'status' => 'SUCCESS',
                            'payload' => ['candles' => [['2026-12-18T00:00:00', 500.0, 510.0, 490.0, 505.0, 100000]]],
                        ], 200);
                    }
                    if ($sym === 'NSE-FNOSYM002') {
                        return Http::response(['status' => 'FAILURE', 'message' => 'Upstream 503'], 503);
                    }

                    throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out');
                }

                return Http::response([
                    'status' => 'SUCCESS',
                    'payload' => ['candles' => [['2026-12-18T00:00:00', 700.0, 725.0, 690.0, 715.0, 100000]]],
                ], 200);
            });

            dispatch(new InitializeIntradaySessionJob($tradingDate));
            DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
            $this->artisan('queue:work', [
                'connection' => 'database',
                '--queue' => 'intraday',
                '--once' => true,
                '--tries' => 0,
                '--timeout' => 180,
            ])->assertSuccessful();

            // Attempt 1 of chunk job: FNOSYM001 persists; 5xx and ConnectionException release job back for retry
            DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
            $this->artisan('queue:work', [
                'connection' => 'database',
                '--queue' => 'intraday',
                '--once' => true,
                '--tries' => 0,
                '--timeout' => 240,
            ])->assertSuccessful();

            $this->assertSame(1, IntradayPreviousDayLevel::where('trading_date', $tradingDate)->count());
            $this->assertSame(1, DB::table('jobs')->where('queue', 'intraday')->count());
            $this->assertSame(0, DB::table('failed_jobs')->count());
            $this->assertSame(
                IntradayTradingSession::STATUS_WAITING,
                IntradayTradingSession::where('trading_date', $tradingDate)->value('session_status')
            );

            // Attempt 2 after transient issues clear: FNOSYM001 is skipped and chunk finishes cleanly
            $clock += 10.0;
            Carbon::setTestNow(Carbon::parse("{$tradingDate} 09:15:10", 'Asia/Kolkata'));
            $phase = 'recover_transient';

            DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
            $this->artisan('queue:work', [
                'connection' => 'database',
                '--queue' => 'intraday',
                '--once' => true,
                '--tries' => 0,
                '--timeout' => 240,
            ])->assertSuccessful();

            $this->assertNotContains('NSE-FNOSYM001', $calledByPhase['recover_transient'] ?? []);
            $this->assertEqualsCanonicalizing(['NSE-FNOSYM002', 'NSE-FNOSYM003'], $calledByPhase['recover_transient'] ?? []);
            $this->assertSame(3, IntradayPreviousDayLevel::where('trading_date', $tradingDate)->count());
            $this->assertSame(0, DB::table('jobs')->where('queue', 'intraday')->count());
            $this->assertSame(0, DB::table('failed_jobs')->count());
            $this->assertDatabaseHas('intraday_trading_sessions', [
                'trading_date' => $tradingDate,
                'session_status' => IntradayTradingSession::STATUS_RUNNING,
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_chunk_queue_work_rejects_malformed_and_empty_candles_and_marks_session_failed(): void
    {
        $tradingDate = '2026-12-21';
        Carbon::setTestNow(Carbon::parse("{$tradingDate} 09:15:00", 'Asia/Kolkata'));
        ScanSetting::set('groww_last_token_update', "{$tradingDate} 07:00:00");

        try {
            $clock = 1797824700.0;
            $this->bindFastVirtualProvider($clock);
            $this->seedFnoUniverse(3);

            Http::fake(function ($request) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
                $sym = (string) ($q['groww_symbol'] ?? '');

                if ($sym === 'NSE-FNOSYM001') {
                    return Http::response([
                        'status' => 'SUCCESS',
                        'payload' => ['candles' => [['2026-12-18T00:00:00', 500.0, 510.0, 490.0, 505.0, 100000]]],
                    ], 200);
                }

                if ($sym === 'NSE-FNOSYM002') {
                    return Http::response([
                        'status' => 'FAILURE',
                        'error' => ['message' => 'Malformed candle response'],
                        'payload' => ['candles' => [['2026-12-18T00:00:00', 100.0, 110.0, 90.0, 105.0, 1000]]],
                    ], 200);
                }

                return Http::response([
                    'status' => 'SUCCESS',
                    'payload' => ['candles' => []],
                ], 200);
            });

            dispatch(new InitializeIntradaySessionJob($tradingDate));
            DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
            $this->artisan('queue:work', [
                'connection' => 'database',
                '--queue' => 'intraday',
                '--once' => true,
                '--tries' => 0,
                '--timeout' => 180,
            ])->assertSuccessful();

            // Execute up to maxExceptions = 5 chunk attempts via queue:work until permanent failure
            for ($attempt = 1; $attempt <= 5; $attempt++) {
                $clock += 2.0;
                Carbon::setTestNow(Carbon::parse("{$tradingDate} 09:15:00", 'Asia/Kolkata')->addSeconds($attempt * 2));
                DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
                $this->artisan('queue:work', [
                    'connection' => 'database',
                    '--queue' => 'intraday',
                    '--once' => true,
                    '--tries' => 0,
                    '--timeout' => 240,
                ])->assertSuccessful();
            }

            $this->assertSame(0, DB::table('jobs')->where('queue', 'intraday')->count());
            $this->assertSame(1, DB::table('failed_jobs')->count());
            $this->assertSame(1, IntradayPreviousDayLevel::where('trading_date', $tradingDate)->count());
            $this->assertDatabaseHas('intraday_previous_day_levels', [
                'trading_date' => $tradingDate,
                'symbol' => 'FNOSYM001',
            ]);
            $this->assertDatabaseHas('intraday_trading_sessions', [
                'trading_date' => $tradingDate,
                'session_status' => IntradayTradingSession::STATUS_FAILED,
            ]);

            $prereq = app(IntradaySessionManager::class)->checkInitializationPrerequisite($tradingDate);
            $this->assertFalse($prereq['levels_ready']);
            $this->assertFalse($prereq['ready']);
            $this->assertEqualsCanonicalizing(['FNOSYM002', 'FNOSYM003'], $prereq['missing_symbols']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_invalid_previous_day_level_rows_are_rejected_and_repaired_while_preserving_valid_rows(): void
    {
        $tradingDate = '2026-12-21';
        Carbon::setTestNow(Carbon::parse("{$tradingDate} 09:15:00", 'Asia/Kolkata'));
        ScanSetting::set('groww_last_token_update', "{$tradingDate} 07:00:00");

        try {
            $clock = 1797824700.0;
            $this->bindFastVirtualProvider($clock);
            $this->seedFnoUniverse(7);

            $session = IntradayTradingSession::create([
                'trading_date' => $tradingDate,
                'session_status' => IntradayTradingSession::STATUS_WAITING,
            ]);

            // 5 distinct invalid rows + 1 future-date row + 1 valid sibling row
            IntradayPreviousDayLevel::create([
                'intraday_session_id' => $session->id,
                'trading_date' => $tradingDate,
                'symbol' => 'FNOSYM001',
                'previous_trading_date' => '2026-12-18',
                'previous_high' => 0.0,
                'previous_low' => 100.0,
            ]);
            IntradayPreviousDayLevel::create([
                'intraday_session_id' => $session->id,
                'trading_date' => $tradingDate,
                'symbol' => 'FNOSYM002',
                'previous_trading_date' => '2026-12-18',
                'previous_high' => 100.0,
                'previous_low' => 0.0,
            ]);
            IntradayPreviousDayLevel::create([
                'intraday_session_id' => $session->id,
                'trading_date' => $tradingDate,
                'symbol' => 'FNOSYM003',
                'previous_trading_date' => '2026-12-18',
                'previous_high' => 95.0,
                'previous_low' => 105.0,
            ]);
            IntradayPreviousDayLevel::create([
                'intraday_session_id' => $session->id,
                'trading_date' => $tradingDate,
                'symbol' => 'FNOSYM004',
                'previous_trading_date' => null,
                'previous_high' => 210.0,
                'previous_low' => 190.0,
            ]);
            IntradayPreviousDayLevel::create([
                'intraday_session_id' => $session->id,
                'trading_date' => $tradingDate,
                'symbol' => 'FNOSYM005',
                'previous_trading_date' => '2026-12-21', // equal to trading_date
                'previous_high' => 210.0,
                'previous_low' => 190.0,
            ]);
            IntradayPreviousDayLevel::create([
                'intraday_session_id' => $session->id,
                'trading_date' => $tradingDate,
                'symbol' => 'FNOSYM006',
                'previous_trading_date' => '2026-12-22', // after trading_date
                'previous_high' => 210.0,
                'previous_low' => 190.0,
            ]);
            IntradayPreviousDayLevel::create([
                'intraday_session_id' => $session->id,
                'trading_date' => $tradingDate,
                'symbol' => 'FNOSYM007',
                'previous_trading_date' => '2026-12-18',
                'previous_high' => 888.0,
                'previous_low' => 777.0,
            ]);

            $manager = app(IntradaySessionManager::class);
            $initialPrereq = $manager->checkInitializationPrerequisite($tradingDate, $session, false);
            $this->assertFalse($initialPrereq['levels_ready']);
            $this->assertSame(1, $initialPrereq['present_count']);
            $this->assertEqualsCanonicalizing(
                ['FNOSYM001', 'FNOSYM002', 'FNOSYM003', 'FNOSYM004', 'FNOSYM005', 'FNOSYM006'],
                $initialPrereq['missing_symbols']
            );

            $phase = 'partial_repair';
            $calledByPhase = [];

            Http::fake(function ($request) use (&$phase, &$calledByPhase) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
                $sym = (string) ($q['groww_symbol'] ?? '');
                $calledByPhase[$phase][] = $sym;

                if ($phase === 'partial_repair' && $sym === 'NSE-FNOSYM006') {
                    return Http::response([
                        'status' => 'SUCCESS',
                        'payload' => ['candles' => []],
                    ], 200);
                }

                return Http::response([
                    'status' => 'SUCCESS',
                    'payload' => ['candles' => [['2026-12-18T00:00:00', 500.0, 520.0, 480.0, 510.0, 100000]]],
                ], 200);
            });

            // Partial repair: 5 invalid rows repaired, valid FNOSYM007 untouched, FNOSYM006 still missing -> throws & stays FAILED
            try {
                $manager->initializeSession($tradingDate);
                $this->fail('Expected IncompleteInitializationException while FNOSYM006 still has empty candles.');
            } catch (\App\Services\Intraday\IncompleteInitializationException $e) {
                $this->assertStringContainsString('FNOSYM006', $e->getMessage());
            }

            $partialSession = IntradayTradingSession::where('trading_date', $tradingDate)->firstOrFail();
            $this->assertSame(IntradayTradingSession::STATUS_FAILED, $partialSession->session_status);
            $this->assertNotContains('NSE-FNOSYM007', $calledByPhase['partial_repair'] ?? []);

            foreach (['FNOSYM001', 'FNOSYM002', 'FNOSYM003', 'FNOSYM004', 'FNOSYM005'] as $repairedSym) {
                $this->assertDatabaseHas('intraday_previous_day_levels', [
                    'trading_date' => $tradingDate,
                    'symbol' => $repairedSym,
                    'previous_trading_date' => '2026-12-18',
                    'previous_high' => 520.0,
                    'previous_low' => 480.0,
                ]);
            }
            $this->assertDatabaseHas('intraday_previous_day_levels', [
                'trading_date' => $tradingDate,
                'symbol' => 'FNOSYM007',
                'previous_trading_date' => '2026-12-18',
                'previous_high' => 888.0,
                'previous_low' => 777.0,
            ]);

            $midPrereq = $manager->checkInitializationPrerequisite($tradingDate, $partialSession, false);
            $this->assertFalse($midPrereq['levels_ready']);
            $this->assertSame(['FNOSYM006'], $midPrereq['missing_symbols']);

            // Complete repair: only remaining invalid FNOSYM006 is re-fetched -> session becomes RUNNING
            $phase = 'complete_repair';
            $repairedSession = $manager->initializeSession($tradingDate);

            $this->assertSame(['NSE-FNOSYM006'], $calledByPhase['complete_repair'] ?? []);
            $this->assertSame(IntradayTradingSession::STATUS_RUNNING, $repairedSession->session_status);
            $this->assertDatabaseHas('intraday_previous_day_levels', [
                'trading_date' => $tradingDate,
                'symbol' => 'FNOSYM006',
                'previous_trading_date' => '2026-12-18',
                'previous_high' => 520.0,
                'previous_low' => 480.0,
            ]);
            $this->assertDatabaseHas('intraday_previous_day_levels', [
                'trading_date' => $tradingDate,
                'symbol' => 'FNOSYM007',
                'previous_high' => 888.0,
                'previous_low' => 777.0,
            ]);
            $this->assertTrue($manager->checkInitializationPrerequisite($tradingDate, $repairedSession, true)['ready']);
        } finally {
            Carbon::setTestNow();
        }
    }
}
