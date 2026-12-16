<?php

namespace App\Console\Commands;

use App\Services\Intraday\IntradaySessionManager;
use App\Services\Intraday\IntradaySignalProcessor;
use Carbon\Carbon;
use Illuminate\Console\Command;

class IntradayProcessCandles extends Command
{
    protected $signature = 'intraday:process-candles {--date= : Trading date (YYYY-MM-DD)} {--as-of= : Timestamp in IST (YYYY-MM-DD HH:MM:SS)}';
    protected $description = 'Collect completed 5-minute OHLCV candles and evaluate intraday strategies';

    public function handle(IntradaySessionManager $sessionManager, IntradaySignalProcessor $processor): int
    {
        $nowIst = Carbon::now('Asia/Kolkata');
        $date = $this->option('date') ?: $nowIst->toDateString();
        $asOf = $this->option('as-of') ? Carbon::parse((string) $this->option('as-of'), 'Asia/Kolkata') : $nowIst;

        $session = $sessionManager->initializeSession($date);
        $result = $processor->processCycle($session, $asOf);

        $this->info("Intraday cycle status: {$result['status']}");
        return self::SUCCESS;
    }
}
