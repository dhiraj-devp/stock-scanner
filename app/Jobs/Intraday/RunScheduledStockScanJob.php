<?php

namespace App\Jobs\Intraday;

use App\Models\ScanLock;
use App\Services\Intraday\IncompleteInitializationException;
use App\Services\Intraday\IntradaySessionManager;
use Carbon\Carbon;
use DateTime;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

class RunScheduledStockScanJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $maxExceptions = 5;
    public int $timeout = 300;
    public int $uniqueFor = 3600;

    public string $slot;
    public string $tradingDate;

    public function __construct(string $slot, ?string $tradingDate = null)
    {
        $this->slot = $slot;
        $this->tradingDate = $tradingDate ?: Carbon::now('Asia/Kolkata')->toDateString();
        $this->onQueue('stock-selection');
    }

    public function uniqueId(): string
    {
        return "stock_selection_{$this->tradingDate}_{$this->slot}";
    }

    /**
     * Allow lock-contention releases for up to 20 minutes without exhausting retry attempts.
     * Genuine uncaught exceptions remain capped by $maxExceptions.
     */
    public function retryUntil(): DateTime
    {
        return now()->addMinutes(20);
    }

    /**
     * Serialize all scheduled stock-selection scans so 09:20, 09:25, and 09:30
     * never collide on ScanLock or silently skip when an earlier scan takes longer.
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('stock-selection-serialized-runner'))->shared()->releaseAfter(15)->expireAfter(330),
        ];
    }

    public function backoff(): array
    {
        return [15, 30, 60, 120];
    }

    public function handle(IntradaySessionManager $sessionManager): void
    {
        // Release without consuming $maxExceptions while initialization or an external/manual ScanLock is active
        if ($this->job !== null && IntradaySessionManager::isInitializationLockHeld($this->tradingDate)) {
            $this->release(15);
            return;
        }

        if ($this->job !== null && ScanLock::isActive('stock_scanner_scan')) {
            $this->release(30);
            return;
        }

        try {
            $sessionManager->runScheduledStockSelection($this->slot, $this->tradingDate);
        } catch (IncompleteInitializationException $e) {
            if ($this->job !== null && IntradaySessionManager::isInitializationLockHeld($this->tradingDate)) {
                $this->release(15);
                return;
            }
            throw $e;
        }
    }
}
