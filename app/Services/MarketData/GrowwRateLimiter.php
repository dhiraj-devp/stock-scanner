<?php

namespace App\Services\MarketData;

use Carbon\Carbon;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class GrowwRateLimiter
{
    public const CACHE_KEY = 'groww_api_rate_limiter_window';
    public const CACHE_LOCK_KEY = 'groww_api_rate_limiter_lock';
    public const REDIS_KEY = '{groww_rl}:window';
    public const REDIS_COOLDOWN_KEY = '{groww_rl}:cooldown';

    protected int $maxPerSecond;
    protected int $maxPerMinute;
    protected ?string $storeName;

    public function __construct(int $maxPerSecond = 10, int $maxPerMinute = 300, ?string $storeName = null)
    {
        $this->maxPerSecond = max(1, $maxPerSecond);
        $this->maxPerMinute = max(1, $maxPerMinute);
        $this->storeName = $storeName;
    }

    /**
     * Blocks execution across all workers using an atomic cache-backed sliding window
     * and shared provider cooldown until global rate limits allow a request.
     *
     * Never holds database transactions or row locks while sleeping.
     * If $maxWaitSeconds is provided and a required wait would exceed it, returns early
     * with allowed=false and budget_exceeded=true without sleeping past the lease budget.
     *
     * @return array{allowed: bool, cooldown_active: bool, wait_ms: int, remaining_wait_ms: int, budget_exceeded: bool}
     */
    public function throttle(?callable $heartbeat = null, ?callable $onWait = null, ?float $maxWaitSeconds = null): array
    {
        $cooldownObserved = false;
        $totalWaitMicros = 0;
        $maxWaitMicros = $maxWaitSeconds !== null ? max(0, (int) round($maxWaitSeconds * 1_000_000)) : null;

        while (true) {
            $attempt = $this->tryAcquireSlot();

            if (!empty($attempt['cooldown_active'])) {
                $cooldownObserved = true;
            }

            if ($attempt['allowed']) {
                if ($heartbeat !== null) {
                    $heartbeat();
                }

                return [
                    'allowed' => true,
                    'cooldown_active' => $cooldownObserved,
                    'wait_ms' => (int) round($totalWaitMicros / 1000),
                    'remaining_wait_ms' => 0,
                    'budget_exceeded' => false,
                ];
            }

            $waitMicros = max(10_000, (int) $attempt['wait_micros']);

            if ($maxWaitMicros !== null && ($totalWaitMicros + $waitMicros) > $maxWaitMicros) {
                if ($heartbeat !== null) {
                    $heartbeat();
                }

                return [
                    'allowed' => false,
                    'cooldown_active' => $cooldownObserved,
                    'wait_ms' => (int) round($totalWaitMicros / 1000),
                    'remaining_wait_ms' => (int) round($waitMicros / 1000),
                    'budget_exceeded' => true,
                ];
            }

            $totalWaitMicros += $waitMicros;

            if ($onWait !== null) {
                $onWait($waitMicros, !empty($attempt['cooldown_active']));
            }

            // Sleep in bounded slices outside locks so renewable lock heartbeats stay fresh
            $remainingMicros = $waitMicros;
            while ($remainingMicros > 0) {
                if ($heartbeat !== null) {
                    $heartbeat();
                }

                $sliceMicros = min(5_000_000, $remainingMicros);
                $this->sleepMicros($sliceMicros);
                $remainingMicros -= $sliceMicros;
            }

            if ($heartbeat !== null) {
                $heartbeat();
            }
        }
    }

    /**
     * Register a shared global HTTP 429 cooldown across all workers.
     * Extends existing cooldown monotonically without shortening a longer active window.
     */
    public function registerCooldown(float $cooldownSeconds, ?float $nowOverride = null): float
    {
        $resolvedStoreName = $this->storeName ?? (string) config('cache.default', 'database');
        $store = Cache::store($resolvedStoreName)->getStore();
        $boundedSeconds = max(0.0, $cooldownSeconds);

        if ($store instanceof RedisStore) {
            return $this->registerCooldownViaRedisLua($store, $boundedSeconds, $nowOverride);
        }

        if ($store instanceof DatabaseStore) {
            return $this->registerCooldownViaDatabaseTransaction($store, $resolvedStoreName, $boundedSeconds, $nowOverride);
        }

        if ($store instanceof ArrayStore && app()->environment('testing')) {
            return $this->registerCooldownViaArrayStore($store, $boundedSeconds, $nowOverride);
        }

        $driverClass = get_class($store);
        throw new RuntimeException(
            "GrowwRateLimiter requires an atomic cross-process cache store (database or redis); configured store [{$resolvedStoreName}:{$driverClass}] cannot provide cross-worker cooldown coordination."
        );
    }

    /**
     * Return remaining shared HTTP 429 cooldown duration in seconds (0.0 when inactive).
     */
    public function getCooldownRemainingSeconds(?float $nowOverride = null): float
    {
        $resolvedStoreName = $this->storeName ?? (string) config('cache.default', 'database');
        $store = Cache::store($resolvedStoreName)->getStore();
        $now = $nowOverride ?? $this->currentMicroTime();

        if ($store instanceof RedisStore) {
            $raw = $store->connection()->get($store->getPrefix() . self::REDIS_COOLDOWN_KEY);
            $until = is_numeric($raw) ? ((float) $raw / 1_000_000.0) : 0.0;
            return max(0.0, $until - $now);
        }

        if ($store instanceof DatabaseStore) {
            $table = (string) config("cache.stores.{$resolvedStoreName}.table", 'cache');
            $key = $store->getPrefix() . self::CACHE_KEY;
            $row = $store->getConnection()->table($table)->where('key', $key)->first();
            $state = ($row && is_string($row->value)) ? $this->decodeState($row->value) : ['timestamps' => [], 'cooldown_until' => 0.0];
            return max(0.0, $state['cooldown_until'] - $now);
        }

        if ($store instanceof ArrayStore && app()->environment('testing')) {
            $state = $this->decodeArrayState($store->get(self::CACHE_KEY));
            return max(0.0, $state['cooldown_until'] - $now);
        }

        $driverClass = get_class($store);
        throw new RuntimeException(
            "GrowwRateLimiter requires an atomic cross-process cache store (database or redis); configured store [{$resolvedStoreName}:{$driverClass}] cannot inspect cooldown."
        );
    }

    /**
     * Attempt to reserve one request slot atomically in the active shared store.
     *
     * @return array{allowed: bool, wait_micros: int, cooldown_active: bool}
     */
    public function tryAcquireSlot(?float $nowOverride = null): array
    {
        $resolvedStoreName = $this->storeName ?? (string) config('cache.default', 'database');
        $store = Cache::store($resolvedStoreName)->getStore();

        if ($store instanceof RedisStore) {
            return $this->acquireViaRedisLua($store, $nowOverride);
        }

        if ($store instanceof DatabaseStore) {
            return $this->acquireViaDatabaseTransaction($store, $resolvedStoreName, $nowOverride);
        }

        if ($store instanceof ArrayStore && app()->environment('testing')) {
            return $this->acquireViaArrayStore($store, $nowOverride);
        }

        $driverClass = get_class($store);
        throw new RuntimeException(
            "GrowwRateLimiter requires an atomic cross-process cache store (database or redis); configured store [{$resolvedStoreName}:{$driverClass}] cannot provide cross-worker rate-limit atomicity."
        );
    }

    public function reset(): void
    {
        $resolvedStoreName = $this->storeName ?? (string) config('cache.default', 'database');
        $store = Cache::store($resolvedStoreName)->getStore();

        if ($store instanceof RedisStore) {
            $prefix = $store->getPrefix();
            $store->connection()->del($prefix . self::REDIS_KEY);
            $store->connection()->del($prefix . self::REDIS_COOLDOWN_KEY);
            return;
        }

        if ($store instanceof DatabaseStore) {
            $table = (string) config("cache.stores.{$resolvedStoreName}.table", 'cache');
            $store->getConnection()->table($table)->where('key', $store->getPrefix() . self::CACHE_KEY)->delete();
            return;
        }

        if ($store instanceof ArrayStore && app()->environment('testing')) {
            $store->forget(self::CACHE_KEY);
        }
    }

    public function getStore(): Store
    {
        $resolvedStoreName = $this->storeName ?? (string) config('cache.default', 'database');
        return Cache::store($resolvedStoreName)->getStore();
    }

    /**
     * Execute atomic cooldown check + dual-window sliding reservation via Redis Lua script.
     * Both keys share the {groww_rl} hash tag for Redis Cluster slot compatibility.
     *
     * @return array{allowed: bool, wait_micros: int, cooldown_active: bool}
     */
    protected function acquireViaRedisLua(RedisStore $store, ?float $nowOverride = null): array
    {
        $lua = <<<'LUA'
local window_key = KEYS[1]
local cooldown_key = KEYS[2]
local now_us = tonumber(ARGV[1])
local max_sec = tonumber(ARGV[2])
local max_min = tonumber(ARGV[3])
local member = ARGV[4]

local cooldown_until = tonumber(redis.call('GET', cooldown_key) or '0') or 0
if cooldown_until > now_us then
    local wait_us = math.max(10000, math.ceil(cooldown_until - now_us + 10000))
    return {0, wait_us, 1}
end

redis.call('ZREMRANGEBYSCORE', window_key, '-inf', now_us - 60000000)

local min_count = redis.call('ZCARD', window_key)
if min_count >= max_min then
    local oldest = redis.call('ZRANGE', window_key, 0, 0, 'WITHSCORES')
    local wait_us = 10000
    if oldest[2] then
        wait_us = math.max(10000, math.ceil((tonumber(oldest[2]) + 60000000) - now_us + 10000))
    end
    return {0, wait_us, 0}
end

local sec_cutoff = now_us - 1000000
local sec_count = redis.call('ZCOUNT', window_key, sec_cutoff, '+inf')
if sec_count >= max_sec then
    local oldest_sec = redis.call('ZRANGEBYSCORE', window_key, sec_cutoff, '+inf', 'WITHSCORES', 'LIMIT', 0, 1)
    local wait_us = 10000
    if oldest_sec[2] then
        wait_us = math.max(10000, math.ceil((tonumber(oldest_sec[2]) + 1000000) - now_us + 10000))
    end
    return {0, wait_us, 0}
end

redis.call('ZADD', window_key, now_us, member)
redis.call('EXPIRE', window_key, 65)
return {1, 0, 0}
LUA;

        $nowUs = (int) round(($nowOverride ?? $this->currentMicroTime()) * 1_000_000);
        $member = $nowUs . '-' . bin2hex(random_bytes(6));
        $prefix = $store->getPrefix();
        $windowKey = $prefix . self::REDIS_KEY;
        $cooldownKey = $prefix . self::REDIS_COOLDOWN_KEY;

        $result = $store->connection()->eval(
            $lua,
            2,
            $windowKey,
            $cooldownKey,
            $nowUs,
            $this->maxPerSecond,
            $this->maxPerMinute,
            $member
        );

        return [
            'allowed' => (int) ($result[0] ?? 0) === 1,
            'wait_micros' => (int) ($result[1] ?? 10_000),
            'cooldown_active' => (int) ($result[2] ?? 0) === 1,
        ];
    }

    /**
     * Atomically extend shared Redis cooldown without shortening a longer active window.
     */
    protected function registerCooldownViaRedisLua(RedisStore $store, float $cooldownSeconds, ?float $nowOverride = null): float
    {
        $lua = <<<'LUA'
local cooldown_key = KEYS[1]
local target_us = tonumber(ARGV[1]) or 0
local ttl_sec = math.max(1, math.floor(tonumber(ARGV[2]) or 1))

local current_us = tonumber(redis.call('GET', cooldown_key) or '0') or 0
if target_us > current_us then
    local encoded = string.format('%.0f', target_us)
    redis.call('SET', cooldown_key, encoded, 'EX', ttl_sec)
    return encoded
end

return string.format('%.0f', current_us)
LUA;

        $now = $nowOverride ?? $this->currentMicroTime();
        $targetUs = $cooldownSeconds > 0 ? (int) round(($now + $cooldownSeconds) * 1_000_000) : 0;
        $ttlSec = max(1, (int) ceil($cooldownSeconds) + 5);
        $cooldownKey = $store->getPrefix() . self::REDIS_COOLDOWN_KEY;

        $result = $store->connection()->eval($lua, 1, $cooldownKey, $targetUs, $ttlSec);

        return is_numeric($result) ? ((float) $result / 1_000_000.0) : 0.0;
    }

    /**
     * Execute atomic cooldown check + dual-window sliding check-and-insert via DB transaction + FOR UPDATE.
     * Queries FOR UPDATE first on existing rows to avoid InnoDB S->X lock-upgrade deadlocks.
     *
     * @return array{allowed: bool, wait_micros: int, cooldown_active: bool}
     */
    protected function acquireViaDatabaseTransaction(DatabaseStore $store, string $storeName, ?float $nowOverride = null): array
    {
        $connection = $store->getConnection();
        $table = (string) config("cache.stores.{$storeName}.table", 'cache');
        $key = $store->getPrefix() . self::CACHE_KEY;

        return $connection->transaction(function () use ($connection, $table, $key, $nowOverride) {
            $now = $nowOverride ?? $this->currentMicroTime();

            $row = $this->lockOrInitializeDatabaseRow($connection, $table, $key, $now);
            $state = ($row && is_string($row->value))
                ? $this->decodeState($row->value)
                : ['timestamps' => [], 'cooldown_until' => 0.0];

            $cooldownUntil = $state['cooldown_until'];
            if ($cooldownUntil > $now) {
                $activeMinute = $this->pruneMinuteWindow($state['timestamps'], $now);
                $waitMicros = max(10_000, (int) ceil((($cooldownUntil - $now) * 1_000_000) + 10_000));

                $connection->table($table)
                    ->where('key', $key)
                    ->update([
                        'value' => json_encode(['timestamps' => $activeMinute, 'cooldown_until' => $cooldownUntil]),
                        'expiration' => max((int) ceil($now) + 120, (int) ceil($cooldownUntil) + 60),
                    ]);

                return [
                    'allowed' => false,
                    'wait_micros' => $waitMicros,
                    'cooldown_active' => true,
                ];
            }

            $decision = $this->evaluateWindow($state['timestamps'], $now);

            $stateChanged = $decision['allowed']
                || $state['cooldown_until'] > 0.0
                || $decision['timestamps'] !== $state['timestamps'];

            if ($stateChanged) {
                $connection->table($table)
                    ->where('key', $key)
                    ->update([
                        'value' => json_encode(['timestamps' => $decision['timestamps'], 'cooldown_until' => 0.0]),
                        'expiration' => (int) ceil($now) + 120,
                    ]);
            }

            return [
                'allowed' => $decision['allowed'],
                'wait_micros' => $decision['wait_micros'],
                'cooldown_active' => false,
            ];
        }, 3);
    }

    /**
     * Atomically extend shared DB cooldown without holding locks across any sleep.
     */
    protected function registerCooldownViaDatabaseTransaction(
        DatabaseStore $store,
        string $storeName,
        float $cooldownSeconds,
        ?float $nowOverride = null
    ): float {
        $connection = $store->getConnection();
        $table = (string) config("cache.stores.{$storeName}.table", 'cache');
        $key = $store->getPrefix() . self::CACHE_KEY;

        return $connection->transaction(function () use ($connection, $table, $key, $cooldownSeconds, $nowOverride) {
            $now = $nowOverride ?? $this->currentMicroTime();

            $row = $this->lockOrInitializeDatabaseRow($connection, $table, $key, $now);
            $state = ($row && is_string($row->value))
                ? $this->decodeState($row->value)
                : ['timestamps' => [], 'cooldown_until' => 0.0];

            $targetUntil = $cooldownSeconds > 0 ? ($now + $cooldownSeconds) : 0.0;
            $updatedUntil = max($state['cooldown_until'], $targetUntil);
            $activeMinute = $this->pruneMinuteWindow($state['timestamps'], $now);

            $connection->table($table)
                ->where('key', $key)
                ->update([
                    'value' => json_encode(['timestamps' => $activeMinute, 'cooldown_until' => $updatedUntil]),
                    'expiration' => max((int) ceil($now) + 120, (int) ceil($updatedUntil) + 60),
                ]);

            return $updatedUntil;
        }, 3);
    }

    /**
     * Avoid InnoDB gap-lock + insert-intention deadlocks on cold initialization by checking existence
     * before insertOrIgnore(), then taking an exclusive row lock via FOR UPDATE.
     */
    protected function lockOrInitializeDatabaseRow(mixed $connection, string $table, string $key, float $now): mixed
    {
        if (!$connection->table($table)->where('key', $key)->exists()) {
            $connection->table($table)->insertOrIgnore([
                'key' => $key,
                'value' => json_encode(['timestamps' => [], 'cooldown_until' => 0.0]),
                'expiration' => (int) ceil($now) + 120,
            ]);
        }

        $row = $connection->table($table)
            ->where('key', $key)
            ->lockForUpdate()
            ->first();

        if ($row !== null) {
            return $row;
        }

        $connection->table($table)->insertOrIgnore([
            'key' => $key,
            'value' => json_encode(['timestamps' => [], 'cooldown_until' => 0.0]),
            'expiration' => (int) ceil($now) + 120,
        ]);

        return $connection->table($table)
            ->where('key', $key)
            ->lockForUpdate()
            ->first();
    }

    /**
     * Testing-only in-process shared sliding window & cooldown backed by ArrayStore.
     *
     * @return array{allowed: bool, wait_micros: int, cooldown_active: bool}
     */
    protected function acquireViaArrayStore(ArrayStore $store, ?float $nowOverride = null): array
    {
        return $store->lock(self::CACHE_LOCK_KEY, 5)->block(5, function () use ($store, $nowOverride) {
            $now = $nowOverride ?? $this->currentMicroTime();
            $state = $this->decodeArrayState($store->get(self::CACHE_KEY));
            $cooldownUntil = $state['cooldown_until'];

            if ($cooldownUntil > $now) {
                $activeMinute = $this->pruneMinuteWindow($state['timestamps'], $now);
                $waitMicros = max(10_000, (int) ceil((($cooldownUntil - $now) * 1_000_000) + 10_000));
                $store->put(self::CACHE_KEY, ['timestamps' => $activeMinute, 'cooldown_until' => $cooldownUntil], 120);

                return [
                    'allowed' => false,
                    'wait_micros' => $waitMicros,
                    'cooldown_active' => true,
                ];
            }

            $decision = $this->evaluateWindow($state['timestamps'], $now);
            $store->put(self::CACHE_KEY, ['timestamps' => $decision['timestamps'], 'cooldown_until' => 0.0], 120);

            return [
                'allowed' => $decision['allowed'],
                'wait_micros' => $decision['wait_micros'],
                'cooldown_active' => false,
            ];
        });
    }

    protected function registerCooldownViaArrayStore(ArrayStore $store, float $cooldownSeconds, ?float $nowOverride = null): float
    {
        return $store->lock(self::CACHE_LOCK_KEY, 5)->block(5, function () use ($store, $cooldownSeconds, $nowOverride) {
            $now = $nowOverride ?? $this->currentMicroTime();
            $state = $this->decodeArrayState($store->get(self::CACHE_KEY));
            $targetUntil = $cooldownSeconds > 0 ? ($now + $cooldownSeconds) : 0.0;
            $updatedUntil = max($state['cooldown_until'], $targetUntil);
            $activeMinute = $this->pruneMinuteWindow($state['timestamps'], $now);

            $ttl = max(120, (int) ceil($cooldownSeconds) + 60);
            $store->put(self::CACHE_KEY, ['timestamps' => $activeMinute, 'cooldown_until' => $updatedUntil], $ttl);

            return $updatedUntil;
        });
    }

    /**
     * @return array{timestamps: float[], cooldown_until: float}
     */
    protected function decodeState(string $rawJson): array
    {
        $decoded = json_decode($rawJson, true);
        return $this->decodeArrayState($decoded);
    }

    /**
     * Support both structured {timestamps, cooldown_until} state and legacy flat timestamp arrays.
     *
     * @return array{timestamps: float[], cooldown_until: float}
     */
    protected function decodeArrayState(mixed $decoded): array
    {
        if (!is_array($decoded)) {
            return ['timestamps' => [], 'cooldown_until' => 0.0];
        }

        if (array_key_exists('timestamps', $decoded)) {
            $timestamps = is_array($decoded['timestamps'])
                ? array_values(array_map('floatval', array_filter($decoded['timestamps'], fn ($ts) => is_numeric($ts))))
                : [];
            $cooldownUntil = isset($decoded['cooldown_until']) && is_numeric($decoded['cooldown_until'])
                ? (float) $decoded['cooldown_until']
                : 0.0;

            return [
                'timestamps' => $timestamps,
                'cooldown_until' => $cooldownUntil,
            ];
        }

        return [
            'timestamps' => array_values(array_map('floatval', array_filter($decoded, fn ($ts) => is_numeric($ts)))),
            'cooldown_until' => 0.0,
        ];
    }

    /**
     * @param float[] $timestamps
     * @return float[]
     */
    protected function pruneMinuteWindow(array $timestamps, float $now): array
    {
        return array_values(array_filter(
            $timestamps,
            fn ($ts) => ($now - (float) $ts) < 60.0
        ));
    }

    /**
     * Shared sliding-window evaluation (used atomically inside DatabaseStore / ArrayStore locks).
     *
     * @param float[] $timestamps
     * @return array{allowed: bool, wait_micros: int, timestamps: float[]}
     */
    protected function evaluateWindow(array $timestamps, float $now): array
    {
        $activeMinute = $this->pruneMinuteWindow($timestamps, $now);

        if (count($activeMinute) >= $this->maxPerMinute) {
            $oldestMin = (float) min($activeMinute);
            $waitMicros = (int) ceil(((60.0 - ($now - $oldestMin)) * 1_000_000) + 10_000);

            return [
                'allowed' => false,
                'wait_micros' => max(10_000, $waitMicros),
                'timestamps' => $activeMinute,
            ];
        }

        $activeSecond = array_values(array_filter(
            $activeMinute,
            fn ($ts) => ($now - (float) $ts) < 1.0
        ));

        if (count($activeSecond) >= $this->maxPerSecond) {
            $oldestSec = (float) min($activeSecond);
            $waitMicros = (int) ceil(((1.0 - ($now - $oldestSec)) * 1_000_000) + 10_000);

            return [
                'allowed' => false,
                'wait_micros' => max(10_000, $waitMicros),
                'timestamps' => $activeMinute,
            ];
        }

        $activeMinute[] = $now;

        return [
            'allowed' => true,
            'wait_micros' => 0,
            'timestamps' => $activeMinute,
        ];
    }

    protected function currentMicroTime(): float
    {
        return microtime(true);
    }

    protected function sleepMicros(int $micros): void
    {
        if ($micros > 0) {
            usleep($micros);
        }
    }
}
