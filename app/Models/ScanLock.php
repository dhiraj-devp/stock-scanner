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
     * Attempt to acquire a distributed lock in the database.
     */
    public static function acquire(string $key, string $owner, int $ttlSeconds = 300): bool
    {
        $now = Carbon::now('Asia/Kolkata');
        $expires = $now->copy()->addSeconds($ttlSeconds);

        // Delete expired locks first
        static::where('lock_key', $key)->where('expires_at', '<', $now)->delete();

        // If lock is already held by this same owner, extend expiry (re-entrant lock)
        $existing = static::where('lock_key', $key)->first();
        if ($existing) {
            if ($existing->acquired_by === $owner) {
                $existing->update([
                    'expires_at' => $expires,
                ]);
                return true;
            }
            return false;
        }

        try {
            DB::table('scan_locks')->insert([
                'lock_key' => $key,
                'acquired_by' => $owner,
                'acquired_at' => $now,
                'expires_at' => $expires,
            ]);
            return true;
        } catch (Throwable) {
            return false;
        }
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
