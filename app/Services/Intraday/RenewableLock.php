<?php

namespace App\Services\Intraday;

use Carbon\Carbon;
use Illuminate\Cache\Lock as AbstractLock;
use Illuminate\Cache\NoLock;
use Illuminate\Contracts\Cache\Lock;
use ReflectionMethod;
use Throwable;

class RenewableLock
{
    protected Lock $lock;
    protected string $key;
    protected int $ttlSeconds;
    protected int $lastRefreshedTs = 0;

    public function __construct(Lock $lock, string $key, int $ttlSeconds, ?int $lastRefreshedTs = null)
    {
        $this->lock = $lock;
        $this->key = $key;
        $this->ttlSeconds = $ttlSeconds;
        if ($lastRefreshedTs !== null) {
            $this->lastRefreshedTs = $lastRefreshedTs;
        }
    }

    /**
     * Verify that the lock driver provides a real, owner-verified refresh() implementation.
     */
    public static function supportsRenewal(Lock $lock): bool
    {
        if ($lock instanceof NoLock) {
            return false;
        }

        if (!method_exists($lock, 'refresh')) {
            return false;
        }

        try {
            $declaringClass = (new ReflectionMethod($lock, 'refresh'))->getDeclaringClass()->getName();
        } catch (Throwable) {
            return false;
        }

        return $declaringClass !== AbstractLock::class;
    }

    /**
     * Acquire the lock and verify its driver supports renewal.
     * Returns false if already held by another owner; throws RecoveryLockException if driver is unsupported.
     */
    public function acquire(): bool
    {
        if (!$this->lock->get()) {
            return false;
        }

        if (!self::supportsRenewal($this->lock)) {
            $driverClass = get_class($this->lock);
            try {
                $this->lock->release();
            } catch (Throwable) {
                // Best effort cleanup before aborting
            }

            throw new RecoveryLockException(
                "Cache lock driver [{$driverClass}] for [{$this->key}] does not support owner-verified lock renewal."
            );
        }

        $this->lastRefreshedTs = Carbon::now()->getTimestamp();

        return true;
    }

    /**
     * Renew the lease if at least 1 second has elapsed, or verify ownership in the same second.
     *
     * @throws RecoveryLockException when ownership is lost, expired, or driver rejects renewal
     */
    public function renewOrFail(): void
    {
        if (!self::supportsRenewal($this->lock)) {
            throw new RecoveryLockException(
                "Cache lock driver [" . get_class($this->lock) . "] for [{$this->key}] does not support lock renewal."
            );
        }

        $nowTs = Carbon::now()->getTimestamp();

        if ($nowTs > $this->lastRefreshedTs) {
            try {
                $refreshed = $this->lock->refresh($this->ttlSeconds);
            } catch (Throwable $e) {
                throw new RecoveryLockException(
                    "Failed to renew lock [{$this->key}]: {$e->getMessage()}",
                    0,
                    $e
                );
            }

            if ($refreshed !== true) {
                throw new RecoveryLockException(
                    "Lost ownership or failed to renew lock [{$this->key}] (expired or held by another process)."
                );
            }

            $this->lastRefreshedTs = $nowTs;

            return;
        }

        if (method_exists($this->lock, 'isOwnedByCurrentProcess') && !$this->lock->isOwnedByCurrentProcess()) {
            throw new RecoveryLockException(
                "Lost ownership of lock [{$this->key}]."
            );
        }
    }

    public function release(): bool
    {
        try {
            return (bool) $this->lock->release();
        } catch (Throwable) {
            return false;
        }
    }

    public function canRenew(): bool
    {
        return self::supportsRenewal($this->lock);
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getTtlSeconds(): int
    {
        return $this->ttlSeconds;
    }
}
