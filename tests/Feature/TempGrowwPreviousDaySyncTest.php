<?php

namespace Tests\Feature;

use App\Models\IntradayPreviousDayLevel;
use App\Models\MarketHoliday;
use App\Models\MarketInstrument;
use App\Models\MarketUniverse;
use App\Models\ScanSetting;
use App\Models\Stock;
use App\Models\TempGrowwPrevDaySyncItem;
use App\Models\TempGrowwPrevDaySyncRun;
use App\Models\User;
use App\Services\Intraday\TempGrowwPreviousDaySyncService;
use App\Services\MarketData\GrowwMarketDataProvider;
use App\Services\MarketData\GrowwRateLimiter;
use App\Services\MarketData\MarketDataService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TempGrowwPreviousDaySyncTest extends TestCase
{
    use RefreshDatabase;

    protected string $tradingDate = '2026-12-21'; // Monday -> expects Friday 2026-12-18

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.timezone' => 'Asia/Kolkata',
            'cache.default' => 'database',
            'queue.default' => 'database',
            'services.groww_temp_prev_day_sync.enabled' => true,
            'services.groww_temp_prev_day_sync.cron_secret' => 'test_cron_secret_at_least_32_characters_long_12345',
            'services.groww_temp_prev_day_sync.rate_limit_per_minute' => 10,
        ]);

        Cache::forgetDriver('database');

        ScanSetting::set('groww_api_rate_limit_per_sec', '10', 'market_data');
        ScanSetting::set('groww_api_rate_limit_per_min', '300', 'market_data');
        ScanSetting::set('api_request_timeout_seconds', '5', 'market_data');
        ScanSetting::set('api_retry_count', '2', 'market_data');
        ScanSetting::set('groww_last_token_update', "{$this->tradingDate} 07:00:00", 'market_data');
        ScanSetting::set('groww_last_connection_status', 'CONNECTED', 'market_data');
        GrowwMarketDataProvider::saveCredentials('test_initial_token', 'test_api_key', 'JBSWY3DPEHPK3PXP');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function bindFastVirtualProvider(float &$virtualClock): GrowwRateLimiter
    {
        $limiter = new class($virtualClock) extends GrowwRateLimiter
        {
            private float $clockRef;

            public function __construct(float &$clock)
            {
                $this->clockRef = &$clock;
                parent::__construct(10, 300, 'database');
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

        $provider = new class($virtualClock, $limiter) extends GrowwMarketDataProvider
        {
            private float $clockRef;

            public function __construct(float &$clock, GrowwRateLimiter $limiter)
            {
                $this->clockRef = &$clock;
                parent::__construct(null, $limiter);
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

        $this->app->instance(GrowwRateLimiter::class, $limiter);
        $this->app->instance(GrowwMarketDataProvider::class, $provider);
        $this->app->instance(MarketDataService::class, new MarketDataService($provider));
        $this->app->forgetInstance(TempGrowwPreviousDaySyncService::class);

        return $limiter;
    }

    /**
     * @return array<int, string>
     */
    protected function seedFnoUniverse(int $count): array
    {
        $symbols = [];
        for ($i = 1; $i <= $count; $i++) {
            $sym = sprintf('TEMPSYM%03d', $i);
            $symbols[] = $sym;

            $stock = Stock::create([
                'symbol' => $sym,
                'company_name' => "{$sym} Ltd",
                'is_active' => true,
            ]);

            MarketUniverse::create([
                'stock_id' => $stock->id,
                'symbol' => $sym,
                'universe_type' => 'FNO',
                'is_active' => true,
            ]);

            MarketInstrument::create([
                'exchange' => 'NSE',
                'segment' => 'CASH',
                'trading_symbol' => $sym,
                'groww_symbol' => "NSE-{$sym}",
                'instrument_token' => "CASH_{$sym}",
                'name' => $sym,
                'is_active' => true,
            ]);
        }

        return $symbols;
    }

    protected function createAdminUser(bool $isAdmin = true): User
    {
        return User::create([
            'name' => $isAdmin ? 'Admin User' : 'Regular User',
            'email' => $isAdmin ? 'admin_sync@example.com' : 'user_sync@example.com',
            'password' => Hash::make('Password123!'),
            'is_admin' => $isAdmin,
        ]);
    }

    public function test_successful_complete_fetch_chunks_25_and_replaces_existing_table_atomically(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:45:00", 'Asia/Kolkata'));
        $clock = 1797826500.0;
        $this->bindFastVirtualProvider($clock);

        $symbols = $this->seedFnoUniverse(28); // ceil(28/25) = 2 chunks

        // Seed existing stale rows (different symbols/dates/prices) that MUST be completely replaced
        IntradayPreviousDayLevel::create([
            'trading_date' => '2026-12-18',
            'symbol' => 'OLDSTALE1',
            'previous_trading_date' => '2026-12-17',
            'previous_high' => 999.0,
            'previous_low' => 888.0,
            'source' => 'OLD_SOURCE',
        ]);
        IntradayPreviousDayLevel::create([
            'trading_date' => $this->tradingDate,
            'symbol' => 'TEMPSYM001',
            'previous_trading_date' => '2026-12-17',
            'previous_high' => 10.0,
            'previous_low' => 5.0,
            'source' => 'OLD_SOURCE',
        ]);

        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'candles' => [
                        ['2026-12-18T00:00:00', 505.0, 525.0, 495.0, 518.0, 250000],
                    ],
                ],
            ], 200),
        ]);

        $admin = $this->createAdminUser(true);

        // Button visible on /intraday and POST starts sync safely
        $this->actingAs($admin)->get('/intraday')->assertOk()->assertSee('Fetch & Replace Previous-Day Data');

        $startRes = $this->actingAs($admin)->postJson('/intraday/temp-groww-sync/start');
        $startRes->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'QUEUED')
            ->assertJsonPath('run.total_symbols', 28);

        $runUuid = $startRes->json('run.run_uuid');
        $batchRow = DB::table('job_batches')->first();
        $this->assertNotNull($batchRow);
        $this->assertSame(2, (int) $batchRow->total_jobs);

        // Existing rows MUST still remain untouched before workers finish
        $this->assertDatabaseHas('intraday_previous_day_levels', ['symbol' => 'OLDSTALE1']);

        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'intraday',
            '--stop-when-empty' => true,
            '--tries' => 0,
            '--timeout' => 240,
        ])->assertSuccessful();

        $run = TempGrowwPrevDaySyncRun::where('run_uuid', $runUuid)->firstOrFail();
        $this->assertSame(TempGrowwPrevDaySyncRun::STATUS_COMPLETED, $run->status);
        $this->assertSame(28, $run->success_count);
        $this->assertSame(0, $run->failed_count);
        $this->assertSame(0, $run->pending_count);
        $this->assertSame(28, $run->committed_count);

        // Staging preserved complete OHLCV fields
        $this->assertDatabaseHas('temp_groww_prev_day_sync_items', [
            'sync_run_id' => $run->id,
            'symbol' => 'TEMPSYM001',
            'previous_trading_date' => '2026-12-18',
            'previous_open' => 505.0,
            'previous_high' => 525.0,
            'previous_low' => 495.0,
            'previous_close' => 518.0,
            'previous_volume' => 250000,
            'status' => 'VALID',
        ]);

        // Final table replaced atomically: stale row gone, all 28 active symbols present
        $this->assertSame(28, IntradayPreviousDayLevel::count());
        $this->assertDatabaseMissing('intraday_previous_day_levels', ['symbol' => 'OLDSTALE1']);
        $this->assertDatabaseHas('intraday_previous_day_levels', [
            'trading_date' => $this->tradingDate,
            'symbol' => 'TEMPSYM001',
            'previous_trading_date' => '2026-12-18',
            'previous_high' => 525.0,
            'previous_low' => 495.0,
        ]);
    }

    public function test_null_daily_open_is_accepted_without_fabrication_and_commits_valid_high_low(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:45:00", 'Asia/Kolkata'));
        $clock = 1797826500.0;
        $this->bindFastVirtualProvider($clock);
        $this->seedFnoUniverse(2);

        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'candles' => [
                        ['2026-12-18T00:00:00', null, 810.0, 790.0, 805.0, 120000],
                    ],
                ],
            ], 200),
        ]);

        $syncService = app(TempGrowwPreviousDaySyncService::class);
        $res = $syncService->startRun('ADMIN_BUTTON', null, $this->tradingDate);
        $this->assertTrue($res['started']);

        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'intraday',
            '--stop-when-empty' => true,
            '--tries' => 0,
            '--timeout' => 240,
        ])->assertSuccessful();

        $run = TempGrowwPrevDaySyncRun::where('run_uuid', $res['run']['run_uuid'])->firstOrFail();
        $this->assertSame(TempGrowwPrevDaySyncRun::STATUS_COMPLETED, $run->status);

        $item = TempGrowwPrevDaySyncItem::where('sync_run_id', $run->id)->where('symbol', 'TEMPSYM001')->firstOrFail();
        $this->assertNull($item->previous_open);
        $this->assertSame(810.0, $item->previous_high);
        $this->assertSame(790.0, $item->previous_low);
        $this->assertSame(805.0, $item->previous_close);
        $this->assertDatabaseHas('intraday_previous_day_levels', [
            'symbol' => 'TEMPSYM001',
            'previous_high' => 810.0,
            'previous_low' => 790.0,
        ]);
    }

    public function test_missing_candles_invalid_high_low_and_partial_failure_preserve_old_table(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:45:00", 'Asia/Kolkata'));
        $clock = 1797826500.0;
        $this->bindFastVirtualProvider($clock);
        $this->seedFnoUniverse(3);

        // Pre-existing levels that MUST remain intact on failure
        IntradayPreviousDayLevel::create([
            'trading_date' => '2026-12-18',
            'symbol' => 'PRESERVED_A',
            'previous_trading_date' => '2026-12-17',
            'previous_high' => 1111.0,
            'previous_low' => 1010.0,
            'source' => 'ORIGINAL',
        ]);

        Http::fake(function ($request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
            $sym = (string) ($q['groww_symbol'] ?? '');

            if ($sym === 'NSE-TEMPSYM001') {
                return Http::response([
                    'status' => 'SUCCESS',
                    'payload' => ['candles' => [['2026-12-18T00:00:00', 500.0, 520.0, 490.0, 510.0, 10000]]],
                ], 200);
            }

            if ($sym === 'NSE-TEMPSYM002') {
                // Missing candles
                return Http::response([
                    'status' => 'SUCCESS',
                    'payload' => ['candles' => []],
                ], 200);
            }

            // Invalid high < low
            return Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => [['2026-12-18T00:00:00', 200.0, 180.0, 210.0, 195.0, 10000]]],
            ], 200);
        });

        $syncService = app(TempGrowwPreviousDaySyncService::class);
        $res = $syncService->startRun('ADMIN_BUTTON', null, $this->tradingDate);

        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'intraday',
            '--stop-when-empty' => true,
            '--tries' => 0,
            '--timeout' => 240,
        ])->assertSuccessful();

        // Permanent failures did not burn 5 chunk retries
        $this->assertSame(0, DB::table('failed_jobs')->count());

        $run = TempGrowwPrevDaySyncRun::where('run_uuid', $res['run']['run_uuid'])->firstOrFail();
        $this->assertSame(TempGrowwPrevDaySyncRun::STATUS_FAILED, $run->status);
        $this->assertSame(1, $run->success_count);
        $this->assertSame(2, $run->failed_count);
        $this->assertSame(0, $run->committed_count);

        $this->assertDatabaseHas('temp_groww_prev_day_sync_items', [
            'sync_run_id' => $run->id,
            'symbol' => 'TEMPSYM001',
            'status' => 'VALID',
        ]);
        $this->assertDatabaseHas('temp_groww_prev_day_sync_items', [
            'sync_run_id' => $run->id,
            'symbol' => 'TEMPSYM002',
            'status' => 'FAILED',
        ]);
        $this->assertDatabaseHas('temp_groww_prev_day_sync_items', [
            'sync_run_id' => $run->id,
            'symbol' => 'TEMPSYM003',
            'status' => 'FAILED',
        ]);

        // Pre-existing table MUST be preserved verbatim
        $this->assertSame(1, IntradayPreviousDayLevel::count());
        $this->assertDatabaseHas('intraday_previous_day_levels', [
            'symbol' => 'PRESERVED_A',
            'previous_high' => 1111.0,
            'previous_low' => 1010.0,
        ]);
    }

    public function test_http_401_triggers_existing_token_refresh_and_succeeds(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:45:00", 'Asia/Kolkata'));
        $clock = 1797826500.0;
        $this->bindFastVirtualProvider($clock);
        $this->seedFnoUniverse(2);

        Http::fake([
            'api.groww.in/v1/token/api/access' => Http::response([
                'token' => 'refreshed_bearer_token_valid',
            ], 200),
            'api.groww.in/v1/historical/candles*' => function ($request) {
                $authHeader = $request->header('Authorization')[0] ?? '';
                if ($authHeader === 'Bearer test_initial_token') {
                    return Http::response(['status' => 'FAILURE', 'message' => 'Token revoked'], 401);
                }

                return Http::response([
                    'status' => 'SUCCESS',
                    'payload' => ['candles' => [['2026-12-18T00:00:00', 400.0, 420.0, 395.0, 412.0, 50000]]],
                ], 200);
            },
        ]);

        $syncService = app(TempGrowwPreviousDaySyncService::class);
        $res = $syncService->startRun('ADMIN_BUTTON', null, $this->tradingDate);

        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'intraday',
            '--stop-when-empty' => true,
            '--tries' => 0,
            '--timeout' => 240,
        ])->assertSuccessful();

        $run = TempGrowwPrevDaySyncRun::where('run_uuid', $res['run']['run_uuid'])->firstOrFail();
        $this->assertSame(TempGrowwPrevDaySyncRun::STATUS_COMPLETED, $run->status);
        $this->assertSame(2, IntradayPreviousDayLevel::count());
        $this->assertSame('refreshed_bearer_token_valid', app(GrowwMarketDataProvider::class)->getAccessToken());
    }

    public function test_http_429_rate_limit_releases_chunk_without_burning_exceptions_and_completes_on_retry(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:45:00", 'Asia/Kolkata'));
        $clock = 1797826500.0;
        $this->bindFastVirtualProvider($clock);
        $this->seedFnoUniverse(3);

        $phase = 'rate_limit';
        Http::fake(function ($request) use (&$phase) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
            $sym = (string) ($q['groww_symbol'] ?? '');

            if ($phase === 'rate_limit' && $sym === 'NSE-TEMPSYM002') {
                return Http::response(['status' => 'FAILURE', 'message' => 'Too many requests'], 429, ['Retry-After' => '4']);
            }

            return Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => [['2026-12-18T00:00:00', 300.0, 315.0, 295.0, 310.0, 80000]]],
            ], 200);
        });

        $syncService = app(TempGrowwPreviousDaySyncService::class);
        $res = $syncService->startRun('ADMIN_BUTTON', null, $this->tradingDate);

        // First worker run hits 429 -> saves TEMPSYM001 in staging and releases job cleanly
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'intraday',
            '--once' => true,
            '--tries' => 0,
            '--timeout' => 240,
        ])->assertSuccessful();

        $run = TempGrowwPrevDaySyncRun::where('run_uuid', $res['run']['run_uuid'])->firstOrFail();
        $this->assertSame(TempGrowwPrevDaySyncRun::STATUS_RUNNING, $run->status);
        $this->assertSame(1, $run->success_count);
        $this->assertSame(1, DB::table('jobs')->where('queue', 'intraday')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(0, IntradayPreviousDayLevel::count());

        // Cooldown expires and phase clears
        $clock += 10.0;
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:45:10", 'Asia/Kolkata'));
        $phase = 'recovered';

        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'intraday',
            '--stop-when-empty' => true,
            '--tries' => 0,
            '--timeout' => 240,
        ])->assertSuccessful();

        $run->refresh();
        $this->assertSame(TempGrowwPrevDaySyncRun::STATUS_COMPLETED, $run->status);
        $this->assertSame(3, IntradayPreviousDayLevel::count());
    }

    public function test_previous_trading_date_respects_weekends_and_market_holidays(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-21 09:45:00', 'Asia/Kolkata'));
        $clock = 1797826500.0;
        $this->bindFastVirtualProvider($clock);
        $this->seedFnoUniverse(1);

        // Monday 2026-12-21 -> skips Sun 20, Sat 19 -> Friday 2026-12-18
        $syncService = app(TempGrowwPreviousDaySyncService::class);
        $this->assertSame('2026-12-18', $syncService->resolveExpectedPreviousTradingDate('2026-12-21'));

        // Mark Friday 2026-12-18 as NSE Market Holiday -> must fall back to Thursday 2026-12-17
        MarketHoliday::create([
            'holiday_date' => '2026-12-18',
            'description' => 'Special Exchange Holiday',
            'is_trading_holiday' => true,
        ]);

        $this->assertSame('2026-12-17', $syncService->resolveExpectedPreviousTradingDate('2026-12-21'));

        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'candles' => [
                        ['2026-12-17T00:00:00', 600.0, 625.0, 590.0, 615.0, 120000],
                        ['2026-12-18T00:00:00', 700.0, 725.0, 690.0, 715.0, 10000], // Holiday -> ignored
                    ],
                ],
            ], 200),
        ]);

        $res = $syncService->startRun('ADMIN_BUTTON', null, '2026-12-21');
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'intraday',
            '--stop-when-empty' => true,
            '--tries' => 0,
            '--timeout' => 240,
        ])->assertSuccessful();

        $this->assertDatabaseHas('intraday_previous_day_levels', [
            'trading_date' => '2026-12-21',
            'symbol' => 'TEMPSYM001',
            'previous_trading_date' => '2026-12-17',
            'previous_high' => 625.0,
            'previous_low' => 590.0,
        ]);
    }

    public function test_duplicate_symbols_rejected_by_validation_and_database_constraint(): void
    {
        $this->seedFnoUniverse(2);

        $run = TempGrowwPrevDaySyncRun::create([
            'run_uuid' => '11111111-1111-4111-8111-111111111111',
            'trigger_source' => 'ADMIN_BUTTON',
            'trading_date' => $this->tradingDate,
            'previous_trading_date' => '2026-12-18',
            'status' => TempGrowwPrevDaySyncRun::STATUS_RUNNING,
            'total_symbols' => 2,
        ]);

        TempGrowwPrevDaySyncItem::create([
            'sync_run_id' => $run->id,
            'trading_date' => $this->tradingDate,
            'symbol' => 'TEMPSYM001',
            'previous_trading_date' => '2026-12-18',
            'previous_high' => 100.0,
            'previous_low' => 90.0,
            'previous_close' => 95.0,
            'status' => TempGrowwPrevDaySyncItem::STATUS_VALID,
        ]);

        // Uniqueness constraint prevents duplicate symbols within same run
        $duplicateBlocked = false;
        try {
            TempGrowwPrevDaySyncItem::create([
                'sync_run_id' => $run->id,
                'trading_date' => $this->tradingDate,
                'symbol' => 'TEMPSYM001',
                'previous_trading_date' => '2026-12-18',
                'previous_high' => 100.0,
                'previous_low' => 90.0,
                'previous_close' => 95.0,
                'status' => TempGrowwPrevDaySyncItem::STATUS_VALID,
            ]);
        } catch (\Throwable) {
            $duplicateBlocked = true;
        }
        $this->assertTrue($duplicateBlocked);

        // Missing second required symbol prevents atomic replacement
        $validation = app(TempGrowwPreviousDaySyncService::class)->validateStagedItemsForReplacement($run);
        $this->assertFalse($validation['valid']);
    }

    public function test_concurrent_admin_and_cron_runs_are_prevented(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:45:00", 'Asia/Kolkata'));
        $this->seedFnoUniverse(3);
        $admin = $this->createAdminUser(true);

        $first = $this->actingAs($admin)->postJson('/intraday/temp-groww-sync/start');
        $first->assertStatus(202)->assertJsonPath('started', null);
        $first->assertJsonPath('success', true);
        $runUuid = $first->json('run.run_uuid');

        // Second admin click must be rejected with 409 ALREADY_RUNNING
        $second = $this->actingAs($admin)->postJson('/intraday/temp-groww-sync/start');
        $second->assertStatus(409)
            ->assertJsonPath('already_running', true)
            ->assertJsonPath('status', 'ALREADY_RUNNING')
            ->assertJsonPath('run.run_uuid', $runUuid);

        // Cron endpoint while active must NOT start a second run
        $cron = $this->withHeaders([
            'X-Cron-Secret' => 'test_cron_secret_at_least_32_characters_long_12345',
        ])->getJson('/internal/cron/groww-previous-day-sync');
        $cron->assertStatus(200)
            ->assertJsonPath('already_running', true)
            ->assertJsonPath('status', 'ALREADY_RUNNING')
            ->assertJsonPath('run_uuid', $runUuid);

        $this->assertSame(1, TempGrowwPrevDaySyncRun::count());
    }

    public function test_cron_authorization_disabled_mode_rate_limit_and_valid_dispatch(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:45:00", 'Asia/Kolkata'));
        $clock = 1797826500.0;
        $this->bindFastVirtualProvider($clock);
        $this->seedFnoUniverse(2);

        // Guest and non-admin blocked from admin endpoints
        $nonAdmin = $this->createAdminUser(false);
        $this->postJson('/intraday/temp-groww-sync/start')->assertStatus(401);
        $this->actingAs($nonAdmin)->postJson('/intraday/temp-groww-sync/start')->assertStatus(403);
        $this->actingAs($nonAdmin)->get('/intraday/temp-groww-sync/status')->assertRedirect('/login');

        // Missing header, incorrect header, and query-string secret -> all rejected with 403
        $this->getJson('/internal/cron/groww-previous-day-sync')->assertStatus(403);
        $this->withHeaders(['X-Cron-Secret' => 'wrong_secret'])
            ->getJson('/internal/cron/groww-previous-day-sync')
            ->assertStatus(403);
        $this->getJson('/internal/cron/groww-previous-day-sync?key=test_cron_secret_at_least_32_characters_long_12345')
            ->assertStatus(403);

        // Disabled flag -> 403 even with valid X-Cron-Secret header
        config(['services.groww_temp_prev_day_sync.enabled' => false]);
        $this->withHeaders(['X-Cron-Secret' => 'test_cron_secret_at_least_32_characters_long_12345'])
            ->getJson('/internal/cron/groww-previous-day-sync')
            ->assertStatus(403)
            ->assertJsonPath('status', 'DISABLED');

        // Enabled with valid X-Cron-Secret header -> dispatches job and returns 202 without exposing secrets or tokens
        config(['services.groww_temp_prev_day_sync.enabled' => true]);
        $resp = $this->withHeaders(['X-Cron-Secret' => 'test_cron_secret_at_least_32_characters_long_12345'])
            ->getJson('/internal/cron/groww-previous-day-sync');
        $resp->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'QUEUED')
            ->assertJsonPath('total_symbols', 2);

        $rawContent = (string) $resp->getContent();
        $this->assertStringNotContainsString('test_cron_secret_at_least_32_characters_long_12345', $rawContent);
        $this->assertStringNotContainsString('test_initial_token', $rawContent);
        $this->assertStringNotContainsString('JBSWY3DPEHPK3PXP', $rawContent);

        // Worker replaces DB table cleanly
        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => ['candles' => [['2026-12-18T00:00:00', 500.0, 520.0, 490.0, 515.0, 90000]]],
            ], 200),
        ]);

        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => 'intraday',
            '--stop-when-empty' => true,
            '--tries' => 0,
            '--timeout' => 240,
        ])->assertSuccessful();

        $this->assertSame(2, IntradayPreviousDayLevel::count());
        $this->assertDatabaseHas('temp_groww_prev_day_sync_runs', [
            'run_uuid' => $resp->json('run_uuid'),
            'trigger_source' => 'CRON_URL',
            'status' => 'COMPLETED',
            'committed_count' => 2,
        ]);
    }

    public function test_cron_endpoint_enforces_rate_limiting_and_admin_status_reports_failures(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:45:00", 'Asia/Kolkata'));
        $clock = 1797826500.0;
        $this->bindFastVirtualProvider($clock);
        $this->seedFnoUniverse(2);

        config(['services.groww_temp_prev_day_sync.rate_limit_per_minute' => 2]);

        $this->withServerVariables(['REMOTE_ADDR' => '10.10.10.99'])
            ->withHeaders(['X-Cron-Secret' => 'wrong_1'])
            ->getJson('/internal/cron/groww-previous-day-sync')
            ->assertStatus(403);
        $this->withServerVariables(['REMOTE_ADDR' => '10.10.10.99'])
            ->withHeaders(['X-Cron-Secret' => 'wrong_2'])
            ->getJson('/internal/cron/groww-previous-day-sync')
            ->assertStatus(403);
        $this->withServerVariables(['REMOTE_ADDR' => '10.10.10.99'])
            ->withHeaders(['X-Cron-Secret' => 'wrong_3'])
            ->getJson('/internal/cron/groww-previous-day-sync')
            ->assertStatus(429);

        // Pre-seed old levels that must survive transient 5xx failure
        IntradayPreviousDayLevel::create([
            'trading_date' => '2026-12-18',
            'symbol' => 'KEEP_EXISTING',
            'previous_trading_date' => '2026-12-17',
            'previous_high' => 1234.0,
            'previous_low' => 1200.0,
            'source' => 'ORIGINAL',
        ]);

        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::response(['status' => 'FAILURE', 'message' => 'Gateway error'], 503),
        ]);

        $admin = $this->createAdminUser(true);
        $this->actingAs($admin)->postJson('/intraday/temp-groww-sync/start')->assertStatus(202);

        // Run up to maxExceptions = 5 attempts cleanly
        for ($i = 0; $i < 5; $i++) {
            DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
            $this->artisan('queue:work', [
                'connection' => 'database',
                '--queue' => 'intraday',
                '--once' => true,
                '--tries' => 0,
                '--timeout' => 240,
            ])->assertSuccessful();
        }

        $statusRes = $this->actingAs($admin)->getJson('/intraday/temp-groww-sync/status');
        $statusRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('active_run_exists', false)
            ->assertJsonPath('table_count', 1)
            ->assertJsonPath('run.status', 'FAILED')
            ->assertJsonPath('run.failed_count', 2)
            ->assertJsonCount(2, 'run.failed_items');

        $this->assertSame(1, IntradayPreviousDayLevel::count());
        $this->assertDatabaseHas('intraday_previous_day_levels', ['symbol' => 'KEEP_EXISTING']);
    }
}
