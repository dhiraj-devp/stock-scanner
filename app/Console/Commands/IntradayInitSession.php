<?php

namespace App\Console\Commands;

use App\Services\Intraday\IntradaySessionManager;
use Carbon\Carbon;
use Illuminate\Console\Command;

class IntradayInitSession extends Command
{
    protected $signature = 'intraday:init-session {--date= : Trading date (YYYY-MM-DD, defaults to today IST)}';
    protected $description = 'Initialize intraday trading session and sync previous trading day High/Low levels';

    public function handle(IntradaySessionManager $sessionManager): int
    {
        $date = $this->option('date') ?: Carbon::now('Asia/Kolkata')->toDateString();
        $session = $sessionManager->initializeSession($date);

        $this->info("Session [{$session->trading_date}] status: {$session->session_status}");
        if ($session->status_reason) {
            $this->warn($session->status_reason);
        }

        return self::SUCCESS;
    }
}
