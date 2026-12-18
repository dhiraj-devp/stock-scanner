<?php

namespace App\Console\Commands;

use App\Models\ScanLock;
use App\Models\StockScan;
use App\Services\Intraday\IncompleteInitializationException;
use App\Services\Intraday\IntradaySessionFinalizer;
use App\Services\Intraday\IntradaySessionManager;
use App\Services\Intraday\IntradaySignalProcessor;
use App\Services\Intraday\RecoveryLockException;
use App\Services\Intraday\RenewableLock;
use App\Services\Intraday\ScanLockBusyException;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class IntradayRecover extends Command
{
    public const RECOVERY_LOCK_TTL_SECONDS = 360;
    public const MAX_RECOVERY_DURATION_SECONDS = 1500;
    public const INIT_OVERLAP_KEY_PREFIX = 'laravel-queue-overlap:intraday_init_';
    public const INIT_LOCK_TTL_SECONDS = 210;
    public const STOCK_SELECTION_OVERLAP_KEY = 'laravel-queue-overlap:stock-selection-serialized-runner';
    public const STOCK_SELECTION_LOCK_TTL_SECONDS = 330;
    public const INTRADAY_CYCLE_OVERLAP_KEY_PREFIX = 'laravel-queue-overlap:intraday_cycle_';
    public const INTRADAY_CYCLE_LOCK_TTL_SECONDS = 270;

    protected $signature = 'intraday:recover {--date= : Trading date (YYYY-MM-DD, defaults to today IST)}';
    protected $description = 'Recover interrupted intraday session, missed stock-selection slots (without repeating completed runs), candles, and finalization';

    public function handle(
        IntradaySessionManager $sessionManager,
        IntradaySignalProcessor $processor,
        IntradaySessionFinalizer $finalizer
    ): int {
        $nowIst = Carbon::now('Asia/Kolkata');
        $date = $this->option('date')
            ? Carbon::parse((string) $this->option('date'), 'Asia/Kolkata')->toDateString()
            : $nowIst->toDateString();

        $recoverLockKey = "intraday_recover_{$date}";
        $recoverLease = new RenewableLock(
            Cache::lock($recoverLockKey, self::RECOVERY_LOCK_TTL_SECONDS),
            $recoverLockKey,
            self::RECOVERY_LOCK_TTL_SECONDS
        );

        try {
            if (!$recoverLease->acquire()) {
                $this->error("Recovery conflict: another intraday:recover process is already running for {$date}. Please retry once it completes.");
                return self::FAILURE;
            }
        } catch (RecoveryLockException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $startedTs = Carbon::now()->getTimestamp();
        $abortRequested = false;

        $signals = array_values(array_filter([
            defined('SIGTERM') ? SIGTERM : null,
            defined('SIGINT') ? SIGINT : null,
        ]));
        if (!empty($signals)) {
            $this->trap($signals, function () use (&$abortRequested): void {
                $abortRequested = true;
            });
        }

        $guardAndRenew = function (RenewableLock ...$leases) use (&$abortRequested, $startedTs): void {
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }

            if ($abortRequested) {
                throw new RecoveryLockException('Recovery aborted cleanly after receiving termination signal.');
            }

            if ((Carbon::now()->getTimestamp() - $startedTs) > self::MAX_RECOVERY_DURATION_SECONDS) {
                throw new RecoveryLockException(
                    'Recovery execution budget of ' . self::MAX_RECOVERY_DURATION_SECONDS . 's exceeded.'
                );
            }

            foreach ($leases as $lease) {
                $lease->renewOrFail();
            }
        };

        try {
            // Step A: Coordinate session initialization & previous-day level sync with InitializeIntradaySessionJob
            $initLockKey = self::INIT_OVERLAP_KEY_PREFIX . $date;
            $initLease = new RenewableLock(
                Cache::lock($initLockKey, self::INIT_LOCK_TTL_SECONDS),
                $initLockKey,
                self::INIT_LOCK_TTL_SECONDS
            );

            if (!$initLease->acquire()) {
                $this->error("Recovery blocked: session initialization lock ({$initLockKey}) is currently held by another process for {$date}. Please retry.");
                return self::FAILURE;
            }

            try {
                if (IntradaySessionManager::hasActiveInitializationBatch($date)) {
                    $this->error("Recovery blocked: chunked initialization batch is currently active for {$date}. Please retry once it completes.");
                    return self::FAILURE;
                }

                $initHeartbeat = fn () => $guardAndRenew($recoverLease, $initLease);
                $session = $sessionManager->initializeSession($date, null, $initHeartbeat);
            } finally {
                $initLease->release();
            }

            if ($session->session_status === 'SKIPPED') {
                $this->warn("Session {$date} skipped: {$session->status_reason}");
                return self::SUCCESS;
            }

            $guardAndRenew($recoverLease);

            // Step B: Recover any missed scheduled stock-selection slots without repeating completed runs
            foreach (IntradaySessionManager::VALID_SLOTS as $slot) {
                $guardAndRenew($recoverLease);

                $slotTime = Carbon::parse("{$date} {$slot}:00", 'Asia/Kolkata');
                if ($nowIst->lt($slotTime)) {
                    continue;
                }

                $completedScan = StockScan::whereDate('scan_date', $date)
                    ->where('scan_type', 'cron')
                    ->where('scheduled_slot', $slot)
                    ->where('scan_status', 'completed')
                    ->first();

                if ($completedScan) {
                    $this->line("Slot {$slot}: already completed (preserved).");
                    if ($slot === '09:30') {
                        $sessionManager->ensureImmutableFinalSnapshot($date, $completedScan, $session);
                    }
                    continue;
                }

                // Exit immediately if manual/active ScanLock is held instead of sleeping 120s
                if (ScanLock::isActive('stock_scanner_scan')) {
                    $this->error("Recovery blocked for slot {$slot}: active ScanLock is currently held. Leaving slot {$slot} recoverable; please retry once it completes.");
                    return self::FAILURE;
                }

                // Coordinate with RunScheduledStockScanJob using exact shared overlap lock key
                $stockLease = new RenewableLock(
                    Cache::lock(self::STOCK_SELECTION_OVERLAP_KEY, self::STOCK_SELECTION_LOCK_TTL_SECONDS),
                    self::STOCK_SELECTION_OVERLAP_KEY,
                    self::STOCK_SELECTION_LOCK_TTL_SECONDS
                );

                if (!$stockLease->acquire()) {
                    $this->error("Recovery blocked for slot {$slot}: stock-selection runner lock (" . self::STOCK_SELECTION_OVERLAP_KEY . ") is currently held by another process. Please retry.");
                    return self::FAILURE;
                }

                try {
                    $this->info("Recovering missed/incomplete scheduled scan slot {$slot}...");
                    $stockHeartbeat = fn () => $guardAndRenew($recoverLease, $stockLease);
                    $slotResult = $sessionManager->runScheduledStockSelection($slot, $date, null, null, null, null, 0, $stockHeartbeat);

                    if (in_array($slotResult['status'] ?? '', ['BLOCKED', 'FAILED'], true)) {
                        $this->error("Recovery stopped for slot {$slot}: " . ($slotResult['message'] ?? $slotResult['status']));
                        return self::FAILURE;
                    }
                } catch (ScanLockBusyException $e) {
                    $this->error("Recovery blocked for slot {$slot}: {$e->getMessage()} Leaving slot {$slot} recoverable.");
                    return self::FAILURE;
                } finally {
                    $stockLease->release();
                }
            }

            $guardAndRenew($recoverLease);

            // Step C: Coordinate candle processing & finalization with queue jobs using exact shared cycle key
            $cycleLockKey = self::INTRADAY_CYCLE_OVERLAP_KEY_PREFIX . $date;
            $cycleLease = new RenewableLock(
                Cache::lock($cycleLockKey, self::INTRADAY_CYCLE_LOCK_TTL_SECONDS),
                $cycleLockKey,
                self::INTRADAY_CYCLE_LOCK_TTL_SECONDS
            );

            if (!$cycleLease->acquire()) {
                $this->error("Recovery blocked: intraday cycle/finalization lock ({$cycleLockKey}) is currently held by another process for {$date}. Please retry.");
                return self::FAILURE;
            }

            try {
                $cycleHeartbeat = fn () => $guardAndRenew($recoverLease, $cycleLease);
                $cutoff = Carbon::parse("{$date} 11:00:00", 'Asia/Kolkata');

                if ($nowIst->gte($cutoff)) {
                    $finalizer->finalize($session->fresh(), null, null, $cycleHeartbeat);
                    $this->info("Intraday session {$date} recovered and finalized.");
                } else {
                    $processor->processCycle($session->fresh(), $nowIst, null, null, $cycleHeartbeat);
                    $this->info("Intraday session {$date} caught up through {$nowIst->format('H:i')} IST.");
                }
            } finally {
                $cycleLease->release();
            }

            return self::SUCCESS;
        } catch (RecoveryLockException|IncompleteInitializationException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        } finally {
            $this->untrap();
            $recoverLease->release();
        }
    }
}
