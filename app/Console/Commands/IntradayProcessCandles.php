<?php

namespace App\Console\Commands;

use App\Services\Intraday\IncompleteInitializationException;
use App\Services\Intraday\IntradaySessionManager;
use App\Services\Intraday\IntradaySignalProcessor;
use App\Services\Intraday\RecoveryLockException;
use App\Services\Intraday\RenewableLock;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class IntradayProcessCandles extends Command
{
    protected $signature = 'intraday:process-candles {--date= : Trading date (YYYY-MM-DD)} {--as-of= : Timestamp in IST (YYYY-MM-DD HH:MM:SS)}';
    protected $description = 'Collect completed 5-minute OHLCV candles and evaluate intraday strategies';

    public function handle(IntradaySessionManager $sessionManager, IntradaySignalProcessor $processor): int
    {
        $nowIst = Carbon::now('Asia/Kolkata');
        $date = $this->option('date')
            ? Carbon::parse((string) $this->option('date'), 'Asia/Kolkata')->toDateString()
            : $nowIst->toDateString();
        $asOf = $this->option('as-of') ? Carbon::parse((string) $this->option('as-of'), 'Asia/Kolkata') : $nowIst;

        $cycleLockKey = IntradayRecover::INTRADAY_CYCLE_OVERLAP_KEY_PREFIX . $date;
        $cycleLease = new RenewableLock(
            Cache::lock($cycleLockKey, IntradayRecover::INTRADAY_CYCLE_LOCK_TTL_SECONDS),
            $cycleLockKey,
            IntradayRecover::INTRADAY_CYCLE_LOCK_TTL_SECONDS
        );

        try {
            if (!$cycleLease->acquire()) {
                $this->error("Candle processing blocked: intraday cycle/finalization lock ({$cycleLockKey}) is currently held by another process for {$date}. Please retry.");
                return self::FAILURE;
            }
        } catch (RecoveryLockException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        try {
            $heartbeat = fn () => $cycleLease->renewOrFail();
            $session = $sessionManager->requireInitializedSession($date, true);
            $result = $processor->processCycle($session, $asOf, null, null, $heartbeat);
        } catch (IncompleteInitializationException|RecoveryLockException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        } finally {
            $cycleLease->release();
        }

        $this->info("Intraday cycle status: {$result['status']}");
        return self::SUCCESS;
    }
}
