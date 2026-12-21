<?php

namespace Tests\Feature;

use App\Models\ScanSetting;
use App\Models\User;
use App\Services\MarketData\GrowwMarketDataProvider;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GrowwCredentialsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\ScanSettingSeeder::class);
    }

    public function test_admin_can_save_groww_credentials_via_api(): void
    {
        $admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@example.com',
            'password' => Hash::make('password'),
            'is_admin' => true,
        ]);

        $response = $this->actingAs($admin)->postJson('/settings/groww/credentials', [
            'groww_access_token' => 'sample_bearer_token_123456789',
            'groww_api_key' => 'sample_key_abc',
            'groww_api_secret' => 'sample_secret_xyz',
            'test_now' => false,
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
        ]);

        // Verify encrypted storage in scan_settings
        $tokenSetting = ScanSetting::where('key', 'groww_access_token')->first();
        $this->assertNotNull($tokenSetting);
        $this->assertNotEquals('sample_bearer_token_123456789', $tokenSetting->value);
        $this->assertEquals('sample_bearer_token_123456789', Crypt::decryptString($tokenSetting->value));

        $keySetting = ScanSetting::where('key', 'groww_api_key')->first();
        $this->assertNotNull($keySetting);
        $this->assertEquals('sample_key_abc', Crypt::decryptString($keySetting->value));

        $secretSetting = ScanSetting::where('key', 'groww_api_secret')->first();
        $this->assertNotNull($secretSetting);
        $this->assertEquals('sample_secret_xyz', Crypt::decryptString($secretSetting->value));

        // Provider can retrieve credentials
        $provider = new GrowwMarketDataProvider();
        $this->assertEquals('sample_bearer_token_123456789', $provider->getAccessToken());
        $this->assertEquals('sample_key_abc', $provider->getApiKey());
        $this->assertEquals('sample_secret_xyz', $provider->getApiSecret());
    }

    public function test_admin_can_save_with_api_key_and_secret_only_and_auto_generates_token(): void
    {
        Http::fake([
            'https://api.groww.in/v1/token/api/access' => Http::response([
                'token' => 'generated_bearer_token_abc_123',
                'token_type' => 'Bearer',
            ], 200),
            'https://api.groww.in/v1/live-data/quote*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'last_price' => 2950.50,
                    'day_change' => 25.00,
                    'day_change_perc' => 0.85,
                    'last_trade_time' => time(),
                ],
            ], 200),
        ]);

        $admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@example.com',
            'password' => Hash::make('password'),
            'is_admin' => true,
        ]);

        // Submit ONLY key and secret, no access token
        $response = $this->actingAs($admin)->postJson('/settings/groww/credentials', [
            'groww_api_key' => 'live_api_key_999',
            'groww_api_secret' => 'JBSWY3DPEHPK3PXP', // Base32 test secret
            'test_now' => true,
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'status' => 'CONNECTED',
        ]);

        // Verify that access token was auto-generated, saved, and encrypted
        $provider = new GrowwMarketDataProvider();
        $this->assertEquals('generated_bearer_token_abc_123', $provider->getAccessToken());
        $this->assertEquals('live_api_key_999', $provider->getApiKey());
        $this->assertEquals('JBSWY3DPEHPK3PXP', $provider->getApiSecret());

        $tokenStatus = $provider->checkTokenStatus();
        $this->assertTrue($tokenStatus['valid']);
    }

    public function test_check_token_status_auto_refreshes_expired_token_when_credentials_present(): void
    {
        Http::fake([
            'https://api.groww.in/v1/token/api/access' => Http::response([
                'token' => 'refreshed_daily_token_456',
            ], 200),
        ]);

        // Save key and secret, with an expired token update timestamp
        GrowwMarketDataProvider::saveCredentials('old_expired_token', 'stored_api_key', 'JBSWY3DPEHPK3PXP');
        ScanSetting::set('groww_last_token_update', Carbon::now('Asia/Kolkata')->subDays(2)->toDateTimeString());

        $provider = new GrowwMarketDataProvider();
        $status = $provider->checkTokenStatus();

        $this->assertTrue($status['valid']);
        $this->assertEquals('VALID', $status['status']);
        $this->assertEquals('refreshed_daily_token_456', $provider->getAccessToken());
    }

    public function test_artisan_groww_set_token_with_key_and_secret_only(): void
    {
        Http::fake([
            'https://api.groww.in/v1/token/api/access' => Http::response([
                'token' => 'artisan_generated_token_777',
            ], 200),
        ]);

        $this->artisan('groww:set-token', [
            '--key' => 'artisan_key_8888',
            '--secret' => 'JBSWY3DPEHPK3PXP',
            '--no-test' => true,
        ])->assertSuccessful();

        $provider = new GrowwMarketDataProvider();
        $this->assertEquals('artisan_generated_token_777', $provider->getAccessToken());
        $this->assertEquals('artisan_key_8888', $provider->getApiKey());
        $this->assertEquals('JBSWY3DPEHPK3PXP', $provider->getApiSecret());
    }

    public function test_generate_groww_token_endpoint(): void
    {
        Http::fake([
            'https://api.groww.in/v1/token/api/access' => Http::response([
                'token' => 'endpoint_token_888',
            ], 200),
            'https://api.groww.in/v1/live-data/quote*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'last_price' => 2950.50,
                    'day_change' => 25.00,
                    'day_change_perc' => 0.85,
                    'last_trade_time' => time(),
                ],
            ], 200),
        ]);

        $admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@example.com',
            'password' => Hash::make('password'),
            'is_admin' => true,
        ]);

        GrowwMarketDataProvider::saveCredentials(null, 'test_key', 'JBSWY3DPEHPK3PXP');

        $response = $this->actingAs($admin)->postJson('/settings/groww/generate-token');
        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'token' => 'endpoint_token_888',
        ]);
    }

    public function test_saving_credentials_returns_explicit_failure_when_groww_token_exchange_fails(): void
    {
        // Mock Groww returning the exact nested error array returned during approval requirement
        Http::fake([
            'https://api.groww.in/v1/token/api/access' => Http::response([
                'header' => null,
                'error' => [
                    'errorCode' => '403',
                    'errorMessage' => 'Session approval required before generating token',
                ],
                'response' => null,
            ], 403),
            'https://api.groww.in/v1/live-data/quote*' => Http::response([], 401),
        ]);

        $admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@example.com',
            'password' => Hash::make('password'),
            'is_admin' => true,
        ]);

        $response = $this->actingAs($admin)->postJson('/settings/groww/credentials', [
            'groww_api_key' => 'sample_jwt_key_999',
            'groww_api_secret' => 'BO55XYZ123456789',
            'test_now' => true,
        ]);

        // Credentials ARE persisted, but endpoint NEVER silently returns success=true when token generation fails
        $response->assertStatus(422);
        $response->assertJson([
            'success' => false,
            'credentials_saved' => true,
            'error_category' => \App\Services\MarketData\GrowwCredentialService::ERROR_INVALID_CREDENTIALS,
        ]);

        // Verify credentials WERE saved in scan_settings!
        $this->assertEquals('sample_jwt_key_999', ScanSetting::getEncrypted('groww_api_key'));
        $this->assertEquals('BO55XYZ123456789', ScanSetting::getEncrypted('groww_api_secret'));

        // Verify last error is a clean string, NOT "Array to string conversion"
        $lastError = ScanSetting::get('groww_last_api_error');
        $this->assertStringNotContainsString('Array to string conversion', $lastError);
        $this->assertStringContainsString('Session approval required', $lastError);
    }

    public function test_totp_first_request_format_and_no_approval_fallback_on_failure(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-18 09:05:00', 'Asia/Kolkata'));

        try {
            $mode = 'ok';
            $capturedRequests = [];
            $failurePayloads = [];

            Http::fake(function ($request) use (&$mode, &$capturedRequests, &$failurePayloads) {
                if ($mode === 'fail') {
                    $failurePayloads[] = $request->data();
                    return Http::response(['message' => 'Invalid TOTP or key'], 401);
                }

                $capturedRequests[] = [
                    'url' => $request->url(),
                    'auth' => $request->header('Authorization')[0] ?? null,
                    'data' => $request->data(),
                ];

                return Http::response(['token' => 'fresh_totp_bearer_999'], 200);
            });

            // 1. Valid Base32 secret sends key_type=totp on the FIRST and ONLY request
            GrowwMarketDataProvider::saveCredentials(null, 'totp_api_key_abc', 'JBSWY3DPEHPK3PXP');
            $provider = new GrowwMarketDataProvider();
            $res = $provider->generateAccessTokenFromCredentials();

            $this->assertTrue($res['success']);
            $this->assertCount(1, $capturedRequests);
            $this->assertSame('Bearer totp_api_key_abc', $capturedRequests[0]['auth']);
            $this->assertSame('totp', $capturedRequests[0]['data']['key_type'] ?? null);
            $this->assertMatchesRegularExpression('/^\d{6}$/', (string) ($capturedRequests[0]['data']['totp'] ?? ''));

            // 2. When TOTP fails (401), DO NOT attempt Approval authentication fallback and preserve credentials
            $mode = 'fail';
            $failProvider = new GrowwMarketDataProvider(null);
            $failProvider->setAccessToken('');
            $failRes = $failProvider->generateAccessTokenFromCredentials();

            $this->assertFalse($failRes['success']);
            $this->assertSame('AUTH_REQUIRED', $failRes['status']);
            $this->assertCount(1, $failurePayloads, 'Must never fall back to Approval after a TOTP credential fails.');
            $this->assertSame('totp', $failurePayloads[0]['key_type'] ?? null);
            $this->assertSame('totp_api_key_abc', ScanSetting::getEncrypted('groww_api_key'));
            $this->assertSame('JBSWY3DPEHPK3PXP', ScanSetting::getEncrypted('groww_api_secret'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_approval_authentication_preserved_for_non_totp_credentials(): void
    {
        $captured = [];
        Http::fake(function ($request) use (&$captured) {
            $captured[] = $request->data();
            return Http::response(['token' => 'approval_flow_token_111'], 200);
        });

        GrowwMarketDataProvider::saveCredentials(null, 'approval_api_key', 'explicit_approval_secret_xyz');
        $res = (new GrowwMarketDataProvider())->generateAccessTokenFromCredentials();

        $this->assertTrue($res['success']);
        $this->assertCount(1, $captured);
        $this->assertSame('approval', $captured[0]['key_type'] ?? null);
        $this->assertArrayHasKey('checksum', $captured[0]);
        $this->assertArrayHasKey('timestamp', $captured[0]);
        $this->assertSame('approval_flow_token_111', ScanSetting::getEncrypted('groww_access_token'));
    }

    public function test_concurrent_token_refresh_lock_recheck_and_timeout_fail_closed(): void
    {
        config(['cache.default' => 'database']);
        $nowIst = Carbon::parse('2026-12-18 09:05:00', 'Asia/Kolkata');
        Carbon::setTestNow($nowIst);

        try {
            GrowwMarketDataProvider::saveCredentials('old_expired_token', 'stored_key_123', 'JBSWY3DPEHPK3PXP');
            ScanSetting::set('groww_last_token_update', '2026-12-17 09:00:00');

            // 1. Peer holds groww_token_refresh_lock, finishes renewal mid-wait, and releases lock:
            // Second worker acquires lock, rechecks DB, adopts new token with ZERO HTTP calls.
            $peerLock = \Illuminate\Support\Facades\Cache::store('database')->lock('groww_token_refresh_lock', 30);
            $this->assertTrue($peerLock->get());

            Http::fake();
            $clock = 1766028900.0;
            $providerA = new class($clock, $peerLock, $nowIst) extends GrowwMarketDataProvider {
                private float $clk;
                private mixed $peerLock;
                private Carbon $nowIst;
                private int $sleeps = 0;

                public function __construct(float &$clk, mixed $peerLock, Carbon $nowIst)
                {
                    $this->clk = &$clk;
                    $this->peerLock = $peerLock;
                    $this->nowIst = $nowIst;
                    parent::__construct();
                }

                protected function currentClockTimestamp(): float
                {
                    return $this->clk;
                }

                protected function sleepSeconds(float $seconds, ?callable $heartbeat = null): void
                {
                    $this->sleeps++;
                    $this->clk += $seconds;
                    if ($this->sleeps === 2) {
                        GrowwMarketDataProvider::saveCredentials('peer_fresh_token_abc', 'stored_key_123', 'JBSWY3DPEHPK3PXP');
                        ScanSetting::set('groww_last_token_update', $this->nowIst->toDateTimeString());
                        $this->peerLock->release();
                    }
                }
            };

            $status = $providerA->checkTokenStatus();
            $this->assertTrue($status['valid']);
            $this->assertSame('VALID', $status['status']);
            $this->assertSame('peer_fresh_token_abc', $providerA->getAccessToken());
            Http::assertNothingSent();

            // 2. Lock timeout while token remains expired MUST fail closed (never mark expired token valid)
            GrowwMarketDataProvider::saveCredentials('still_expired_token', 'stored_key_123', 'JBSWY3DPEHPK3PXP');
            ScanSetting::set('groww_last_token_update', '2026-12-17 09:00:00');
            $stuckLock = \Illuminate\Support\Facades\Cache::store('database')->lock('groww_token_refresh_lock', 30);
            $this->assertTrue($stuckLock->get());

            $clock2 = 1766028900.0;
            $providerB = new class($clock2) extends GrowwMarketDataProvider {
                private float $clk;

                public function __construct(float &$clk)
                {
                    $this->clk = &$clk;
                    parent::__construct();
                }

                protected function currentClockTimestamp(): float
                {
                    return $this->clk;
                }

                protected function sleepSeconds(float $seconds, ?callable $heartbeat = null): void
                {
                    $this->clk += 20.0; // Exceed 15s wait deadline immediately
                }
            };

            $timeoutStatus = $providerB->checkTokenStatus();
            $this->assertFalse($timeoutStatus['valid']);
            $this->assertSame('AUTH_REQUIRED', $timeoutStatus['status']);
            $this->assertTrue($timeoutStatus['retryable'] ?? false);
            Http::assertNothingSent();
            $stuckLock->release();
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_refresh_groww_token_job_lifecycle_retries_and_safe_scan_blocking(): void
    {
        config(['queue.default' => 'database', 'cache.default' => 'database']);
        $nowIst = Carbon::parse('2026-12-18 09:05:00', 'Asia/Kolkata');
        Carbon::setTestNow($nowIst);
        \Database\Seeders\ScanSettingSeeder::class;
        $this->seed(\Database\Seeders\ScanSettingSeeder::class);

        try {
            $totpUsed = null;
            $mode = 'transient_503_then_200';
            $attempt = 0;

            Http::fake(function ($request) use (&$mode, &$attempt, &$totpUsed) {
                $attempt++;
                $totpUsed = (string) ($request->data()['totp'] ?? '');

                if ($mode === 'transient_503_then_200' && $attempt === 1) {
                    return Http::response(['message' => 'Service temporarily unavailable'], 503);
                }

                if ($mode === 'auth_rejected') {
                    return Http::response(['message' => "Invalid TOTP {$totpUsed} for secret"], 401);
                }

                return Http::response(['token' => 'job_refreshed_token_555'], 200);
            });

            GrowwMarketDataProvider::saveCredentials('expired_token_old', 'my_key_secret_99', 'JBSWY3DPEHPK3PXP');
            ScanSetting::set('groww_last_token_update', '2026-12-17 09:05:00');

            // 1. Transient 503 retries cleanly on intraday queue and succeeds on attempt 2
            dispatch(new \App\Jobs\Intraday\RefreshGrowwTokenJob('2026-12-18'));
            $queuedRow = \Illuminate\Support\Facades\DB::table('jobs')->first();
            $this->assertNotNull($queuedRow);
            $this->assertSame('intraday', $queuedRow->queue);

            \Illuminate\Support\Facades\DB::table('jobs')->update(['available_at' => Carbon::now()->subSecond()->timestamp]);
            app('queue.worker')->runNextJob('database', 'intraday', new \Illuminate\Queue\WorkerOptions(maxTries: 3, timeout: 60));
            $this->assertSame(1, \Illuminate\Support\Facades\DB::table('jobs')->count(), 'Transient 503 must schedule retry.');

            \Illuminate\Support\Facades\DB::table('jobs')->update(['available_at' => Carbon::now()->subSecond()->timestamp]);
            app('queue.worker')->runNextJob('database', 'intraday', new \Illuminate\Queue\WorkerOptions(maxTries: 3, timeout: 60));
            $this->assertSame(0, \Illuminate\Support\Facades\DB::table('jobs')->count());
            $this->assertSame(0, \Illuminate\Support\Facades\DB::table('failed_jobs')->count());
            $this->assertSame('job_refreshed_token_555', ScanSetting::getEncrypted('groww_access_token'));

            // 2. Already-valid post-06:00 IST token performs ZERO HTTP calls (no-op)
            $callsBeforeNoop = $attempt;
            (new \App\Jobs\Intraday\RefreshGrowwTokenJob('2026-12-18'))->handle(
                new GrowwMarketDataProvider(),
                app(\App\Services\StockScanner\ScannerLogger::class)
            );
            $this->assertSame($callsBeforeNoop, $attempt);

            // 3. Permanent auth rejection preserves credentials, redacts secrets/TOTP, marks AUTH_REQUIRED, and blocks scans safely
            $mode = 'auth_rejected';
            GrowwMarketDataProvider::saveCredentials('expired_token_old', 'my_key_secret_99', 'JBSWY3DPEHPK3PXP');
            ScanSetting::set('groww_last_token_update', '2026-12-17 09:05:00');

            (new \App\Jobs\Intraday\RefreshGrowwTokenJob('2026-12-18'))->handle(
                new GrowwMarketDataProvider(),
                app(\App\Services\StockScanner\ScannerLogger::class)
            );

            $this->assertSame('AUTH_REQUIRED', ScanSetting::get('groww_last_connection_status'));
            $this->assertSame('my_key_secret_99', ScanSetting::getEncrypted('groww_api_key'));
            $this->assertSame('JBSWY3DPEHPK3PXP', ScanSetting::getEncrypted('groww_api_secret'));
            $this->assertStringNotContainsString($totpUsed, (string) ScanSetting::get('groww_last_api_error'));

            // Downstream StockScanOrchestrator safely blocks with INVALID direction when renewal fails
            $scan = app(\App\Services\StockScanner\StockScanOrchestrator::class)->execute('cron');
            $this->assertSame('blocked', $scan->scan_status);
            $this->assertSame('INVALID', $scan->market_direction);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_save_api_rejects_missing_api_key_or_secret_with_missing_credentials_category(): void
    {
        $admin = User::create([
            'name' => 'Admin User',
            'email' => 'admin@example.com',
            'password' => Hash::make('password'),
            'is_admin' => true,
        ]);

        // 1. Missing API key (secret only)
        $resNoKey = $this->actingAs($admin)->postJson('/settings/groww/credentials', [
            'groww_api_key' => '   ',
            'groww_api_secret' => 'JBSWY3DPEHPK3PXP',
        ]);
        $resNoKey->assertStatus(422)->assertJson([
            'success' => false,
            'credentials_saved' => true,
            'error_category' => \App\Services\MarketData\GrowwCredentialService::ERROR_MISSING_CREDENTIALS,
        ]);

        // 2. Missing API secret (key only on clean DB)
        ScanSetting::where('key', 'groww_api_secret')->delete();
        $resNoSecret = $this->actingAs($admin)->postJson('/settings/groww/credentials', [
            'groww_api_key' => 'fresh_only_key_123',
            'groww_api_secret' => '',
        ]);
        $resNoSecret->assertStatus(422)->assertJson([
            'success' => false,
            'credentials_saved' => true,
            'error_category' => \App\Services\MarketData\GrowwCredentialService::ERROR_MISSING_CREDENTIALS,
        ]);
    }

    public function test_credentials_saved_then_read_by_refresh_job_after_earlier_http_400_and_stale_cache(): void
    {
        config(['queue.default' => 'database', 'cache.default' => 'database']);
        config([
            'services.groww.api_key' => 'stale_cached_env_key',
            'services.groww.api_secret' => 'stale_cached_env_secret',
            'services.groww.access_token' => 'stale_cached_env_token',
        ]);

        $nowIst = Carbon::parse('2026-12-21 09:05:00', 'Asia/Kolkata');
        Carbon::setTestNow($nowIst);

        try {
            $admin = User::create([
                'name' => 'Admin User',
                'email' => 'admin@example.com',
                'password' => Hash::make('password'),
                'is_admin' => true,
            ]);

            $seenAuthHeaders = [];
            Http::fake(function ($request) use (&$seenAuthHeaders) {
                $url = $request->url();
                if (str_contains($url, '/v1/token/api/access')) {
                    $auth = $request->header('Authorization')[0] ?? '';
                    $seenAuthHeaders[] = $auth;

                    if ($auth === 'Bearer bad_old_key_400') {
                        return Http::response(['message' => 'Invalid credentials'], 400);
                    }
                    if ($auth === 'Bearer updated_valid_key_200') {
                        return Http::response(['token' => 'new_valid_bearer_999'], 200);
                    }

                    return Http::response(['message' => 'Unexpected stale env credential used!'], 400);
                }

                return Http::response([
                    'status' => 'SUCCESS',
                    'payload' => [
                        'last_price' => 2500.0,
                        'day_change' => 20.0,
                        'day_change_perc' => 0.81,
                        'last_trade_time' => Carbon::now('Asia/Kolkata')->timestamp,
                    ],
                ], 200);
            });

            // 1. Seed bad/expired credentials + stale cached marker; first 09:05 job fails with HTTP 400 Invalid credentials
            GrowwMarketDataProvider::saveCredentials('expired_tok', '  bad_old_key_400  ', 'JBSWY3DPEHPK3PXP');
            ScanSetting::set('groww_last_token_update', '2026-12-18 09:05:00');
            \Illuminate\Support\Facades\Cache::put(\App\Services\MarketData\GrowwCredentialService::CACHE_KEY_CREDENTIALS_STATE, ['api_key' => 'stale_cache'], 600);

            dispatch(new \App\Jobs\Intraday\RefreshGrowwTokenJob('2026-12-21'));
            $rawPayload = (string) \Illuminate\Support\Facades\DB::table('jobs')->value('payload');
            // Queued job payload MUST NOT embed any credentials or tokens
            $this->assertStringNotContainsString('bad_old_key_400', $rawPayload);
            $this->assertStringNotContainsString('JBSWY3DPEHPK3PXP', $rawPayload);
            $this->assertStringNotContainsString('expired_tok', $rawPayload);

            \Illuminate\Support\Facades\DB::table('jobs')->update(['available_at' => Carbon::now()->subSecond()->timestamp]);
            $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'intraday', '--once' => true, '--tries' => 3, '--timeout' => 60])->assertSuccessful();

            $failedLog = \App\Models\IntradayAutomationLog::where('job_type', 'GROWW_TOKEN_REFRESH')->latest('id')->firstOrFail();
            $this->assertSame('FAILED', $failedLog->status);
            $this->assertSame(\App\Services\MarketData\GrowwCredentialService::ERROR_INVALID_CREDENTIALS, $failedLog->payload['error_category'] ?? null);
            $this->assertSame(0, \Illuminate\Support\Facades\DB::table('jobs')->count(), 'HTTP 400 Invalid credentials must not retry indefinitely.');

            // 2. User opens Settings and saves valid new API Key + Secret -> cache invalidated, token generated, probe CONNECTED
            $saveRes = $this->actingAs($admin)->postJson('/settings/groww/credentials', [
                'groww_api_key' => "  updated_valid_key_200\n",
                'groww_api_secret' => ' JBSWY3DPEHPK3PXP ',
                'test_now' => true,
            ]);
            $saveRes->assertStatus(200)->assertJson([
                'success' => true,
                'credentials_saved' => true,
                'status' => 'CONNECTED',
            ]);
            $this->assertNull(\Illuminate\Support\Facades\Cache::get(\App\Services\MarketData\GrowwCredentialService::CACHE_KEY_CREDENTIALS_STATE));

            // 3. Subsequent scheduled job reads persisted credentials immediately without using stale config or cached token
            ScanSetting::set('groww_last_token_update', '2026-12-20 09:05:00');
            $longLivedProvider = new GrowwMarketDataProvider();
            $longLivedProvider->setAccessToken(''); // Simulate stale/cleared in-memory token before refreshCredentialsFromStore()

            (new \App\Jobs\Intraday\RefreshGrowwTokenJob('2026-12-21'))->handle(
                $longLivedProvider,
                app(\App\Services\StockScanner\ScannerLogger::class)
            );

            $this->assertSame('new_valid_bearer_999', ScanSetting::getEncrypted('groww_access_token'));
            $this->assertNotContains('Bearer stale_cached_env_key', $seenAuthHeaders);

            // 4. Logs record credential availability/source cleanly and never leak actual key, secret, or bearer token
            $allLogsText = json_encode(\App\Models\ScannerExecutionLog::all(['message', 'request_payload', 'response_payload', 'processing_summary'])->toArray());
            $this->assertStringContainsString('Evaluated Groww credential availability', $allLogsText);
            $this->assertStringContainsString('key=present(db), secret=present(db)', $allLogsText);
            $this->assertStringNotContainsString('updated_valid_key_200', $allLogsText);
            $this->assertStringNotContainsString('JBSWY3DPEHPK3PXP', $allLogsText);
            $this->assertStringNotContainsString('new_valid_bearer_999', $allLogsText);

            // 5. Corrupted/undecryptable DB ciphertext must NOT silently fall back to config('services.groww.*')
            ScanSetting::where('key', 'groww_api_key')->update(['value' => 'not_valid_laravel_ciphertext']);
            $corruptedCreds = app(\App\Services\MarketData\GrowwCredentialService::class)->resolveCredentials();
            $this->assertTrue($corruptedCreds['db_decryption_error']);
            $this->assertNull($corruptedCreds['api_key']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_generate_groww_token_endpoint_saves_and_uses_submitted_credentials_when_provided(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-21 09:09:00', 'Asia/Kolkata'));

        try {
            $admin = User::create([
                'name' => 'Admin User',
                'email' => 'admin@example.com',
                'password' => Hash::make('password'),
                'is_admin' => true,
            ]);

            // Old stale DB credentials already saved
            GrowwMarketDataProvider::saveCredentials('old_token', 'stale_old_key', 'OLDSECRETOLDSECRET');

            $seenAuthHeaders = [];
            Http::fake(function ($request) use (&$seenAuthHeaders) {
                $url = $request->url();
                if (str_contains($url, '/v1/token/api/access')) {
                    $seenAuthHeaders[] = $request->header('Authorization')[0] ?? '';
                    if (($request->header('Authorization')[0] ?? '') !== 'Bearer fresh_ui_key_300') {
                        return Http::response(['message' => 'Invalid credentials'], 400);
                    }

                    return Http::response(['token' => 'fresh_ui_bearer_300'], 200);
                }

                return Http::response([
                    'status' => 'SUCCESS',
                    'payload' => [
                        'last_price' => 2955.0,
                        'day_change' => 15.0,
                        'day_change_perc' => 0.51,
                        'last_trade_time' => time(),
                    ],
                ], 200);
            });

            $response = $this->actingAs($admin)->postJson('/settings/groww/generate-token', [
                'groww_api_key' => "  fresh_ui_key_300 \n",
                'groww_api_secret' => ' JBSWY3DPEHPK3PXP ',
            ]);

            $response->assertStatus(200)->assertJson([
                'success' => true,
                'status' => 'CONNECTED',
                'token' => 'fresh_ui_bearer_300',
            ]);

            $this->assertSame('fresh_ui_key_300', ScanSetting::getEncrypted('groww_api_key'));
            $this->assertSame('JBSWY3DPEHPK3PXP', ScanSetting::getEncrypted('groww_api_secret'));
            $this->assertSame('fresh_ui_bearer_300', ScanSetting::getEncrypted('groww_access_token'));
            $this->assertSame(['Bearer fresh_ui_key_300'], $seenAuthHeaders);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_check_token_status_auto_renews_revoked_token_on_same_day_when_keys_exist(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-21 09:16:00', 'Asia/Kolkata'));

        try {
            // Same-day token timestamp (> 06:00 IST), previously marked AUTH_REQUIRED after 401
            GrowwMarketDataProvider::saveCredentials('revoked_same_day_token', 'valid_totp_key', 'JBSWY3DPEHPK3PXP');
            ScanSetting::set('groww_last_token_update', '2026-12-21 09:05:00');

            $quoteCall = 0;
            Http::fake(function ($request) use (&$quoteCall) {
                $url = $request->url();
                if (str_contains($url, '/v1/token/api/access')) {
                    return Http::response(['token' => 'renewed_after_401_token'], 200);
                }

                $quoteCall++;
                if ($quoteCall === 1) {
                    return Http::response(['status' => 'FAILURE', 'message' => 'Token expired or revoked'], 401);
                }

                return Http::response([
                    'status' => 'SUCCESS',
                    'payload' => ['last_price' => 2960.0, 'day_change' => 20.0, 'day_change_perc' => 0.68],
                ], 200);
            });

            $provider = new GrowwMarketDataProvider();

            // 1. Live quote gets 401 -> marks groww_last_connection_status = AUTH_REQUIRED
            $firstQuote = $provider->getQuote('RELIANCE');
            $this->assertFalse($firstQuote['success']);
            $this->assertSame('AUTH_REQUIRED', $firstQuote['status']);
            $this->assertSame('AUTH_REQUIRED', ScanSetting::get('groww_last_connection_status'));

            // 2. Next checkTokenStatus() sees AUTH_REQUIRED + stored keys and renews via TOTP lock
            $status = $provider->checkTokenStatus();
            $this->assertTrue($status['valid']);
            $this->assertSame('VALID', $status['status']);
            $this->assertSame('renewed_after_401_token', ScanSetting::getEncrypted('groww_access_token'));
            $this->assertSame('CONNECTED', ScanSetting::get('groww_last_connection_status'));

            // 3. Subsequent quote succeeds with renewed token
            $secondQuote = $provider->getQuote('RELIANCE');
            $this->assertTrue($secondQuote['success']);
        } finally {
            Carbon::setTestNow();
        }
    }
}
