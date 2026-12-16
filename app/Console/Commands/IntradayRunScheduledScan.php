<?php

namespace App\Console\Commands;

use App\Services\Intraday\IntradaySessionManager;
use Carbon\Carbon;
use Illuminate\Console\Command;

class IntradayRunScheduledScan extends Command
{
    protected $signature = 'intraday:run-scheduled-scan {slot : Scheduled slot (09:20, 09:25, or 09:30)} {--date= : Trading date (YYYY-MM-DD)}';
    protected $description = 'Run one of the three scheduled stock-selection scans (09:20, 09:25, 09:30 IST)';

    public function handle(IntradaySessionManager $sessionManager): int
    {
        $slot = (string) $this->argument('slot');
        $date = $this->option('date') ?: Carbon::now('Asia/Kolkata')->toDateString();

        $result = $sessionManager->runScheduledStockSelection($slot, $date);
        $this->info("[{$slot}] {$result['status']}: {$result['message']}");

        return in_array($result['status'], ['COMPLETED', 'ALREADY_COMPLETED', 'SKIPPED'], true)
            ? self::SUCCESS
            : self::FAILURE;
    }
}
