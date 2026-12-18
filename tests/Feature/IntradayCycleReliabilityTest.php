<?php

namespace Tests\Feature;

use App\Jobs\Intraday\ProcessIntradayCandlesAndStrategiesJob;
use App\Models\IntradayAutomationLog;
use App\Models\IntradayCandle;
use App\Models\IntradayPreviousDayLevel;
use App\Models\IntradayTradingSession;
use App\Models\IntradaySignal;
use App\Models\MarketInstrument;
use App\Models\MarketUniverse;
use App\Models\ScanSetting;
use App\Models\Stock;
use App\Services\Intraday\IntradayCandleService;
use App\Services\Intraday\IntradayMarketDataProvider;
use App\Services\Intraday\IntradaySignalProcessor;
use App\Services\Intraday\IntradayStrategy1FirstCandleBreakout;
use App\Services\MarketData\GrowwMarketDataProvider;
use App\Services\MarketData\GrowwRateLimiter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IntradayCycleReliabilityTest extends TestCase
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
        ScanSetting::set('intraday_strategy1_combined_formula', IntradayStrategy1FirstCandleBreakout::FORMULA_NET_C1_OPEN_TO_C2_CLOSE);

        (new GrowwRateLimiter(10, 300, 'database'))->reset();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param array<int, string>|null $customSymbols
     * @return array<int, string>
     */
    protected function seedInitializedSession(int $count = 2, ?array $customSymbols = null): array
    {
        $session = IntradayTradingSession::create([
            'trading_date' => $this->tradingDate,
            'session_status' => IntradayTradingSession::STATUS_RUNNING,
            'market_direction' => 'BULLISH',
            'started_at' => Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata'),
        ]);

        $symbols = $customSymbols ?? array_map(fn ($i) => sprintf('FNO%03d', $i), range(1, $count));

        foreach ($symbols as $sym) {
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
            IntradayPreviousDayLevel::create([
                'intraday_session_id' => $session->id,
                'trading_date' => $this->tradingDate,
                'stock_id' => $stock->id,
                'symbol' => $sym,
                'previous_trading_date' => '2026-12-15',
                'previous_high' => 1000.0,
                'previous_low' => 980.0,
                'source' => 'GROWW_HISTORICAL_1DAY',
                'retrieved_at' => Carbon::parse("{$this->tradingDate} 09:16:00", 'Asia/Kolkata'),
            ]);
        }

        return $symbols;
    }

    protected function bindFastVirtualProvider(float &$virtualClock): void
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
        $this->app->forgetInstance(IntradayCandleService::class);
        $this->app->forgetInstance(IntradaySignalProcessor::class);
    }

    protected function storeCandle(IntradayTradingSession $session, string $symbol, string $hhmm, float $open, float $high, float $low, float $close, int $vol = 5000): IntradayCandle
    {
        $start = Carbon::parse("{$this->tradingDate} {$hhmm}:00", 'Asia/Kolkata');
        $stock = Stock::where('symbol', $symbol)->first();

        return IntradayCandle::create([
            'intraday_session_id' => $session->id,
            'trading_date' => $this->tradingDate,
            'stock_id' => $stock?->id,
            'symbol' => $symbol,
            'stock_name' => $stock?->company_name ?: $symbol,
            'candle_start_at' => $start,
            'candle_end_at' => $start->copy()->addMinutes(5),
            'interval_minutes' => 5,
            'open' => $open,
            'high' => $high,
            'low' => $low,
            'close' => $close,
            'volume' => $vol,
            'is_complete' => true,
            'source' => 'GROWW_HISTORICAL_5MIN',
        ]);
    }

    public function test_all_candles_already_collected_makes_zero_api_calls(): void
    {
        $asOf = Carbon::parse("{$this->tradingDate} 09:25:00", 'Asia/Kolkata');
        Carbon::setTestNow($asOf);

        $symbols = $this->seedInitializedSession(2, ['RELIANCE', 'TCS']);
        $session = IntradayTradingSession::where('trading_date', $this->tradingDate)->first();

        foreach ($symbols as $sym) {
            $this->storeCandle($session, $sym, '09:15', 998.0, 1009.0, 997.0, 1006.0, 5000);
            $this->storeCandle($session, $sym, '09:20', 1006.0, 1013.0, 1005.0, 1012.0, 4000);
        }

        Http::fake();

        $res = app(IntradayCandleService::class)->collectCompletedCandlesWithinBudget($session, $asOf, null, null, 240.0, 15.0, 75.0);

        $this->assertTrue($res['completed']);
        $this->assertSame(0, $res['stored']);
        $this->assertSame(2, $res['skipped_existing']);
        $this->assertTrue($res['opening_window_complete']);
        $this->assertSame('09:25', $res['latest_candle_end']?->format('H:i'));
        Http::assertNothingSent();
    }

    public function test_missing_candles_fetch_only_from_earliest_missing_interval(): void
    {
        $asOf = Carbon::parse("{$this->tradingDate} 09:25:00", 'Asia/Kolkata');
        Carbon::setTestNow($asOf);
        $clock = 1765857300.0;
        $this->bindFastVirtualProvider($clock);

        $this->seedInitializedSession(2, ['RELIANCE', 'TCS']);
        $session = IntradayTradingSession::where('trading_date', $this->tradingDate)->first();

        // RELIANCE already has 09:15-09:20; only 09:20-09:25 is missing.
        // TCS has 09:15 AND 09:20 already; should not trigger any request.
        $this->storeCandle($session, 'RELIANCE', '09:15', 998.0, 1009.0, 997.0, 1006.0, 5000);
        $this->storeCandle($session, 'TCS', '09:15', 998.0, 1009.0, 997.0, 1006.0, 5000);
        $this->storeCandle($session, 'TCS', '09:20', 1006.0, 1013.0, 1005.0, 1012.0, 4000);

        $capturedStartTimes = [];
        Http::fake(function ($request) use (&$capturedStartTimes) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
            $capturedStartTimes[$query['groww_symbol'] ?? ''] = $query['start_time'] ?? null;

            return Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'candles' => [
                        ["{$this->tradingDate}T09:20:00", 1006.0, 1013.0, 1005.0, 1012.0, 4000],
                    ],
                ],
            ], 200);
        });

        $res = app(IntradayCandleService::class)->collectCompletedCandlesWithinBudget($session, $asOf, null, null, 240.0, 15.0, 75.0);

        $this->assertTrue($res['completed']);
        $this->assertSame(1, $res['stored']);
        $this->assertSame(1, $res['skipped_existing']);
        $this->assertCount(1, $capturedStartTimes);
        $this->assertSame("{$this->tradingDate} 09:20:00", $capturedStartTimes['NSE-RELIANCE'] ?? null);
        $this->assertArrayNotHasKey('NSE-TCS', $capturedStartTimes);
    }

    public function test_218_symbol_candle_collection_completes_within_execution_budget(): void
    {
        $asOf = Carbon::parse("{$this->tradingDate} 09:25:00", 'Asia/Kolkata');
        Carbon::setTestNow($asOf);
        $clock = 1765857300.0;
        $this->bindFastVirtualProvider($clock);

        $this->seedInitializedSession(218);
        $session = IntradayTradingSession::where('trading_date', $this->tradingDate)->first();

        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'candles' => [
                        ["{$this->tradingDate}T09:15:00", 998.0, 1009.0, 997.0, 1006.0, 5000],
                        ["{$this->tradingDate}T09:20:00", 1006.0, 1013.0, 1005.0, 1012.0, 4000],
                    ],
                ],
            ], 200),
        ]);

        // Advance virtual clock slightly per request (0.1s * 218 = 21.8s < 75s budget)
        $stepClock = static function () use (&$clock): float {
            $clock += 0.05;
            return $clock;
        };

        $res = app(IntradayCandleService::class)->collectCompletedCandlesWithinBudget(
            $session,
            $asOf,
            null,
            null,
            240.0,
            15.0,
            75.0,
            $stepClock,
            $clock
        );

        $this->assertTrue($res['completed']);
        $this->assertTrue($res['opening_window_complete']);
        $this->assertSame(436, $res['stored']);
        $this->assertSame(436, IntradayCandle::where('trading_date', $this->tradingDate)->count());
        $this->assertSame('COMPLETED', $session->fresh()->candle_collection_status);
    }

    public function test_http_429_cooldown_releases_and_resumes_without_consuming_max_exceptions_and_preserves_partial_candles(): void
    {
        $asOf = Carbon::parse("{$this->tradingDate} 09:25:00", 'Asia/Kolkata');
        Carbon::setTestNow($asOf);
        $clock = 1765857300.0;
        $this->bindFastVirtualProvider($clock);

        $this->seedInitializedSession(4, ['FNO001', 'FNO002', 'FNO003', 'FNO004']);

        $callNum = 0;
        Http::fake(function () use (&$callNum) {
            $callNum++;
            // FNO001 succeeds, FNO002 triggers 429 Retry-After: 30 (active shared cooldown > 12s -> RATE_LIMITED!)
            if ($callNum === 1) {
                return Http::response([
                    'status' => 'SUCCESS',
                    'payload' => [
                        'candles' => [
                            ["{$this->tradingDate}T09:15:00", 998.0, 1009.0, 997.0, 1006.0, 5000],
                            ["{$this->tradingDate}T09:20:00", 1006.0, 1013.0, 1005.0, 1012.0, 4000],
                        ],
                    ],
                ], 200);
            }

            if ($callNum === 2) {
                return Http::response(['message' => 'Too Many Requests'], 429, ['Retry-After' => '30']);
            }

            return Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'candles' => [
                        ["{$this->tradingDate}T09:15:00", 998.0, 1009.0, 997.0, 1006.0, 5000],
                        ["{$this->tradingDate}T09:20:00", 1006.0, 1013.0, 1005.0, 1012.0, 4000],
                    ],
                ],
            ], 200);
        });

        dispatch(new ProcessIntradayCandlesAndStrategiesJob($this->tradingDate, "{$this->tradingDate} 09:25:00"));

        // Release 1..4 intentionally exceed $maxExceptions = 3 to prove cooldown releases do NOT consume retries
        for ($attempt = 1; $attempt <= 4; $attempt++) {
            DB::table('jobs')->update(['available_at' => Carbon::now()->subSecond()->timestamp]);
            app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 240));

            $this->assertSame(0, DB::table('failed_jobs')->count(), "Attempt {$attempt} must release cleanly, not fail.");
            $this->assertSame(1, DB::table('jobs')->count(), 'Paused cycle must remain queued.');
        }

        // Verify partial candles stored during attempt 1 survived on disk DB and Strategy 1 stayed WAITING (not locked)
        $this->assertSame(2, IntradayCandle::where('trading_date', $this->tradingDate)->where('symbol', 'FNO001')->count());
        $this->assertSame(4, (int) DB::table('jobs')->value('attempts'));
        $session = IntradayTradingSession::where('trading_date', $this->tradingDate)->first();
        $this->assertSame('PARTIAL', $session->candle_collection_status);
        $this->assertSame('WAITING', $session->strategy_1_status);
        $this->assertSame(0, IntradaySignal::where('trading_date', $this->tradingDate)->count());

        // Advance virtual clock + Carbon past 30s cooldown -> resumed run fetches only FNO002..FNO004 (total HTTP calls = 2 + 3 = 5) and completes!
        $clock += 35.0;
        Carbon::setTestNow($asOf->copy()->addSeconds(35));
        DB::table('jobs')->update(['available_at' => Carbon::now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 240));

        $this->assertSame(5, $callNum, 'FNO001 must be skipped on resume so only 3 remaining symbols are fetched.');
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(8, IntradayCandle::where('trading_date', $this->tradingDate)->count());
        $this->assertSame('COMPLETED', $session->fresh()->strategy_1_status);
        $this->assertSame(4, IntradaySignal::where('trading_date', $this->tradingDate)->where('strategy_code', IntradaySignal::STRATEGY_1)->count());
    }

    public function test_strategy_1_stays_waiting_when_0915_0925_incomplete_then_recovers_without_duplicate_signals(): void
    {
        $t0925 = Carbon::parse("{$this->tradingDate} 09:25:00", 'Asia/Kolkata');
        Carbon::setTestNow($t0925);
        $clock = 1765857300.0;
        $this->bindFastVirtualProvider($clock);

        $this->seedInitializedSession(2, ['RELIANCE', 'TCS']);
        $session = IntradayTradingSession::where('trading_date', $this->tradingDate)->first();

        // At 09:25: RELIANCE returns both [09:15, 09:20] and qualifies; TCS returns only [09:15] (missing 09:20 yet)
        $phase = 'missing_tcs_0920';
        Http::fake(function ($request) use (&$phase) {
            $sym = $request['groww_symbol'] ?? '';
            if ($sym === 'NSE-RELIANCE') {
                return Http::response([
                    'status' => 'SUCCESS',
                    'payload' => [
                        'candles' => [
                            ["{$this->tradingDate}T09:15:00", 998.0, 1009.0, 997.0, 1006.0, 5000],
                            ["{$this->tradingDate}T09:20:00", 1006.0, 1013.0, 1005.0, 1012.0, 4000],
                            ["{$this->tradingDate}T09:25:00", 1012.0, 1015.0, 1011.0, 1014.0, 3000],
                        ],
                    ],
                ], 200);
            }

            if ($phase === 'missing_tcs_0920') {
                return Http::response([
                    'status' => 'SUCCESS',
                    'payload' => [
                        'candles' => [
                            ["{$this->tradingDate}T09:15:00", 998.0, 1009.0, 997.0, 1006.0, 5000],
                        ],
                    ],
                ], 200);
            }

            return Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'candles' => [
                        ["{$this->tradingDate}T09:20:00", 1006.0, 1013.0, 1005.0, 1012.0, 4000],
                        ["{$this->tradingDate}T09:25:00", 1012.0, 1015.0, 1011.0, 1014.0, 3000],
                    ],
                ],
            ], 200);
        });

        $processor = app(IntradaySignalProcessor::class);

        // 1. Cycle at 09:25 -> RELIANCE signal saved, TCS incomplete -> Strategy 1 MUST remain WAITING (retryable!)
        $res0925 = $processor->processCycle($session, $t0925);
        $this->assertSame('WAITING', $res0925['strategy_1']['status']);
        $this->assertSame('WAITING', $session->fresh()->strategy_1_status);
        $this->assertSame(1, IntradaySignal::where('strategy_code', IntradaySignal::STRATEGY_1)->count());

        // 2. Recovery cycle at 09:30 -> TCS completes -> both signals exist, zero duplicates, Strategy 1 now COMPLETED!
        $phase = 'recovered';
        $t0930 = Carbon::parse("{$this->tradingDate} 09:30:00", 'Asia/Kolkata');
        Carbon::setTestNow($t0930);

        $res0930 = $processor->processCycle($session->fresh(), $t0930);
        $this->assertSame('COMPLETED', $res0930['strategy_1']['status']);
        $this->assertSame('COMPLETED', $session->fresh()->strategy_1_status);
        $this->assertSame(1, $res0930['strategy_1']['signals_created']); // Only TCS newly created; RELIANCE not duplicated
        $this->assertSame(2, IntradaySignal::where('strategy_code', IntradaySignal::STRATEGY_1)->count());

        // 3. Subsequent cycle at 09:35 -> Strategy 1 finalized & idempotent (zero duplicate signals)
        $t0935 = Carbon::parse("{$this->tradingDate} 09:35:00", 'Asia/Kolkata');
        Carbon::setTestNow($t0935);
        $res0935 = $processor->processCycle($session->fresh(), $t0935);
        $this->assertSame('COMPLETED', $res0935['strategy_1']['status']);
        $this->assertSame(0, $res0935['strategy_1']['signals_created']);
        $this->assertSame(2, IntradaySignal::where('strategy_code', IntradaySignal::STRATEGY_1)->count());
    }

    public function test_worker_timeout_safety_stops_before_hard_timeout_margin(): void
    {
        $asOf = Carbon::parse("{$this->tradingDate} 09:25:00", 'Asia/Kolkata');
        Carbon::setTestNow($asOf);
        $clock = 1765857300.0;
        $this->bindFastVirtualProvider($clock);

        $this->seedInitializedSession(5);
        $session = IntradayTradingSession::where('trading_date', $this->tradingDate)->first();

        $requestsMade = 0;
        Http::fake(function () use (&$requestsMade) {
            $requestsMade++;
            return Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'candles' => [
                        ["{$this->tradingDate}T09:15:00", 998.0, 1009.0, 997.0, 1006.0, 5000],
                        ["{$this->tradingDate}T09:20:00", 1006.0, 1013.0, 1005.0, 1012.0, 4000],
                    ],
                ],
            ], 200);
        });

        // Simulate clock starting cleanly then jumping +90s after 2 requests:
        // hardTimeout = 240s, maxSingleBlocking = 146s, safetyMargin = 15s -> remaining (240 - 90 = 150s) < 161s -> must stop BEFORE request #3!
        $fakeTime = 1000.0;
        $clockFn = static function () use (&$fakeTime, &$requestsMade): float {
            if ($requestsMade >= 2) {
                return 1090.0;
            }
            return $fakeTime;
        };

        $res = app(IntradayCandleService::class)->collectCompletedCandlesWithinBudget(
            $session,
            $asOf,
            null,
            null,
            240.0,
            15.0,
            null,
            $clockFn,
            1000.0
        );

        $this->assertFalse($res['completed']);
        $this->assertSame('INSUFFICIENT_TIME_MARGIN', $res['stop_reason']);
        $this->assertSame(2, $requestsMade);
        $this->assertSame(4, $res['stored']);
        $this->assertSame(4, IntradayCandle::where('trading_date', $this->tradingDate)->count());
    }

    public function test_strategies_2_and_3_remain_unaffected_while_strategy_1_recovers(): void
    {
        $t1000 = Carbon::parse("{$this->tradingDate} 10:00:00", 'Asia/Kolkata');
        Carbon::setTestNow($t1000);
        $clock = 1765859400.0;
        $this->bindFastVirtualProvider($clock);

        $this->seedInitializedSession(1, ['RELIANCE']);
        $session = IntradayTradingSession::where('trading_date', $this->tradingDate)->first();

        // Craft candles from 09:15 to 09:55 that satisfy:
        // - Strategy 1: 09:15 crosses above prev_high (1000), 09:20 confirms <1% & combined <=2.5%
        // - Strategy 2: inside candle at 09:40 within 09:35 (higher vol > 09:35), without touching 1000
        // - Strategy 3: 09:55 has lowest volume since 09:30 & closes red (< open) above 1000
        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'candles' => [
                        ["{$this->tradingDate}T09:15:00", 998.0, 1009.0, 997.0, 1006.0, 5000],
                        ["{$this->tradingDate}T09:20:00", 1006.0, 1013.0, 1005.0, 1012.0, 4000],
                        ["{$this->tradingDate}T09:25:00", 1012.0, 1020.0, 1010.0, 1018.0, 4500],
                        ["{$this->tradingDate}T09:30:00", 1018.0, 1026.0, 1014.0, 1024.0, 6000],
                        ["{$this->tradingDate}T09:35:00", 1024.0, 1034.0, 1015.0, 1030.0, 4200],
                        ["{$this->tradingDate}T09:40:00", 1025.0, 1032.0, 1020.0, 1029.0, 7000], // Inside candle (S2)
                        ["{$this->tradingDate}T09:45:00", 1029.0, 1035.0, 1022.0, 1033.0, 4500],
                        ["{$this->tradingDate}T09:50:00", 1033.0, 1038.0, 1026.0, 1035.0, 3800],
                        ["{$this->tradingDate}T09:55:00", 1035.0, 1036.0, 1028.0, 1030.0, 1200], // Red lowest volume since 09:30 (S3)
                    ],
                ],
            ], 200),
        ]);

        $res = app(IntradaySignalProcessor::class)->processCycle($session, $t1000);

        $this->assertSame('PROCESSED', $res['status']);
        $this->assertSame('COMPLETED', $res['strategy_1']['status']);
        $this->assertSame('RUNNING', $res['strategy_2']['status']);
        $this->assertSame('RUNNING', $res['strategy_3']['status']);
        $this->assertSame(1, IntradaySignal::where('strategy_code', IntradaySignal::STRATEGY_1)->count());
        $this->assertGreaterThanOrEqual(1, IntradaySignal::where('strategy_code', IntradaySignal::STRATEGY_2)->count());
        $this->assertSame(1, IntradaySignal::where('strategy_code', IntradaySignal::STRATEGY_3)->count());
    }
}
