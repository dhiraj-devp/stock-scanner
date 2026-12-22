<?php

namespace App\Services\MarketData;

use App\Models\MarketDataLog;
use App\Models\MarketInstrument;
use App\Models\ScanSetting;
use App\Services\Intraday\RecoveryLockException;
use App\Services\StockScanner\ScannerLogger;
use Carbon\Carbon;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class GrowwMarketDataProvider
{
    public const MIN_TIMEOUT_SECONDS = 1;
    public const MAX_TIMEOUT_SECONDS = 15;
    public const DEFAULT_TIMEOUT_SECONDS = 10;
    public const MIN_RETRY_COUNT = 0;
    public const MAX_RETRY_COUNT = 3;
    public const DEFAULT_RETRY_COUNT = 2;
    public const SHORTEST_LEASE_SECONDS = 210;
    public const MAX_RATE_LIMIT_WAIT_SECONDS = 61;
    public const MIN_COOLDOWN_SECONDS = 0.5;
    public const MAX_RETRY_WAIT_SECONDS = 12.0;
    public const MAX_COOLDOWN_SECONDS = self::MAX_RETRY_WAIT_SECONDS;
    public const MAX_SHARED_COOLDOWN_SECONDS = 300.0;
    public const MAX_BACKOFF_SECONDS = 8.0;
    public const MAX_JITTER_SECONDS = 0.5;

    protected string $baseUrl = 'https://api.groww.in';
    protected ?string $accessToken = null;
    protected bool $explicitTokenOverride = false;
    protected GrowwRateLimiter $rateLimiter;
    protected ScannerLogger $scannerLogger;
    protected GrowwCredentialService $credentialService;
    protected int $timeout;
    protected int $retryCount;

    public function __construct(
        ?string $accessToken = null,
        ?GrowwRateLimiter $rateLimiter = null,
        ?ScannerLogger $scannerLogger = null,
        ?GrowwCredentialService $credentialService = null
    ) {
        $this->scannerLogger = $scannerLogger ?? app(ScannerLogger::class);
        $this->credentialService = $credentialService ?? app(GrowwCredentialService::class);
        if ($accessToken !== null && trim($accessToken) !== '') {
            $this->accessToken = trim($accessToken);
            $this->explicitTokenOverride = true;
        } else {
            $this->accessToken = $this->credentialService->getAccessToken();
        }

        $perSec = $this->validateBoundedInt(
            'groww_api_rate_limit_per_sec',
            ScanSetting::get('groww_api_rate_limit_per_sec', 10),
            1,
            10,
            10
        );
        $perMin = $this->validateBoundedInt(
            'groww_api_rate_limit_per_min',
            ScanSetting::get('groww_api_rate_limit_per_min', 300),
            1,
            300,
            300
        );

        $this->rateLimiter = $rateLimiter ?? new GrowwRateLimiter($perSec, $perMin);

        $this->timeout = $this->validateBoundedInt(
            'api_request_timeout_seconds',
            ScanSetting::get('api_request_timeout_seconds', self::DEFAULT_TIMEOUT_SECONDS),
            self::MIN_TIMEOUT_SECONDS,
            self::MAX_TIMEOUT_SECONDS,
            self::DEFAULT_TIMEOUT_SECONDS
        );
        $this->retryCount = $this->validateBoundedInt(
            'api_retry_count',
            ScanSetting::get('api_retry_count', self::DEFAULT_RETRY_COUNT),
            self::MIN_RETRY_COUNT,
            self::MAX_RETRY_COUNT,
            self::DEFAULT_RETRY_COUNT
        );

        while (self::calculateWorstCaseBlockingSeconds($this->timeout, $this->retryCount) > self::SHORTEST_LEASE_SECONDS) {
            if ($this->retryCount > 0) {
                $this->retryCount--;
            } elseif ($this->timeout > self::MIN_TIMEOUT_SECONDS) {
                $this->timeout--;
            } else {
                break;
            }
            $this->warnUnsafeConfig(
                "Combined Groww timeout ({$this->timeout}s) and retry ({$this->retryCount}) clamped to keep worst-case blocking within " . self::SHORTEST_LEASE_SECONDS . 's lease.'
            );
        }
    }

    public function getTimeout(): int
    {
        return $this->timeout;
    }

    public function getRetryCount(): int
    {
        return $this->retryCount;
    }

    /**
     * Worst-case single-call blocking time: token refresh (up to 3 POSTs) + cumulative rate-limiter
     * wait budget across all attempts (MAX_RATE_LIMIT_WAIT_SECONDS) + HTTP attempts (retryCount + 1)
     * + bounded per-retry backoff/wait budget (MAX_RETRY_WAIT_SECONDS + MAX_JITTER_SECONDS).
     */
    public static function calculateWorstCaseBlockingSeconds(
        int $timeoutSeconds,
        int $retryCount,
        int $rateLimitWaitSeconds = self::MAX_RATE_LIMIT_WAIT_SECONDS
    ): float {
        $tokenRefreshSeconds = 3 * $timeoutSeconds;
        $httpAttemptsSeconds = ($retryCount + 1) * $timeoutSeconds;
        $retryDelaySeconds = $retryCount * (self::MAX_RETRY_WAIT_SECONDS + self::MAX_JITTER_SECONDS);

        return $tokenRefreshSeconds + $rateLimitWaitSeconds + $httpAttemptsSeconds + $retryDelaySeconds;
    }

    public function getRateLimiter(): GrowwRateLimiter
    {
        return $this->rateLimiter;
    }

    public function getMaxSingleRequestBlockingSeconds(): float
    {
        return self::calculateWorstCaseBlockingSeconds($this->timeout, $this->retryCount);
    }

    /**
     * Parse an HTTP Retry-After header (numeric seconds or RFC HTTP-date) preserving valid long
     * provider cooldowns up to MAX_SHARED_COOLDOWN_SECONDS (never truncating to MAX_RETRY_WAIT_SECONDS).
     * Returns null when absent, expired, non-positive, or malformed so fallback backoff applies.
     */
    public function parseRetryAfterSeconds(?string $headerValue, ?float $nowTimestamp = null): ?float
    {
        return $this->parseRetryAfterDetails($headerValue, $nowTimestamp)['seconds'];
    }

    /**
     * @return array{seconds: ?float, capped: bool}
     */
    protected function parseRetryAfterDetails(?string $headerValue, ?float $nowTimestamp = null): array
    {
        if ($headerValue === null) {
            return ['seconds' => null, 'capped' => false];
        }

        $trimmed = trim($headerValue);
        if ($trimmed === '') {
            return ['seconds' => null, 'capped' => false];
        }

        if (is_numeric($trimmed)) {
            $seconds = (float) $trimmed;
            if (!is_finite($seconds) || $seconds <= 0.0) {
                return ['seconds' => null, 'capped' => false];
            }

            $capped = $seconds > self::MAX_SHARED_COOLDOWN_SECONDS;
            $bounded = min(self::MAX_SHARED_COOLDOWN_SECONDS, max(self::MIN_COOLDOWN_SECONDS, $seconds));

            return ['seconds' => $bounded, 'capped' => $capped];
        }

        try {
            $target = Carbon::parse($trimmed, 'UTC');
        } catch (Throwable) {
            return ['seconds' => null, 'capped' => false];
        }

        $now = $nowTimestamp ?? $this->currentClockTimestamp();
        $delta = (float) $target->getTimestamp() - $now;
        if (!is_finite($delta) || $delta <= 0.0) {
            return ['seconds' => null, 'capped' => false];
        }

        $capped = $delta > self::MAX_SHARED_COOLDOWN_SECONDS;
        $bounded = min(self::MAX_SHARED_COOLDOWN_SECONDS, max(self::MIN_COOLDOWN_SECONDS, $delta));

        return ['seconds' => $bounded, 'capped' => $capped];
    }

    protected function calculateRetryDelaySeconds(int $attempt, float $baseSeconds, float $maxSeconds): float
    {
        $exponential = min($maxSeconds, $baseSeconds * (2 ** max(0, $attempt - 1)));
        $jitter = $this->randomJitterSeconds(self::MAX_JITTER_SECONDS);

        return min($maxSeconds + self::MAX_JITTER_SECONDS, $exponential + $jitter);
    }

    protected function randomJitterSeconds(float $maxJitterSeconds): float
    {
        $maxMillis = max(0, (int) round($maxJitterSeconds * 1000));
        if ($maxMillis <= 0) {
            return 0.0;
        }

        return random_int(0, $maxMillis) / 1000.0;
    }

    protected function currentClockTimestamp(): float
    {
        $now = Carbon::now();
        return (float) $now->getTimestamp() + ($now->micro / 1_000_000.0);
    }

    protected function sleepSeconds(float $seconds, ?callable $heartbeat = null): void
    {
        $remainingMicros = max(0, (int) round($seconds * 1_000_000));
        while ($remainingMicros > 0) {
            if ($heartbeat !== null) {
                $heartbeat();
            }

            $sliceMicros = min(5_000_000, $remainingMicros);
            $this->sleepMicros($sliceMicros);
            $remainingMicros -= $sliceMicros;
        }

        if ($heartbeat !== null && $seconds > 0.0) {
            $heartbeat();
        }
    }

    protected function sleepMicros(int $micros): void
    {
        if ($micros > 0) {
            usleep($micros);
        }
    }

    /**
     * Centralized authenticated Groww GET execution with per-attempt rate-limit reservation,
     * shared HTTP 429 cooldown propagation, Retry-After support, bounded exponential backoff + jitter,
     * heartbeat-safe wait slicing, and structured attempt/delay logging.
     *
     * @return array{
     *   success: bool,
     *   status: string,
     *   status_code: int,
     *   message: ?string,
     *   response: ?Response,
     *   summary: array<string, mixed>
     * }
     */
    protected function executeAuthenticatedRequest(
        string $endpoint,
        array $params = [],
        ?string $symbol = null,
        ?int $batchNumber = null,
        ?string $stage = null,
        int $symbolsRequested = 1,
        ?int $scanId = null,
        array $extraMetadata = [],
        ?callable $heartbeat = null,
        array $nonRetryableStatuses = [400, 401, 403, 404]
    ): array {
        $startTime = microtime(true);
        $attempt = 0;
        $response = null;
        $lastException = null;
        $attemptHistory = [];
        $lastRetryDelaySeconds = 0.0;
        $lastRetryAfterUsed = false;
        $lastRetryAfterSeconds = null;
        $lastRetryAfterCapped = false;
        $lastCooldownRegisteredMs = 0;
        $anyCooldownActive = false;
        $retryBudgetExceeded = false;
        $rateLimitedBeforeHttp = false;
        $remainingThrottleBudget = (float) self::MAX_RATE_LIMIT_WAIT_SECONDS;

        while ($attempt <= $this->retryCount) {
            $attempt++;
            $response = null;
            $lastException = null;

            $throttleResult = $this->rateLimiter->throttle($heartbeat, null, $remainingThrottleBudget);
            $remainingThrottleBudget = max(0.0, $remainingThrottleBudget - (($throttleResult['wait_ms'] ?? 0) / 1000.0));
            $throttleCooldownActive = !empty($throttleResult['cooldown_active']);
            if ($throttleCooldownActive) {
                $anyCooldownActive = true;
            }

            if (empty($throttleResult['allowed'])) {
                $rateLimitedBeforeHttp = true;
                $retryBudgetExceeded = true;
                $remainingWaitMs = (int) ($throttleResult['remaining_wait_ms'] ?? 0);

                $attemptHistory[] = [
                    'attempt' => $attempt,
                    'http_status' => 429,
                    'retry_delay_ms' => 0,
                    'retry_after_used' => false,
                    'shared_cooldown_active' => $throttleCooldownActive,
                    'throttle_wait_ms' => (int) ($throttleResult['wait_ms'] ?? 0),
                    'remaining_cooldown_ms' => $throttleCooldownActive ? $remainingWaitMs : 0,
                    'remaining_wait_ms' => $remainingWaitMs,
                    'retry_budget_exceeded' => true,
                    'skipped_before_http' => true,
                ];
                break;
            }

            try {
                $response = $this->client()->get($endpoint, $params);
            } catch (RecoveryLockException $e) {
                throw $e;
            } catch (Throwable $e) {
                $lastException = $e;
            }

            if ($heartbeat !== null) {
                $heartbeat();
            }

            $statusCode = $response ? $response->status() : 0;
            $isSuccess = $response ? $response->successful() : false;

            if ($isSuccess) {
                $attemptHistory[] = [
                    'attempt' => $attempt,
                    'http_status' => $statusCode,
                    'retry_delay_ms' => 0,
                    'retry_after_used' => false,
                    'shared_cooldown_active' => !empty($throttleResult['cooldown_active']),
                    'throttle_wait_ms' => $throttleResult['wait_ms'],
                ];
                break;
            }

            if ($response && in_array($statusCode, $nonRetryableStatuses, true)) {
                $attemptHistory[] = [
                    'attempt' => $attempt,
                    'http_status' => $statusCode,
                    'retry_delay_ms' => 0,
                    'retry_after_used' => false,
                    'shared_cooldown_active' => !empty($throttleResult['cooldown_active']),
                    'throttle_wait_ms' => $throttleResult['wait_ms'],
                ];
                break;
            }

            $is429 = $response && $statusCode === 429;
            $is5xx = $response && $response->serverError();
            $isNetworkError = $response === null && $lastException !== null;

            if (!$is429 && !$is5xx && !$isNetworkError) {
                $attemptHistory[] = [
                    'attempt' => $attempt,
                    'http_status' => $statusCode,
                    'retry_delay_ms' => 0,
                    'retry_after_used' => false,
                    'shared_cooldown_active' => !empty($throttleResult['cooldown_active']),
                    'throttle_wait_ms' => $throttleResult['wait_ms'],
                ];
                break;
            }

            $willRetry = $attempt <= $this->retryCount;

            if ($is429) {
                $retryAfterHeader = $response->header('Retry-After');
                $parsed = $this->parseRetryAfterDetails($retryAfterHeader !== '' ? $retryAfterHeader : null);
                $parsedRetryAfter = $parsed['seconds'];
                $retryAfterUsed = $parsedRetryAfter !== null;
                $cooldownSeconds = $retryAfterUsed
                    ? $parsedRetryAfter
                    : $this->calculateRetryDelaySeconds($attempt, 2.0, self::MAX_RETRY_WAIT_SECONDS);

                $this->rateLimiter->registerCooldown($cooldownSeconds);
                $anyCooldownActive = true;
                $lastRetryAfterUsed = $retryAfterUsed;
                $lastRetryAfterSeconds = $parsedRetryAfter;
                $lastRetryAfterCapped = $parsed['capped'];
                $lastCooldownRegisteredMs = (int) round($cooldownSeconds * 1000);

                $effectiveWaitSeconds = max($cooldownSeconds, $this->rateLimiter->getCooldownRemainingSeconds());
                $exceedsPerRetryBudget = $effectiveWaitSeconds > self::MAX_RETRY_WAIT_SECONDS;
                $exceedsCallThrottleBudget = $effectiveWaitSeconds > $remainingThrottleBudget;

                if ($exceedsPerRetryBudget || $exceedsCallThrottleBudget) {
                    $retryBudgetExceeded = true;
                }

                $canRetryThisRequest = $willRetry && !$exceedsPerRetryBudget && !$exceedsCallThrottleBudget;

                if ($canRetryThisRequest) {
                    $lastRetryDelaySeconds = $effectiveWaitSeconds;
                }

                $entry = [
                    'attempt' => $attempt,
                    'http_status' => 429,
                    'retry_delay_ms' => $canRetryThisRequest ? (int) round($effectiveWaitSeconds * 1000) : 0,
                    'retry_after_used' => $retryAfterUsed,
                    'retry_after_seconds' => $parsedRetryAfter !== null ? round($parsedRetryAfter, 3) : null,
                    'retry_after_capped' => $parsed['capped'],
                    'shared_cooldown_active' => true,
                    'cooldown_registered_ms' => $lastCooldownRegisteredMs,
                    'effective_cooldown_ms' => (int) round($effectiveWaitSeconds * 1000),
                    'retry_budget_exceeded' => ($exceedsPerRetryBudget || $exceedsCallThrottleBudget),
                    'throttle_wait_ms' => $throttleResult['wait_ms'],
                    'exhausted' => !$canRetryThisRequest,
                ];
                $attemptHistory[] = $entry;

                if (!$canRetryThisRequest) {
                    if ($exceedsPerRetryBudget || $exceedsCallThrottleBudget) {
                        $this->scannerLogger->warning(
                            'API_RATE_LIMIT',
                            "HTTP 429 from {$endpoint}: shared cooldown ({$entry['effective_cooldown_ms']}ms) exceeds per-request retry budget; returning RATE_LIMITED without early retry.",
                            [
                                'endpoint' => $endpoint,
                                'http_method' => 'GET',
                                'response_status' => 429,
                                'symbol' => $symbol,
                                'batch_number' => $batchNumber,
                                'stage' => $stage,
                                'summary' => $entry,
                            ]
                        );
                    }
                    break;
                }

                $this->scannerLogger->warning('API_RETRY', "HTTP 429 from {$endpoint} on attempt {$attempt}; shared cooldown {$entry['cooldown_registered_ms']}ms active.", [
                    'endpoint' => $endpoint,
                    'http_method' => 'GET',
                    'response_status' => 429,
                    'symbol' => $symbol,
                    'batch_number' => $batchNumber,
                    'stage' => $stage,
                    'summary' => $entry,
                ]);

                // Cooldown wait executes atomically inside next attempt's rateLimiter->throttle($heartbeat)
                continue;
            }

            // 5xx or network failure: exponential backoff with jitter before reserving next slot
            $delaySeconds = $willRetry
                ? $this->calculateRetryDelaySeconds($attempt, 0.5, self::MAX_BACKOFF_SECONDS)
                : 0.0;

            if ($willRetry) {
                $lastRetryDelaySeconds = $delaySeconds;
            }

            $entry = [
                'attempt' => $attempt,
                'http_status' => $statusCode,
                'retry_delay_ms' => (int) round($delaySeconds * 1000),
                'retry_after_used' => false,
                'shared_cooldown_active' => !empty($throttleResult['cooldown_active']),
                'throttle_wait_ms' => $throttleResult['wait_ms'],
                'error' => $lastException?->getMessage(),
                'exhausted' => !$willRetry,
            ];
            $attemptHistory[] = $entry;

            if (!$willRetry) {
                break;
            }

            $this->scannerLogger->warning('API_RETRY', ($statusCode > 0 ? "HTTP {$statusCode}" : 'Network error') . " from {$endpoint} on attempt {$attempt}; retrying in {$entry['retry_delay_ms']}ms.", [
                'endpoint' => $endpoint,
                'http_method' => 'GET',
                'response_status' => $statusCode,
                'symbol' => $symbol,
                'batch_number' => $batchNumber,
                'stage' => $stage,
                'summary' => $entry,
            ]);

            $this->sleepSeconds($delaySeconds, $heartbeat);
        }

        $durationMs = (int) round((microtime(true) - $startTime) * 1000);
        $statusCode = $rateLimitedBeforeHttp ? 429 : ($response ? $response->status() : 0);
        $isSuccess = !$rateLimitedBeforeHttp && ($response ? $response->successful() : false);
        $errorMessage = null;

        if (!$isSuccess) {
            if ($rateLimitedBeforeHttp) {
                $lastAttemptEntry = $attemptHistory[count($attemptHistory) - 1] ?? [];
                $cooldownWasActive = !empty($lastAttemptEntry['shared_cooldown_active']);
                if ($cooldownWasActive) {
                    $remMs = (int) ($lastAttemptEntry['remaining_cooldown_ms'] ?? 0);
                    $errorMessage = "HTTP 429: Active shared cooldown exceeds remaining rate-limit wait budget ({$remMs}ms remaining).";
                } else {
                    $remMs = (int) ($lastAttemptEntry['remaining_wait_ms'] ?? 0);
                    $errorMessage = "HTTP 429: Sliding-window rate-limit wait exceeds remaining rate-limit wait budget ({$remMs}ms remaining).";
                }
            } else {
                if ($response) {
                    $bodySnippet = substr($this->redactErrorMessage(substr($response->body(), 0, 2000)), 0, 200);
                    $errorMessage = $this->redactErrorMessage("HTTP {$response->status()}: {$bodySnippet}");
                } else {
                    $errorMessage = $lastException
                        ? $this->redactErrorMessage($lastException->getMessage())
                        : 'Unknown error';
                }
            }
            $this->logError($errorMessage);
        }

        $summary = [
            'attempt_number' => $attempt,
            'max_attempts' => $this->retryCount + 1,
            'http_status' => $statusCode,
            'retry_delay_ms' => (int) round($lastRetryDelaySeconds * 1000),
            'retry_after_used' => $lastRetryAfterUsed,
            'retry_after_seconds' => $lastRetryAfterSeconds !== null ? round($lastRetryAfterSeconds, 3) : null,
            'retry_after_capped' => $lastRetryAfterCapped,
            'cooldown_registered_ms' => $lastCooldownRegisteredMs,
            'shared_cooldown_active' => $anyCooldownActive,
            'retry_budget_exceeded' => $retryBudgetExceeded,
            'attempts' => $attemptHistory,
        ];

        $this->scannerLogger->logApiCall(
            $endpoint,
            'GET',
            $params,
            null,
            $statusCode,
            $response ? $response->body() : null,
            $durationMs,
            $symbol,
            $batchNumber,
            $stage,
            $errorMessage,
            $summary
        );

        $this->logMarketData([
            'stock_scan_id' => $scanId,
            'endpoint' => $endpoint,
            'request_method' => 'GET',
            'status_code' => $statusCode,
            'duration_ms' => $durationMs,
            'symbols_requested' => $symbolsRequested,
            'is_success' => $isSuccess,
            'error_message' => $errorMessage,
            'metadata' => array_merge($extraMetadata, $summary),
        ]);

        if (!$isSuccess) {
            $status = match (true) {
                in_array($statusCode, [401, 403], true) => 'AUTH_REQUIRED',
                $statusCode === 429 => 'RATE_LIMITED',
                default => 'ERROR',
            };

            if ($status === 'AUTH_REQUIRED') {
                ScanSetting::set('groww_last_connection_status', 'AUTH_REQUIRED', 'market_data');
            }

            return [
                'success' => false,
                'status' => $status,
                'status_code' => $statusCode,
                'message' => $errorMessage,
                'response' => $response,
                'summary' => $summary,
            ];
        }

        return [
            'success' => true,
            'status' => 'OK',
            'status_code' => $statusCode,
            'message' => null,
            'response' => $response,
            'summary' => $summary,
        ];
    }

    protected function validateBoundedInt(string $key, mixed $rawValue, int $min, int $max, int $default): int
    {
        if (!is_numeric($rawValue) || (is_string($rawValue) && trim($rawValue) === '')) {
            $this->warnUnsafeConfig("Invalid non-numeric setting [{$key}] replaced with safe default {$default}.");
            return $default;
        }

        $intVal = (int) $rawValue;
        if ((float) $rawValue < $min) {
            $this->warnUnsafeConfig("Unsafe setting [{$key}={$rawValue}] below minimum {$min}; clamped to {$min}.");
            return $min;
        }

        if ($intVal > $max) {
            $this->warnUnsafeConfig("Unsafe setting [{$key}={$intVal}] exceeds maximum {$max}; clamped to {$max}.");
            return $max;
        }

        return $intVal;
    }

    protected function warnUnsafeConfig(string $message): void
    {
        Log::warning("[GrowwProvider] {$message}");
        try {
            $this->scannerLogger->warning('CONFIG', $message, ['stage' => 'CONFIG_VALIDATION']);
        } catch (Throwable) {
            // Do not fail construction if logger table is unavailable
        }
    }

    /**
     * Save, trim, encrypt, and invalidate cache for Groww API credentials.
     */
    public static function saveCredentials(?string $token, ?string $apiKey = null, ?string $apiSecret = null): void
    {
        app(GrowwCredentialService::class)->saveCredentials($token, $apiKey, $apiSecret);
    }

    public function getCredentialService(): GrowwCredentialService
    {
        return $this->credentialService;
    }

    public function refreshCredentialsFromStore(): self
    {
        $this->explicitTokenOverride = false;
        $this->credentialService->invalidateCache();
        $this->accessToken = $this->credentialService->getAccessToken();
        return $this;
    }

    public function getApiKey(): ?string
    {
        return $this->credentialService->getApiKey();
    }

    public function getApiSecret(): ?string
    {
        return $this->credentialService->getApiSecret();
    }

    public function setAccessToken(string $token): self
    {
        $trimmed = trim($token);
        $this->accessToken = $trimmed;
        $this->explicitTokenOverride = $trimmed !== '';
        return $this;
    }

    public function getAccessToken(): ?string
    {
        if (!$this->explicitTokenOverride) {
            $this->accessToken = $this->credentialService->getAccessToken();
        }
        return $this->accessToken;
    }

    /**
     * Determine whether $secret is a valid Base32 RFC 4648 TOTP secret (at least 16 Base32 chars).
     */
    protected function isValidBase32TotpSecret(string $secret): bool
    {
        $normalized = strtoupper(str_replace([' ', '-', '='], '', trim($secret)));

        return $normalized !== ''
            && strlen($normalized) >= 16
            && preg_match('/^[A-Z2-7]+$/', $normalized) === 1
            && strlen(TotpHelper::generate($normalized)) === 6;
    }

    protected function currentDailyExpiryCutoffIst(?Carbon $nowIst = null): Carbon
    {
        $now = ($nowIst ?? Carbon::now('Asia/Kolkata'))->copy()->timezone('Asia/Kolkata');
        $today6Am = Carbon::today('Asia/Kolkata')->setTime(6, 0, 0);

        return $now->gte($today6Am) ? $today6Am : $today6Am->copy()->subDay();
    }

    protected function isTokenTimestampWithinDailyWindow(?string $lastUpdateStr, ?Carbon $nowIst = null): bool
    {
        if (empty($lastUpdateStr)) {
            return false;
        }

        try {
            $updatedAt = Carbon::parse($lastUpdateStr, 'Asia/Kolkata');
        } catch (Throwable) {
            return false;
        }

        return $updatedAt->gte($this->currentDailyExpiryCutoffIst($nowIst));
    }

    /**
     * Acquire the shared Groww token-refresh lock cleanly with bounded waiting and optional heartbeat slices.
     * Returns ['acquired' => bool, 'lock' => \Illuminate\Contracts\Cache\Lock].
     *
     * @return array{acquired: bool, lock: mixed}
     */
    protected function acquireTokenRefreshLock(?callable $heartbeat = null, float $waitSeconds = 15.0): array
    {
        $lock = Cache::lock('groww_token_refresh_lock', 30);
        $acquired = false;

        try {
            $acquired = (bool) $lock->get();
            if (!$acquired && $waitSeconds > 0.0) {
                $deadline = $this->currentClockTimestamp() + $waitSeconds;
                while (!$acquired && $this->currentClockTimestamp() < $deadline) {
                    if ($heartbeat !== null) {
                        $heartbeat();
                    }
                    $slice = min(0.25, max(0.01, $deadline - $this->currentClockTimestamp()));
                    $this->sleepSeconds($slice, $heartbeat);
                    $acquired = (bool) $lock->get();
                }
            }
        } catch (RecoveryLockException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::warning('[GrowwProvider] Token refresh lock inspection failed: ' . $this->redactErrorMessage($e->getMessage()));
            return ['acquired' => false, 'lock' => null];
        }

        return ['acquired' => $acquired, 'lock' => $lock];
    }

    /**
     * Programmatically generate and encrypt a daily Groww Bearer access token
     * using Groww TOTP authentication (preferred when Base32 TOTP secret is configured)
     * or Approval authentication for explicit approval secrets.
     */
    public function generateAccessTokenFromCredentials(
        ?string $apiKey = null,
        ?string $apiSecret = null,
        ?callable $heartbeat = null
    ): array {
        $resolved = $this->credentialService->resolveCredentials();
        $useExplicit = ($apiKey !== null || $apiSecret !== null);
        $key = trim((string) ($apiKey ?? $resolved['api_key'] ?? ''));
        $secret = trim((string) ($apiSecret ?? $resolved['api_secret'] ?? ''));

        if ($key === '' || $secret === '') {
            if (!$useExplicit) {
                $this->credentialService->logCredentialAvailability('TOKEN_EXCHANGE_PRECHECK', $resolved);
            }
            $message = $resolved['db_decryption_error'] && !$useExplicit
                ? 'Stored Groww API credentials could not be decrypted. Please re-enter and save your Groww API Key and Secret Token.'
                : ($key === '' && $secret === ''
                    ? 'Groww API Key and Secret Token are required to generate an access token.'
                    : ($key === ''
                        ? 'Groww API Key is missing. Both API Key and Secret Token are required.'
                        : 'Groww API Secret Token is missing. Both API Key and Secret Token are required.'));

            return [
                'success' => false,
                'status' => 'AUTH_REQUIRED',
                'error_category' => GrowwCredentialService::ERROR_MISSING_CREDENTIALS,
                'retryable' => false,
                'message' => $message,
            ];
        }

        $lockState = $this->acquireTokenRefreshLock($heartbeat, 15.0);
        if (!$lockState['acquired']) {
            return [
                'success' => false,
                'status' => 'AUTH_REQUIRED',
                'error_category' => GrowwCredentialService::ERROR_AUTH_ENDPOINT,
                'retryable' => true,
                'message' => 'Groww token refresh lock busy; timed out waiting to acquire token generation lock.',
            ];
        }

        try {
            if (!$useExplicit) {
                $latest = $this->credentialService->resolveCredentials();
                $this->credentialService->logCredentialAvailability('TOKEN_EXCHANGE', $latest);
                $key = trim((string) ($latest['api_key'] ?? ''));
                $secret = trim((string) ($latest['api_secret'] ?? ''));
                if ($key === '' || $secret === '') {
                    return [
                        'success' => false,
                        'status' => 'AUTH_REQUIRED',
                        'error_category' => GrowwCredentialService::ERROR_MISSING_CREDENTIALS,
                        'retryable' => false,
                        'message' => 'Groww API Key and Secret Token are missing in persisted storage.',
                    ];
                }
            }

            return $this->executeTokenExchange($key, $secret, $heartbeat);
        } finally {
            if ($lockState['lock'] !== null) {
                try {
                    $lockState['lock']->release();
                } catch (Throwable) {
                    // Best-effort cleanup
                }
            }
        }
    }

    /**
     * Execute the authenticated /v1/token/api/access token exchange while caller holds groww_token_refresh_lock.
     */
    protected function executeTokenExchange(
        string $key,
        string $secret,
        ?callable $heartbeat = null
    ): array {
        $isStaticOtp = preg_match('/^\d{6}$/', $secret) === 1;
        $isBase32Totp = !$isStaticOtp && $this->isValidBase32TotpSecret($secret);
        $isTotpFlow = $isStaticOtp || $isBase32Totp;
        $totp = $isStaticOtp ? $secret : ($isBase32Totp ? TotpHelper::generate($secret) : null);

        $endpoint = '/v1/token/api/access';

        try {
            if ($isTotpFlow && !empty($totp)) {
                // TOTP Flow ONLY: never fall back to Approval authentication if a valid TOTP credential fails
                $response = Http::baseUrl($this->baseUrl)
                    ->timeout($this->timeout)
                    ->withHeaders([
                        'Authorization' => 'Bearer ' . $key,
                        'Content-Type' => 'application/json',
                        'Accept' => 'application/json',
                        'X-API-VERSION' => '1.0',
                    ])
                    ->post($endpoint, [
                        'key_type' => 'totp',
                        'totp' => (string) $totp,
                    ]);
                if ($heartbeat !== null) {
                    $heartbeat();
                }
            } else {
                // Explicit Approval Flow (for non-TOTP approval secrets)
                $timestamp = (string) time();
                $checksum = hash('sha256', $secret . $timestamp);

                $response = Http::baseUrl($this->baseUrl)
                    ->timeout($this->timeout)
                    ->withHeaders([
                        'Authorization' => 'Bearer ' . $key,
                        'Content-Type' => 'application/json',
                        'Accept' => 'application/json',
                        'X-API-VERSION' => '1.0',
                    ])
                    ->post($endpoint, [
                        'key_type' => 'approval',
                        'checksum' => $checksum,
                        'timestamp' => $timestamp,
                    ]);
                if ($heartbeat !== null) {
                    $heartbeat();
                }
            }

            if ($response->successful()) {
                $data = $response->json();
                $token = $data['token'] ?? $data['access_token'] ?? $data['data']['token'] ?? $data['data']['access_token'] ?? null;

                if (!empty($token)) {
                    $trimmedToken = trim((string) $token);
                    $this->credentialService->saveCredentials($trimmedToken, $key, $secret);
                    $this->accessToken = $trimmedToken;
                    $this->explicitTokenOverride = false;
                    ScanSetting::set('groww_last_connection_status', 'CONNECTED', 'market_data');
                    ScanSetting::set('groww_last_token_update', Carbon::now('Asia/Kolkata')->toDateTimeString(), 'market_data');
                    ScanSetting::set('groww_last_api_error', null, 'market_data');

                    return [
                        'success' => true,
                        'status' => 'CONNECTED',
                        'error_category' => null,
                        'retryable' => false,
                        'message' => 'Groww access token generated successfully using ' . ($isTotpFlow ? 'TOTP authentication.' : 'API Key & Approval Secret.'),
                        'token' => $trimmedToken,
                    ];
                }

                $this->logError('Groww token endpoint returned HTTP ' . $response->status() . ' without access token.');
                ScanSetting::set('groww_last_connection_status', 'AUTH_REQUIRED', 'market_data');
                return [
                    'success' => false,
                    'status' => 'AUTH_REQUIRED',
                    'error_category' => GrowwCredentialService::ERROR_AUTH_ENDPOINT,
                    'retryable' => false,
                    'message' => 'Groww authentication endpoint succeeded without returning a Bearer token.',
                ];
            }

            $errorMsg = $this->redactErrorMessage($this->extractErrorMessage($response));
            if (!empty($totp)) {
                $errorMsg = str_replace((string) $totp, '[REDACTED_TOTP]', $errorMsg);
            }

            // Give user friendly instructions if session approval is required on Groww
            if (!$isTotpFlow && (stripos($errorMsg, 'approval required') !== false || stripos($errorMsg, 'Session approval') !== false)) {
                $errorMsg = 'Session approval required: Please approve the API login request in your Groww mobile app or Groww Web, then click "⚡ Auto-Generate Token".';
            }

            $httpStatus = $response->status();
            $isRetryable = $response->serverError() || $httpStatus === 429;
            $errorCategory = in_array($httpStatus, [400, 401, 403], true)
                ? GrowwCredentialService::ERROR_INVALID_CREDENTIALS
                : GrowwCredentialService::ERROR_AUTH_ENDPOINT;

            $this->logError("Groww token generation notice ({$httpStatus}): {$errorMsg}");
            ScanSetting::set('groww_last_connection_status', 'AUTH_REQUIRED', 'market_data');
            ScanSetting::set('groww_last_api_error', substr($errorMsg, 0, 500), 'market_data');

            return [
                'success' => false,
                'status' => 'AUTH_REQUIRED',
                'error_category' => $errorCategory,
                'retryable' => $isRetryable,
                'message' => $errorMsg,
            ];
        } catch (RecoveryLockException $e) {
            throw $e;
        } catch (Throwable $e) {
            if ($heartbeat !== null) {
                $heartbeat();
            }
            $msg = $this->redactErrorMessage((string) $e->getMessage());
            if (!empty($totp)) {
                $msg = str_replace((string) $totp, '[REDACTED_TOTP]', $msg);
            }
            $this->logError("Exception during Groww token generation: {$msg}");
            ScanSetting::set('groww_last_connection_status', 'AUTH_REQUIRED', 'market_data');
            ScanSetting::set('groww_last_api_error', substr($msg, 0, 500), 'market_data');

            return [
                'success' => false,
                'status' => 'AUTH_REQUIRED',
                'error_category' => GrowwCredentialService::ERROR_NETWORK,
                'retryable' => true,
                'message' => "Connection error during token generation: {$msg}",
            ];
        }
    }

    /**
     * Safely extract a clean string error message from a Groww API response.
     */
    public function extractErrorMessage(?Response $response): string
    {
        if (!$response) {
            return 'No response received from Groww API.';
        }

        try {
            $data = $response->json();
            if (is_array($data)) {
                if (isset($data['error']) && is_array($data['error'])) {
                    return (string) ($data['error']['errorMessage'] ?? $data['error']['message'] ?? json_encode($data['error']));
                }
                if (isset($data['error']) && is_string($data['error'])) {
                    return $data['error'];
                }
                if (isset($data['message'])) {
                    return is_string($data['message']) ? $data['message'] : json_encode($data['message']);
                }
            }
        } catch (Throwable) {
            // Not JSON
        }

        $body = $response->body();
        return is_string($body) && !empty($body) ? substr($body, 0, 500) : 'Authentication rejected by Groww API';
    }

    /**
     * Check whether Groww access token is present and valid within the daily 06:00 AM IST window.
     * If missing or expired, uses a shared cache lock and double-checked DB re-read before generating
     * a new token so concurrent workers never race on /v1/token/api/access.
     */
    public function checkTokenStatus(?callable $heartbeat = null): array
    {
        $resolved = $this->credentialService->resolveCredentials();
        if (!$this->explicitTokenOverride) {
            $this->accessToken = $resolved['access_token'];
        }

        $lastUpdateStr = $resolved['last_token_update'];
        $timestampValid = $lastUpdateStr !== null && $lastUpdateStr !== '' && $this->isTokenTimestampWithinDailyWindow($lastUpdateStr);
        $missingTimestampWithKeys = !$this->explicitTokenOverride
            && empty($lastUpdateStr)
            && !empty($this->accessToken)
            && $resolved['has_api_key']
            && $resolved['has_api_secret'];
        $revokedTokenWithKeys = !$this->explicitTokenOverride
            && ($resolved['last_connection_status'] ?? null) === 'AUTH_REQUIRED'
            && $resolved['has_api_key']
            && $resolved['has_api_secret'];

        $needsRefresh = empty($this->accessToken)
            || ($lastUpdateStr !== null && $lastUpdateStr !== '' && !$timestampValid)
            || $missingTimestampWithKeys
            || $revokedTokenWithKeys;

        if (!$needsRefresh) {
            return [
                'status' => 'VALID',
                'error_category' => null,
                'message' => 'Token configured and within daily validity window.',
                'valid' => true,
            ];
        }

        $lockState = $this->acquireTokenRefreshLock($heartbeat, 15.0);

        if (!$lockState['acquired']) {
            // Lock timed out: recheck DB once in case peer completed renewal; never treat an expired token as valid
            $freshCreds = $this->credentialService->resolveCredentials();
            $freshToken = $freshCreds['access_token'];
            $freshUpdated = $freshCreds['last_token_update'];
            $freshRevoked = ($freshCreds['last_connection_status'] ?? null) === 'AUTH_REQUIRED';
            if (!$freshRevoked && !empty($freshToken) && $this->isTokenTimestampWithinDailyWindow($freshUpdated)) {
                $this->accessToken = $freshToken;
                $this->explicitTokenOverride = false;
                return [
                    'status' => 'VALID',
                    'error_category' => null,
                    'message' => 'Groww token renewed by concurrent worker.',
                    'valid' => true,
                ];
            }

            return [
                'status' => 'AUTH_REQUIRED',
                'error_category' => GrowwCredentialService::ERROR_AUTH_ENDPOINT,
                'retryable' => true,
                'message' => 'Groww token refresh lock busy; timed out waiting for concurrent token renewal.',
                'valid' => false,
            ];
        }

        try {
            // Re-read credentials & token timestamp inside lock before calling Groww API
            $freshCreds = $this->credentialService->resolveCredentials();
            $this->credentialService->logCredentialAvailability('TOKEN_STATUS_CHECK', $freshCreds);

            $freshToken = $freshCreds['access_token'];
            $freshUpdated = $freshCreds['last_token_update'];
            $freshRevoked = ($freshCreds['last_connection_status'] ?? null) === 'AUTH_REQUIRED';
            if (!$freshRevoked && !empty($freshToken) && $this->isTokenTimestampWithinDailyWindow($freshUpdated)) {
                $this->accessToken = $freshToken;
                $this->explicitTokenOverride = false;
                return [
                    'status' => 'VALID',
                    'error_category' => null,
                    'message' => 'Groww token already renewed within current daily validity window.',
                    'valid' => true,
                ];
            }

            $apiKey = trim((string) ($freshCreds['api_key'] ?? ''));
            $apiSecret = trim((string) ($freshCreds['api_secret'] ?? ''));

            if ($apiKey !== '' && $apiSecret !== '') {
                $exchange = $this->executeTokenExchange($apiKey, $apiSecret, $heartbeat);
                if ($exchange['success']) {
                    return [
                        'status' => 'VALID',
                        'error_category' => null,
                        'message' => 'Groww token automatically renewed for today using stored credentials.',
                        'valid' => true,
                    ];
                }

                return [
                    'status' => 'AUTH_REQUIRED',
                    'error_category' => $exchange['error_category'] ?? GrowwCredentialService::ERROR_AUTH_ENDPOINT,
                    'retryable' => (bool) ($exchange['retryable'] ?? false),
                    'message' => $exchange['message'],
                    'valid' => false,
                ];
            }

            if ($freshCreds['db_decryption_error']) {
                return [
                    'status' => 'AUTH_REQUIRED',
                    'error_category' => GrowwCredentialService::ERROR_MISSING_CREDENTIALS,
                    'retryable' => false,
                    'message' => 'Stored Groww API credentials could not be decrypted. Please re-enter and save your Groww API Key and Secret Token.',
                    'valid' => false,
                ];
            }

            if (empty($this->accessToken)) {
                return [
                    'status' => 'AUTH_REQUIRED',
                    'error_category' => GrowwCredentialService::ERROR_MISSING_CREDENTIALS,
                    'retryable' => false,
                    'message' => 'Groww credentials are not configured. Please enter your Groww API Key and Secret Token.',
                    'valid' => false,
                ];
            }

            return [
                'status' => 'AUTH_REQUIRED',
                'error_category' => GrowwCredentialService::ERROR_MISSING_CREDENTIALS,
                'retryable' => false,
                'message' => 'Groww access token expired at 06:00 AM IST. Re-authentication required.',
                'valid' => false,
                'expired_at' => $this->currentDailyExpiryCutoffIst()->toIso8601String(),
            ];
        } finally {
            if ($lockState['lock'] !== null) {
                try {
                    $lockState['lock']->release();
                } catch (Throwable) {
                    // Best-effort cleanup
                }
            }
        }
    }

    /**
     * Build the authenticated HTTP client with official required headers.
     */
    protected function client(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->timeout($this->timeout)
            ->withHeaders([
                'Authorization' => 'Bearer ' . $this->accessToken,
                'Accept' => 'application/json',
                'X-API-VERSION' => '1.0',
            ]);
    }

    /**
     * Fetch single instrument live quote.
     */
    public function getQuote(
        string $symbol,
        string $segment = 'CASH',
        string $exchange = 'NSE',
        ?int $scanId = null,
        ?callable $heartbeat = null
    ): array {
        $tokenCheck = $this->checkTokenStatus($heartbeat);
        if (!$tokenCheck['valid']) {
            return [
                'success' => false,
                'status' => $tokenCheck['status'],
                'message' => $tokenCheck['message'],
                'data' => null,
            ];
        }

        $endpoint = '/v1/live-data/quote';
        $params = [
            'exchange' => $exchange,
            'segment' => $segment,
            'trading_symbol' => $symbol,
        ];

        $result = $this->executeAuthenticatedRequest(
            endpoint: $endpoint,
            params: $params,
            symbol: $symbol,
            batchNumber: null,
            stage: null,
            symbolsRequested: 1,
            scanId: $scanId,
            extraMetadata: ['symbol' => $symbol, 'segment' => $segment, 'exchange' => $exchange],
            heartbeat: $heartbeat,
            nonRetryableStatuses: [401, 403, 404]
        );

        if (!$result['success'] || !$result['response']) {
            return [
                'success' => false,
                'status' => $result['status'],
                'status_code' => $result['status_code'],
                'message' => $result['message'],
                'data' => null,
            ];
        }

        $json = $result['response']->json();
        if (!is_array($json)) {
            return [
                'success' => false,
                'status' => 'INVALID_PAYLOAD',
                'status_code' => $result['status_code'],
                'message' => 'Groww returned invalid JSON payload.',
                'data' => null,
            ];
        }

        $data = $this->normalizeQuoteData($json, $symbol);

        ScanSetting::set('groww_last_connection_status', 'CONNECTED', 'market_data');
        ScanSetting::set('groww_last_successful_connection', Carbon::now('Asia/Kolkata')->toDateTimeString(), 'market_data');

        return [
            'success' => true,
            'status' => 'OK',
            'status_code' => $result['status_code'],
            'data' => $data,
        ];
    }

    /**
     * Batch fetch quotes for multiple symbols with deduplication and rate limits.
     */
    public function getQuotes(
        array $symbols,
        string $segment = 'CASH',
        string $exchange = 'NSE',
        ?int $scanId = null,
        ?callable $heartbeat = null
    ): array {
        $uniqueSymbols = array_values(array_unique(array_filter($symbols)));
        $results = [];

        foreach ($uniqueSymbols as $symbol) {
            if ($heartbeat !== null) {
                $heartbeat();
            }
            $quoteResult = $heartbeat !== null
                ? $this->getQuote($symbol, $segment, $exchange, $scanId, $heartbeat)
                : $this->getQuote($symbol, $segment, $exchange, $scanId);
            $results[$symbol] = $quoteResult;
        }

        return $results;
    }

    /**
     * Normalize and validate documented Groww quote response fields.
     */
    protected function normalizeQuoteData(array $payload, string $symbol): array
    {
        // Groww API returns fields directly or wrapped under root 'payload' key
        $data = (isset($payload['payload']) && is_array($payload['payload'])) ? $payload['payload'] : $payload;

        $lastPrice = isset($data['last_price']) && is_numeric($data['last_price']) ? (float) $data['last_price'] : null;
        $dayChange = isset($data['day_change']) && is_numeric($data['day_change']) ? (float) $data['day_change'] : null;
        $dayChangePerc = isset($data['day_change_perc']) && is_numeric($data['day_change_perc']) ? (float) $data['day_change_perc'] : null;
        $lastTradeTime = $data['last_trade_time'] ?? null;
        $openInterest = isset($data['open_interest']) && is_numeric($data['open_interest']) ? (float) $data['open_interest'] : null;
        $prevOI = isset($data['previous_open_interest']) && is_numeric($data['previous_open_interest']) ? (float) $data['previous_open_interest'] : null;
        $oiChangeRaw = isset($data['oi_day_change']) && is_numeric($data['oi_day_change']) ? (float) $data['oi_day_change'] : null;
        // Groww returns open_interest & previous_open_interest in lots, while oi_day_change is scaled by (lot_size / 100).
        // Compute oi_day_change in lots whenever both current and previous session OI are present.
        $oiChange = ($openInterest !== null && $prevOI !== null) ? ($openInterest - $prevOI) : $oiChangeRaw;
        $oiChangePerc = isset($data['oi_day_change_percentage']) && is_numeric($data['oi_day_change_percentage'])
            ? (float) $data['oi_day_change_percentage']
            : (($prevOI !== null && $prevOI > 0 && $oiChange !== null) ? (($oiChange / $prevOI) * 100.0) : null);
        $volume = isset($data['volume']) && is_numeric($data['volume']) ? (int) $data['volume'] : null;

        return [
            'symbol' => $symbol,
            'last_price' => $lastPrice,
            'day_change' => $dayChange,
            'day_change_perc' => $dayChangePerc,
            'last_trade_time' => $lastTradeTime,
            'open_interest' => $openInterest,
            'previous_open_interest' => $prevOI,
            'oi_day_change' => $oiChange,
            'raw_oi_day_change' => $oiChangeRaw,
            'oi_day_change_percentage' => $oiChangePerc,
            'volume' => $volume,
            'is_valid_coverage' => ($dayChangePerc !== null),
            'raw' => $payload,
        ];
    }

    /**
     * Fetch Bulk LTP for up to 50 instruments per request.
     */
    public function getBulkLtp(
        array $symbols,
        string $segment = 'CASH',
        string $exchange = 'NSE',
        ?int $scanId = null,
        ?callable $heartbeat = null
    ): array {
        $tokenCheck = $this->checkTokenStatus($heartbeat);
        if (!$tokenCheck['valid']) {
            return [
                'success' => false,
                'status' => $tokenCheck['status'],
                'message' => $tokenCheck['message'],
                'data' => [],
                'total_batches' => 0,
                'failed_batches' => 0,
                'errors' => [],
            ];
        }

        $unique = array_values(array_unique(array_filter($symbols)));
        $chunks = array_chunk($unique, 50); // Groww max 50 per batch
        $totalBatches = count($chunks);
        $allResults = [];
        $failedBatches = 0;
        $batchErrors = [];
        $lastFailStatus = 'ERROR';

        foreach ($chunks as $chunkIndex => $chunk) {
            if ($heartbeat !== null) {
                $heartbeat();
            }

            $endpoint = '/v1/live-data/ltp';
            $formattedSymbols = array_map(function ($s) use ($exchange) {
                return str_starts_with($s, $exchange . '_') ? $s : ($exchange . '_' . $s);
            }, $chunk);
            $params = [
                'segment' => $segment,
                'exchange_symbols' => implode(',', $formattedSymbols),
            ];

            $result = $this->executeAuthenticatedRequest(
                endpoint: $endpoint,
                params: $params,
                symbol: null,
                batchNumber: $chunkIndex + 1,
                stage: null,
                symbolsRequested: count($chunk),
                scanId: $scanId,
                extraMetadata: ['batch_number' => $chunkIndex + 1, 'segment' => $segment, 'exchange' => $exchange],
                heartbeat: $heartbeat
            );

            if (!$result['success'] || !$result['response']) {
                $failedBatches++;
                $lastFailStatus = $result['status'];
                $batchErrors[$chunkIndex] = $result['message'] ?: "Batch " . ($chunkIndex + 1) . " failed";
                if ($result['status'] === 'AUTH_REQUIRED') {
                    break;
                }
                continue;
            }

            $json = $result['response']->json();
            $data = (isset($json['payload']) && is_array($json['payload'])) ? $json['payload'] : $json;
            if (!is_array($data)) {
                $failedBatches++;
                $lastFailStatus = 'INVALID_PAYLOAD';
                $batchErrors[$chunkIndex] = "Batch " . ($chunkIndex + 1) . " returned invalid JSON payload.";
                continue;
            }

            $exchangePrefix = $exchange . '_';
            foreach ($data as $key => $item) {
                $keyStr = (string) $key;
                $cleanSymbol = str_starts_with($keyStr, $exchangePrefix)
                    ? substr($keyStr, strlen($exchangePrefix))
                    : $keyStr;
                if (is_numeric($item)) {
                    $allResults[$cleanSymbol] = ['trading_symbol' => $cleanSymbol, 'last_price' => (float) $item];
                } elseif (is_array($item)) {
                    $sym = $item['trading_symbol'] ?? $cleanSymbol;
                    $allResults[$sym] = $item;
                }
            }
        }

        if ($failedBatches > 0) {
            $status = count($allResults) > 0 ? 'PARTIAL_FAILURE' : $lastFailStatus;
            $message = sprintf(
                'Bulk LTP completed with %d/%d failed batch(es): %s',
                $failedBatches,
                $totalBatches,
                implode('; ', array_slice($batchErrors, 0, 3))
            );

            return [
                'success' => false,
                'status' => $status,
                'message' => $message,
                'data' => $allResults,
                'total_batches' => $totalBatches,
                'failed_batches' => $failedBatches,
                'errors' => $batchErrors,
            ];
        }

        return [
            'success' => true,
            'status' => 'OK',
            'data' => $allResults,
            'total_batches' => $totalBatches,
            'failed_batches' => 0,
            'errors' => [],
        ];
    }

    /**
     * Fetch historical OHLCV candles from Groww Trade API (/v1/historical/candles).
     *
     * @param string $growwSymbol Groww symbol (e.g., NSE-RELIANCE)
     * @param string $startTime Format: yyyy-MM-dd HH:mm:ss (IST)
     * @param string $endTime Format: yyyy-MM-dd HH:mm:ss (IST)
     * @param string $candleInterval e.g., '5minute', '1day'
     */
    public function getHistoricalCandles(
        string $growwSymbol,
        string $startTime,
        string $endTime,
        string $candleInterval = '5minute',
        string $segment = 'CASH',
        string $exchange = 'NSE',
        ?int $scanId = null,
        ?callable $heartbeat = null
    ): array {
        $tokenCheck = $this->checkTokenStatus($heartbeat);
        if (!$tokenCheck['valid']) {
            return [
                'success' => false,
                'status' => $tokenCheck['status'],
                'status_code' => 401,
                'message' => $tokenCheck['message'],
                'candles' => [],
            ];
        }

        $endpoint = '/v1/historical/candles';
        $params = [
            'exchange' => $exchange,
            'segment' => $segment,
            'groww_symbol' => $growwSymbol,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'candle_interval' => $candleInterval,
        ];

        $result = $this->executeAuthenticatedRequest(
            endpoint: $endpoint,
            params: $params,
            symbol: $growwSymbol,
            batchNumber: null,
            stage: 'INTRADAY_HISTORICAL_CANDLES',
            symbolsRequested: 1,
            scanId: $scanId,
            extraMetadata: [
                'groww_symbol' => $growwSymbol,
                'segment' => $segment,
                'exchange' => $exchange,
                'candle_interval' => $candleInterval,
            ],
            heartbeat: $heartbeat
        );

        if (!$result['success'] || !$result['response']) {
            return [
                'success' => false,
                'status' => $result['status'],
                'status_code' => $result['status_code'],
                'message' => $result['message'],
                'candles' => [],
            ];
        }

        $json = $result['response']->json();
        if (!is_array($json)) {
            return [
                'success' => false,
                'status' => 'INVALID_PAYLOAD',
                'status_code' => $result['status_code'],
                'message' => 'Groww historical candles response is not valid JSON.',
                'candles' => [],
            ];
        }

        $envelopeStatus = strtoupper(trim((string) ($json['status'] ?? '')));
        if (in_array($envelopeStatus, ['FAILURE', 'FAILED', 'ERROR'], true)) {
            $envelopeMsg = $this->redactErrorMessage($this->extractErrorMessage($result['response']));
            return [
                'success' => false,
                'status' => 'INVALID_PAYLOAD',
                'status_code' => $result['status_code'],
                'message' => "Groww historical candles response indicated {$envelopeStatus}: {$envelopeMsg}",
                'candles' => [],
            ];
        }

        if (array_key_exists('payload', $json)) {
            if (!is_array($json['payload'])) {
                return [
                    'success' => false,
                    'status' => 'INVALID_PAYLOAD',
                    'status_code' => $result['status_code'],
                    'message' => 'Groww historical candles response has non-array payload.',
                    'candles' => [],
                ];
            }
            $payload = $json['payload'];
        } else {
            $payload = $json;
        }

        if (!array_key_exists('candles', $payload) || !is_array($payload['candles'])) {
            return [
                'success' => false,
                'status' => 'INVALID_PAYLOAD',
                'status_code' => $result['status_code'],
                'message' => 'Groww historical candles response is missing a valid candles array.',
                'candles' => [],
            ];
        }

        $rawCandles = $payload['candles'];

        return [
            'success' => true,
            'status' => 'OK',
            'status_code' => $result['status_code'],
            'candles' => $rawCandles,
            'raw' => $json,
        ];
    }

    /**
     * Fetch OHLC for an instrument.
     */
    public function getOhlc(
        string $symbol,
        string $segment = 'CASH',
        string $exchange = 'NSE',
        ?int $scanId = null,
        ?callable $heartbeat = null
    ): ?array {
        $tokenCheck = $this->checkTokenStatus($heartbeat);
        if (!$tokenCheck['valid']) {
            return null;
        }

        $endpoint = '/v1/live-data/ohlc';
        $formattedSymbol = str_starts_with($symbol, $exchange . '_') ? $symbol : ($exchange . '_' . $symbol);
        $params = [
            'exchange' => $exchange,
            'segment' => $segment,
            'trading_symbol' => $symbol,
            'exchange_symbols' => $formattedSymbol,
        ];

        $result = $this->executeAuthenticatedRequest(
            endpoint: $endpoint,
            params: $params,
            symbol: $symbol,
            batchNumber: null,
            stage: null,
            symbolsRequested: 1,
            scanId: $scanId,
            extraMetadata: ['symbol' => $symbol, 'segment' => $segment, 'exchange' => $exchange],
            heartbeat: $heartbeat
        );

        if (!$result['success'] || !$result['response']) {
            return null;
        }

        $json = $result['response']->json();
        if (!is_array($json)) {
            return null;
        }

        return (isset($json['payload']) && is_array($json['payload'])) ? $json['payload'] : $json;
    }

    /**
     * Download and parse Groww public instrument master CSV.
     * Dynamic header detection: does not assume column order.
     */
    public function syncInstrumentMaster(?string $csvPathOrUrl = null): array
    {
        $url = $csvPathOrUrl ?? 'https://growwapi-assets.groww.in/instruments/instrument.csv';
        $startTime = microtime(true);

        $tempFile = null;
        if (filter_var($url, FILTER_VALIDATE_URL)) {
            $response = Http::timeout(60)->get($url);
            if (!$response->successful()) {
                $error = "Failed to download instrument CSV from {$url}. HTTP {$response->status()}";
                $this->logError($error);
                return ['success' => false, 'message' => $error, 'imported' => 0];
            }
            $tempFile = tempnam(sys_get_temp_dir(), 'groww_inst_');
            file_put_contents($tempFile, $response->body());
            $handle = fopen($tempFile, 'r');
        } else {
            if (!file_exists($url)) {
                return ['success' => false, 'message' => "CSV file not found: {$url}", 'imported' => 0];
            }
            $handle = fopen($url, 'r');
        }

        if (!$handle) {
            return ['success' => false, 'message' => 'Unable to open CSV handle.', 'imported' => 0];
        }

        $headerRow = fgetcsv($handle);
        if (!$headerRow) {
            fclose($handle);
            if ($tempFile && file_exists($tempFile)) unlink($tempFile);
            return ['success' => false, 'message' => 'Empty CSV file.', 'imported' => 0];
        }

        // Map column names dynamically (case-insensitive trim)
        $columnMap = [];
        foreach ($headerRow as $index => $col) {
            $clean = strtolower(trim($col));
            $columnMap[$clean] = $index;
        }

        // Verify required columns
        $requiredCols = ['exchange', 'trading_symbol', 'segment'];
        foreach ($requiredCols as $rc) {
            if (!isset($columnMap[$rc])) {
                fclose($handle);
                if ($tempFile && file_exists($tempFile)) unlink($tempFile);
                return ['success' => false, 'message' => "Missing required CSV column: {$rc}", 'imported' => 0];
            }
        }

        $now = Carbon::now('Asia/Kolkata');
        $batch = [];
        $totalProcessed = 0;
        $totalImported = 0;

        while (($row = fgetcsv($handle)) !== false) {
            $totalProcessed++;
            if (empty($row) || count($row) < count($requiredCols)) {
                continue;
            }

            $exchange = strtoupper(trim($row[$columnMap['exchange']] ?? ''));
            // Filter NSE instruments only as per specification
            if ($exchange !== 'NSE') {
                continue;
            }

            $segment = strtoupper(trim($row[$columnMap['segment']] ?? ''));
            $tradingSymbol = trim($row[$columnMap['trading_symbol']] ?? '');
            if (empty($tradingSymbol)) {
                continue;
            }

            $growwSymbol = isset($columnMap['groww_symbol']) ? trim($row[$columnMap['groww_symbol']] ?? '') : null;
            $instrumentType = isset($columnMap['instrument_type']) ? strtoupper(trim($row[$columnMap['instrument_type']] ?? '')) : null;
            $series = isset($columnMap['series']) ? trim($row[$columnMap['series']] ?? '') : null;
            $underlyingSymbol = isset($columnMap['underlying_symbol']) ? trim($row[$columnMap['underlying_symbol']] ?? '') : null;

            $expiryDate = null;
            if (isset($columnMap['expiry_date']) && !empty($row[$columnMap['expiry_date']])) {
                try {
                    $expiryDate = Carbon::parse($row[$columnMap['expiry_date']])->toDateString();
                } catch (Throwable) {
                    $expiryDate = null;
                }
            }

            $strikePrice = null;
            if (isset($columnMap['strike_price']) && is_numeric($row[$columnMap['strike_price']])) {
                $strikePrice = (float) $row[$columnMap['strike_price']];
            }

            $batch[] = [
                'exchange' => $exchange,
                'segment' => $segment,
                'trading_symbol' => $tradingSymbol,
                'groww_symbol' => $growwSymbol,
                'instrument_type' => $instrumentType,
                'series' => $series,
                'underlying_symbol' => $underlyingSymbol ?: null,
                'expiry_date' => $expiryDate,
                'strike_price' => $strikePrice,
                'is_active' => true,
                'last_synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (count($batch) >= 500) {
                MarketInstrument::upsert(
                    $batch,
                    ['exchange', 'segment', 'trading_symbol'],
                    ['groww_symbol', 'instrument_type', 'series', 'underlying_symbol', 'expiry_date', 'strike_price', 'is_active', 'last_synced_at', 'updated_at']
                );
                $totalImported += count($batch);
                $batch = [];
            }
        }

        if (count($batch) > 0) {
            MarketInstrument::upsert(
                $batch,
                ['exchange', 'segment', 'trading_symbol'],
                ['groww_symbol', 'instrument_type', 'series', 'underlying_symbol', 'expiry_date', 'strike_price', 'is_active', 'last_synced_at', 'updated_at']
            );
            $totalImported += count($batch);
        }

        fclose($handle);
        if ($tempFile && file_exists($tempFile)) {
            unlink($tempFile);
        }

        $durationMs = (int) round((microtime(true) - $startTime) * 1000);
        ScanSetting::set('groww_last_master_sync', $now->toDateTimeString(), 'market_data');

        return [
            'success' => true,
            'message' => "Successfully processed {$totalProcessed} rows and imported {$totalImported} NSE instruments.",
            'total_processed' => $totalProcessed,
            'imported' => $totalImported,
            'duration_ms' => $durationMs,
        ];
    }

    /**
     * Provider health-check button / probe method.
     */
    public function testConnection(): array
    {
        $tokenCheck = $this->checkTokenStatus();
        if (!$tokenCheck['valid']) {
            ScanSetting::set('groww_last_connection_status', $tokenCheck['status'], 'market_data');
            return [
                'success' => false,
                'status' => $tokenCheck['status'],
                'message' => $tokenCheck['message'],
            ];
        }

        // Test with RELIANCE CASH equity quote
        $quoteRes = $this->getQuote('RELIANCE', 'CASH', 'NSE');

        if ($quoteRes['success']) {
            ScanSetting::set('groww_last_connection_status', 'CONNECTED', 'market_data');
            ScanSetting::set('groww_last_successful_connection', Carbon::now('Asia/Kolkata')->toDateTimeString(), 'market_data');
            return [
                'success' => true,
                'status' => 'CONNECTED',
                'message' => 'Groww API is connected and responding with valid quotes.',
                'sample' => [
                    'symbol' => 'RELIANCE',
                    'last_price' => $quoteRes['data']['last_price'] ?? null,
                    'day_change_perc' => $quoteRes['data']['day_change_perc'] ?? null,
                ],
            ];
        }

        ScanSetting::set('groww_last_connection_status', $quoteRes['status'], 'market_data');
        $lastErrorMsg = is_string($quoteRes['message'] ?? null)
            ? substr($this->redactErrorMessage($quoteRes['message']), 0, 500)
            : null;
        ScanSetting::set('groww_last_api_error', $lastErrorMsg, 'market_data');

        return [
            'success' => false,
            'status' => $quoteRes['status'],
            'message' => $quoteRes['message'],
        ];
    }

    protected function redactErrorMessage(string $message): string
    {
        if ($message === '') {
            return '';
        }

        $redacted = $this->scannerLogger->redactSensitiveData($message);

        return is_string($redacted) ? $redacted : $message;
    }

    protected function logMarketData(array $attributes): void
    {
        if (isset($attributes['error_message']) && is_string($attributes['error_message'])) {
            $attributes['error_message'] = $this->redactErrorMessage($attributes['error_message']);
        }

        try {
            MarketDataLog::create($attributes);
        } catch (Throwable $e) {
            Log::warning('Failed to write market data log: ' . $this->redactErrorMessage($e->getMessage()));
        }
    }

    protected function logError(string $message): void
    {
        $safeMessage = $this->redactErrorMessage($message);
        ScanSetting::set('groww_last_api_error', substr($safeMessage, 0, 500), 'market_data');
        Log::error("[GrowwProvider] {$safeMessage}");
    }
}
