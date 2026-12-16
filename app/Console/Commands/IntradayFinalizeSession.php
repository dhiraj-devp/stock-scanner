<?php

namespace App\Console\Commands;

use App\Services\Intraday\IntradaySessionFinalizer;
use App\Services\Intraday\IntradaySessionManager;
use Carbon\Carbon;
use Illuminate\Console\Command;

class IntradayFinalizeSession extends Command
{
    protected $signature = 'intraday:finalize-session {--date= : Trading date (YYYY-MM-DD)}';
    protected $description = 'Finalize intraday session at 11:00 AM IST cutoff and stop new signal generation';

    public function handle(IntradaySessionManager $sessionManager, IntradaySessionFinalizer $finalizer): int
    {
        $date = $this->option('date') ?: Carbon::now('Asia/Kolkata')->toDateString();
        $session = $sessionManager->initializeSession($date);
        $result = $finalizer->finalize($session);

        $this->info($result['message'] ?? "Finalized: {$result['status']}");
        return self::SUCCESS;
    }
}
