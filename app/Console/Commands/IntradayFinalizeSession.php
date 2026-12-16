<?php

namespace App\Console\Commands;

use App\Services\Intraday\IncompleteInitializationException;
use App\Services\Intraday\IntradaySessionFinalizer;
use App\Services\Intraday\IntradaySessionManager;
use App\Services\Intraday\RecoveryLockException;
use App\Services\Intraday\RenewableLock;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class IntradayFinalizeSession extends Command
{
    protected $signature = 'intraday:finalize-session {--date= : Trading date (YYYY-MM-DD)}';
    protected $description = 'Finalize intraday session at 11:00 AM IST cutoff and stop new signal generation';

    public function handle(IntradaySessionManager $sessionManager, IntradaySessionFinalizer $finalizer): int
    {
        $date = $this->option('date')
            ? Carbon::parse((string) $this->option('date'), 'Asia/Kolkata')->toDateString()
            : Carbon::now('Asia/Kolkata')->toDateString();

        $cycleLockKey = IntradayRecover::INTRADAY_CYCLE_OVERLAP_KEY_PREFIX . $date;
        $cycleLease = new RenewableLock(
            Cache::lock($cycleLockKey, IntradayRecover::INTRADAY_CYCLE_LOCK_TTL_SECONDS),
            $cycleLockKey,
            IntradayRecover::INTRADAY_CYCLE_LOCK_TTL_SECONDS
        );

        try {
            if (!$cycleLease->acquire()) {
                $this->error("Finalization blocked: intraday cycle/finalization lock ({$cycleLockKey}) is currently held by another process for {$date}. Please retry.");
                return self::FAILURE;
            }
        } catch (RecoveryLockException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        try {
            $heartbeat = fn () => $cycleLease->renewOrFail();
            $session = $sessionManager->requireInitializedSession($date, true);
            $result = $finalizer->finalize($session, null, null, $heartbeat);
        } catch (IncompleteInitializationException|RecoveryLockException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        } finally {
            $cycleLease->release();
        }

        $this->info($result['message'] ?? "Finalized: {$result['status']}");
        return self::SUCCESS;
    }
}
