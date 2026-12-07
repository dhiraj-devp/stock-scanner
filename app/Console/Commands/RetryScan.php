<?php

namespace App\Console\Commands;

use App\Models\StockScan;
use App\Services\StockScanner\StockScanOrchestrator;
use Illuminate\Console\Command;

class RetryScan extends Command
{
    protected $signature = 'scanner:retry {scan_id? : ID of the stock scan to retry}';
    protected $description = 'Resume and retry an interrupted or failed stock scan from its saved stage';

    public function handle(StockScanOrchestrator $orchestrator): int
    {
        $scanId = $this->argument('scan_id');

        if ($scanId) {
            $scan = StockScan::find($scanId);
            if (!$scan) {
                $this->error("StockScan #{$scanId} not found.");
                return self::FAILURE;
            }
        } else {
            // Find most recent failed or incomplete scan
            $scan = StockScan::whereIn('scan_status', ['failed', 'running'])
                ->latest('id')
                ->first();

            if (!$scan) {
                $this->warn("No failed or incomplete scans found to retry.");
                return self::SUCCESS;
            }
        }

        $this->info("Resuming Scan #{$scan->id} [{$scan->scan_reference}] from Stage: {$scan->execution_stage}");

        $result = $orchestrator->retryScan($scan);
        $this->line("Status: " . ($result['message'] ?? 'Resumed'));

        // Step through remaining stages
        while ($scan->scan_status === 'running' && $scan->execution_stage !== StockScan::STAGE_13_COMPLETED) {
            $this->line("Executing {$scan->execution_stage}...");
            $stepResult = $orchestrator->processNextStage($scan);
            $scan->refresh();

            $this->line("  -> " . ($stepResult['message'] ?? 'Processed'));

            if (!$stepResult['success'] || in_array($scan->scan_status, ['failed', 'blocked'])) {
                break;
            }
        }

        if ($scan->scan_status === 'completed') {
            $this->info("Scan #{$scan->id} resumed and completed successfully. Market Direction: {$scan->market_direction}");
            return self::SUCCESS;
        }

        if ($scan->scan_status === 'blocked') {
            $this->warn("Scan #{$scan->id} blocked: {$scan->final_market_reason}");
            return self::SUCCESS;
        }

        $this->error("Scan #{$scan->id} failed at {$scan->execution_stage}: {$scan->error_message}");
        return self::FAILURE;
    }
}
