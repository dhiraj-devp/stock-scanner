<?php

namespace App\Console\Commands;

use App\Models\StockScan;
use App\Services\Intraday\IntradaySessionFinalizer;
use App\Services\Intraday\IntradaySessionManager;
use App\Services\Intraday\IntradaySignalProcessor;
use Carbon\Carbon;
use Illuminate\Console\Command;

class IntradayRecover extends Command
{
    protected $signature = 'intraday:recover {--date= : Trading date (YYYY-MM-DD, defaults to today IST)}';
    protected $description = 'Recover interrupted intraday session, missed stock-selection slots (without repeating completed runs), candles, and finalization';

    public function handle(
        IntradaySessionManager $sessionManager,
        IntradaySignalProcessor $processor,
        IntradaySessionFinalizer $finalizer
    ): int {
        $nowIst = Carbon::now('Asia/Kolkata');
        $date = $this->option('date') ?: $nowIst->toDateString();

        $session = $sessionManager->initializeSession($date);
        if ($session->session_status === 'SKIPPED') {
            $this->warn("Session {$date} skipped: {$session->status_reason}");
            return self::SUCCESS;
        }

        // Recover any missed scheduled stock-selection slots whose time has passed without repeating completed runs
        foreach (IntradaySessionManager::VALID_SLOTS as $slot) {
            $slotTime = Carbon::parse("{$date} {$slot}:00", 'Asia/Kolkata');
            if ($nowIst->lt($slotTime)) {
                continue;
            }

            $alreadyDone = StockScan::whereDate('scan_date', $date)
                ->where('scan_type', 'cron')
                ->where('scheduled_slot', $slot)
                ->where('scan_status', 'completed')
                ->exists();

            if ($alreadyDone) {
                $this->line("Slot {$slot}: already completed (preserved).");
                if ($slot === '09:30') {
                    $completed0930 = StockScan::whereDate('scan_date', $date)
                        ->where('scan_type', 'cron')
                        ->where('scheduled_slot', '09:30')
                        ->where('scan_status', 'completed')
                        ->first();
                    if ($completed0930) {
                        $sessionManager->ensureImmutableFinalSnapshot($date, $completed0930, $session);
                    }
                }
                continue;
            }

            $this->info("Recovering missed/incomplete scheduled scan slot {$slot}...");
            $sessionManager->runScheduledStockSelection($slot, $date);
        }

        $cutoff = Carbon::parse("{$date} 11:00:00", 'Asia/Kolkata');
        if ($nowIst->gte($cutoff)) {
            $finalizer->finalize($session->fresh());
            $this->info("Intraday session {$date} recovered and finalized.");
        } else {
            $processor->processCycle($session->fresh(), $nowIst);
            $this->info("Intraday session {$date} caught up through {$nowIst->format('H:i')} IST.");
        }

        return self::SUCCESS;
    }
}
