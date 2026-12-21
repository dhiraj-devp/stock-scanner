<?php

namespace App\Services\Intraday;

use App\Models\IntradayPreviousDayLevel;
use App\Models\IntradayTradingSession;
use App\Services\MarketData\MarketDataService;
use Carbon\Carbon;

class IntradaySignalProcessor
{
    protected IntradaySessionManager $sessionManager;
    protected PreviousTradingDayLevelService $levelService;
    protected IntradayCandleService $candleService;
    protected MarketDataService $marketDataService;
    protected IntradayStrategy1FirstCandleBreakout $strategy1;
    protected IntradayStrategy2InsideCandle $strategy2;
    protected IntradayStrategy3VolumeReversal $strategy3;
    protected IntradayStockMatchingService $matchingService;

    public function __construct(
        ?IntradaySessionManager $sessionManager = null,
        ?PreviousTradingDayLevelService $levelService = null,
        ?IntradayCandleService $candleService = null,
        ?IntradayStrategy1FirstCandleBreakout $strategy1 = null,
        ?IntradayStrategy2InsideCandle $strategy2 = null,
        ?IntradayStrategy3VolumeReversal $strategy3 = null,
        ?IntradayStockMatchingService $matchingService = null,
        ?MarketDataService $marketDataService = null
    ) {
        $this->sessionManager = $sessionManager ?? app(IntradaySessionManager::class);
        $this->levelService = $levelService ?? app(PreviousTradingDayLevelService::class);
        $this->candleService = $candleService ?? app(IntradayCandleService::class);
        $this->marketDataService = $marketDataService ?? app(MarketDataService::class);
        $this->strategy1 = $strategy1 ?? app(IntradayStrategy1FirstCandleBreakout::class);
        $this->strategy2 = $strategy2 ?? app(IntradayStrategy2InsideCandle::class);
        $this->strategy3 = $strategy3 ?? app(IntradayStrategy3VolumeReversal::class);
        $this->matchingService = $matchingService ?? app(IntradayStockMatchingService::class);
    }

    /**
     * Execute one intraday monitoring cycle up to $asOfIst (defaults to now in Asia/Kolkata).
     *
     * @return array<string, mixed>
     */
    public function processCycle(
        IntradayTradingSession $session,
        ?Carbon $asOfIst = null,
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
        $nowIst = ($asOfIst ?? Carbon::now('Asia/Kolkata'))->copy()->timezone('Asia/Kolkata');
        $tradingDate = Carbon::parse($session->trading_date, 'Asia/Kolkata')->toDateString();

        if ($session->session_status === IntradayTradingSession::STATUS_SKIPPED) {
            return [
                'status' => 'SKIPPED',
                'message' => $session->status_reason ?: 'Session skipped (holiday or weekend).',
            ];
        }

        if ($session->session_status === IntradayTradingSession::STATUS_COMPLETED) {
            return [
                'status' => 'COMPLETED',
                'message' => 'Intraday session is already finalized.',
            ];
        }

        // Enforce prerequisite: previous trading-day levels must already be initialized under initialization lock
        $this->sessionManager->assertPreviousDayLevelsReady($session);

        // Collect completed 5-minute OHLCV candles incrementally within time budget
        $candleResult = ($hardTimeoutSeconds !== null || $softBudgetSeconds !== null || $clockSeconds !== null || $startedAtSeconds !== null)
            ? $this->candleService->collectCompletedCandlesWithinBudget(
                $session,
                $nowIst,
                $injectedCandles,
                $heartbeat,
                $hardTimeoutSeconds,
                $safetyMarginSeconds,
                $softBudgetSeconds,
                $clockSeconds,
                $startedAtSeconds
            )
            : $this->candleService->collectCompletedCandles($session, $nowIst, $injectedCandles, $heartbeat);

        if (($candleResult['completed'] ?? true) === false) {
            if (!empty($candleResult['latest_candle_end'])) {
                $session->update([
                    'last_processed_candle_at' => $candleResult['latest_candle_end'],
                ]);
            }

            return [
                'status' => 'PAUSED',
                'stop_reason' => $candleResult['stop_reason'] ?? 'PAUSED',
                'cooldown_remaining_seconds' => (float) ($candleResult['cooldown_remaining_seconds'] ?? 0.0),
                'candles' => $candleResult,
                'strategy_1' => null,
                'strategy_2' => null,
                'strategy_3' => null,
                'matching' => null,
            ];
        }

        $s1Result = null;
        $s2Result = null;
        $s3Result = null;

        $time0925 = Carbon::parse($tradingDate . ' 09:25:00', 'Asia/Kolkata');
        $time0935 = Carbon::parse($tradingDate . ' 09:35:00', 'Asia/Kolkata');
        $cutoffAt = Carbon::parse($tradingDate . ' 11:00:00', 'Asia/Kolkata');
        $snapshotCutoff = $nowIst->lt($cutoffAt) ? $nowIst->copy() : $cutoffAt->copy();

        $snapshot = $this->marketDataService->loadIntradaySessionSnapshot($tradingDate, $snapshotCutoff);
        $sharedCandles = $snapshot['candles_by_symbol'];
        $sharedPrevLevels = $snapshot['prev_levels_by_symbol'];

        $openingWindowIncomplete = !empty($candleResult['errors'])
            || (array_key_exists('opening_window_complete', $candleResult) && !$candleResult['opening_window_complete']);

        // Strategy 1 evaluates after 09:20-09:25 closes, staying WAITING if 09:15-09:25 collection is incomplete
        if ($nowIst->gte($time0925)) {
            $s1Result = $this->strategy1->evaluateSession($session, $nowIst, $heartbeat, $openingWindowIncomplete, $sharedCandles, $sharedPrevLevels);
        }

        // Strategy 2 evaluates every completed 5-min candle from 09:20-09:25 until 11:00
        if ($nowIst->gte($time0925)) {
            $s2Result = $this->strategy2->evaluateSession($session, $nowIst, $heartbeat, $sharedCandles, $sharedPrevLevels);
        }

        // Strategy 3 starts monitoring at 09:30 (first candle 09:30-09:35 completes at 09:35)
        if ($nowIst->gte($time0935)) {
            $s3Result = $this->strategy3->evaluateSession($session, $nowIst, $heartbeat, $sharedCandles, $sharedPrevLevels);
        }

        // Match qualifying signals against immutable 09:30 final snapshot (when created)
        $matchResult = $this->matchingService->matchSession($session, $heartbeat);

        if ($heartbeat !== null) {
            $heartbeat();
        }

        $session->update([
            'last_processed_candle_at' => $candleResult['latest_candle_end'] ?? $session->last_processed_candle_at,
        ]);

        return [
            'status' => 'PROCESSED',
            'candles' => $candleResult,
            'strategy_1' => $s1Result,
            'strategy_2' => $s2Result,
            'strategy_3' => $s3Result,
            'matching' => $matchResult,
        ];
    }
}
