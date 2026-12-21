<?php

namespace App\Services\MarketData;

use App\Models\ScanSetting;
use App\Services\StockScanner\ScannerLogger;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Single shared credential manager for manual Settings/CLI credential saves and scheduled token refresh.
 * Always reads fresh persisted settings from scan_settings, validates encryption/trimming,
 * and never logs sensitive credential values.
 */
class GrowwCredentialService
{
    public const CACHE_KEY_CREDENTIALS_STATE = 'groww_credentials_state_v1';
    public const CACHE_KEY_TOKEN_SUMMARY = 'groww_token_status_summary_v1';

    public const ERROR_MISSING_CREDENTIALS = 'MISSING_CREDENTIALS';
    public const ERROR_INVALID_CREDENTIALS = 'INVALID_CREDENTIALS';
    public const ERROR_AUTH_ENDPOINT = 'AUTH_ENDPOINT_ERROR';
    public const ERROR_NETWORK = 'NETWORK_ERROR';

    protected ScannerLogger $scannerLogger;

    public function __construct(?ScannerLogger $scannerLogger = null)
    {
        $this->scannerLogger = $scannerLogger ?? app(ScannerLogger::class);
    }

    /**
     * Resolve current Groww credentials freshly from persisted database settings,
     * falling back to config('services.groww.*') only when no DB row/value exists.
     * Never silently replaces an undecryptable DB ciphertext with stale config values.
     *
     * @return array{
     *   api_key: ?string,
     *   api_secret: ?string,
     *   access_token: ?string,
     *   last_token_update: ?string,
     *   last_connection_status: ?string,
     *   key_source: string,
     *   secret_source: string,
     *   token_source: string,
     *   has_api_key: bool,
     *   has_api_secret: bool,
     *   has_access_token: bool,
     *   db_decryption_error: bool
     * }
     */
    public function resolveCredentials(): array
    {
        $keys = [
            'groww_api_key',
            'groww_api_secret',
            'groww_access_token',
            'groww_last_token_update',
            'groww_last_connection_status',
        ];

        $rows = collect();
        try {
            $rows = ScanSetting::whereIn('key', $keys)->get()->keyBy('key');
        } catch (Throwable) {
            $rows = collect();
        }

        $decryptionError = false;

        $keyResolved = $this->resolveEncryptedSetting($rows->get('groww_api_key')?->value, (string) (config('services.groww.api_key') ?? ''));
        if ($keyResolved['decryption_error']) {
            $decryptionError = true;
        }

        $secretResolved = $this->resolveEncryptedSetting($rows->get('groww_api_secret')?->value, (string) (config('services.groww.api_secret') ?? ''));
        if ($secretResolved['decryption_error']) {
            $decryptionError = true;
        }

        $tokenResolved = $this->resolveEncryptedSetting($rows->get('groww_access_token')?->value, (string) (config('services.groww.access_token') ?? ''));
        if ($tokenResolved['decryption_error']) {
            $decryptionError = true;
        }

        $lastUpdateRaw = $rows->get('groww_last_token_update')?->value;
        $lastUpdate = ($lastUpdateRaw !== null && trim((string) $lastUpdateRaw) !== '')
            ? trim((string) $lastUpdateRaw)
            : null;

        $statusRaw = $rows->get('groww_last_connection_status')?->value;
        $lastConnStatus = ($statusRaw !== null && trim((string) $statusRaw) !== '')
            ? trim((string) $statusRaw)
            : null;

        return [
            'api_key' => $keyResolved['value'],
            'api_secret' => $secretResolved['value'],
            'access_token' => $tokenResolved['value'],
            'last_token_update' => $lastUpdate,
            'last_connection_status' => $lastConnStatus,
            'key_source' => $keyResolved['source'],
            'secret_source' => $secretResolved['source'],
            'token_source' => $tokenResolved['source'],
            'has_api_key' => $keyResolved['value'] !== null && $keyResolved['value'] !== '',
            'has_api_secret' => $secretResolved['value'] !== null && $secretResolved['value'] !== '',
            'has_access_token' => $tokenResolved['value'] !== null && $tokenResolved['value'] !== '',
            'db_decryption_error' => $decryptionError,
        ];
    }

    public function getApiKey(): ?string
    {
        return $this->resolveCredentials()['api_key'];
    }

    public function getApiSecret(): ?string
    {
        return $this->resolveCredentials()['api_secret'];
    }

    public function getAccessToken(): ?string
    {
        return $this->resolveCredentials()['access_token'];
    }

    public function getLastTokenUpdate(): ?string
    {
        return $this->resolveCredentials()['last_token_update'];
    }

    /**
     * Validate and save Groww credentials encrypted in scan_settings,
     * trimming outer whitespace consistently and invalidating credential caches.
     *
     * @return array{saved_token: bool, saved_key: bool, saved_secret: bool}
     */
    public function saveCredentials(?string $token, ?string $apiKey = null, ?string $apiSecret = null): array
    {
        $now = Carbon::now('Asia/Kolkata');
        $savedToken = false;
        $savedKey = false;
        $savedSecret = false;

        $trimmedToken = $token !== null ? trim($token) : '';
        $trimmedKey = $apiKey !== null ? trim($apiKey) : '';
        $trimmedSecret = $apiSecret !== null ? trim($apiSecret) : '';

        if ($trimmedToken !== '') {
            ScanSetting::setEncrypted('groww_access_token', $trimmedToken, 'market_data', 'Encrypted Groww Bearer access token');
            ScanSetting::set('groww_last_token_update', $now->toDateTimeString(), 'market_data');
            ScanSetting::set('groww_last_connection_status', 'TOKEN_UPDATED', 'market_data');
            $savedToken = true;
        }

        if ($trimmedKey !== '') {
            ScanSetting::setEncrypted('groww_api_key', $trimmedKey, 'market_data', 'Encrypted Groww API Key');
            $savedKey = true;
        }

        if ($trimmedSecret !== '') {
            ScanSetting::setEncrypted('groww_api_secret', $trimmedSecret, 'market_data', 'Encrypted Groww API Secret / Secret Token');
            $savedSecret = true;
        }

        $this->invalidateCache();

        return [
            'saved_token' => $savedToken,
            'saved_key' => $savedKey,
            'saved_secret' => $savedSecret,
        ];
    }

    /**
     * Invalidate any cached Groww credential/status entries across active cache stores.
     */
    public function invalidateCache(): void
    {
        $cacheKeys = [
            self::CACHE_KEY_CREDENTIALS_STATE,
            self::CACHE_KEY_TOKEN_SUMMARY,
        ];

        $stores = array_values(array_unique(array_filter([
            (string) config('cache.default', 'database'),
            'database',
            'array',
            'file',
        ])));

        foreach ($stores as $storeName) {
            try {
                $repo = Cache::store($storeName);
                foreach ($cacheKeys as $key) {
                    $repo->forget($key);
                }
            } catch (Throwable) {
                // Ignore unconfigured or unavailable secondary cache stores
            }
        }
    }

    /**
     * Record credential availability and source without exposing any secret values.
     */
    public function logCredentialAvailability(string $stage = 'TOKEN_REFRESH', ?array $resolved = null): void
    {
        $creds = $resolved ?? $this->resolveCredentials();
        $summary = [
            'api_key_configured' => $creds['has_api_key'],
            'api_secret_configured' => $creds['has_api_secret'],
            'bearer_configured' => $creds['has_access_token'],
            'key_origin' => $creds['key_source'],
            'secret_origin' => $creds['secret_source'],
            'bearer_origin' => $creds['token_source'],
            'last_refresh_at' => $creds['last_token_update'],
            'db_decryption_error' => $creds['db_decryption_error'],
        ];

        $message = sprintf(
            'Evaluated Groww credential availability: key=%s(%s), secret=%s(%s), bearer=%s(%s), db_decryption_error=%s.',
            $creds['has_api_key'] ? 'present' : 'missing',
            $creds['key_source'],
            $creds['has_api_secret'] ? 'present' : 'missing',
            $creds['secret_source'],
            $creds['has_access_token'] ? 'present' : 'missing',
            $creds['token_source'],
            $creds['db_decryption_error'] ? 'true' : 'false'
        );

        try {
            $this->scannerLogger->info('AUTH', $message, [
                'stage' => $stage,
                'summary' => $summary,
            ]);
        } catch (Throwable) {
            Log::info("[GrowwCredentials] {$message}", $summary);
        }
    }

    /**
     * @return array{value: ?string, source: string, decryption_error: bool}
     */
    protected function resolveEncryptedSetting(mixed $rawDbCiphertext, string $configFallback): array
    {
        if ($rawDbCiphertext !== null && trim((string) $rawDbCiphertext) !== '') {
            try {
                $decrypted = trim(Crypt::decryptString((string) $rawDbCiphertext));
                if ($decrypted !== '') {
                    return [
                        'value' => $decrypted,
                        'source' => 'db',
                        'decryption_error' => false,
                    ];
                }
            } catch (Throwable) {
                return [
                    'value' => null,
                    'source' => 'db_corrupted',
                    'decryption_error' => true,
                ];
            }
        }

        $trimmedFallback = trim($configFallback);
        if ($trimmedFallback !== '') {
            return [
                'value' => $trimmedFallback,
                'source' => 'config',
                'decryption_error' => false,
            ];
        }

        return [
            'value' => null,
            'source' => 'none',
            'decryption_error' => false,
        ];
    }
}
