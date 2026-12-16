<?php

namespace App\Services\Intraday;

use App\Models\IntradayTradingSession;
use Carbon\Carbon;

class IntradaySessionFinalizer
{
    protected IntradaySignalProcessor $processor;

    public function __construct(?IntradaySignalProcessor $processor = null)
    {
        $this->processor = $processor ?? app(IntradaySignalProcessor::class);
    }

    /**
     * Stop generating new signals at 11:00 AM IST cutoff, run final candle & strategy processing,
     * execute final matching, and mark the session COMPLETED.
     */
    public function finalize(
        IntradayTradingSession $session,
        ?array $injectedCandles = null,
        ?array $injectedDailyCandles = null,
        ?callable $heartbeat = null
    ): array {
        if ($heartbeat !== null) {
            $heartbeat();
        }
        $tradingDate = Carbon::parse($session->trading_date, 'Asia/Kolkata')->toDateString();

        if ($session->session_status === IntradayTradingSession::STATUS_SKIPPED) {
            return [
                'status' => 'SKIPPED',
                'message' => $session->status_reason ?: 'Session skipped.',
            ];
        }

        $cutoffIst = Carbon::parse($tradingDate . ' 11:00:00', 'Asia/Kolkata');

        // Run final cycle pinned at exactly 11:00:00 IST
        $cycleResult = $this->processor->processCycle($session, $cutoffIst, $injectedCandles, $injectedDailyCandles, $heartbeat);

        if ($heartbeat !== null) {
            $heartbeat();
        }

        $session->refresh();

        $session->update([
            'session_status' => IntradayTradingSession::STATUS_COMPLETED,
            'finalized_at' => Carbon::now('Asia/Kolkata'),
        ]);

        return [
            'status' => 'COMPLETED',
            'cycle' => $cycleResult,
            'message' => "Intraday session for {$tradingDate} finalized at 11:00 AM cutoff.",
        ];
    }
}
