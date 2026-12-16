<?php

namespace Tests\Feature;

use App\Models\MarketDataLog;
use App\Models\ScanSetting;
use App\Models\ScannerExecutionLog;
use App\Services\Intraday\RecoveryLockException;
use App\Services\MarketData\GrowwMarketDataProvider;
use App\Services\MarketData\GrowwRateLimiter;
use Carbon\Carbon;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GrowwRateLimitingAndRetryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\ScanSettingSeeder::class);
        config(['cache.default' => 'database']);

        ScanSetting::setEncrypted('groww_access_token', 'secret_bearer_token_do_not_log', 'market_data');
        ScanSetting::set('groww_last_token_update', Carbon::now('Asia/Kolkata')->toDateTimeString(), 'market_data');
        ScanSetting::set('api_request_timeout_seconds', 10);
        ScanSetting::set('api_retry_count', 2);

        (new GrowwRateLimiter(10, 300, 'database'))->reset();
    }

    /**
     * Create a virtual-clock GrowwRateLimiter so long waits execute deterministically without wall-clock sleeps.
     */
    protected function makeVirtualRateLimiter(float &$virtualClock, array &$sleepSlices, int $maxSec = 10, int $maxMin = 300): GrowwRateLimiter
    {
        return new class($virtualClock, $sleepSlices, $maxSec, $maxMin) extends GrowwRateLimiter {
            private float $clockRef;
            private array $slicesRef;

            public function __construct(float &$clock, array &$slices, int $maxSec, int $maxMin)
            {
                parent::__construct($maxSec, $maxMin, 'database');
                $this->clockRef = &$clock;
                $this->slicesRef = &$slices;
            }

            protected function currentMicroTime(): float
            {
                return $this->clockRef;
            }

            protected function sleepMicros(int $micros): void
            {
                $this->slicesRef[] = $micros;
                $this->clockRef += $micros / 1_000_000.0;
            }
        };
    }

    /**
     * Create a virtual-clock GrowwMarketDataProvider paired with a controllable limiter and zero/bounded jitter.
     */
    protected function makeVirtualProvider(
        float &$virtualClock,
        array &$sleepSlices,
        ?GrowwRateLimiter $limiter = null,
        float $fixedJitter = 0.25
    ): GrowwMarketDataProvider {
        $limiter ??= $this->makeVirtualRateLimiter($virtualClock, $sleepSlices);

        return new class($virtualClock, $sleepSlices, $fixedJitter, $limiter) extends GrowwMarketDataProvider {
            private float $clockRef;
            private array $slicesRef;
            private float $fixedJitter;

            public function __construct(float &$clock, array &$slices, float $fixedJitter, GrowwRateLimiter $limiter)
            {
                $this->clockRef = &$clock;
                $this->slicesRef = &$slices;
                $this->fixedJitter = $fixedJitter;
                parent::__construct('secret_bearer_token_do_not_log', $limiter);
            }

            protected function currentClockTimestamp(): float
            {
                return $this->clockRef;
            }

            protected function randomJitterSeconds(float $maxJitterSeconds): float
            {
                return min($maxJitterSeconds, $this->fixedJitter);
            }

            protected function sleepMicros(int $micros): void
            {
                $this->slicesRef[] = $micros;
                $this->clockRef += $micros / 1_000_000.0;
            }
        };
    }

    public function test_every_retry_reserves_a_fresh_rate_limit_slot(): void
    {
        $clock = 1765857600.0;
        $slices = [];
        $spyLimiter = new class($clock, $slices) extends GrowwRateLimiter {
            public int $slotReservations = 0;
            private float $clockRef;
            private array $slicesRef;

            public function __construct(float &$clock, array &$slices)
            {
                parent::__construct(10, 300, 'database');
                $this->clockRef = &$clock;
                $this->slicesRef = &$slices;
            }

            public function tryAcquireSlot(?float $nowOverride = null): array
            {
                $res = parent::tryAcquireSlot($nowOverride);
                if ($res['allowed']) {
                    $this->slotReservations++;
                }
                return $res;
            }

            protected function currentMicroTime(): float
            {
                return $this->clockRef;
            }

            protected function sleepMicros(int $micros): void
            {
                $this->slicesRef[] = $micros;
                $this->clockRef += $micros / 1_000_000.0;
            }
        };

        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::sequence()
                ->push(['status' => 'ERROR'], 503)
                ->push(['status' => 'ERROR'], 429, ['Retry-After' => '2'])
                ->push(['status' => 'SUCCESS', 'payload' => ['candles' => [['2026-12-16 09:15:00', 100, 102, 99, 101, 5000]]]], 200),
        ]);

        $provider = $this->makeVirtualProvider($clock, $slices, $spyLimiter);
        $res = $provider->getHistoricalCandles('NSE-RELIANCE', '2026-12-16 09:15:00', '2026-12-16 09:20:00');

        $this->assertTrue($res['success']);
        $this->assertCount(1, $res['candles']);
        $this->assertSame(3, $spyLimiter->slotReservations);
    }

    public function test_http_429_with_numeric_retry_after_sets_shared_cooldown_and_retries(): void
    {
        $clock = 1765857600.0;
        $slices = [];
        $limiter = $this->makeVirtualRateLimiter($clock, $slices);

        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::sequence()
                ->push(['status' => 'RATE_LIMIT'], 429, ['Retry-After' => '3'])
                ->push(['status' => 'SUCCESS', 'payload' => ['candles' => [['2026-12-16 09:15:00', 100, 101, 99, 100.5, 1200]]]], 200),
        ]);

        $provider = $this->makeVirtualProvider($clock, $slices, $limiter);
        $res = $provider->getHistoricalCandles('NSE-SBIN', '2026-12-16 09:15:00', '2026-12-16 09:20:00');

        $this->assertTrue($res['success']);
        $this->assertGreaterThanOrEqual(3_000_000, array_sum($slices));

        $log = MarketDataLog::latest('id')->first();
        $this->assertNotNull($log);
        $this->assertTrue($log->is_success);
        $this->assertSame(2, $log->metadata['attempt_number']);
        $this->assertSame(200, $log->metadata['http_status']);
        $this->assertTrue($log->metadata['retry_after_used']);
        $this->assertTrue($log->metadata['shared_cooldown_active']);
        $this->assertGreaterThanOrEqual(3000, $log->metadata['retry_delay_ms']);
    }

    public function test_http_429_with_http_date_retry_after_sets_shared_cooldown_and_handles_past_date(): void
    {
        $base = Carbon::parse('2026-12-16 09:20:00', 'UTC');
        Carbon::setTestNow($base);
        $clock = (float) $base->getTimestamp();
        $slices = [];
        $limiter = $this->makeVirtualRateLimiter($clock, $slices);
        $provider = $this->makeVirtualProvider($clock, $slices, $limiter, 0.4);

        // Future HTTP-date (+4s within retry budget) -> exact parsed delta
        $future4Header = $base->copy()->addSeconds(4)->toRfc7231String();
        $this->assertSame(4.0, $provider->parseRetryAfterSeconds($future4Header, $clock));

        // Future HTTP-date (+30s) -> preserved verbatim (never truncated to 12s)
        $future30AtT0 = $base->copy()->addSeconds(30)->toRfc7231String();
        $this->assertSame(30.0, $provider->parseRetryAfterSeconds($future30AtT0, $clock));

        // Past HTTP-date -> rejected (null) so bounded fallback applies
        $pastHeader = $base->copy()->subSeconds(10)->toRfc7231String();
        $this->assertNull($provider->parseRetryAfterSeconds($pastHeader, $clock));

        // Excessively large HTTP-date (+600s) -> bounded to MAX_SHARED_COOLDOWN_SECONDS (300s), never 12s
        $hugeHeader = $base->copy()->addSeconds(600)->toRfc7231String();
        $this->assertSame(GrowwMarketDataProvider::MAX_SHARED_COOLDOWN_SECONDS, $provider->parseRetryAfterSeconds($hugeHeader, $clock));

        // Within retry budget (+4s): waits 4s, retries, and succeeds
        Http::fake([
            'api.groww.in/v1/live-data/quote*' => Http::sequence()
                ->push(['status' => 'RATE_LIMIT'], 429, ['Retry-After' => $future4Header])
                ->push(['status' => 'SUCCESS', 'payload' => ['last_price' => 500.0, 'day_change' => 2.5, 'day_change_perc' => 0.5]], 200),
            'api.groww.in/v1/historical/candles*' => function () use (&$clock) {
                $target = Carbon::createFromTimestamp((int) round($clock), 'UTC')->addSeconds(30)->toRfc7231String();
                return Http::response(['status' => 'RATE_LIMIT'], 429, ['Retry-After' => $target]);
            },
        ]);

        $res = $provider->getQuote('SBIN');

        $this->assertTrue($res['success']);
        $this->assertGreaterThanOrEqual(4_000_000, array_sum($slices));
        $log = MarketDataLog::latest('id')->first();
        $this->assertTrue($log->metadata['retry_after_used']);
        $this->assertTrue($log->metadata['shared_cooldown_active']);

        // Future HTTP-date (+30s from current clock) exceeds 12s retry budget -> registers full 30s cooldown and returns RATE_LIMITED immediately
        $slicesBefore30 = array_sum($slices);
        $clockAt30 = $clock;
        $candleRes = $provider->getHistoricalCandles('NSE-SBIN', '2026-12-16 09:15:00', '2026-12-16 09:20:00');

        $this->assertFalse($candleRes['success']);
        $this->assertSame('RATE_LIMITED', $candleRes['status']);
        $this->assertSame(429, $candleRes['status_code']);
        $this->assertSame($slicesBefore30, array_sum($slices)); // No sleep after returning RATE_LIMITED
        $this->assertEqualsWithDelta(30.0, $limiter->getCooldownRemainingSeconds($clockAt30), 0.5);

        Carbon::setTestNow();
    }

    public function test_http_429_long_retry_after_30_60_and_excessive_preserve_full_cooldown_without_premature_retry(): void
    {
        $clock = 1765857600.0;
        $slices = [];
        $limiter = $this->makeVirtualRateLimiter($clock, $slices);
        $provider = $this->makeVirtualProvider($clock, $slices, $limiter);

        $attemptCalls = 0;
        $mode = 'retry_after_5';
        Http::fake(function ($request) use (&$attemptCalls, &$mode) {
            $attemptCalls++;
            if ($mode === 'retry_after_5') {
                if ($attemptCalls === 1) {
                    return Http::response(['status' => 'RATE_LIMIT'], 429, ['Retry-After' => '5']);
                }
                return Http::response(['status' => 'SUCCESS', 'payload' => ['candles' => [['2026-12-16 09:15:00', 100, 102, 99, 101, 500]]]], 200);
            }
            if ($mode === 'retry_after_30') {
                return Http::response(['status' => 'RATE_LIMIT'], 429, ['Retry-After' => '30']);
            }
            if ($mode === 'retry_after_60') {
                return Http::response(['status' => 'RATE_LIMIT'], 429, ['Retry-After' => '60']);
            }
            if ($mode === 'retry_after_excessive') {
                return Http::response(['status' => 'RATE_LIMIT'], 429, ['Retry-After' => '86400']);
            }
            return Http::response(['status' => 'SUCCESS', 'payload' => ['last_price' => 100.0, 'day_change' => 1.0, 'day_change_perc' => 1.0]], 200);
        });

        // 1. Retry-After: 5 <= 12s budget -> waits 5s, retries once, succeeds
        $res5 = $provider->getHistoricalCandles('NSE-RELIANCE', '2026-12-16 09:15:00', '2026-12-16 09:20:00');
        $this->assertTrue($res5['success']);
        $this->assertSame(2, $attemptCalls);

        // 2. Retry-After: 30 -> MUST NOT truncate to 12s, MUST NOT retry at 12s, MUST return RATE_LIMITED
        $limiter->reset();
        $attemptCalls = 0;
        $mode = 'retry_after_30';
        $slicesBefore30 = array_sum($slices);
        $res30 = $provider->getHistoricalCandles('NSE-SBIN', '2026-12-16 09:15:00', '2026-12-16 09:20:00');

        $this->assertFalse($res30['success']);
        $this->assertSame('RATE_LIMITED', $res30['status']);
        $this->assertSame(429, $res30['status_code']);
        $this->assertSame(1, $attemptCalls); // Only 1 HTTP attempt; no early retry
        $this->assertSame($slicesBefore30, array_sum($slices));
        $this->assertEqualsWithDelta(30.0, $limiter->getCooldownRemainingSeconds($clock), 0.1);

        $log30 = MarketDataLog::latest('id')->first();
        $this->assertTrue($log30->metadata['retry_after_used']);
        $this->assertEqualsWithDelta(30.0, $log30->metadata['retry_after_seconds'], 0.01);
        $this->assertTrue($log30->metadata['retry_budget_exceeded']);
        $this->assertSame(30000, $log30->metadata['cooldown_registered_ms']);

        // 3. Another worker calling getQuote() during active 30s cooldown MUST wait the full 30s (NOT 12s)
        $slicesB = [];
        $limiterB = $this->makeVirtualRateLimiter($clock, $slicesB);
        $workerB = $this->makeVirtualProvider($clock, $slicesB, $limiterB);
        $mode = 'ok';
        $tBeforeWait = $clock;
        $quoteB = $workerB->getQuote('RELIANCE');
        $this->assertTrue($quoteB['success']);
        $this->assertGreaterThanOrEqual(30.0, $clock - $tBeforeWait);

        // 4. Retry-After: 60 -> full 60s cooldown stored, returns RATE_LIMITED immediately, second worker respects full 60s
        $limiter->reset();
        $attemptCalls = 0;
        $mode = 'retry_after_60';
        $res60 = $provider->getHistoricalCandles('NSE-TCS', '2026-12-16 09:15:00', '2026-12-16 09:20:00');
        $this->assertFalse($res60['success']);
        $this->assertSame('RATE_LIMITED', $res60['status']);
        $this->assertSame(1, $attemptCalls);
        $this->assertEqualsWithDelta(60.0, $limiter->getCooldownRemainingSeconds($clock), 0.1);

        // 5. Shorter later cooldown cannot reduce active 60s cooldown
        $limiterB->registerCooldown(5.0, $clock + 1.0);
        $this->assertGreaterThan(58.0, $limiter->getCooldownRemainingSeconds($clock + 1.0));

        // 6. Excessively large Retry-After (86400s) -> capped safely to MAX_SHARED_COOLDOWN_SECONDS (300s), returns RATE_LIMITED, and subsequent worker refuses to sleep past 61s budget
        $limiter->reset();
        $attemptCalls = 0;
        $mode = 'retry_after_excessive';
        $resExcessive = $provider->getQuote('INFY');
        $this->assertFalse($resExcessive['success']);
        $this->assertSame('RATE_LIMITED', $resExcessive['status']);
        $this->assertSame(1, $attemptCalls);
        $this->assertEqualsWithDelta(300.0, $limiter->getCooldownRemainingSeconds($clock), 0.1);

        $logExcess = MarketDataLog::latest('id')->first();
        $this->assertTrue($logExcess->metadata['retry_after_capped']);

        $attemptCalls = 0;
        $mode = 'ok';
        $slicesBeforeB = array_sum($slicesB);
        $blockedWorkerB = $workerB->getQuote('RELIANCE');
        $this->assertFalse($blockedWorkerB['success']);
        $this->assertSame('RATE_LIMITED', $blockedWorkerB['status']);
        $this->assertSame(429, $blockedWorkerB['status_code']);
        $this->assertSame(0, $attemptCalls); // Never sent HTTP during active 300s cooldown
        $this->assertSame($slicesBeforeB, array_sum($slicesB)); // Never slept past 61s budget
    }

    public function test_bulk_ltp_short_circuits_immediately_on_auth_required(): void
    {
        $clock = 1765857600.0;
        $slices = [];
        $provider = $this->makeVirtualProvider($clock, $slices);

        $symbols = [];
        for ($i = 1; $i <= 120; $i++) {
            $symbols[] = "SYM{$i}"; // 3 batches
        }

        Http::fake([
            'api.groww.in/v1/live-data/ltp*' => Http::response(['status' => 'UNAUTHORIZED'], 401),
        ]);

        $res = $provider->getBulkLtp($symbols);

        $this->assertFalse($res['success']);
        $this->assertSame('AUTH_REQUIRED', $res['status']);
        $this->assertSame(1, $res['failed_batches']);
        $this->assertSame(3, $res['total_batches']);
        Http::assertSentCount(1); // Stopped after batch 1 instead of wasting batches 2 & 3
    }

    public function test_http_429_without_valid_header_uses_bounded_fallback_and_registers_cooldown(): void
    {
        $clock = 1765857600.0;
        $slices = [];
        $limiter = $this->makeVirtualRateLimiter($clock, $slices);
        $provider = $this->makeVirtualProvider($clock, $slices, $limiter, 0.3);

        $this->assertNull($provider->parseRetryAfterSeconds(null));
        $this->assertNull($provider->parseRetryAfterSeconds(''));
        $this->assertNull($provider->parseRetryAfterSeconds('-3'));
        $this->assertNull($provider->parseRetryAfterSeconds('0'));
        $this->assertNull($provider->parseRetryAfterSeconds('not-a-valid-date'));

        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::sequence()
                ->push(['status' => 'RATE_LIMIT'], 429, ['Retry-After' => 'invalid-header'])
                ->push(['status' => 'RATE_LIMIT'], 429) // missing header on attempt 2
                ->push(['status' => 'SUCCESS', 'payload' => ['candles' => [['2026-12-16 09:15:00', 10, 11, 9, 10.5, 50]]]], 200),
        ]);

        $res = $provider->getHistoricalCandles('NSE-ITC', '2026-12-16 09:15:00', '2026-12-16 09:20:00');

        $this->assertTrue($res['success']);
        // Fallback exponential cooldown: attempt 1 -> 2.0 + 0.3 = 2.3s, attempt 2 -> 4.0 + 0.3 = 4.3s
        $this->assertGreaterThanOrEqual(6_600_000, array_sum($slices));

        $log = MarketDataLog::latest('id')->first();
        $this->assertFalse($log->metadata['retry_after_used']);
        $this->assertTrue($log->metadata['shared_cooldown_active']);
        $this->assertSame(3, $log->metadata['attempt_number']);
    }

    public function test_http_5xx_retries_consistently_across_all_authenticated_endpoints(): void
    {
        $clock = 1765857600.0;
        $slices = [];
        $provider = $this->makeVirtualProvider($clock, $slices);

        Http::fake([
            'api.groww.in/v1/live-data/quote*' => Http::sequence()
                ->push(['error' => 'upstream'], 502)
                ->push(['status' => 'SUCCESS', 'payload' => ['last_price' => 1200.0, 'day_change' => 10.0, 'day_change_perc' => 0.84]], 200),
            'api.groww.in/v1/live-data/ltp*' => Http::sequence()
                ->push(['error' => 'upstream'], 503)
                ->push(['status' => 'SUCCESS', 'payload' => ['NSE_RELIANCE' => 1350.25]], 200),
            'api.groww.in/v1/historical/candles*' => Http::sequence()
                ->push(['error' => 'upstream'], 500)
                ->push(['status' => 'SUCCESS', 'payload' => ['candles' => [['2026-12-16 09:15:00', 100, 105, 99, 104, 1000]]]], 200),
            'api.groww.in/v1/live-data/ohlc*' => Http::sequence()
                ->push(['error' => 'upstream'], 504)
                ->push(['status' => 'SUCCESS', 'payload' => ['NSE_RELIANCE' => ['open' => 100, 'high' => 105, 'low' => 98, 'close' => 104]]], 200),
        ]);

        $quoteRes = $provider->getQuote('RELIANCE');
        $ltpRes = $provider->getBulkLtp(['RELIANCE']);
        $candleRes = $provider->getHistoricalCandles('NSE-RELIANCE', '2026-12-16 09:15:00', '2026-12-16 09:20:00');
        $ohlcRes = $provider->getOhlc('RELIANCE');

        $this->assertTrue($quoteRes['success']);
        $this->assertTrue($ltpRes['success']);
        $this->assertSame(1350.25, $ltpRes['data']['RELIANCE']['last_price']);
        $this->assertTrue($candleRes['success']);
        $this->assertIsArray($ohlcRes);
        $this->assertArrayHasKey('NSE_RELIANCE', $ohlcRes);
    }

    public function test_network_exception_retries_consistently_across_all_authenticated_endpoints(): void
    {
        $clock = 1765857600.0;
        $slices = [];
        $provider = $this->makeVirtualProvider($clock, $slices);

        Http::fake([
            'api.groww.in/v1/live-data/quote*' => Http::sequence()
                ->pushFailedConnection('cURL error 28: Operation timed out')
                ->push(['status' => 'SUCCESS', 'payload' => ['last_price' => 250.0, 'day_change' => 1.0, 'day_change_perc' => 0.4]], 200),
            'api.groww.in/v1/live-data/ltp*' => Http::sequence()
                ->pushFailedConnection('cURL error 7: Failed to connect')
                ->push(['status' => 'SUCCESS', 'payload' => ['NSE_ITC' => 450.5]], 200),
            'api.groww.in/v1/historical/candles*' => Http::sequence()
                ->pushFailedConnection('Connection reset by peer')
                ->push(['status' => 'SUCCESS', 'payload' => ['candles' => [['2026-12-16 09:15:00', 440, 452, 439, 450, 9000]]]], 200),
            'api.groww.in/v1/live-data/ohlc*' => Http::sequence()
                ->pushFailedConnection('SSL connection timeout')
                ->push(['status' => 'SUCCESS', 'payload' => ['NSE_ITC' => ['open' => 440, 'high' => 452, 'low' => 439, 'close' => 450]]], 200),
        ]);

        $this->assertTrue($provider->getQuote('ITC')['success']);
        $this->assertTrue($provider->getBulkLtp(['ITC'])['success']);
        $this->assertTrue($provider->getHistoricalCandles('NSE-ITC', '2026-12-16 09:15:00', '2026-12-16 09:20:00')['success']);
        $this->assertNotNull($provider->getOhlc('ITC'));
    }

    public function test_retry_exhaustion_reports_failure_and_preserves_429_cooldown_across_endpoints(): void
    {
        $clock = 1765857600.0;
        $slices = [];
        $limiter = $this->makeVirtualRateLimiter($clock, $slices);
        $provider = $this->makeVirtualProvider($clock, $slices, $limiter, 0.1);

        $ohlcAttempts = 0;
        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::response(['status' => 'RATE_LIMIT'], 429, ['Retry-After' => '5']),
            'api.groww.in/v1/live-data/quote*' => Http::response(['status' => 'ERROR'], 500),
            'api.groww.in/v1/live-data/ohlc*' => function () use (&$ohlcAttempts) {
                $ohlcAttempts++;
                throw new ConnectionException('Network unreachable');
            },
        ]);

        // 1. 429 Retry-After=5 exhausts all 3 attempts (retry_count=2) and STILL registers final 5s cooldown without sleeping after final attempt
        $candleRes = $provider->getHistoricalCandles('NSE-DLF', '2026-12-16 09:15:00', '2026-12-16 09:20:00');
        $this->assertFalse($candleRes['success']);
        $this->assertSame('RATE_LIMITED', $candleRes['status']);
        $this->assertSame(429, $candleRes['status_code']);
        $this->assertSame([], $candleRes['candles']);
        $this->assertGreaterThan(4.5, $limiter->getCooldownRemainingSeconds($clock));
        // Each 429 retry registered 5s cooldown; cumulative wait for retries 2 & 3 exceeded 10s
        $this->assertGreaterThanOrEqual(10_000_000, array_sum($slices));

        // Reset cooldown for 5xx/network checks
        $limiter->reset();

        // 2. 5xx exhaustion on getQuote
        $quoteRes = $provider->getQuote('DLF');
        $this->assertFalse($quoteRes['success']);
        $this->assertSame('ERROR', $quoteRes['status']);
        $this->assertSame(500, $quoteRes['status_code']);
        $this->assertNull($quoteRes['data']);

        // 3. Network exception exhaustion on getOhlc
        $ohlcRes = $provider->getOhlc('DLF');
        $this->assertNull($ohlcRes);

        Http::assertSentCount(6); // 3 candle + 3 quote attempts
        $this->assertSame(3, $ohlcAttempts); // 3 network exception attempts on getOhlc
    }

    public function test_heartbeat_is_invoked_across_bounded_slices_during_long_waits(): void
    {
        $clock = 1765857600.0;
        $slices = [];
        $limiter = $this->makeVirtualRateLimiter($clock, $slices);
        $provider = $this->makeVirtualProvider($clock, $slices, $limiter);

        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::sequence()
                ->push(['status' => 'RATE_LIMIT'], 429, ['Retry-After' => '12'])
                ->push(['status' => 'SUCCESS', 'payload' => ['candles' => [['2026-12-16 09:15:00', 100, 102, 99, 101, 2000]]]], 200),
        ]);

        $heartbeatTimes = [];
        $res = $provider->getHistoricalCandles(
            'NSE-RELIANCE',
            '2026-12-16 09:15:00',
            '2026-12-16 09:20:00',
            '5minute',
            'CASH',
            'NSE',
            null,
            function () use (&$clock, &$heartbeatTimes): void {
                $heartbeatTimes[] = $clock;
            }
        );

        $this->assertTrue($res['success']);
        // Every sleep slice must be <= 5_000_000 microseconds (5 seconds)
        $this->assertNotEmpty($slices);
        $this->assertLessThanOrEqual(5_000_000, max($slices));
        $this->assertGreaterThanOrEqual(3, count($slices)); // 12s -> 5s + 5s + 2.01s
        $this->assertGreaterThanOrEqual(6, count($heartbeatTimes));
    }

    public function test_recovery_lock_exception_propagates_immediately_without_swallowing_or_writes(): void
    {
        $clock = 1765857600.0;
        $slices = [];
        $limiter = $this->makeVirtualRateLimiter($clock, $slices);
        $provider = $this->makeVirtualProvider($clock, $slices, $limiter);

        MarketDataLog::query()->delete();
        ScannerExecutionLog::query()->delete();

        // Single Http::fake map covering both LTP (never called) and OHLC (500 triggers retry backoff sleep)
        $limiter->registerCooldown(11.0, $clock);
        Http::fake([
            'api.groww.in/v1/live-data/ltp*' => Http::response(['status' => 'SUCCESS'], 200),
            'api.groww.in/v1/live-data/ohlc*' => Http::response(['status' => 'ERROR'], 500),
        ]);

        $calls = 0;
        try {
            $provider->getBulkLtp(['RELIANCE', 'TCS'], 'CASH', 'NSE', null, function () use (&$calls): void {
                $calls++;
                if ($calls >= 2) {
                    throw new RecoveryLockException('Lock lost while waiting for 429 cooldown');
                }
            });
            $this->fail('Expected RecoveryLockException in getBulkLtp cooldown wait.');
        } catch (RecoveryLockException $e) {
            $this->assertSame('Lock lost while waiting for 429 cooldown', $e->getMessage());
        }
        Http::assertNothingSent();
        $this->assertSame(0, MarketDataLog::count());
        $this->assertSame(0, ScannerExecutionLog::count());

        // 2. RecoveryLockException during 5xx backoff sleep in getOhlc()
        $limiter->reset();

        $ohlcCalls = 0;
        try {
            $provider->getOhlc('RELIANCE', 'CASH', 'NSE', null, function () use (&$ohlcCalls): void {
                $ohlcCalls++;
                // Allow attempt 1 throttle + post-HTTP heartbeat; fail during retry backoff slice
                if ($ohlcCalls >= 3) {
                    throw new RecoveryLockException('Lock lost during 5xx backoff');
                }
            });
            $this->fail('Expected RecoveryLockException in getOhlc.');
        } catch (RecoveryLockException $e) {
            $this->assertSame('Lock lost during 5xx backoff', $e->getMessage());
        }

        Http::assertSentCount(1); // Attempt 2 never fired after RecoveryLockException during backoff sleep
        $this->assertSame(0, MarketDataLog::count());
        $this->assertSame(0, ScannerExecutionLog::where('log_category', 'API_REQUEST')->count());
    }

    public function test_shared_cooldown_blocks_independent_provider_instances_until_expiry(): void
    {
        $clock = 1765857600.0;
        $slicesA = [];
        $slicesB = [];

        $limiterA = $this->makeVirtualRateLimiter($clock, $slicesA);
        $limiterB = $this->makeVirtualRateLimiter($clock, $slicesB);

        $workerA = $this->makeVirtualProvider($clock, $slicesA, $limiterA);
        $workerB = $this->makeVirtualProvider($clock, $slicesB, $limiterB);

        // Worker A hits 429 Retry-After=6 (exhausted with retry_count=0 so cooldown persists immediately)
        ScanSetting::set('api_retry_count', 0);
        $workerA = $this->makeVirtualProvider($clock, $slicesA, $limiterA);

        Http::fake([
            'api.groww.in/v1/historical/candles*' => Http::response(['status' => 'RATE_LIMIT'], 429, ['Retry-After' => '6']),
            'api.groww.in/v1/live-data/quote*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => ['last_price' => 3000.0, 'day_change' => 15.0, 'day_change_perc' => 0.5],
            ], 200),
        ]);

        $resA = $workerA->getHistoricalCandles('NSE-TCS', '2026-12-16 09:15:00', '2026-12-16 09:20:00');
        $this->assertFalse($resA['success']);
        $this->assertSame('RATE_LIMITED', $resA['status']);

        // Worker B (separate provider + separate limiter instance backed by same DB cache) must see and wait >= 6s
        $tBefore = $clock;
        $resB = $workerB->getQuote('TCS');
        $waitedSeconds = $clock - $tBefore;

        $this->assertTrue($resB['success']);
        $this->assertGreaterThanOrEqual(6.0, $waitedSeconds);
        $this->assertNotEmpty($slicesB);

        $logB = MarketDataLog::where('endpoint', '/v1/live-data/quote')->latest('id')->first();
        $this->assertTrue($logB->metadata['shared_cooldown_active']);
    }

    public function test_concurrent_database_backed_rate_limit_reservations_and_monotonic_cooldown(): void
    {
        $limiter1 = new GrowwRateLimiter(10, 300, 'database');
        $limiter2 = new GrowwRateLimiter(10, 300, 'database');
        $limiter1->reset();

        $t0 = 1765857600.0;

        // Interleave reservations across two independent instances sharing the same cache row
        for ($i = 0; $i < 10; $i++) {
            $limiter = ($i % 2 === 0) ? $limiter1 : $limiter2;
            $res = $limiter->tryAcquireSlot($t0 + ($i * 0.01));
            $this->assertTrue($res['allowed']);
            $this->assertFalse($res['cooldown_active']);
        }

        // 11th reservation blocked by 10/s ceiling across instances
        $blocked = $limiter2->tryAcquireSlot($t0 + 0.15);
        $this->assertFalse($blocked['allowed']);
        $this->assertFalse($blocked['cooldown_active']);

        // Register a 5s cooldown, then verify a shorter 2s cooldown cannot overwrite it
        $until5s = $limiter1->registerCooldown(5.0, $t0 + 0.2);
        $untilAfterShort = $limiter2->registerCooldown(2.0, $t0 + 0.25);
        $this->assertEqualsWithDelta($until5s, $untilAfterShort, 0.0001);

        // Neither instance can reserve a slot while cooldown is active
        $duringCooldown = $limiter1->tryAcquireSlot($t0 + 2.0);
        $this->assertFalse($duringCooldown['allowed']);
        $this->assertTrue($duringCooldown['cooldown_active']);
        $this->assertGreaterThan(3_000_000, $duringCooldown['wait_micros']);

        // Verify cache row exists cleanly without duplicate rows
        $prefix = Cache::store('database')->getPrefix();
        $this->assertSame(1, DB::table('cache')->where('key', $prefix . GrowwRateLimiter::CACHE_KEY)->count());

        // Once clock passes cooldown (+5.21s), slot reservation succeeds cleanly again
        $afterCooldown = $limiter2->tryAcquireSlot($t0 + 5.21);
        $this->assertTrue($afterCooldown['allowed']);
        $this->assertFalse($afterCooldown['cooldown_active']);
    }

    public function test_redis_backed_rate_limiter_executes_cluster_safe_lua_for_window_and_cooldown(): void
    {
        $state = [
            'eval_calls' => [],
            'kv' => [],
            'zsets' => [],
            'deleted' => [],
        ];

        // Stateful fake Redis connection supporting eval(), get(), del() without requiring ext-redis
        $fakeConnection = new class($state) {
            private array $stateRef;

            public function __construct(array &$state)
            {
                $this->stateRef = &$state;
            }

            public function get(string $key): mixed
            {
                return $this->stateRef['kv'][$key] ?? null;
            }

            public function del(string $key): int
            {
                $this->stateRef['deleted'][] = $key;
                unset($this->stateRef['kv'][$key], $this->stateRef['zsets'][$key]);
                return 1;
            }

            public function eval(string $lua, int $numKeys, mixed ...$args): mixed
            {
                $this->stateRef['eval_calls'][] = ['numKeys' => $numKeys, 'args' => $args];

                if ($numKeys === 1) {
                    $cooldownKey = (string) $args[0];
                    $targetUs = (float) $args[1];
                    $currentUs = (float) ($this->stateRef['kv'][$cooldownKey] ?? 0);
                    if ($targetUs > $currentUs) {
                        $encoded = sprintf('%.0f', $targetUs);
                        $this->stateRef['kv'][$cooldownKey] = $encoded;
                        return $encoded;
                    }
                    return sprintf('%.0f', $currentUs);
                }

                // numKeys === 2: acquireViaRedisLua
                [$windowKey, $cooldownKey, $nowUs, $maxSec, $maxMin, $member] = $args;
                $cooldownUntil = (float) ($this->stateRef['kv'][$cooldownKey] ?? 0);
                if ($cooldownUntil > (float) $nowUs) {
                    $waitUs = max(10000, (int) ceil($cooldownUntil - (float) $nowUs + 10000));
                    return [0, $waitUs, 1];
                }

                $zset = $this->stateRef['zsets'][$windowKey] ?? [];
                $cutoffMin = (float) $nowUs - 60000000;
                $zset = array_filter($zset, fn ($score) => $score > $cutoffMin);
                $this->stateRef['zsets'][$windowKey] = $zset;

                if (count($zset) >= (int) $maxMin) {
                    $oldest = min($zset);
                    $waitUs = max(10000, (int) ceil(($oldest + 60000000) - (float) $nowUs + 10000));
                    return [0, $waitUs, 0];
                }

                $cutoffSec = (float) $nowUs - 1000000;
                $secEntries = array_filter($zset, fn ($score) => $score >= $cutoffSec);
                if (count($secEntries) >= (int) $maxSec) {
                    $oldestSec = min($secEntries);
                    $waitUs = max(10000, (int) ceil(($oldestSec + 1000000) - (float) $nowUs + 10000));
                    return [0, $waitUs, 0];
                }

                $this->stateRef['zsets'][$windowKey][(string) $member] = (float) $nowUs;
                return [1, 0, 0];
            }
        };

        $fakeFactory = new class($fakeConnection) implements RedisFactory {
            private object $conn;
            public function __construct(object $conn) { $this->conn = $conn; }
            public function connection($name = null) { return $this->conn; }
            public function resolve($name = null) { return $this->conn; }
        };

        $redisStore = new RedisStore($fakeFactory, 'app_prefix:', 'cache');
        Cache::extend('fake_redis_audit', fn () => Cache::repository($redisStore));
        config(['cache.stores.fake_redis_audit' => ['driver' => 'fake_redis_audit']]);

        $limiter = new GrowwRateLimiter(2, 5, 'fake_redis_audit');
        $t0 = 1765857600.0;

        // Allow 2 requests/sec
        $r1 = $limiter->tryAcquireSlot($t0);
        $r2 = $limiter->tryAcquireSlot($t0 + 0.1);
        $r3 = $limiter->tryAcquireSlot($t0 + 0.2);

        $this->assertTrue($r1['allowed']);
        $this->assertTrue($r2['allowed']);
        $this->assertFalse($r3['allowed']);
        $this->assertFalse($r3['cooldown_active']);

        // Assert hash-tagged cluster-safe keys were passed to eval(lua, 2, ...)
        $this->assertSame('app_prefix:{groww_rl}:window', $state['eval_calls'][0]['args'][0]);
        $this->assertSame('app_prefix:{groww_rl}:cooldown', $state['eval_calls'][0]['args'][1]);

        // Cooldown blocks subsequent reservation and returns cooldown_active=true
        $until = $limiter->registerCooldown(4.0, $t0 + 0.25);
        $this->assertEqualsWithDelta($t0 + 4.25, $until, 0.001);

        $blockedByCooldown = $limiter->tryAcquireSlot($t0 + 2.0);
        $this->assertFalse($blockedByCooldown['allowed']);
        $this->assertTrue($blockedByCooldown['cooldown_active']);
        $this->assertGreaterThan(2_000_000, $blockedByCooldown['wait_micros']);
        $this->assertEqualsWithDelta(2.25, $limiter->getCooldownRemainingSeconds($t0 + 2.0), 0.001);

        // Once expired, allows next reservation again
        $after = $limiter->tryAcquireSlot($t0 + 4.30);
        $this->assertTrue($after['allowed']);
        $this->assertFalse($after['cooldown_active']);

        // Reset deletes both hash-tagged Redis keys
        $limiter->reset();
        $this->assertContains('app_prefix:{groww_rl}:window', $state['deleted']);
        $this->assertContains('app_prefix:{groww_rl}:cooldown', $state['deleted']);
    }

    public function test_bulk_ltp_retries_failed_batches_and_reports_partial_failures_accurately(): void
    {
        $clock = 1765857600.0;
        $slices = [];
        $provider = $this->makeVirtualProvider($clock, $slices);

        // Generate 60 symbols -> split into 2 batches (50 + 10)
        $symbols = [];
        $batch1Payload = [];
        for ($i = 1; $i <= 50; $i++) {
            $sym = "SYM{$i}";
            $symbols[] = $sym;
            $batch1Payload["NSE_{$sym}"] = 100.0 + $i;
        }
        $batch2Payload = [];
        for ($i = 51; $i <= 60; $i++) {
            $sym = "SYM{$i}";
            $symbols[] = $sym;
            $batch2Payload["NSE_{$sym}"] = 200.0 + $i;
        }

        // Case 1: Batch 1 recovers after 503 retry, Batch 2 succeeds -> overall success=true
        // Case 2: Batch 1 exhausts retries with 500, Batch 2 succeeds -> PARTIAL_FAILURE preserving Batch 2
        $failBatch1Permanently = false;
        $batch1Calls = 0;
        Http::fake(function ($request) use (&$failBatch1Permanently, &$batch1Calls, $batch1Payload, $batch2Payload) {
            $exchangeSymbols = (string) ($request['exchange_symbols'] ?? '');
            $isBatch1 = str_contains($exchangeSymbols, 'NSE_SYM1,');

            if ($isBatch1) {
                $batch1Calls++;
                if ($failBatch1Permanently) {
                    return Http::response(['error' => 'service down'], 500);
                }
                if ($batch1Calls === 1) {
                    return Http::response(['error' => 'temp unavailable'], 503);
                }
            }

            return Http::response([
                'status' => 'SUCCESS',
                'payload' => $isBatch1 ? $batch1Payload : $batch2Payload,
            ], 200);
        });

        $recovered = $provider->getBulkLtp($symbols);
        $this->assertTrue($recovered['success']);
        $this->assertSame('OK', $recovered['status']);
        $this->assertSame(0, $recovered['failed_batches']);
        $this->assertSame(2, $recovered['total_batches']);
        $this->assertCount(60, $recovered['data']);
        $this->assertSame(101.0, $recovered['data']['SYM1']['last_price']);
        $this->assertSame(260.0, $recovered['data']['SYM60']['last_price']);

        $failBatch1Permanently = true;

        $partial = $provider->getBulkLtp($symbols);
        $this->assertFalse($partial['success']);
        $this->assertSame('PARTIAL_FAILURE', $partial['status']);
        $this->assertSame(2, $partial['total_batches']);
        $this->assertSame(1, $partial['failed_batches']);
        $this->assertArrayHasKey(0, $partial['errors']);
        $this->assertCount(10, $partial['data']);
        $this->assertSame(251.0, $partial['data']['SYM51']['last_price']);
    }

    public function test_successful_endpoints_retain_existing_response_structures_and_redact_credentials_in_logs(): void
    {
        $clock = 1765857600.0;
        $slices = [];
        $provider = $this->makeVirtualProvider($clock, $slices);

        Http::fake([
            'api.groww.in/v1/live-data/quote*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'last_price' => 2800.5,
                    'day_change' => 28.0,
                    'day_change_perc' => 1.01,
                    'open_interest' => 500.0,
                    'previous_open_interest' => 450.0,
                    'volume' => 123456,
                ],
            ], 200),
            'api.groww.in/v1/live-data/ltp*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => ['NSE_RELIANCE' => 2800.5],
            ], 200),
            'api.groww.in/v1/historical/candles*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'candles' => [['2026-12-16 09:15:00', 2780.0, 2810.0, 2775.0, 2800.5, 45000]],
                ],
            ], 200),
            'api.groww.in/v1/live-data/ohlc*' => Http::response([
                'status' => 'SUCCESS',
                'payload' => [
                    'NSE_RELIANCE' => ['open' => 2780.0, 'high' => 2810.0, 'low' => 2775.0, 'close' => 2800.5],
                ],
            ], 200),
        ]);

        $quote = $provider->getQuote('RELIANCE');
        $this->assertTrue($quote['success']);
        $this->assertSame('OK', $quote['status']);
        $this->assertSame(200, $quote['status_code']);
        $this->assertSame(2800.5, $quote['data']['last_price']);
        $this->assertSame(50.0, $quote['data']['oi_day_change']);

        $ltp = $provider->getBulkLtp(['RELIANCE']);
        $this->assertTrue($ltp['success']);
        $this->assertSame('OK', $ltp['status']);
        $this->assertSame(2800.5, $ltp['data']['RELIANCE']['last_price']);

        $candles = $provider->getHistoricalCandles('NSE-RELIANCE', '2026-12-16 09:15:00', '2026-12-16 09:20:00');
        $this->assertTrue($candles['success']);
        $this->assertSame('OK', $candles['status']);
        $this->assertSame(200, $candles['status_code']);
        $this->assertCount(1, $candles['candles']);
        $this->assertIsArray($candles['raw']);

        $ohlc = $provider->getOhlc('RELIANCE');
        $this->assertIsArray($ohlc);
        $this->assertSame(2800.5, $ohlc['NSE_RELIANCE']['close']);

        // Never leak bearer tokens or authorization headers in persisted logs
        foreach (ScannerExecutionLog::all() as $entry) {
            $blob = json_encode($entry->toArray());
            $this->assertStringNotContainsString('secret_bearer_token_do_not_log', $blob);
            $this->assertStringNotContainsString('Bearer secret_', $blob);
        }
        foreach (MarketDataLog::all() as $mdEntry) {
            $blob = json_encode($mdEntry->toArray());
            $this->assertStringNotContainsString('secret_bearer_token_do_not_log', $blob);
        }
    }

    public function test_sliding_window_wait_budget_exhaustion_without_shared_cooldown_reports_accurately(): void
    {
        $clock = 1765857600.0;
        $slices = [];
        // 1 request per minute so the first request consumes ~60s of the 61s throttle budget,
        // leaving < 1s for retry attempt 2's minute-window wait without any 429 cooldown ever active.
        $limiter = $this->makeVirtualRateLimiter($clock, $slices, 1, 1);
        $provider = $this->makeVirtualProvider($clock, $slices, $limiter, 0.25);

        // Pre-fill the single 1-minute slot at t=0.0s
        $preFill = $limiter->tryAcquireSlot();
        $this->assertTrue($preFill['allowed']);

        $attemptCalls = 0;
        Http::fake(function () use (&$attemptCalls) {
            $attemptCalls++;
            return Http::response(['status' => 'ERROR', 'message' => 'transient 500'], 500);
        });

        $result = $provider->getQuote('RELIANCE');

        $this->assertFalse($result['success']);
        $this->assertSame('RATE_LIMITED', $result['status']);
        $this->assertSame(429, $result['status_code']);
        $this->assertStringContainsString('Sliding-window rate-limit wait exceeds remaining rate-limit wait budget', $result['message']);
        $this->assertStringNotContainsString('Active shared cooldown', $result['message']);

        $mdLog = MarketDataLog::latest('id')->first();
        $this->assertNotNull($mdLog);
        $summary = $mdLog->metadata;
        $this->assertFalse($summary['shared_cooldown_active']);
        $this->assertTrue($summary['retry_budget_exceeded']);
        $this->assertCount(2, $summary['attempts']);
        $this->assertTrue($summary['attempts'][1]['skipped_before_http']);
        $this->assertFalse($summary['attempts'][1]['shared_cooldown_active']);
        $this->assertSame(0, $summary['attempts'][1]['remaining_cooldown_ms']);
        $this->assertGreaterThan(50_000, $summary['attempts'][1]['remaining_wait_ms']);

        // Second HTTP attempt must never be dispatched once throttle wait budget is exhausted
        $this->assertSame(1, $attemptCalls);
        Http::assertSentCount(1);
    }

    public function test_actual_shared_cooldown_exhaustion_preserves_shared_cooldown_active_and_metadata(): void
    {
        $clock = 1765857600.0;
        $slices = [];
        $limiter = $this->makeVirtualRateLimiter($clock, $slices);
        $provider = $this->makeVirtualProvider($clock, $slices, $limiter);

        $limiter->registerCooldown(90.0);

        Http::fake([
            '*' => Http::response(['status' => 'SUCCESS', 'payload' => []], 200),
        ]);

        $result = $provider->getQuote('RELIANCE');

        Http::assertSentCount(0);
        $this->assertFalse($result['success']);
        $this->assertSame('RATE_LIMITED', $result['status']);
        $this->assertSame(429, $result['status_code']);
        $this->assertStringContainsString('Active shared cooldown exceeds remaining rate-limit wait budget', $result['message']);

        $mdLog = MarketDataLog::latest('id')->first();
        $this->assertNotNull($mdLog);
        $summary = $mdLog->metadata;
        $this->assertTrue($summary['shared_cooldown_active']);
        $this->assertTrue($summary['retry_budget_exceeded']);
        $this->assertTrue($summary['attempts'][0]['shared_cooldown_active']);
        $this->assertTrue($summary['attempts'][0]['skipped_before_http']);
        $this->assertGreaterThan(85_000, $summary['attempts'][0]['remaining_cooldown_ms']);
    }

    public function test_http_403_responses_do_not_trigger_retries_across_endpoints(): void
    {
        $clock = 1765857600.0;
        $slices = [];
        $provider = $this->makeVirtualProvider($clock, $slices);

        $sent403 = 0;
        Http::fake(function () use (&$sent403) {
            $sent403++;
            return Http::response(['status' => 'FAILURE', 'message' => 'Forbidden'], 403);
        });

        $quote403 = $provider->getQuote('RELIANCE');
        $this->assertFalse($quote403['success']);
        $this->assertSame('AUTH_REQUIRED', $quote403['status']);
        $this->assertSame(403, $quote403['status_code']);
        $this->assertCount(1, MarketDataLog::latest('id')->first()->metadata['attempts']);
        $this->assertSame('AUTH_REQUIRED', ScanSetting::get('groww_last_connection_status'));

        $candles403 = $provider->getHistoricalCandles('NSE-RELIANCE', '2026-12-16 09:15:00', '2026-12-16 09:20:00');
        $this->assertFalse($candles403['success']);
        $this->assertSame('AUTH_REQUIRED', $candles403['status']);
        $this->assertSame(403, $candles403['status_code']);
        $this->assertCount(1, MarketDataLog::latest('id')->first()->metadata['attempts']);

        $ltp403 = $provider->getBulkLtp(['RELIANCE']);
        $this->assertFalse($ltp403['success']);
        $this->assertSame('AUTH_REQUIRED', $ltp403['status']);

        $ohlc403 = $provider->getOhlc('RELIANCE');
        $this->assertNull($ohlc403);
        $this->assertSame(4, $sent403);
    }

    public function test_http_404_responses_do_not_trigger_retries_across_endpoints(): void
    {
        $clock = 1765857600.0;
        $slices = [];
        $provider = $this->makeVirtualProvider($clock, $slices);

        $sent404 = 0;
        Http::fake(function () use (&$sent404) {
            $sent404++;
            return Http::response(['status' => 'FAILURE', 'message' => 'Not found'], 404);
        });

        $quote404 = $provider->getQuote('RELIANCE');
        $this->assertFalse($quote404['success']);
        $this->assertSame('ERROR', $quote404['status']);
        $this->assertSame(404, $quote404['status_code']);
        $this->assertCount(1, MarketDataLog::latest('id')->first()->metadata['attempts']);

        $candles404 = $provider->getHistoricalCandles('NSE-RELIANCE', '2026-12-16 09:15:00', '2026-12-16 09:20:00');
        $this->assertFalse($candles404['success']);
        $this->assertSame('ERROR', $candles404['status']);
        $this->assertSame(404, $candles404['status_code']);
        $this->assertCount(1, MarketDataLog::latest('id')->first()->metadata['attempts']);

        $ltp404 = $provider->getBulkLtp(['RELIANCE']);
        $this->assertFalse($ltp404['success']);
        $this->assertSame('ERROR', $ltp404['status']);

        $ohlc404 = $provider->getOhlc('RELIANCE');
        $this->assertNull($ohlc404);
        $this->assertSame(4, $sent404);
    }

    public function test_cooldown_methods_reject_unsupported_non_atomic_cache_stores_in_production_mode(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        try {
            foreach (['array', 'file'] as $storeName) {
                $unsupportedLimiter = new GrowwRateLimiter(10, 300, $storeName);

                $registerThrew = false;
                try {
                    $unsupportedLimiter->registerCooldown(10.0);
                } catch (\RuntimeException $e) {
                    $registerThrew = true;
                    $this->assertStringContainsString('atomic', strtolower($e->getMessage()));
                }
                $this->assertTrue($registerThrew, "registerCooldown() must reject {$storeName} cache store in production mode");

                $remainingThrew = false;
                try {
                    $unsupportedLimiter->getCooldownRemainingSeconds();
                } catch (\RuntimeException $e) {
                    $remainingThrew = true;
                    $this->assertStringContainsString('atomic', strtolower($e->getMessage()));
                }
                $this->assertTrue($remainingThrew, "getCooldownRemainingSeconds() must reject {$storeName} cache store in production mode");
            }
        } finally {
            $this->app->detectEnvironment(fn () => 'testing');
        }
    }

    public function test_scanner_logger_redacts_string_responses_and_exception_messages_without_altering_normal_data(): void
    {
        $logger = app(\App\Services\StockScanner\ScannerLogger::class);

        $sensitiveRawResponse = 'Header Bearer my_secret_jwt_123.abc/def= body {"Authorization":"Bearer nested_auth_val","access_token":"raw_json_token_value","payload":{"open":100,"symbol":"RELIANCE"}}';
        $normalRawResponse = '{"status":"SUCCESS","payload":{"symbol":"RELIANCE","open":2780.0,"close":2800.5}}';

        $entry1 = $logger->logApiCall(
            '/v1/live-data/quote',
            'GET',
            ['symbol' => 'RELIANCE'],
            null,
            200,
            $sensitiveRawResponse,
            45,
            'RELIANCE',
            null,
            'TESTING',
            'Error with Bearer msg_secret_tok_999'
        );

        $this->assertNotNull($entry1);
        $this->assertStringNotContainsString('my_secret_jwt_123.abc/def=', $entry1->response_payload);
        $this->assertStringNotContainsString('nested_auth_val', $entry1->response_payload);
        $this->assertStringNotContainsString('raw_json_token_value', $entry1->response_payload);
        $this->assertStringContainsString('Bearer [REDACTED_TOKEN]', $entry1->response_payload);
        $this->assertStringContainsString('"Authorization":"[REDACTED]"', $entry1->response_payload);
        $this->assertStringContainsString('"access_token":"[REDACTED]"', $entry1->response_payload);
        $this->assertStringContainsString('"symbol":"RELIANCE"', $entry1->response_payload);
        $this->assertStringNotContainsString('msg_secret_tok_999', $entry1->message);
        $this->assertStringContainsString('Bearer [REDACTED_TOKEN]', $entry1->message);

        $entry2 = $logger->logApiCall(
            '/v1/live-data/quote',
            'GET',
            ['symbol' => 'RELIANCE'],
            null,
            200,
            $normalRawResponse,
            25,
            'RELIANCE',
            null,
            'TESTING'
        );

        $this->assertNotNull($entry2);
        $this->assertSame($normalRawResponse, $entry2->response_payload);

        $entry3 = $logger->error(
            'API_ERROR',
            'Failure using Bearer inline_secret_tok',
            [
                'exception' => new \RuntimeException('Failed using Bearer exc_secret_tok and api_key=plain_key_val'),
            ]
        );

        $this->assertNotNull($entry3);
        $this->assertStringNotContainsString('inline_secret_tok', $entry3->message);
        $this->assertStringNotContainsString('exc_secret_tok', $entry3->exception_message);
        $this->assertStringNotContainsString('plain_key_val', $entry3->exception_message);
        $this->assertStringContainsString('Bearer [REDACTED_TOKEN]', $entry3->exception_message);
        $this->assertStringContainsString('api_key=[REDACTED]', $entry3->exception_message);
    }

    public function test_provider_redacts_sensitive_http_error_bodies_from_market_data_log_and_last_api_error(): void
    {
        $clock = 1765857600.0;
        $slices = [];
        $provider = $this->makeVirtualProvider($clock, $slices);

        $sensitiveBody = json_encode([
            'error_code' => 'ERR_AUTH_401',
            'message' => 'Rejected Bearer leaked_bearer_123.abc/def=',
            'access_token' => 'leaked_access_tok_456',
            'api_key' => 'leaked_api_key_789',
            'password' => 'leaked_password_111',
            'secret' => 'leaked_secret_222',
        ]);

        Http::fake([
            'api.groww.in/v1/live-data/quote*' => Http::response($sensitiveBody, 401),
        ]);

        $quote = $provider->getQuote('RELIANCE');

        $this->assertFalse($quote['success']);
        $this->assertSame('AUTH_REQUIRED', $quote['status']);
        $this->assertSame(401, $quote['status_code']);
        $this->assertStringContainsString('HTTP 401:', $quote['message']);
        $this->assertStringContainsString('ERR_AUTH_401', $quote['message']);

        $mdLog = MarketDataLog::latest('id')->first();
        $lastApiError = (string) ScanSetting::get('groww_last_api_error');

        $this->assertNotNull($mdLog);
        foreach ([$mdLog->error_message, $lastApiError, $quote['message']] as $persistedText) {
            $this->assertStringContainsString('HTTP 401:', $persistedText);
            $this->assertStringContainsString('ERR_AUTH_401', $persistedText);
            $this->assertStringNotContainsString('leaked_bearer_123.abc/def=', $persistedText);
            $this->assertStringNotContainsString('leaked_access_tok_456', $persistedText);
            $this->assertStringNotContainsString('leaked_api_key_789', $persistedText);
            $this->assertStringNotContainsString('leaked_password_111', $persistedText);
            $this->assertStringNotContainsString('leaked_secret_222', $persistedText);
        }
    }

    public function test_provider_redacts_sensitive_exceptions_and_token_errors_from_market_data_log_and_last_api_error(): void
    {
        $clock = 1765857600.0;
        $slices = [];
        $provider = $this->makeVirtualProvider($clock, $slices);

        // 1. Network exception with secrets in URL query string and Bearer token
        Http::fake([
            'api.groww.in/v1/live-data/quote*' => function () {
                throw new ConnectionException(
                    'cURL error 28 for https://api.groww.in/v1/live-data/quote?access_token=qs_secret_tok&api_key=qs_api_key&password=qs_pwd Header Bearer exc_bearer_999'
                );
            },
            'api.groww.in/v1/token/api/access*' => function () {
                throw new ConnectionException(
                    'Token endpoint error with Bearer tok_endpoint_secret and api_secret=tok_ep_secret_val'
                );
            },
        ]);

        $quoteRes = $provider->getQuote('TCS');
        $this->assertFalse($quoteRes['success']);
        $this->assertSame('ERROR', $quoteRes['status']);
        $this->assertSame(0, $quoteRes['status_code']);
        $this->assertStringContainsString('cURL error 28', $quoteRes['message']);

        $mdLog = MarketDataLog::latest('id')->first();
        $lastApiError = (string) ScanSetting::get('groww_last_api_error');

        $this->assertNotNull($mdLog);
        foreach ([$mdLog->error_message, $lastApiError, $quoteRes['message']] as $persistedText) {
            $this->assertStringContainsString('cURL error 28', $persistedText);
            $this->assertStringNotContainsString('qs_secret_tok', $persistedText);
            $this->assertStringNotContainsString('qs_api_key', $persistedText);
            $this->assertStringNotContainsString('qs_pwd', $persistedText);
            $this->assertStringNotContainsString('exc_bearer_999', $persistedText);
            $this->assertStringContainsString('access_token=[REDACTED]', $persistedText);
            $this->assertStringContainsString('api_key=[REDACTED]', $persistedText);
            $this->assertStringContainsString('password=[REDACTED]', $persistedText);
            $this->assertStringContainsString('Bearer [REDACTED_TOKEN]', $persistedText);
        }

        // 2. Token generation exception also redacts secrets in groww_last_api_error
        $tokenRes = $provider->generateAccessTokenFromCredentials('raw_key_secret_1', 'raw_totp_secret_2');
        $this->assertFalse($tokenRes['success']);
        $this->assertSame('AUTH_REQUIRED', $tokenRes['status']);

        $tokenErr = (string) ScanSetting::get('groww_last_api_error');
        $this->assertStringNotContainsString('tok_endpoint_secret', $tokenErr);
        $this->assertStringNotContainsString('tok_ep_secret_val', $tokenErr);
        $this->assertStringContainsString('Bearer [REDACTED_TOKEN]', $tokenErr);
        $this->assertStringContainsString('api_secret=[REDACTED]', $tokenErr);
    }
}
