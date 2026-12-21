<?php

namespace Tests\Feature;

use App\Jobs\Intraday\FinalizeIntradaySessionJob;
use App\Models\IntradayCandle;
use App\Models\IntradayPreviousDayLevel;
use App\Models\IntradaySignal;
use App\Models\IntradayTradingSession;
use App\Models\MarketHoliday;
use App\Models\MarketInstrument;
use App\Models\MarketUniverse;
use App\Models\ScanSetting;
use App\Models\Stock;
use App\Models\StockScan;
use App\Services\Intraday\IntradayCandleService;
use App\Services\Intraday\IntradayCommonRuleValidator;
use App\Services\Intraday\IntradaySignalProcessor;
use App\Services\Intraday\IntradayStrategy1FirstCandleBreakout;
use App\Services\Intraday\IntradayStrategy2InsideCandle;
use App\Services\Intraday\IntradayStrategy3VolumeReversal;
use App\Services\Intraday\PreviousTradingDayLevelService;
use App\Services\MarketData\GrowwMarketDataProvider;
use App\Services\MarketData\GrowwRateLimiter;
use App\Services\MarketData\MarketDataService;
use App\Services\StockScanner\StockScanOrchestrator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MarketDataArchitectureTest extends TestCase
{
    use RefreshDatabase;

    protected string $tradingDate = '2026-12-16'; // Wednesday

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\ScanSettingSeeder::class);
        $this->seed(\Database\Seeders\SectorSeeder::class);
        $this->seed(\Database\Seeders\Nifty50Seeder::class);

        config([
            'queue.default' => 'database',
            'cache.default' => 'database',
            'queue.connections.database.retry_after' => 420,
        ]);

        ScanSetting::setEncrypted('groww_access_token', 'test_token');
        ScanSetting::set('groww_last_token_update', "{$this->tradingDate} 07:00:00");
        ScanSetting::set('api_request_timeout_seconds', 10);
        ScanSetting::set('api_retry_count', 2);
        ScanSetting::set('max_data_age_minutes', 15);
        ScanSetting::set('intraday_strategy1_combined_formula', IntradayStrategy1FirstCandleBreakout::FORMULA_NET_C1_OPEN_TO_C2_CLOSE);

        (new GrowwRateLimiter(1000, 100000, 'database'))->reset();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param array<int, string> $symbols
     */
    protected function seedFnoUniverse(array $symbols, ?IntradayTradingSession $session = null): void
    {
        foreach ($symbols as $sym) {
            $stock = Stock::firstOrCreate(
                ['symbol' => $sym],
                ['company_name' => "{$sym} Ltd", 'is_active' => true]
            );
            MarketUniverse::updateOrCreate(
                ['universe_type' => 'FNO', 'symbol' => $sym],
                ['stock_id' => $stock->id, 'is_active' => true, 'source' => 'GROWW_INSTRUMENTS']
            );
            MarketInstrument::updateOrCreate(
                ['exchange' => 'NSE', 'segment' => 'CASH', 'trading_symbol' => $sym],
                ['groww_symbol' => "NSE-{$sym}", 'instrument_type' => 'EQ', 'is_active' => true]
            );

            if ($session !== null) {
                IntradayPreviousDayLevel::updateOrCreate(
                    ['trading_date' => $this->tradingDate, 'symbol' => $sym],
                    [
                        'intraday_session_id' => $session->id,
                        'stock_id' => $stock->id,
                        'previous_trading_date' => '2026-12-15',
                        'previous_high' => 1000.0,
                        'previous_low' => 980.0,
                        'source' => 'GROWW_HISTORICAL_1DAY',
                        'retrieved_at' => Carbon::parse("{$this->tradingDate} 09:15:30", 'Asia/Kolkata'),
                    ]
                );
            }
        }
    }

    public function test_groww_quote_and_candle_response_normalization_and_ohlcv_validation(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:30:00", 'Asia/Kolkata'));

        Http::fake([
            'api.groww.in/v1/live-data/quote*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'last_price' => 1250.50,
                    'day_change' => 25.10,
                    'day_change_perc' => 2.05,
                    'last_trade_time' => Carbon::parse("{$this->tradingDate} 09:28:00", 'Asia/Kolkata')->timestamp,
                    'open_interest' => 1200,
                    'previous_open_interest' => 1000,
                    'oi_day_change' => 999999,
                    'volume' => 150000,
                ],
            ], 200),
        ]);

        $service = app(MarketDataService::class);
        $quote = $service->fetchQuote('RELIANCE', 'CASH', 'NSE', null, null, true);

        $this->assertTrue($quote['success']);
        $this->assertSame(1250.5, $quote['data']['last_price']);
        $this->assertSame(200.0, $quote['data']['oi_day_change']);
        $this->assertFalse($quote['data']['is_stale']);

        // Valid array candle
        $valid = $service->normalizeRawCandle(["{$this->tradingDate}T09:15:00", 100, 105, 99, 104, 5000], 5);
        $this->assertNotNull($valid);
        $this->assertSame('09:20:00', $valid['candle_end_at']->format('H:i:s'));

        // Valid associative candle with ms epoch
        $tsMs = Carbon::parse("{$this->tradingDate} 09:20:00", 'Asia/Kolkata')->timestamp * 1000;
        $validAssoc = $service->normalizeRawCandle([
            'timestamp' => $tsMs,
            'open' => 104,
            'high' => 108,
            'low' => 103,
            'close' => 107,
            'volume' => 2500,
        ], 5);
        $this->assertNotNull($validAssoc);

        // Invalid OHLCV: high < open, low > close, negative volume, zero price, non-numeric volume
        $this->assertNull($service->normalizeRawCandle(["{$this->tradingDate}T09:15:00", 105, 104, 99, 102, 5000], 5));
        $this->assertNull($service->normalizeRawCandle(["{$this->tradingDate}T09:15:00", 100, 105, 101, 100, 5000], 5));
        $this->assertNull($service->normalizeRawCandle(["{$this->tradingDate}T09:15:00", 100, 105, 99, 102, -1], 5));
        $this->assertNull($service->normalizeRawCandle(["{$this->tradingDate}T09:15:00", 0, 105, 99, 102, 5000], 5));
        $this->assertNull($service->normalizeRawCandle(["{$this->tradingDate}T09:15:00", 100, 105, 99, 102, 'bad'], 5));
    }

    public function test_symbol_mapping_resolves_groww_instruments_and_rejects_missing_or_blank_symbols(): void
    {
        MarketInstrument::create([
            'exchange' => 'NSE',
            'segment' => 'CASH',
            'trading_symbol' => 'M&M',
            'groww_symbol' => 'NSE-M_AND_M',
            'instrument_type' => 'EQ',
            'is_active' => true,
        ]);
        MarketInstrument::create([
            'exchange' => 'NSE',
            'segment' => 'CASH',
            'trading_symbol' => 'INACTIVE_SYM',
            'groww_symbol' => 'NSE-INACTIVE_SYM',
            'instrument_type' => 'EQ',
            'is_active' => false,
        ]);

        $service = app(MarketDataService::class);
        $service->preloadGrowwSymbols(['M&M', 'MISSING_SYM', 'INACTIVE_SYM']);

        // Valid active instrument mapping preserved
        $this->assertSame('NSE-M_AND_M', $service->resolveGrowwSymbol('m&m'));
        // Missing or inactive instruments must NOT fabricate NSE-<SYMBOL>
        $this->assertSame('', $service->resolveGrowwSymbol('MISSING_SYM'));
        $this->assertSame('', $service->resolveGrowwSymbol('INACTIVE_SYM'));
        $this->assertSame('', $service->resolveGrowwSymbol('   '));

        Http::fake();
        $resInvalid = $service->fetch5MinuteCandles(
            '',
            Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata'),
            Carbon::parse("{$this->tradingDate} 09:20:00", 'Asia/Kolkata')
        );
        $this->assertFalse($resInvalid['success']);
        $this->assertSame('INVALID_SYMBOL', $resInvalid['status']);

        $resMissing5m = $service->fetch5MinuteCandles(
            'MISSING_SYM',
            Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata'),
            Carbon::parse("{$this->tradingDate} 09:20:00", 'Asia/Kolkata')
        );
        $this->assertFalse($resMissing5m['success']);
        $this->assertSame('MISSING_INSTRUMENT', $resMissing5m['status']);

        $resInactive1d = $service->fetchDailyCandles(
            'INACTIVE_SYM',
            Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata')->subDays(7),
            Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata')
        );
        $this->assertFalse($resInactive1d['success']);
        $this->assertSame('MISSING_INSTRUMENT', $resInactive1d['status']);

        Http::assertNothingSent();
    }

    public function test_previous_day_candle_retrieval_excludes_holidays_and_weekends_and_stores_verified_levels(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata'));
        $session = IntradayTradingSession::create([
            'trading_date' => $this->tradingDate,
            'session_status' => IntradayTradingSession::STATUS_WAITING,
            'market_direction' => 'BULLISH',
        ]);
        $this->seedFnoUniverse(['RELIANCE']);

        MarketHoliday::create([
            'holiday_date' => '2026-12-15',
            'description' => 'Test Exchange Holiday',
            'is_trading_holiday' => true,
        ]);

        Http::fake([
            'api.groww.in/v1/historical/candles*candle_interval=1day*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'candles' => [
                        ['2026-12-14T00:00:00', 950, 995, 945, 990, 200000], // Monday (valid previous trading day)
                        ['2026-12-15T00:00:00', 990, 1050, 980, 1010, 10],   // Tuesday (holiday -> excluded)
                        ['2026-12-16T00:00:00', 1010, 1020, 1005, 1015, 5],  // Same trading day -> excluded
                    ],
                ],
            ], 200),
        ]);

        $res = app(PreviousTradingDayLevelService::class)->syncForSession($session);
        $this->assertTrue($res['completed']);
        $this->assertSame(1, $res['stored']);

        $level = IntradayPreviousDayLevel::where('trading_date', $this->tradingDate)->where('symbol', 'RELIANCE')->firstOrFail();
        $this->assertSame('2026-12-14', $level->previous_trading_date);
        $this->assertSame(995.0, $level->previous_high);
        $this->assertSame(945.0, $level->previous_low);
        $this->assertSame('GROWW_HISTORICAL_1DAY', $level->source);
    }

    public function test_intraday_five_minute_retrieval_deduplicates_and_tracks_delayed_candles(): void
    {
        $t0930 = Carbon::parse("{$this->tradingDate} 09:30:00", 'Asia/Kolkata');
        Carbon::setTestNow($t0930);

        $session = IntradayTradingSession::create([
            'trading_date' => $this->tradingDate,
            'session_status' => IntradayTradingSession::STATUS_RUNNING,
            'market_direction' => 'BULLISH',
            'started_at' => Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata'),
        ]);
        $this->seedFnoUniverse(['RELIANCE', 'INFY'], $session);

        Http::fake([
            'api.groww.in/v1/historical/candles*groww_symbol=NSE-RELIANCE*' => Http::sequence()
                ->push([
                    'status' => 'SUCCESS',
                    'payload' => [
                        'candles' => [
                            ["{$this->tradingDate}T09:15:00", 1001, 1010, 1000.5, 1008, 5000],
                            ["{$this->tradingDate}T09:20:00", 1008, 1014, 1007, 1012, 4000],
                            ["{$this->tradingDate}T09:25:00", 1012, 1018, 1011, 1016, 4200],
                            // 09:30-09:35 incomplete at 09:30 -> must be skipped
                            ["{$this->tradingDate}T09:30:00", 1016, 1020, 1015, 1019, 1000],
                        ],
                    ],
                ], 200),
            'api.groww.in/v1/historical/candles*groww_symbol=NSE-INFY*' => Http::sequence()
                ->push([
                    'status' => 'SUCCESS',
                    'payload' => [
                        'candles' => [
                            // Only up to 09:15-09:20 available -> delayed relative to 09:25-09:30
                            ["{$this->tradingDate}T09:15:00", 1001, 1009, 1000.5, 1007, 3000],
                        ],
                    ],
                ], 200)
                ->push([
                    'status' => 'SUCCESS',
                    'payload' => [
                        'candles' => [
                            ["{$this->tradingDate}T09:20:00", 1007, 1011, 1006, 1010, 2800],
                            ["{$this->tradingDate}T09:25:00", 1010, 1015, 1009, 1013, 2600],
                        ],
                    ],
                ], 200),
        ]);

        $candleService = app(IntradayCandleService::class);
        $first = $candleService->collectCompletedCandles($session, $t0930);

        $this->assertTrue($first['completed']);
        $this->assertSame(4, $first['stored']); // 3 RELIANCE + 1 INFY
        $this->assertGreaterThanOrEqual(1, $first['skipped_incomplete']);
        $this->assertContains('INFY', $first['delayed_symbols']);
        $this->assertNotContains('RELIANCE', $first['delayed_symbols']);

        // Second run at 09:30 makes zero RELIANCE requests and zero duplicate candle rows
        $second = $candleService->collectCompletedCandles($session, $t0930);
        $this->assertSame(1, $second['skipped_existing']); // RELIANCE skipped
        $this->assertSame(2, $second['stored']); // Remaining 2 INFY candles
        $this->assertEmpty($second['delayed_symbols']);
        $this->assertSame(3, IntradayCandle::where('symbol', 'RELIANCE')->count());
        $this->assertSame(3, IntradayCandle::where('symbol', 'INFY')->count());
    }

    public function test_authentication_errors_short_circuit_without_repeated_retries(): void
    {
        $t0925 = Carbon::parse("{$this->tradingDate} 09:25:00", 'Asia/Kolkata');
        Carbon::setTestNow($t0925);

        $session = IntradayTradingSession::create([
            'trading_date' => $this->tradingDate,
            'session_status' => IntradayTradingSession::STATUS_WAITING,
            'market_direction' => 'BULLISH',
        ]);
        $this->seedFnoUniverse(['SYM1', 'SYM2', 'SYM3']);

        $attempts = 0;
        Http::fake([
            'api.groww.in/v1/historical/candles*' => function () use (&$attempts) {
                $attempts++;
                return Http::response(['status' => 'FAILURE', 'error' => ['message' => 'Invalid Bearer token']], 401);
            },
        ]);

        $prevRes = app(PreviousTradingDayLevelService::class)->syncForSession($session);
        $this->assertFalse($prevRes['completed']);
        $this->assertSame('AUTH_REQUIRED', $prevRes['stop_reason']);
        $this->assertSame(1, $attempts, 'AUTH_REQUIRED must abort after first failed symbol instead of retrying remaining symbols.');

        // Candle service also short-circuits after first 403/401
        $session->update(['session_status' => IntradayTradingSession::STATUS_RUNNING]);
        $candleAttempts = 0;
        Http::fake([
            'api.groww.in/v1/historical/candles*' => function () use (&$candleAttempts) {
                $candleAttempts++;
                return Http::response(['status' => 'FAILURE', 'message' => 'Forbidden'], 403);
            },
        ]);

        $candleRes = app(IntradayCandleService::class)->collectCompletedCandles($session, $t0925);
        $this->assertFalse($candleRes['completed']);
        $this->assertSame('AUTH_REQUIRED', $candleRes['stop_reason']);
        $this->assertSame(1, $candleAttempts);
    }

    public function test_stale_quote_data_exceeding_max_data_age_minutes_is_rejected_without_zero_substitution(): void
    {
        $now = Carbon::parse("{$this->tradingDate} 09:30:00", 'Asia/Kolkata');
        Carbon::setTestNow($now);
        ScanSetting::set('max_data_age_minutes', 15);

        $staleEpoch = $now->copy()->subMinutes(20)->timestamp;
        Http::fake([
            'api.groww.in/v1/live-data/quote*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'last_price' => 1500.0,
                    'day_change' => 15.0,
                    'day_change_perc' => 1.0,
                    'last_trade_time' => $staleEpoch,
                ],
            ], 200),
        ]);

        $service = app(MarketDataService::class);
        $res = $service->fetchQuote('RELIANCE', 'CASH', 'NSE', null, null, true);

        $this->assertFalse($res['success']);
        $this->assertSame('STALE_DATA', $res['status']);
        $this->assertNull($res['data']);
    }

    public function test_api_transient_failure_retries_cleanly_and_finalizer_pauses_on_429_without_premature_completion(): void
    {
        $t1100 = Carbon::parse("{$this->tradingDate} 11:00:00", 'Asia/Kolkata');
        Carbon::setTestNow($t1100);

        $session = IntradayTradingSession::create([
            'trading_date' => $this->tradingDate,
            'session_status' => IntradayTradingSession::STATUS_RUNNING,
            'market_direction' => 'BULLISH',
            'started_at' => Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata'),
        ]);
        $this->seedFnoUniverse(['RELIANCE'], $session);

        // 1. Transient 500 -> retries and succeeds without failing symbol
        $quoteCalls = 0;
        Http::fake([
            'api.groww.in/v1/live-data/quote*' => function () use (&$quoteCalls) {
                $quoteCalls++;
                if ($quoteCalls === 1) {
                    return Http::response(['status' => 'ERROR'], 500);
                }
                return Http::response([
                    'status' => 'SUCCESS',
                    'payload' => [
                        'last_price' => 1010.0,
                        'day_change' => 10.0,
                        'day_change_perc' => 1.0,
                    ],
                ], 200);
            },
            'api.groww.in/v1/historical/candles*' => Http::response(
                ['status' => 'FAILURE', 'message' => 'Too Many Requests'],
                429,
                ['Retry-After' => '30']
            ),
        ]);

        $provider = new GrowwMarketDataProvider();
        $retryRes = (new MarketDataService($provider))->fetchQuote('RELIANCE');
        $this->assertTrue($retryRes['success']);
        $this->assertSame(2, $quoteCalls);

        // 2. FinalizeIntradaySessionJob hitting 429 cooldown pauses & releases cleanly WITHOUT completing session prematurely
        dispatch(new FinalizeIntradaySessionJob($this->tradingDate));
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        app('queue.worker')->runNextJob('database', 'intraday', new WorkerOptions(maxTries: 0, timeout: 240));

        $session->refresh();
        $this->assertSame(IntradayTradingSession::STATUS_RUNNING, $session->session_status);
        $this->assertSame(1, DB::table('jobs')->where('queue', 'intraday')->count());
        $this->assertDatabaseHas('intraday_automation_logs', [
            'trading_date' => $this->tradingDate,
            'job_type' => 'INTRADAY_SESSION_FINALIZE',
            'status' => 'RETRYING',
        ]);
    }

    public function test_all_three_strategies_share_consistent_market_inputs_with_audit_and_reject_incomplete_data(): void
    {
        $t1000 = Carbon::parse("{$this->tradingDate} 10:00:00", 'Asia/Kolkata');
        Carbon::setTestNow($t1000);

        $session = IntradayTradingSession::create([
            'trading_date' => $this->tradingDate,
            'session_status' => IntradayTradingSession::STATUS_RUNNING,
            'market_direction' => 'BULLISH',
            'started_at' => Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata'),
        ]);
        $this->seedFnoUniverse(['RELIANCE', 'TCS', 'INFY'], $session);

        // RELIANCE: complete contiguous candles satisfying Strategies 1, 2, and 3
        // TCS: missing intermediate 09:20-09:25 candle -> Strategy 1 stays WAITING and Strategy 3 produces 0 signals
        // INFY: missing preceding/confirmation candles -> Strategy 1, 2, 3 produce 0 signals
        Http::fake([
            'api.groww.in/v1/historical/candles*groww_symbol=NSE-RELIANCE*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'candles' => [
                        ["{$this->tradingDate}T09:15:00", 998.0, 1009.0, 997.0, 1006.0, 5000],
                        ["{$this->tradingDate}T09:20:00", 1006.0, 1013.0, 1005.0, 1012.0, 4000],
                        ["{$this->tradingDate}T09:25:00", 1012.0, 1020.0, 1010.0, 1018.0, 4500],
                        ["{$this->tradingDate}T09:30:00", 1018.0, 1026.0, 1014.0, 1024.0, 6000],
                        ["{$this->tradingDate}T09:35:00", 1024.0, 1034.0, 1015.0, 1030.0, 4200],
                        ["{$this->tradingDate}T09:40:00", 1025.0, 1032.0, 1020.0, 1029.0, 7000],
                        ["{$this->tradingDate}T09:45:00", 1029.0, 1035.0, 1022.0, 1033.0, 4500],
                        ["{$this->tradingDate}T09:50:00", 1033.0, 1038.0, 1026.0, 1035.0, 3800],
                        ["{$this->tradingDate}T09:55:00", 1035.0, 1036.0, 1028.0, 1030.0, 1200],
                    ],
                ],
            ], 200),
            'api.groww.in/v1/historical/candles*groww_symbol=NSE-TCS*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'candles' => [
                        ["{$this->tradingDate}T09:15:00", 998.0, 1009.0, 997.0, 1006.0, 5000],
                        // Gap at 09:20-09:25!
                        ["{$this->tradingDate}T09:25:00", 1012.0, 1026.0, 1010.0, 1024.0, 6000],
                        ["{$this->tradingDate}T09:30:00", 1023.0, 1025.0, 1011.0, 1015.0, 4000],
                        ["{$this->tradingDate}T09:35:00", 1015.0, 1018.0, 1012.0, 1013.0, 1000],
                    ],
                ],
            ], 200),
            'api.groww.in/v1/historical/candles*groww_symbol=NSE-INFY*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'candles' => [
                        ["{$this->tradingDate}T09:15:00", 998.0, 1009.0, 997.0, 1006.0, 5000],
                        // Only invalid negative-volume 09:20 candle -> rejected!
                        ["{$this->tradingDate}T09:20:00", 1006.0, 1010.0, 1005.0, 1009.0, -50],
                    ],
                ],
            ], 200),
        ]);

        $processor = app(IntradaySignalProcessor::class);
        $res = $processor->processCycle($session, $t1000);

        $this->assertSame('PROCESSED', $res['status']);
        // Strategy 1 sees TCS/INFY opening window missing and stays WAITING instead of finalizing falsely
        $this->assertSame('WAITING', $res['strategy_1']['status']);

        // RELIANCE generates verified signals for all 3 strategies with Groww audit metadata
        foreach ([IntradaySignal::STRATEGY_1, IntradaySignal::STRATEGY_2, IntradaySignal::STRATEGY_3] as $strategyCode) {
            $sig = IntradaySignal::where('symbol', 'RELIANCE')
                ->where('strategy_code', $strategyCode)
                ->first();
            $this->assertNotNull($sig, "Expected RELIANCE signal for {$strategyCode}");
            $this->assertSame('GROWW_HISTORICAL_5MIN', $sig->metadata['groww_audit']['candle_source'] ?? null);
            $this->assertSame('GROWW_HISTORICAL_1DAY', $sig->metadata['groww_audit']['previous_day_source'] ?? null);
            $this->assertSame('2026-12-15', $sig->metadata['groww_audit']['previous_trading_date'] ?? null);
        }

        // TCS (missing intermediate interval) produces ZERO signals for Strategy 1 & Strategy 3
        $this->assertSame(0, IntradaySignal::where('symbol', 'TCS')->whereIn('strategy_code', [IntradaySignal::STRATEGY_1, IntradaySignal::STRATEGY_3])->count());
        // INFY (invalid negative volume) produces ZERO signals across ALL strategies
        $this->assertSame(0, IntradaySignal::where('symbol', 'INFY')->count());
    }

    public function test_stock_scan_orchestrator_blocks_immediately_on_auth_required_during_quote_collection(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:22:00", 'Asia/Kolkata'));

        Http::fake([
            'api.groww.in/v1/live-data/quote*' => Http::response(['status' => 'FAILURE', 'message' => 'Token revoked'], 401),
        ]);

        $orchestrator = new StockScanOrchestrator();
        $scan = StockScan::create([
            'scan_reference' => 'SCAN-AUTH-SHORT',
            'scan_date' => $this->tradingDate,
            'scan_type' => 'manual',
            'scan_status' => 'running',
            'execution_stage' => StockScan::STAGE_4_MARKET_DATA_COLLECTION,
            'current_batch' => 0,
            'total_batches' => 1,
            'stage_details' => [
                'symbols_queue' => ['RELIANCE', 'TCS', 'INFY'],
                'batch_size' => 20,
            ],
        ]);

        $res = $orchestrator->processNextStage($scan);
        $scan->refresh();

        $this->assertSame('blocked', $scan->scan_status);
        $this->assertSame('INVALID', $scan->market_direction);
        $this->assertStringContainsString('Groww Authentication Required', (string) $scan->final_market_reason);
        $this->assertFalse($res['success']);
    }

    public function test_quote_freshness_enforcement_rejects_missing_or_invalid_timestamps_and_preserves_non_strict_mode(): void
    {
        $now = Carbon::parse("{$this->tradingDate} 09:30:00", 'Asia/Kolkata');
        Carbon::setTestNow($now);
        ScanSetting::set('max_data_age_minutes', 15);

        $futureEpoch = $now->copy()->addMinutes(10)->timestamp;
        Http::fake([
            'api.groww.in/v1/live-data/quote*trading_symbol=NOTIME*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => ['last_price' => 500.0, 'day_change' => 5.0, 'day_change_perc' => 1.0],
            ], 200),
            'api.groww.in/v1/live-data/quote*trading_symbol=BADTIME*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => ['last_price' => 500.0, 'day_change' => 5.0, 'day_change_perc' => 1.0, 'last_trade_time' => 'not-a-date'],
            ], 200),
            'api.groww.in/v1/live-data/quote*trading_symbol=FUTTIME*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => ['last_price' => 500.0, 'day_change' => 5.0, 'day_change_perc' => 1.0, 'last_trade_time' => $futureEpoch],
            ], 200),
        ]);

        $service = app(MarketDataService::class);

        // Strict freshness enabled: missing, unparseable, and future timestamps are rejected
        $missingStrict = $service->fetchQuote('NOTIME', 'CASH', 'NSE', null, null, true);
        $this->assertFalse($missingStrict['success']);
        $this->assertSame('MISSING_QUOTE_TIMESTAMP', $missingStrict['status']);
        $this->assertNull($missingStrict['data']);

        $badStrict = $service->fetchQuote('BADTIME', 'CASH', 'NSE', null, null, true);
        $this->assertFalse($badStrict['success']);
        $this->assertSame('INVALID_QUOTE_TIMESTAMP', $badStrict['status']);
        $this->assertNull($badStrict['data']);

        $futureStrict = $service->fetchQuote('FUTTIME', 'CASH', 'NSE', null, null, true);
        $this->assertFalse($futureStrict['success']);
        $this->assertSame('INVALID_QUOTE_TIMESTAMP', $futureStrict['status']);
        $this->assertNull($futureStrict['data']);

        // Non-strict mode: missing/invalid timestamps do not reject quote
        $missingNonStrict = $service->fetchQuote('NOTIME', 'CASH', 'NSE', null, null, false);
        $this->assertTrue($missingNonStrict['success']);
        $this->assertSame('OK', $missingNonStrict['status']);
        $this->assertNull($missingNonStrict['data']['quote_timestamp']);
        $this->assertFalse($missingNonStrict['data']['is_stale']);

        $badNonStrict = $service->fetchQuote('BADTIME', 'CASH', 'NSE', null, null, false);
        $this->assertTrue($badNonStrict['success']);
        $this->assertNull($badNonStrict['data']['quote_timestamp']);
    }

    public function test_historical_candle_response_validates_candles_array_and_interval_timestamps(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:30:00", 'Asia/Kolkata'));
        $start5m = Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata');
        $end5m = Carbon::parse("{$this->tradingDate} 09:30:00", 'Asia/Kolkata');
        $this->seedFnoUniverse(['RELIANCE']);

        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::sequence()
                // 1. Missing 'candles' key -> INVALID_PAYLOAD
                ->push(['status' => 'SUCCESS', 'payload' => ['items' => []]], 200)
                // 2. Non-array 'candles' value -> INVALID_PAYLOAD
                ->push(['status' => 'SUCCESS', 'payload' => ['candles' => 'corrupted']], 200)
                // 3. Only off-interval (09:17) & out-of-window timestamps -> INVALID_CANDLE_DATA
                ->push([
                    'status' => 'SUCCESS',
                    'payload' => [
                        'candles' => [
                            ["{$this->tradingDate}T09:17:00", 100, 105, 99, 103, 5000],
                            ['2026-12-15T09:15:00', 100, 105, 99, 103, 5000],
                        ],
                    ],
                ], 200)
                // 4. Mixed valid + misaligned 5minute candles -> filters invalid cleanly without fabrication
                ->push([
                    'status' => 'SUCCESS',
                    'payload' => [
                        'candles' => [
                            ["{$this->tradingDate}T09:15:00", 100, 105, 99, 103, 5000],
                            ["{$this->tradingDate}T09:18:00", 103, 106, 102, 104, 2000],
                            ["{$this->tradingDate}T09:20:00", 103, 108, 102, 107, 4500],
                        ],
                    ],
                ], 200)
                // 5. Daily 1day candles outside requested window -> INVALID_CANDLE_DATA
                ->push([
                    'status' => 'SUCCESS',
                    'payload' => [
                        'candles' => [
                            ['2026-12-01T00:00:00', 980, 1000, 975, 995, 100000],
                        ],
                    ],
                ], 200),
        ]);

        $service = app(MarketDataService::class);

        $missingKey = $service->fetch5MinuteCandles('RELIANCE', $start5m, $end5m);
        $this->assertFalse($missingKey['success']);
        $this->assertSame('INVALID_PAYLOAD', $missingKey['status']);
        $this->assertSame([], $missingKey['candles']);

        $nonArray = $service->fetch5MinuteCandles('RELIANCE', $start5m, $end5m);
        $this->assertFalse($nonArray['success']);
        $this->assertSame('INVALID_PAYLOAD', $nonArray['status']);

        $onlyBadTimestamps = $service->fetch5MinuteCandles('RELIANCE', $start5m, $end5m);
        $this->assertFalse($onlyBadTimestamps['success']);
        $this->assertSame('INVALID_CANDLE_DATA', $onlyBadTimestamps['status']);
        $this->assertSame(2, $onlyBadTimestamps['rejected_invalid_candles']);

        $mixed = $service->fetch5MinuteCandles('RELIANCE', $start5m, $end5m);
        $this->assertTrue($mixed['success']);
        $this->assertCount(2, $mixed['candles']);
        $this->assertSame(1, $mixed['rejected_invalid_candles']);
        $this->assertSame('09:15:00', $mixed['candles'][0]['candle_start_at']->format('H:i:s'));
        $this->assertSame('09:20:00', $mixed['candles'][1]['candle_start_at']->format('H:i:s'));

        $badDaily = $service->fetchDailyCandles(
            'RELIANCE',
            Carbon::parse('2026-12-10 09:00:00', 'Asia/Kolkata'),
            Carbon::parse('2026-12-15 23:59:59', 'Asia/Kolkata')
        );
        $this->assertFalse($badDaily['success']);
        $this->assertSame('INVALID_CANDLE_DATA', $badDaily['status']);
        $this->assertSame(1, $badDaily['rejected_invalid_candles']);
    }

    public function test_stock_scan_stage4_accepts_real_index_quote_with_null_last_trade_time_and_local_seeder_works(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:22:00", 'Asia/Kolkata'));

        Http::fake([
            'api.groww.in/v1/live-data/quote*trading_symbol=BANKNIFTY*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'last_price' => 52100.50,
                    'day_change' => 310.20,
                    'day_change_perc' => 0.60,
                    'last_trade_time' => null, // Actual Groww live index behavior
                ],
            ], 200),
        ]);

        $orchestrator = new StockScanOrchestrator();
        $scan = StockScan::create([
            'scan_reference' => 'SCAN-INDEX-NULL-LTT',
            'scan_date' => $this->tradingDate,
            'scan_type' => 'manual',
            'scan_status' => 'running',
            'execution_stage' => StockScan::STAGE_4_MARKET_DATA_COLLECTION,
            'current_batch' => 0,
            'total_batches' => 1,
            'stage_details' => [
                'symbols_queue' => ['BANKNIFTY'],
                'batch_size' => 20,
            ],
        ]);

        $res = $orchestrator->processNextStage($scan);
        $scan->refresh();

        $this->assertTrue($res['success']);
        $this->assertSame(StockScan::STAGE_5_NIFTY_BREADTH, $scan->execution_stage);

        // LocalTestDatasetSeeder populates clean anonymized fixture records safely
        $this->seed(\Database\Seeders\LocalTestDatasetSeeder::class);
        $this->assertDatabaseHas('market_instruments', [
            'trading_symbol' => 'TESTEQ01',
            'groww_symbol' => 'NSE-TESTEQ01',
            'is_active' => 1,
        ]);
        $this->assertDatabaseHas('intraday_previous_day_levels', [
            'trading_date' => '2026-12-21',
            'symbol' => 'TESTEQ01',
            'previous_trading_date' => '2026-12-18',
        ]);
    }

    public function test_stock_scan_orchestrator_blocks_immediately_on_auth_required_during_method1_oi_collection(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:22:00", 'Asia/Kolkata'));

        \App\Models\ScanLock::acquire('stock_scanner_scan', 'SCAN-M1-AUTH', 600);

        Http::fake([
            'api.groww.in/v1/live-data/quote*' => Http::response(['status' => 'FAILURE', 'message' => 'FNO OI Unauthorized'], 401),
        ]);

        $orchestrator = new StockScanOrchestrator();
        $scan = StockScan::create([
            'scan_reference' => 'SCAN-M1-AUTH',
            'scan_date' => $this->tradingDate,
            'scan_type' => 'manual',
            'scan_status' => 'running',
            'execution_stage' => StockScan::STAGE_8_METHOD_1,
            'market_direction' => 'BULLISH',
            'stage_details' => [
                'method1_fno_queue' => [
                    ['underlying_symbol' => 'RELIANCE', 'trading_symbol' => 'RELIANCE26DECFUT', 'expiry_date' => '2026-12-31'],
                ],
                'method1_fno_batch' => 0,
                'method1_fno_total_batches' => 1,
                'method1_contract_oi' => [],
            ],
        ]);

        $res = $orchestrator->processNextStage($scan);
        $scan->refresh();

        $this->assertFalse($res['success']);
        $this->assertSame('blocked', $scan->scan_status);
        $this->assertSame('INVALID', $scan->market_direction);
        $this->assertSame(StockScan::STAGE_13_COMPLETED, $scan->execution_stage);
        $this->assertStringContainsString('Groww Authentication Required', (string) $scan->final_market_reason);
        $this->assertFalse(\App\Models\ScanLock::isActive('stock_scanner_scan'));
    }
}
