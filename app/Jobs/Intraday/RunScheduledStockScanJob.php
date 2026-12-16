<?php

namespace App\Jobs\Intraday;

use App\Services\Intraday\IntradaySessionManager;
use Carbon\Carbon;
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

    public int $tries = 5;
    public int $timeout = 360;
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
     * Serialize all scheduled stock-selection scans so 09:20, 09:25, and 09:30
     * never collide on ScanLock or silently skip when an earlier scan takes longer.
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('stock-selection-serialized-runner'))->releaseAfter(15)->expireAfter(360),
        ];
    }

    public function backoff(): array
    {
        return [15, 30, 60, 120];
    }

    public function handle(IntradaySessionManager $sessionManager): void
    {
        $sessionManager->runScheduledStockSelection($this->slot, $this->tradingDate);
    }
}
