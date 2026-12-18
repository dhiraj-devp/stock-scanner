<?php

namespace App\Console\Commands;

use App\Services\Intraday\IncompleteInitializationException;
use App\Services\Intraday\IntradaySessionManager;
use App\Services\Intraday\RecoveryLockException;
use App\Services\Intraday\RenewableLock;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class IntradayInitSession extends Command
{
    protected $signature = 'intraday:init-session {--date= : Trading date (YYYY-MM-DD, defaults to today IST)}';
    protected $description = 'Initialize intraday trading session and sync previous trading day High/Low levels';

    public function handle(IntradaySessionManager $sessionManager): int
    {
        $date = $this->option('date')
            ? Carbon::parse((string) $this->option('date'), 'Asia/Kolkata')->toDateString()
            : Carbon::now('Asia/Kolkata')->toDateString();

        $initLockKey = IntradayRecover::INIT_OVERLAP_KEY_PREFIX . $date;
        $initLease = new RenewableLock(
            Cache::lock($initLockKey, IntradayRecover::INIT_LOCK_TTL_SECONDS),
            $initLockKey,
            IntradayRecover::INIT_LOCK_TTL_SECONDS
        );

        try {
            if (!$initLease->acquire()) {
                $this->error("Initialization blocked: session initialization lock ({$initLockKey}) is currently held by another process for {$date}. Please retry.");
                return self::FAILURE;
            }
        } catch (RecoveryLockException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        try {
            if (IntradaySessionManager::hasActiveInitializationBatch($date)) {
                $this->error("Initialization blocked: chunked initialization batch is currently active for {$date}. Please retry once it completes.");
                return self::FAILURE;
            }

            $initHeartbeat = fn () => $initLease->renewOrFail();
            $session = $sessionManager->initializeSession($date, null, $initHeartbeat);

            $this->info("Session [{$session->trading_date}] status: {$session->session_status}");
            if ($session->status_reason) {
                $this->warn($session->status_reason);
            }

            return self::SUCCESS;
        } catch (IncompleteInitializationException|RecoveryLockException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        } finally {
            $initLease->release();
        }
    }
}
