<?php

namespace App\Console\Commands;

use App\Services\StockScanner\StockScanOrchestrator;
use Illuminate\Console\Command;

class RunStockScan extends Command
{
    protected $signature = 'scanner:run {--type=manual : Scan execution type (manual or cron)}';
    protected $description = 'Trigger the synchronous stock scan orchestrator';

    public function handle(StockScanOrchestrator $orchestrator): int
    {
        $type = $this->option('type') ?: 'manual';
        $this->info("Initiating {$type} stock market scan...");

        $scan = $orchestrator->execute($type);

        $this->line("Scan Reference: <comment>{$scan->scan_reference}</comment>");
        $this->line("Scan Status:    <info>{$scan->scan_status}</info>");
        $this->line("Market Direction: <info>{$scan->market_direction}</info>");
        $this->line("Reason: {$scan->final_market_reason}");

        if ($scan->scan_status === 'blocked') {
            $this->warn("Scan blocked by market-direction gate or prerequisite check.");
            return self::FAILURE;
        }

        if ($scan->scan_status === 'failed') {
            $this->error("Scan failed: {$scan->error_message}");
            return self::FAILURE;
        }

        $this->info("Scan completed successfully.");
        return self::SUCCESS;
    }
}
