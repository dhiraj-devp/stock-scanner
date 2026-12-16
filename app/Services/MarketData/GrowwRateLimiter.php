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
    public const REDIS_KEY = 'groww_api_rate_limiter';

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
     * until global per-second and per-minute Groww rate limits allow a request.
     */
    public function throttle(?callable $heartbeat = null): void
    {
        while (true) {
            $attempt = $this->tryAcquireSlot();

            if ($attempt['allowed']) {
                if ($heartbeat !== null) {
                    $heartbeat();
                }

                return;
            }

            $waitMicros = max(10000, (int) $attempt['wait_micros']);

            // Sleep in bounded slices so renewable lock heartbeats stay fresh during long 60s window waits
            $remainingMicros = $waitMicros;
            while ($remainingMicros > 0) {
                if ($heartbeat !== null) {
                    $heartbeat();
                }

                $sliceMicros = min(5_000_000, $remainingMicros);
                usleep($sliceMicros);
                $remainingMicros -= $sliceMicros;
            }

            if ($heartbeat !== null) {
                $heartbeat();
            }
        }
    }

    /**
     * Attempt to reserve one request slot atomically in the active shared store.
     *
     * @return array{allowed: bool, wait_micros: int}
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
            $store->connection()->del($store->getPrefix() . self::REDIS_KEY);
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
     * Execute atomic dual-window sliding check-and-insert via Redis Lua script.
     *
     * @return array{allowed: bool, wait_micros: int}
     */
    protected function acquireViaRedisLua(RedisStore $store, ?float $nowOverride = null): array
    {
        $lua = <<<'LUA'
local key = KEYS[1]
local now_us = tonumber(ARGV[1])
local max_sec = tonumber(ARGV[2])
local max_min = tonumber(ARGV[3])
local member = ARGV[4]

redis.call('ZREMRANGEBYSCORE', key, '-inf', now_us - 60000000)

local min_count = redis.call('ZCARD', key)
if min_count >= max_min then
    local oldest = redis.call('ZRANGE', key, 0, 0, 'WITHSCORES')
    local wait_us = 10000
    if oldest[2] then
        wait_us = math.max(10000, math.ceil((tonumber(oldest[2]) + 60000000) - now_us + 10000))
    end
    return {0, wait_us}
end

local sec_cutoff = now_us - 1000000
local sec_count = redis.call('ZCOUNT', key, sec_cutoff, '+inf')
if sec_count >= max_sec then
    local oldest_sec = redis.call('ZRANGEBYSCORE', key, sec_cutoff, '+inf', 'WITHSCORES', 'LIMIT', 0, 1)
    local wait_us = 10000
    if oldest_sec[2] then
        wait_us = math.max(10000, math.ceil((tonumber(oldest_sec[2]) + 1000000) - now_us + 10000))
    end
    return {0, wait_us}
end

redis.call('ZADD', key, now_us, member)
redis.call('EXPIRE', key, 65)
return {1, 0}
LUA;

        $nowUs = (int) round(($nowOverride ?? $this->currentMicroTime()) * 1_000_000);
        $member = $nowUs . '-' . bin2hex(random_bytes(6));
        $key = $store->getPrefix() . self::REDIS_KEY;

        $result = $store->connection()->eval(
            $lua,
            1,
            $key,
            $nowUs,
            $this->maxPerSecond,
            $this->maxPerMinute,
            $member
        );

        return [
            'allowed' => (int) ($result[0] ?? 0) === 1,
            'wait_micros' => (int) ($result[1] ?? 10000),
        ];
    }

    /**
     * Execute atomic dual-window sliding check-and-insert via DB transaction + FOR UPDATE row lock.
     *
     * @return array{allowed: bool, wait_micros: int}
     */
    protected function acquireViaDatabaseTransaction(DatabaseStore $store, string $storeName, ?float $nowOverride = null): array
    {
        $connection = $store->getConnection();
        $table = (string) config("cache.stores.{$storeName}.table", 'cache');
        $key = $store->getPrefix() . self::CACHE_KEY;

        return $connection->transaction(function () use ($connection, $table, $key, $nowOverride) {
            $now = $nowOverride ?? $this->currentMicroTime();

            $connection->table($table)->insertOrIgnore([
                'key' => $key,
                'value' => json_encode([]),
                'expiration' => (int) ceil($now) + 120,
            ]);

            $row = $connection->table($table)
                ->where('key', $key)
                ->lockForUpdate()
                ->first();

            $timestamps = [];
            if ($row && is_string($row->value)) {
                $decoded = json_decode($row->value, true);
                if (is_array($decoded)) {
                    $timestamps = array_values(array_filter($decoded, fn ($ts) => is_numeric($ts)));
                }
            }

            $decision = $this->evaluateWindow($timestamps, $now);

            $connection->table($table)
                ->where('key', $key)
                ->update([
                    'value' => json_encode($decision['timestamps']),
                    'expiration' => (int) ceil($now) + 120,
                ]);

            return [
                'allowed' => $decision['allowed'],
                'wait_micros' => $decision['wait_micros'],
            ];
        }, 3);
    }

    /**
     * Testing-only in-process shared sliding window backed by ArrayStore.
     *
     * @return array{allowed: bool, wait_micros: int}
     */
    protected function acquireViaArrayStore(ArrayStore $store, ?float $nowOverride = null): array
    {
        return $store->lock(self::CACHE_LOCK_KEY, 5)->block(5, function () use ($store, $nowOverride) {
            $now = $nowOverride ?? $this->currentMicroTime();
            $raw = $store->get(self::CACHE_KEY);
            $timestamps = is_array($raw) ? array_values(array_filter($raw, fn ($ts) => is_numeric($ts))) : [];

            $decision = $this->evaluateWindow($timestamps, $now);
            $store->put(self::CACHE_KEY, $decision['timestamps'], 120);

            return [
                'allowed' => $decision['allowed'],
                'wait_micros' => $decision['wait_micros'],
            ];
        });
    }

    /**
     * Shared sliding-window evaluation (used atomically inside DatabaseStore / ArrayStore locks).
     *
     * @param float[] $timestamps
     * @return array{allowed: bool, wait_micros: int, timestamps: float[]}
     */
    protected function evaluateWindow(array $timestamps, float $now): array
    {
        $activeMinute = array_values(array_filter(
            $timestamps,
            fn ($ts) => ($now - (float) $ts) < 60.0
        ));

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
}
