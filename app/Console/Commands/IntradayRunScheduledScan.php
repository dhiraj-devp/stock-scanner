<?php

namespace App\Console\Commands;

use App\Models\ScanLock;
use App\Services\Intraday\IncompleteInitializationException;
use App\Services\Intraday\IntradaySessionManager;
use App\Services\Intraday\RecoveryLockException;
use App\Services\Intraday\RenewableLock;
use App\Services\Intraday\ScanLockBusyException;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class IntradayRunScheduledScan extends Command
{
    protected $signature = 'intraday:run-scheduled-scan {slot : Scheduled slot (09:20, 09:25, or 09:30)} {--date= : Trading date (YYYY-MM-DD)}';
    protected $description = 'Run one of the three scheduled stock-selection scans (09:20, 09:25, 09:30 IST)';

    public function handle(IntradaySessionManager $sessionManager): int
    {
        $slot = (string) $this->argument('slot');
        $date = $this->option('date')
            ? Carbon::parse((string) $this->option('date'), 'Asia/Kolkata')->toDateString()
            : Carbon::now('Asia/Kolkata')->toDateString();

        if (ScanLock::isActive('stock_scanner_scan')) {
            $this->error("Scan blocked for slot {$slot}: active ScanLock is currently held by another process. Please retry.");
            return self::FAILURE;
        }

        $stockLease = new RenewableLock(
            Cache::lock(IntradayRecover::STOCK_SELECTION_OVERLAP_KEY, IntradayRecover::STOCK_SELECTION_LOCK_TTL_SECONDS),
            IntradayRecover::STOCK_SELECTION_OVERLAP_KEY,
            IntradayRecover::STOCK_SELECTION_LOCK_TTL_SECONDS
        );

        try {
            if (!$stockLease->acquire()) {
                $this->error("Scan blocked for slot {$slot}: stock-selection runner lock (" . IntradayRecover::STOCK_SELECTION_OVERLAP_KEY . ") is currently held by another process. Please retry.");
                return self::FAILURE;
            }
        } catch (RecoveryLockException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        try {
            $heartbeat = fn () => $stockLease->renewOrFail();
            $result = $sessionManager->runScheduledStockSelection($slot, $date, null, null, null, null, 0, $heartbeat);
            $this->info("[{$slot}] {$result['status']}: {$result['message']}");

            return in_array($result['status'], ['COMPLETED', 'ALREADY_COMPLETED', 'SKIPPED'], true)
                ? self::SUCCESS
                : self::FAILURE;
        } catch (ScanLockBusyException|IncompleteInitializationException|RecoveryLockException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        } finally {
            $stockLease->release();
        }
    }
}
