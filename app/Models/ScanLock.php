<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

class ScanLock extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'lock_key',
        'acquired_by',
        'acquired_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'acquired_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * Normalized current timestamp in the configured application timezone
     * so raw DB queries and Eloquent datetime casts never diverge across UTC/IST.
     */
    public static function appNow(): Carbon
    {
        return Carbon::now()->timezone((string) config('app.timezone', 'UTC'));
    }

    /**
     * Check whether an unexpired lock currently exists for the given key.
     */
    public static function isActive(string $key = 'stock_scanner_scan'): bool
    {
        $nowStr = self::appNow()->format('Y-m-d H:i:s');

        return static::where('lock_key', $key)
            ->where('expires_at', '>', $nowStr)
            ->exists();
    }

    /**
     * Return active lock record if unexpired, or null.
     */
    public static function getActive(string $key = 'stock_scanner_scan'): ?self
    {
        $nowStr = self::appNow()->format('Y-m-d H:i:s');

        return static::where('lock_key', $key)
            ->where('expires_at', '>', $nowStr)
            ->first();
    }

    /**
     * Attempt to acquire a distributed lock in the database.
     */
    public static function acquire(string $key, string $owner, int $ttlSeconds = 300): bool
    {
        $now = self::appNow();
        $nowStr = $now->format('Y-m-d H:i:s');
        $expires = $now->copy()->addSeconds($ttlSeconds);
        $expiresStr = $expires->format('Y-m-d H:i:s');

        // Delete expired locks first
        static::where('lock_key', $key)->where('expires_at', '<=', $nowStr)->delete();

        // If lock is already held by this same owner, extend expiry (re-entrant lock)
        $existing = static::where('lock_key', $key)->first();
        if ($existing) {
            if ($existing->acquired_by === $owner) {
                static::where('lock_key', $key)
                    ->where('acquired_by', $owner)
                    ->update(['expires_at' => $expiresStr]);
                return true;
            }
            return false;
        }

        try {
            DB::table('scan_locks')->insert([
                'lock_key' => $key,
                'acquired_by' => $owner,
                'acquired_at' => $nowStr,
                'expires_at' => $expiresStr,
            ]);
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Renew an actively held, unexpired lock owned by the given owner.
     * Returns false if missing, expired, or owned by another scan.
     */
    public static function renew(string $key, string $owner, int $ttlSeconds = 300): bool
    {
        $now = self::appNow();
        $nowStr = $now->format('Y-m-d H:i:s');

        $existing = static::where('lock_key', $key)
            ->where('acquired_by', $owner)
            ->where('expires_at', '>', $nowStr)
            ->first();

        if (!$existing) {
            return false;
        }

        $expires = $now->copy()->addSeconds($ttlSeconds);
        $expiresStr = $expires->format('Y-m-d H:i:s');

        if ($existing->expires_at && $existing->expires_at->timezone($now->getTimezone())->gte($expires)) {
            return true;
        }

        $affected = static::where('lock_key', $key)
            ->where('acquired_by', $owner)
            ->where('expires_at', '>', $nowStr)
            ->update(['expires_at' => $expiresStr]);

        if ($affected >= 1) {
            return true;
        }

        return static::where('lock_key', $key)
            ->where('acquired_by', $owner)
            ->where('expires_at', '>', $nowStr)
            ->exists();
    }

    /**
     * Release the lock if owned by owner.
     */
    public static function release(string $key, string $owner): bool
    {
        return (bool) static::where('lock_key', $key)
            ->where('acquired_by', $owner)
            ->delete();
    }
}
