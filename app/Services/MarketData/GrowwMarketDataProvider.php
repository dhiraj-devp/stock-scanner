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

    protected string $baseUrl = 'https://api.groww.in';
    protected ?string $accessToken = null;
    protected GrowwRateLimiter $rateLimiter;
    protected ScannerLogger $scannerLogger;
    protected int $timeout;
    protected int $retryCount;

    public function __construct(?string $accessToken = null, ?GrowwRateLimiter $rateLimiter = null, ?ScannerLogger $scannerLogger = null)
    {
        $this->accessToken = $accessToken 
            ?? ScanSetting::getEncrypted('groww_access_token') 
            ?? config('services.groww.access_token');
        $this->scannerLogger = $scannerLogger ?? app(ScannerLogger::class);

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
     * Worst-case single-call blocking time: token refresh (up to 3 POSTs) + rate-limiter sleep
     * + HTTP attempts (retryCount + 1) + inter-attempt backoff sleeps.
     */
    public static function calculateWorstCaseBlockingSeconds(
        int $timeoutSeconds,
        int $retryCount,
        int $rateLimitWaitSeconds = self::MAX_RATE_LIMIT_WAIT_SECONDS
    ): float {
        $tokenRefreshSeconds = 3 * $timeoutSeconds;
        $httpAttemptsSeconds = ($retryCount + 1) * $timeoutSeconds;
        $backoffSeconds = 0.0;
        for ($i = 1; $i <= $retryCount; $i++) {
            $backoffSeconds += 0.2 * $i;
        }

        return $tokenRefreshSeconds + $rateLimitWaitSeconds + $httpAttemptsSeconds + $backoffSeconds;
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
     * Easily save and encrypt Groww API credentials.
     */
    public static function saveCredentials(?string $token, ?string $apiKey = null, ?string $apiSecret = null): void
    {
        $now = Carbon::now('Asia/Kolkata');

        if (!empty($token)) {
            ScanSetting::setEncrypted('groww_access_token', trim($token), 'market_data', 'Encrypted Groww Bearer access token');
            ScanSetting::set('groww_last_token_update', $now->toDateTimeString(), 'market_data');
            ScanSetting::set('groww_last_connection_status', 'TOKEN_UPDATED', 'market_data');
        }

        if ($apiKey !== null && $apiKey !== '') {
            ScanSetting::setEncrypted('groww_api_key', trim($apiKey), 'market_data', 'Encrypted Groww API Key');
        }

        if ($apiSecret !== null && $apiSecret !== '') {
            ScanSetting::setEncrypted('groww_api_secret', trim($apiSecret), 'market_data', 'Encrypted Groww API Secret / Secret Token');
        }
    }

    public function getApiKey(): ?string
    {
        return ScanSetting::getEncrypted('groww_api_key') ?? config('services.groww.api_key');
    }

    public function getApiSecret(): ?string
    {
        return ScanSetting::getEncrypted('groww_api_secret') ?? config('services.groww.api_secret');
    }

    public function setAccessToken(string $token): self
    {
        $this->accessToken = $token;
        return $this;
    }

    public function getAccessToken(): ?string
    {
        return $this->accessToken;
    }

    /**
     * Programmatically generate and encrypt a daily Groww Bearer access token
     * using the official Groww API Key and API Secret / TOTP token.
     */
    public function generateAccessTokenFromCredentials(
        ?string $apiKey = null,
        ?string $apiSecret = null,
        ?callable $heartbeat = null
    ): array {
        $key = $apiKey ?? $this->getApiKey();
        $secret = $apiSecret ?? $this->getApiSecret();

        if (empty($key) || empty($secret)) {
            return [
                'success' => false,
                'status' => 'AUTH_REQUIRED',
                'message' => 'Groww API Key and Secret Token are required to generate an access token.',
            ];
        }

        $key = trim($key);
        $secret = trim($secret);

        // Derive 6-digit TOTP code if secret is Base32, or use secret directly if 6 digits
        $totp = null;
        if (preg_match('/^\d{6}$/', $secret)) {
            $totp = $secret;
        } else {
            $totp = TotpHelper::generate($secret);
        }

        $endpoint = '/v1/token/api/access';
        $timestamp = (string) time();
        $checksum = hash('sha256', $secret . $timestamp);

        try {
            // Attempt 1: Official Groww Approval Flow (with Authorization: Bearer <API_KEY>)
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

            // Attempt 2: Official Groww TOTP Flow (with Authorization: Bearer <API_KEY>)
            if (!$response->successful() && !empty($totp)) {
                $totpResponse = Http::baseUrl($this->baseUrl)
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
                if ($totpResponse->successful()) {
                    $response = $totpResponse;
                }
            }

            // Attempt 3: Direct body payload fallback (api_key in json body)
            if (!$response->successful()) {
                $payload = !empty($totp) ? ['api_key' => $key, 'totp' => $totp] : ['api_key' => $key, 'secret' => $secret];
                $altResponse = Http::baseUrl($this->baseUrl)
                    ->timeout($this->timeout)
                    ->withHeaders([
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json',
                        'X-API-VERSION' => '1.0',
                    ])
                    ->post($endpoint, $payload);
                if ($heartbeat !== null) {
                    $heartbeat();
                }
                if ($altResponse->successful()) {
                    $response = $altResponse;
                }
            }

            if ($response->successful()) {
                $data = $response->json();
                $token = $data['token'] ?? $data['access_token'] ?? $data['data']['token'] ?? $data['data']['access_token'] ?? null;

                if (!empty($token)) {
                    self::saveCredentials($token, $key, $secret);
                    $this->accessToken = $token;
                    ScanSetting::set('groww_last_connection_status', 'CONNECTED', 'market_data');
                    ScanSetting::set('groww_last_token_update', Carbon::now('Asia/Kolkata')->toDateTimeString(), 'market_data');
                    ScanSetting::set('groww_last_api_error', null, 'market_data');

                    return [
                        'success' => true,
                        'status' => 'CONNECTED',
                        'message' => 'Groww access token generated successfully using API Key & Secret.',
                        'token' => $token,
                    ];
                }
            }

            $errorMsg = $this->extractErrorMessage($response);

            // Give user friendly instructions if session approval is required on Groww
            if (stripos($errorMsg, 'approval required') !== false || stripos($errorMsg, 'Session approval') !== false) {
                $errorMsg = 'Session approval required: Please approve the API login request in your Groww mobile app or Groww Web, then click "⚡ Auto-Generate Token".';
            }

            $this->logError("Groww token generation notice ({$response->status()}): {$errorMsg}");
            ScanSetting::set('groww_last_connection_status', 'AUTH_REQUIRED', 'market_data');
            ScanSetting::set('groww_last_api_error', substr($errorMsg, 0, 500), 'market_data');

            return [
                'success' => false,
                'status' => 'AUTH_REQUIRED',
                'message' => $errorMsg,
            ];
        } catch (RecoveryLockException $e) {
            throw $e;
        } catch (Throwable $e) {
            if ($heartbeat !== null) {
                $heartbeat();
            }
            $msg = (string) $e->getMessage();
            $this->logError("Exception during Groww token generation: {$msg}");
            ScanSetting::set('groww_last_connection_status', 'AUTH_REQUIRED', 'market_data');
            ScanSetting::set('groww_last_api_error', substr($msg, 0, 500), 'market_data');

            return [
                'success' => false,
                'status' => 'AUTH_REQUIRED',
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
     * Check whether Groww access token is present and not expired past 6:00 AM IST.
     * If missing or expired, attempts automatic generation if API Key & Secret are configured.
     */
    public function checkTokenStatus(?callable $heartbeat = null): array
    {
        if (empty($this->accessToken)) {
            $apiKey = $this->getApiKey();
            $apiSecret = $this->getApiSecret();

            if (!empty($apiKey) && !empty($apiSecret)) {
                $exchange = $this->generateAccessTokenFromCredentials($apiKey, $apiSecret, $heartbeat);
                if ($exchange['success']) {
                    return [
                        'status' => 'VALID',
                        'message' => 'Groww token automatically generated using API Key & Secret.',
                        'valid' => true,
                    ];
                }

                return [
                    'status' => 'AUTH_REQUIRED',
                    'message' => $exchange['message'],
                    'valid' => false,
                ];
            }

            return [
                'status' => 'AUTH_REQUIRED',
                'message' => 'Groww credentials are not configured. Please enter your Groww API Key and Secret Token.',
                'valid' => false,
            ];
        }

        $lastUpdateStr = ScanSetting::get('groww_last_token_update');
        if ($lastUpdateStr) {
            $updatedAt = Carbon::parse($lastUpdateStr, 'Asia/Kolkata');
            $now = Carbon::now('Asia/Kolkata');

            // Daily 6 AM IST expiry threshold:
            // If current time is past 6 AM today, the cutoff was today 6 AM.
            // If current time is before 6 AM today, the cutoff was yesterday 6 AM.
            $today6AM = Carbon::today('Asia/Kolkata')->setHour(6)->setMinute(0)->setSecond(0);
            $cutoff = $now->gte($today6AM) ? $today6AM : $today6AM->copy()->subDay();

            if ($updatedAt->lt($cutoff)) {
                $apiKey = $this->getApiKey();
                $apiSecret = $this->getApiSecret();

                if (!empty($apiKey) && !empty($apiSecret)) {
                    $exchange = $this->generateAccessTokenFromCredentials($apiKey, $apiSecret, $heartbeat);
                    if ($exchange['success']) {
                        return [
                            'status' => 'VALID',
                            'message' => 'Groww token automatically renewed for today using API Key & Secret.',
                            'valid' => true,
                        ];
                    }
                }

                return [
                    'status' => 'AUTH_REQUIRED',
                    'message' => 'Groww access token expired at 06:00 AM IST. Re-authentication required.',
                    'valid' => false,
                    'expired_at' => $cutoff->toIso8601String(),
                ];
            }
        }

        return [
            'status' => 'VALID',
            'message' => 'Token configured and within daily validity window.',
            'valid' => true,
        ];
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

        $this->rateLimiter->throttle($heartbeat);

        $startTime = microtime(true);
        $endpoint = '/v1/live-data/quote';
        $params = [
            'exchange' => $exchange,
            'segment' => $segment,
            'trading_symbol' => $symbol,
        ];

        $attempt = 0;
        $response = null;
        $lastException = null;

        while ($attempt <= $this->retryCount) {
            $attempt++;
            $response = null;
            $lastException = null;
            try {
                $response = $this->client()->get($endpoint, $params);
            } catch (Throwable $e) {
                $lastException = $e;
            }

            if ($heartbeat !== null) {
                $heartbeat();
            }

            if ($response) {
                if ($response->successful()) {
                    break;
                }
                // Do not retry 401/403 auth errors or 404
                if (in_array($response->status(), [401, 403, 404])) {
                    break;
                }
                // Rate limited (429) or 5xx: brief pause then retry (skip sleep on final attempt)
                if ($response->status() === 429 || $response->serverError()) {
                    if ($attempt > $this->retryCount) {
                        break;
                    }
                    usleep(200000 * $attempt);
                } else {
                    break;
                }
            } else {
                if ($attempt > $this->retryCount) {
                    break;
                }
                usleep(200000 * $attempt);
            }
        }

        $durationMs = (int) round((microtime(true) - $startTime) * 1000);
        $statusCode = $response ? $response->status() : 0;
        $isSuccess = $response ? $response->successful() : false;
        $errorMessage = null;

        if (!$isSuccess) {
            $errorMessage = $response ? "HTTP {$response->status()}: " . substr($response->body(), 0, 200) : ($lastException ? $lastException->getMessage() : 'Unknown error');
            $this->logError($errorMessage);
        }

        $this->scannerLogger->logApiCall(
            $endpoint,
            'GET',
            $params,
            null,
            $statusCode,
            $response ? $response->body() : null,
            $durationMs,
            $symbol,
            null,
            null,
            $errorMessage
        );

        $this->logMarketData([
            'stock_scan_id' => $scanId,
            'endpoint' => $endpoint,
            'request_method' => 'GET',
            'status_code' => $statusCode,
            'duration_ms' => $durationMs,
            'symbols_requested' => 1,
            'is_success' => $isSuccess,
            'error_message' => $errorMessage,
            'metadata' => ['symbol' => $symbol, 'segment' => $segment, 'exchange' => $exchange],
        ]);

        if (!$isSuccess) {
            $status = 'ERROR';
            if ($statusCode === 401 || $statusCode === 403) {
                $status = 'AUTH_REQUIRED';
                ScanSetting::set('groww_last_connection_status', 'AUTH_REQUIRED', 'market_data');
            } elseif ($statusCode === 429) {
                $status = 'RATE_LIMITED';
            }
            return [
                'success' => false,
                'status' => $status,
                'status_code' => $statusCode,
                'message' => $errorMessage,
                'data' => null,
            ];
        }

        $json = $response->json();
        if (!is_array($json)) {
            return [
                'success' => false,
                'status' => 'INVALID_PAYLOAD',
                'message' => 'Groww returned invalid JSON payload.',
                'data' => null,
            ];
        }

        // Validate documented fields
        $data = $this->normalizeQuoteData($json, $symbol);

        ScanSetting::set('groww_last_connection_status', 'CONNECTED', 'market_data');
        ScanSetting::set('groww_last_successful_connection', Carbon::now('Asia/Kolkata')->toDateTimeString(), 'market_data');

        return [
            'success' => true,
            'status' => 'OK',
            'status_code' => $statusCode,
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
            ];
        }

        $unique = array_values(array_unique(array_filter($symbols)));
        $chunks = array_chunk($unique, 50); // Groww max 50 per batch
        $allResults = [];

        foreach ($chunks as $chunkIndex => $chunk) {
            $this->rateLimiter->throttle($heartbeat);
            $startTime = microtime(true);
            $endpoint = '/v1/live-data/ltp';
            $formattedSymbols = array_map(function ($s) use ($exchange) {
                return str_starts_with($s, $exchange . '_') ? $s : ($exchange . '_' . $s);
            }, $chunk);
            $params = [
                'segment' => $segment,
                'exchange_symbols' => implode(',', $formattedSymbols),
            ];

            try {
                $response = $this->client()->get($endpoint, $params);
                if ($heartbeat !== null) {
                    $heartbeat();
                }
                $durationMs = (int) round((microtime(true) - $startTime) * 1000);
                $isSuccess = $response->successful();
                $statusCode = $response->status();

                $this->scannerLogger->logApiCall(
                    $endpoint,
                    'GET',
                    $params,
                    null,
                    $statusCode,
                    $response->body(),
                    $durationMs,
                    null,
                    $chunkIndex + 1,
                    null,
                    $isSuccess ? null : substr($response->body(), 0, 200)
                );

                $this->logMarketData([
                    'stock_scan_id' => $scanId,
                    'endpoint' => $endpoint,
                    'request_method' => 'GET',
                    'status_code' => $statusCode,
                    'duration_ms' => $durationMs,
                    'symbols_requested' => count($chunk),
                    'is_success' => $isSuccess,
                    'error_message' => $isSuccess ? null : substr($response->body(), 0, 200),
                ]);

                if ($isSuccess) {
                    $json = $response->json();
                    $data = (isset($json['payload']) && is_array($json['payload'])) ? $json['payload'] : $json;
                    if (is_array($data)) {
                        foreach ($data as $key => $item) {
                            $cleanSymbol = str_replace($exchange . '_', '', (string) $key);
                            if (is_numeric($item)) {
                                $allResults[$cleanSymbol] = ['trading_symbol' => $cleanSymbol, 'last_price' => (float) $item];
                            } elseif (is_array($item)) {
                                $sym = $item['trading_symbol'] ?? $cleanSymbol;
                                $allResults[$sym] = $item;
                            }
                        }
                    }
                }
            } catch (RecoveryLockException $e) {
                throw $e;
            } catch (Throwable $e) {
                if ($heartbeat !== null) {
                    $heartbeat();
                }
                $this->logError($e->getMessage());
            }
        }

        return [
            'success' => true,
            'status' => 'OK',
            'data' => $allResults,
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

        $this->rateLimiter->throttle($heartbeat);

        $startMs = microtime(true);
        $endpoint = '/v1/historical/candles';
        $params = [
            'exchange' => $exchange,
            'segment' => $segment,
            'groww_symbol' => $growwSymbol,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'candle_interval' => $candleInterval,
        ];

        $attempt = 0;
        $response = null;
        $lastException = null;

        while ($attempt <= $this->retryCount) {
            $attempt++;
            $response = null;
            $lastException = null;
            try {
                $response = $this->client()->get($endpoint, $params);
            } catch (Throwable $e) {
                $lastException = $e;
            }

            if ($heartbeat !== null) {
                $heartbeat();
            }

            if ($response) {
                if ($response->successful()) {
                    break;
                }
                if (in_array($response->status(), [400, 401, 403, 404])) {
                    break;
                }
                if ($response->status() === 429 || $response->serverError()) {
                    if ($attempt > $this->retryCount) {
                        break;
                    }
                    usleep(200000 * $attempt);
                } else {
                    break;
                }
            } else {
                if ($attempt > $this->retryCount) {
                    break;
                }
                usleep(200000 * $attempt);
            }
        }

        $durationMs = (int) round((microtime(true) - $startMs) * 1000);
        $statusCode = $response ? $response->status() : 0;
        $isSuccess = $response ? $response->successful() : false;
        $errorMessage = null;

        if (!$isSuccess) {
            $errorMessage = $response
                ? "HTTP {$response->status()}: " . substr($response->body(), 0, 200)
                : ($lastException ? $lastException->getMessage() : 'Unknown error');
            $this->logError($errorMessage);
        }

        $this->scannerLogger->logApiCall(
            $endpoint,
            'GET',
            $params,
            null,
            $statusCode,
            $response ? $response->body() : null,
            $durationMs,
            $growwSymbol,
            null,
            'INTRADAY_HISTORICAL_CANDLES',
            $errorMessage
        );

        $this->logMarketData([
            'stock_scan_id' => $scanId,
            'endpoint' => $endpoint,
            'request_method' => 'GET',
            'status_code' => $statusCode,
            'duration_ms' => $durationMs,
            'symbols_requested' => 1,
            'is_success' => $isSuccess,
            'error_message' => $errorMessage,
            'metadata' => [
                'groww_symbol' => $growwSymbol,
                'segment' => $segment,
                'exchange' => $exchange,
                'candle_interval' => $candleInterval,
            ],
        ]);

        if (!$isSuccess) {
            $status = match (true) {
                in_array($statusCode, [401, 403]) => 'AUTH_REQUIRED',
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
                'candles' => [],
            ];
        }

        $json = $response->json();
        $payload = (isset($json['payload']) && is_array($json['payload'])) ? $json['payload'] : $json;
        $rawCandles = (isset($payload['candles']) && is_array($payload['candles'])) ? $payload['candles'] : [];

        return [
            'success' => true,
            'status' => 'OK',
            'status_code' => $statusCode,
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

        $this->rateLimiter->throttle($heartbeat);
        $startTime = microtime(true);
        $endpoint = '/v1/live-data/ohlc';
        $formattedSymbol = str_starts_with($symbol, $exchange . '_') ? $symbol : ($exchange . '_' . $symbol);
        $params = [
            'exchange' => $exchange,
            'segment' => $segment,
            'trading_symbol' => $symbol,
            'exchange_symbols' => $formattedSymbol,
        ];

        try {
            $response = $this->client()->get($endpoint, $params);
            if ($heartbeat !== null) {
                $heartbeat();
            }
            $durationMs = (int) round((microtime(true) - $startTime) * 1000);
            $isSuccess = $response->successful();
            $statusCode = $response->status();

            $this->scannerLogger->logApiCall(
                $endpoint,
                'GET',
                $params,
                null,
                $statusCode,
                $response->body(),
                $durationMs,
                $symbol,
                null,
                null,
                $isSuccess ? null : substr($response->body(), 0, 200)
            );

            $this->logMarketData([
                'stock_scan_id' => $scanId,
                'endpoint' => $endpoint,
                'request_method' => 'GET',
                'status_code' => $statusCode,
                'duration_ms' => $durationMs,
                'symbols_requested' => 1,
                'is_success' => $isSuccess,
                'error_message' => $isSuccess ? null : substr($response->body(), 0, 200),
            ]);

            if ($isSuccess) {
                $json = $response->json();
                return (isset($json['payload']) && is_array($json['payload'])) ? $json['payload'] : $json;
            }
            return null;
        } catch (RecoveryLockException $e) {
            throw $e;
        } catch (Throwable $e) {
            if ($heartbeat !== null) {
                $heartbeat();
            }
            $this->logError($e->getMessage());
            return null;
        }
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
        ScanSetting::set('groww_last_api_error', $quoteRes['message'], 'market_data');

        return [
            'success' => false,
            'status' => $quoteRes['status'],
            'message' => $quoteRes['message'],
        ];
    }

    protected function logMarketData(array $attributes): void
    {
        try {
            MarketDataLog::create($attributes);
        } catch (Throwable $e) {
            Log::warning('Failed to write market data log: ' . $e->getMessage());
        }
    }

    protected function logError(string $message): void
    {
        ScanSetting::set('groww_last_api_error', substr($message, 0, 500), 'market_data');
        Log::error("[GrowwProvider] {$message}");
    }
}
