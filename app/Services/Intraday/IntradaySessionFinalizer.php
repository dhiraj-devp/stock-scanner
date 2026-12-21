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
        ?callable $heartbeat = null,
        ?float $hardTimeoutSeconds = null,
        float $safetyMarginSeconds = 15.0,
        ?float $softBudgetSeconds = null,
        ?callable $clockSeconds = null,
        ?float $startedAtSeconds = null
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
        $cycleResult = ($hardTimeoutSeconds !== null || $softBudgetSeconds !== null || $clockSeconds !== null || $startedAtSeconds !== null)
            ? $this->processor->processCycle(
                $session,
                $cutoffIst,
                $injectedCandles,
                $injectedDailyCandles,
                $heartbeat,
                $hardTimeoutSeconds,
                $safetyMarginSeconds,
                $softBudgetSeconds,
                $clockSeconds,
                $startedAtSeconds
            )
            : $this->processor->processCycle($session, $cutoffIst, $injectedCandles, $injectedDailyCandles, $heartbeat);

        if ($heartbeat !== null) {
            $heartbeat();
        }

        if (($cycleResult['status'] ?? '') === 'PAUSED') {
            return [
                'status' => 'PAUSED',
                'stop_reason' => $cycleResult['stop_reason'] ?? 'PAUSED',
                'cooldown_remaining_seconds' => (float) ($cycleResult['cooldown_remaining_seconds'] ?? 0.0),
                'cycle' => $cycleResult,
                'message' => "Finalization paused ({$cycleResult['stop_reason']}) before 11:00 AM candles completed.",
            ];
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
