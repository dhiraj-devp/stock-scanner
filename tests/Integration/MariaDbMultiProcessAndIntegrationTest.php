<?php

namespace Tests\Integration;

use App\Jobs\Intraday\InitializeIntradaySessionJob;
use App\Jobs\Intraday\RefreshGrowwTokenJob;
use App\Models\IntradayAutomationLog;
use App\Models\IntradayPreviousDayLevel;
use App\Models\IntradayTradingSession;
use App\Models\MarketHoliday;
use App\Models\MarketInstrument;
use App\Models\MarketUniverse;
use App\Models\ScanSetting;
use App\Models\ScannerExecutionLog;
use App\Models\Stock;
use App\Models\User;
use App\Services\MarketData\GrowwCredentialService;
use App\Services\MarketData\GrowwMarketDataProvider;
use App\Services\MarketData\GrowwRateLimiter;
use Carbon\Carbon;
use Database\Seeders\LocalTestDatasetSeeder;
use Database\Seeders\ScanSettingSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Multi-process MariaDB integration test suite executed via phpunit.mariadb.xml
 * against the dedicated `stockscanner_test` MariaDB database (never production).
 * Does NOT wrap tests in DB transactions so spawned OS child PHP processes share real committed InnoDB rows.
 */
class MariaDbMultiProcessAndIntegrationTest extends TestCase
{
    protected static bool $migratedOnce = false;
    protected string $tradingDate = '2026-12-21';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('mariadb', config('database.default'), 'MariaDbMultiProcessAndIntegrationTest must run under phpunit.mariadb.xml');
        $this->assertSame('stockscanner_test', DB::connection()->getDatabaseName());
        $this->assertSame('database', config('cache.default'));
        $this->assertSame('database', config('queue.default'));
        $this->assertSame('Asia/Kolkata', config('app.timezone'));

        if (!static::$migratedOnce) {
            Artisan::call('migrate:fresh', ['--force' => true]);
            static::$migratedOnce = true;
        }

        $this->truncateAllTables();
        $this->seed(ScanSettingSeeder::class);
        (new GrowwRateLimiter(10, 300, 'database'))->reset();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function truncateAllTables(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach ([
            'intraday_signal_matches',
            'intraday_signals',
            'intraday_selection_snapshot_items',
            'intraday_selection_snapshots',
            'intraday_candles',
            'intraday_previous_day_levels',
            'intraday_automation_logs',
            'intraday_trading_sessions',
            'market_data_logs',
            'scanner_execution_logs',
            'cron_execution_logs',
            'scan_method_results',
            'scan_candidates',
            'sector_snapshots',
            'scan_breadth_snapshots',
            'stock_scans',
            'market_universes',
            'market_instruments',
            'market_holidays',
            'sector_stocks',
            'sectors',
            'stocks',
            'scan_settings',
            'scan_locks',
            'jobs',
            'job_batches',
            'failed_jobs',
            'cache',
            'cache_locks',
            'users',
        ] as $table) {
            DB::table($table)->truncate();
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }

    /**
     * @return array<string, mixed>
     */
    protected function mariaDbChildEnv(): array
    {
        return array_merge($_ENV, [
            'APP_ENV' => 'testing',
            'APP_TIMEZONE' => 'Asia/Kolkata',
            'CACHE_STORE' => 'database',
            'QUEUE_CONNECTION' => 'database',
            'DB_CONNECTION' => 'mariadb',
            'DB_HOST' => (string) env('DB_HOST', '127.0.0.1'),
            'DB_PORT' => (string) env('DB_PORT', '3306'),
            'DB_DATABASE' => 'stockscanner_test',
            'DB_USERNAME' => (string) env('DB_USERNAME', 'root'),
            'DB_PASSWORD' => (string) env('DB_PASSWORD', ''),
            'DB_QUEUE_RETRY_AFTER' => '420',
        ]);
    }

    /**
     * @param array<int, string> $args
     */
    protected function makeWorkerProcess(array $args): Process
    {
        $script = base_path('tests/Support/mariadb_rate_limiter_worker.php');
        return new Process(
            array_merge([PHP_BINARY, $script], $args),
            base_path(),
            $this->mariaDbChildEnv(),
            null,
            30
        );
    }

    public function test_step2_mariadb_schema_engines_and_local_dataset_seeder(): void
    {
        $versionRow = DB::selectOne('SELECT VERSION() AS ver, @@default_storage_engine AS engine, @@tx_isolation AS iso');
        $this->assertStringContainsString('MariaDB', (string) $versionRow->ver);
        $this->assertSame('InnoDB', (string) $versionRow->engine);
        $this->assertSame('REPEATABLE-READ', (string) $versionRow->iso);

        $this->seed(LocalTestDatasetSeeder::class);

        $tables = DB::select(
            "SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'stockscanner_test' AND TABLE_NAME IN ('cache','cache_locks','jobs','failed_jobs','job_batches','stocks','market_instruments','market_holidays','intraday_previous_day_levels','intraday_trading_sessions')"
        );
        $this->assertCount(10, $tables);
        foreach ($tables as $tbl) {
            $this->assertSame('InnoDB', $tbl->ENGINE, "Table {$tbl->TABLE_NAME} must use InnoDB.");
        }

        $this->assertSame(5, Stock::count());
        $this->assertSame(5, MarketInstrument::count());
        $this->assertSame(1, MarketHoliday::count());
        $this->assertSame(5, IntradayPreviousDayLevel::count());
        $this->assertSame(1, IntradayTradingSession::count());
    }

    public function test_step3_real_multiprocess_mariadb_rate_limiter_concurrency_and_shared_cooldown(): void
    {
        $workerCount = 8; // > 5 independent OS PHP processes
        $maxPerSec = 5;
        $maxPerMin = 8;
        $iterationsPerWorker = 4;

        // 1. Delete cache row completely to test concurrent cold-row initialization across 8 processes
        $prefix = Cache::store('database')->getPrefix();
        DB::table('cache')->where('key', $prefix . GrowwRateLimiter::CACHE_KEY)->delete();

        $barrier1 = microtime(true) + 0.8;
        /** @var array<int, Process> $processes */
        $processes = [];
        for ($i = 1; $i <= $workerCount; $i++) {
            $proc = $this->makeWorkerProcess([
                'burst_acquire',
                (string) $i,
                (string) $barrier1,
                (string) $iterationsPerWorker,
                (string) $maxPerSec,
                (string) $maxPerMin,
            ]);
            $proc->start();
            $processes[] = $proc;
        }

        $outputs = [];
        $pids = [];
        $totalAllowedWave1 = 0;
        $allErrors = [];

        foreach ($processes as $proc) {
            $proc->wait();
            $this->assertTrue($proc->isSuccessful(), 'Worker process failed: ' . $proc->getErrorOutput() . ' / ' . $proc->getOutput());
            $decoded = json_decode($proc->getOutput(), true);
            $this->assertIsArray($decoded);
            $this->assertSame('mariadb', $decoded['connection']);
            $this->assertSame('stockscanner_test', $decoded['database']);
            $this->assertSame('database', $decoded['cache_driver']);
            $pids[] = $decoded['pid'];

            foreach ($decoded['errors'] ?? [] as $err) {
                $allErrors[] = $err;
            }
            foreach ($decoded['results'] ?? [] as $r) {
                if (!empty($r['allowed'])) {
                    $totalAllowedWave1++;
                }
            }
            $outputs[] = $decoded;
        }

        // Verify distinct OS PIDs and zero deadlocks/transaction failures
        $this->assertCount($workerCount, array_unique($pids), 'All 8 workers must run in distinct OS PHP processes.');
        $this->assertEmpty($allErrors, 'Concurrent cold-row initialization and reservations produced errors: ' . json_encode($allErrors));

        // Exactly 1 shared row exists in MariaDB cache table (no duplicates)
        $this->assertSame(1, DB::table('cache')->where('key', $prefix . GrowwRateLimiter::CACHE_KEY)->count());

        // Per-second ceiling enforced (all 8 processes hit within 1 second -> allowed <= maxPerSec = 5)
        $this->assertGreaterThanOrEqual(1, $totalAllowedWave1);
        $this->assertLessThanOrEqual($maxPerSec, $totalAllowedWave1);

        // 2. Wait 1.15s for 1-second window reset (still inside 60s window) and launch 8 processes again -> total must never exceed maxPerMin=8
        usleep(1_150_000);
        $barrier2 = microtime(true) + 0.6;
        $wave2Processes = [];
        for ($i = 1; $i <= $workerCount; $i++) {
            $proc = $this->makeWorkerProcess([
                'burst_acquire',
                (string) $i,
                (string) $barrier2,
                (string) $iterationsPerWorker,
                (string) $maxPerSec,
                (string) $maxPerMin,
            ]);
            $proc->start();
            $wave2Processes[] = $proc;
        }

        $totalAllowedWave2 = 0;
        foreach ($wave2Processes as $proc) {
            $proc->wait();
            $this->assertTrue($proc->isSuccessful(), $proc->getErrorOutput());
            $decoded = json_decode($proc->getOutput(), true);
            foreach ($decoded['errors'] ?? [] as $err) {
                $allErrors[] = $err;
            }
            foreach ($decoded['results'] ?? [] as $r) {
                if (!empty($r['allowed'])) {
                    $totalAllowedWave2++;
                }
            }
        }
        $this->assertEmpty($allErrors);
        $this->assertSame($maxPerMin, $totalAllowedWave1 + $totalAllowedWave2, 'Combined reservations across two 1s waves must respect 1-minute limit exactly.');

        // 3. One process registers a shared 2.5s cooldown; 5 other independent processes must ALL observe it concurrently
        (new GrowwRateLimiter(10, 300, 'database'))->reset();
        $regProc = $this->makeWorkerProcess(['register_cooldown', '99', '0', '1', '10', '300', '2.5']);
        $regProc->run();
        $this->assertTrue($regProc->isSuccessful(), $regProc->getErrorOutput());

        $barrier3 = microtime(true) + 0.4;
        $obsProcesses = [];
        for ($i = 2; $i <= 7; $i++) { // 6 independent observer processes
            $proc = $this->makeWorkerProcess([
                'check_cooldown',
                (string) $i,
                (string) $barrier3,
                '2',
                '10',
                '300',
            ]);
            $proc->start();
            $obsProcesses[] = $proc;
        }

        foreach ($obsProcesses as $proc) {
            $proc->wait();
            $this->assertTrue($proc->isSuccessful(), $proc->getErrorOutput());
            $decoded = json_decode($proc->getOutput(), true);
            $this->assertEmpty($decoded['errors']);
            foreach ($decoded['results'] as $r) {
                $this->assertFalse($r['allowed']);
                $this->assertTrue($r['cooldown_active']);
                $this->assertGreaterThan(0.5, $r['remaining_seconds']);
            }
        }

        // 4. Wait until 2.5s cooldown expires cleanly, then verify all processes resume slot reservations
        usleep(2_300_000);
        $barrier4 = microtime(true) + 0.3;
        $resumeProcesses = [];
        for ($i = 1; $i <= 6; $i++) {
            $proc = $this->makeWorkerProcess([
                'burst_acquire',
                (string) $i,
                (string) $barrier4,
                '1',
                '10',
                '300',
            ]);
            $proc->start();
            $resumeProcesses[] = $proc;
        }

        $resumedAllowed = 0;
        foreach ($resumeProcesses as $proc) {
            $proc->wait();
            $this->assertTrue($proc->isSuccessful(), $proc->getErrorOutput());
            $decoded = json_decode($proc->getOutput(), true);
            $this->assertEmpty($decoded['errors']);
            if (!empty($decoded['results'][0]['allowed'])) {
                $resumedAllowed++;
            }
            $this->assertFalse($decoded['results'][0]['cooldown_active']);
        }
        $this->assertSame(6, $resumedAllowed);
    }

    public function test_step4_mariadb_queue_recovery_with_http_429_retry_after_30_and_partial_persistence(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:15:00", 'Asia/Kolkata'));

        ScanSetting::setEncrypted('groww_access_token', 'mariadb_valid_token');
        ScanSetting::set('groww_last_token_update', "{$this->tradingDate} 07:00:00");
        ScanSetting::set('api_request_timeout_seconds', 10);
        ScanSetting::set('api_retry_count', 2);

        $symbols = ['MDBSYM1', 'MDBSYM2', 'MDBSYM3', 'MDBSYM4'];
        foreach ($symbols as $sym) {
            $stock = Stock::create(['symbol' => $sym, 'company_name' => "{$sym} Ltd", 'is_active' => true]);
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

        // Mock HTTP: MDBSYM1 succeeds immediately; MDBSYM2 triggers HTTP 429 Retry-After: 30
        $callsBySymbol = [];
        $cooldownPhase = true;
        Http::fake(function ($request) use (&$callsBySymbol, &$cooldownPhase) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
            $gs = (string) ($q['groww_symbol'] ?? '');
            $callsBySymbol[$gs] = ($callsBySymbol[$gs] ?? 0) + 1;

            if ($cooldownPhase && $gs === 'NSE-MDBSYM2') {
                return Http::response(['status' => 'RATE_LIMIT', 'message' => '429 throttled'], 429, ['Retry-After' => '30']);
            }

            return Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'candles' => [
                        ['2026-12-18T00:00:00', 500.0, 520.0, 495.0, 515.0, 100000],
                    ],
                ],
            ], 200);
        });

        // 1. Coordinator dispatches chunk to MariaDB jobs + job_batches
        dispatch(new InitializeIntradaySessionJob($this->tradingDate));
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'intraday', '--once' => true, '--tries' => 0, '--timeout' => 180])->assertSuccessful();

        // 2. Worker A executes chunk: MDBSYM1 persists in MariaDB, MDBSYM2 hits 429 Retry-After: 30 -> job released safely
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'intraday', '--once' => true, '--tries' => 0, '--timeout' => 240])->assertSuccessful();

        $this->assertSame(1, IntradayPreviousDayLevel::where('trading_date', $this->tradingDate)->count());
        $this->assertDatabaseHas('intraday_previous_day_levels', [
            'trading_date' => $this->tradingDate,
            'symbol' => 'MDBSYM1',
            'previous_trading_date' => '2026-12-18',
        ]);
        $this->assertSame(1, DB::table('jobs')->where('queue', 'intraday')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());

        // 3. Separate OS PHP process inspects the exact MariaDB cooldown (~30s) concurrently
        $obsProc = $this->makeWorkerProcess(['check_cooldown', '50', '0', '1', '10', '300']);
        $obsProc->run();
        $this->assertTrue($obsProc->isSuccessful(), $obsProc->getErrorOutput());
        $obsJson = json_decode($obsProc->getOutput(), true);
        $this->assertFalse($obsJson['results'][0]['allowed']);
        $this->assertTrue($obsJson['results'][0]['cooldown_active']);
        $this->assertGreaterThan(20.0, $obsJson['results'][0]['remaining_seconds']);

        // 4. Worker B runs while 30s cooldown is active -> skips API calls (0 additional calls) and releases cleanly
        $callsSnapshotBeforeB = $callsBySymbol;
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'intraday', '--once' => true, '--tries' => 0, '--timeout' => 240])->assertSuccessful();
        $this->assertSame($callsSnapshotBeforeB, $callsBySymbol, 'Worker during active 30s cooldown must make zero Groww HTTP calls.');
        $this->assertSame(0, DB::table('failed_jobs')->count());

        // 5. Simulate cooldown expiry cleanly in MariaDB cache row and let Worker C recover
        $prefix = Cache::store('database')->getPrefix();
        $cacheRow = DB::table('cache')->where('key', $prefix . GrowwRateLimiter::CACHE_KEY)->first();
        $state = json_decode((string) $cacheRow->value, true);
        $state['cooldown_until'] = microtime(true) - 1.0;
        DB::table('cache')->where('key', $prefix . GrowwRateLimiter::CACHE_KEY)->update(['value' => json_encode($state)]);

        $cooldownPhase = false;
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'intraday', '--once' => true, '--tries' => 0, '--timeout' => 240])->assertSuccessful();

        // MDBSYM1 was already persisted and MUST NOT be refetched; MDBSYM2..4 completed cleanly
        $this->assertSame(1, $callsBySymbol['NSE-MDBSYM1'] ?? 0);
        $this->assertSame(2, $callsBySymbol['NSE-MDBSYM2'] ?? 0); // 1 failed 429 + 1 recovered
        $this->assertSame(1, $callsBySymbol['NSE-MDBSYM3'] ?? 0);
        $this->assertSame(1, $callsBySymbol['NSE-MDBSYM4'] ?? 0);
        $this->assertSame(4, IntradayPreviousDayLevel::where('trading_date', $this->tradingDate)->count());
        $this->assertSame(0, DB::table('jobs')->where('queue', 'intraday')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertDatabaseHas('intraday_trading_sessions', [
            'trading_date' => $this->tradingDate,
            'session_status' => IntradayTradingSession::STATUS_RUNNING,
        ]);
    }

    public function test_step5_mariadb_credential_save_refresh_rejection_and_recovery_flow(): void
    {
        Carbon::setTestNow(Carbon::parse("{$this->tradingDate} 09:05:00", 'Asia/Kolkata'));

        $admin = User::create([
            'name' => 'MariaDB Test Admin',
            'email' => 'mdbadmin@example.com',
            'password' => Hash::make('password'),
            'is_admin' => true,
        ]);

        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, '/v1/token/api/access')) {
                $auth = $request->header('Authorization')[0] ?? '';
                if ($auth === 'Bearer mdb_bad_key_400') {
                    return Http::response(['message' => 'Invalid credentials'], 400);
                }
                if ($auth === 'Bearer mdb_valid_key_v1') {
                    return Http::response(['token' => 'mdb_bearer_tok_v1'], 200);
                }
                if ($auth === 'Bearer mdb_valid_key_v2') {
                    return Http::response(['token' => 'mdb_bearer_tok_v2'], 200);
                }

                return Http::response(['message' => 'Unknown key'], 401);
            }

            return Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'last_price' => 1500.0,
                    'day_change' => 10.0,
                    'day_change_perc' => 0.67,
                    'last_trade_time' => Carbon::now('Asia/Kolkata')->timestamp,
                ],
            ], 200);
        });

        // 1. Save valid credentials via controller -> persisted encrypted in MariaDB & auto-generated token
        $saveValid = $this->actingAs($admin)->postJson('/settings/groww/credentials', [
            'groww_api_key' => '  mdb_valid_key_v1  ',
            'groww_api_secret' => ' JBSWY3DPEHPK3PXP ',
            'test_now' => true,
        ]);
        $saveValid->assertStatus(200)->assertJson(['success' => true, 'status' => 'CONNECTED']);

        $creds = app(GrowwCredentialService::class)->resolveCredentials();
        $this->assertSame('db', $creds['key_source']);
        $this->assertSame('mdb_valid_key_v1', $creds['api_key']);
        $this->assertSame('mdb_bearer_tok_v1', $creds['access_token']);

        // 2. Save invalid credentials -> controller persists key but rejects with 422 INVALID_CREDENTIALS
        $saveInvalid = $this->actingAs($admin)->postJson('/settings/groww/credentials', [
            'groww_api_key' => 'mdb_bad_key_400',
            'groww_api_secret' => 'JBSWY3DPEHPK3PXP',
            'test_now' => true,
        ]);
        $saveInvalid->assertStatus(422)->assertJson([
            'success' => false,
            'credentials_saved' => true,
            'error_category' => GrowwCredentialService::ERROR_INVALID_CREDENTIALS,
        ]);

        // RefreshGrowwTokenJob fails cleanly without leaking secrets
        ScanSetting::set('groww_last_token_update', '2026-12-20 09:05:00');
        dispatch(new RefreshGrowwTokenJob($this->tradingDate));
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'intraday', '--once' => true, '--tries' => 3, '--timeout' => 60])->assertSuccessful();
        $this->assertDatabaseHas('intraday_automation_logs', [
            'trading_date' => $this->tradingDate,
            'job_type' => 'GROWW_TOKEN_REFRESH',
            'status' => 'FAILED',
        ]);

        // 3. Correct credentials -> RefreshGrowwTokenJob reads persisted MariaDB credentials and updates token
        $saveFixed = $this->actingAs($admin)->postJson('/settings/groww/credentials', [
            'groww_api_key' => 'mdb_valid_key_v2',
            'groww_api_secret' => 'JBSWY3DPEHPK3PXP',
            'test_now' => true,
        ]);
        $saveFixed->assertStatus(200)->assertJson(['success' => true, 'status' => 'CONNECTED']);

        ScanSetting::set('groww_last_token_update', '2026-12-20 09:05:00');
        dispatch(new RefreshGrowwTokenJob($this->tradingDate));
        DB::table('jobs')->update(['available_at' => now()->subSecond()->timestamp]);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'intraday', '--once' => true, '--tries' => 3, '--timeout' => 60])->assertSuccessful();

        $this->assertSame('mdb_bearer_tok_v2', Crypt::decryptString((string) ScanSetting::where('key', 'groww_access_token')->value('value')));

        // 4. Verify zero sensitive values leaked into MariaDB logs
        $logText = json_encode(ScannerExecutionLog::all(['message', 'request_payload', 'response_payload', 'processing_summary'])->toArray())
            . ' ' . json_encode(IntradayAutomationLog::all(['error_message', 'payload'])->toArray());
        $this->assertStringNotContainsString('mdb_bad_key_400', $logText);
        $this->assertStringNotContainsString('mdb_valid_key_v1', $logText);
        $this->assertStringNotContainsString('mdb_valid_key_v2', $logText);
        $this->assertStringNotContainsString('JBSWY3DPEHPK3PXP', $logText);
        $this->assertStringNotContainsString('mdb_bearer_tok_v2', $logText);
    }
}
