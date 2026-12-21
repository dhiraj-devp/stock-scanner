<?php

namespace App\Services\Intraday;

use App\Models\IntradayCandle;
use App\Models\IntradayTradingSession;
use App\Services\MarketData\UniverseManager;
use App\Services\StockScanner\ScannerLogger;
use Carbon\Carbon;

class IntradayCandleService
{
    protected IntradayMarketDataProvider $provider;
    protected UniverseManager $universeManager;
    protected ScannerLogger $logger;

    public function __construct(
        ?IntradayMarketDataProvider $provider = null,
        ?UniverseManager $universeManager = null,
        ?ScannerLogger $logger = null
    ) {
        $this->provider = $provider ?? app(IntradayMarketDataProvider::class);
        $this->universeManager = $universeManager ?? app(UniverseManager::class);
        $this->logger = $logger ?? app(ScannerLogger::class);
    }

    /**
     * Return all expected 5-minute candle start timestamps between 09:15 and 10:55 IST (ending at 11:00).
     *
     * @return array<int, array{start: Carbon, end: Carbon}>
     */
    public function getSessionIntervals(string $tradingDate): array
    {
        $cursor = Carbon::parse($tradingDate . ' 09:15:00', 'Asia/Kolkata');
        $cutoff = Carbon::parse($tradingDate . ' 11:00:00', 'Asia/Kolkata');
        $intervals = [];

        while ($cursor->lt($cutoff)) {
            $end = $cursor->copy()->addMinutes(5);
            $intervals[] = [
                'start' => $cursor->copy(),
                'end' => $end,
            ];
            $cursor = $end;
        }

        return $intervals;
    }

    /**
     * Collect and persist all completed 5-minute OHLCV candles from 09:15 up to $asOfIst (capped at 11:00 IST).
     * Incrementally skips already-collected symbols and preloads instrument mappings.
     *
     * @param array<string, array>|null $injectedCandles Optional keyed candles for automated tests
     * @return array{
     *   completed: bool,
     *   stop_reason: ?string,
     *   cooldown_remaining_seconds: float,
     *   opening_window_complete: bool,
     *   stored: int,
     *   skipped_existing: int,
     *   skipped_incomplete: int,
     *   missing_symbols: array<int, string>,
     *   errors: array<string, string>,
     *   latest_candle_end: ?Carbon
     * }
     */
    public function collectCompletedCandles(
        IntradayTradingSession $session,
        ?Carbon $asOfIst = null,
        ?array $injectedCandles = null,
        ?callable $heartbeat = null
    ): array {
        return $this->collectCompletedCandlesWithinBudget($session, $asOfIst, $injectedCandles, $heartbeat);
    }

    /**
     * Collect completed 5-minute OHLCV candles incrementally within optional time budget and cooldown guards.
     *
     * @param array<string, array>|null $injectedCandles Optional keyed candles for automated tests
     * @return array{
     *   completed: bool,
     *   stop_reason: ?string,
     *   cooldown_remaining_seconds: float,
     *   opening_window_complete: bool,
     *   stored: int,
     *   skipped_existing: int,
     *   skipped_incomplete: int,
     *   missing_symbols: array<int, string>,
     *   errors: array<string, string>,
     *   latest_candle_end: ?Carbon
     * }
     */
    public function collectCompletedCandlesWithinBudget(
        IntradayTradingSession $session,
        ?Carbon $asOfIst = null,
        ?array $injectedCandles = null,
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

        $nowFn = $clockSeconds ?? static fn (): float => microtime(true);
        $startedAt = $startedAtSeconds ?? (float) $nowFn();

        $tradingDate = Carbon::parse($session->trading_date, 'Asia/Kolkata')->toDateString();
        $nowIst = ($asOfIst ?? Carbon::now('Asia/Kolkata'))->copy()->timezone('Asia/Kolkata');

        $sessionOpen = Carbon::parse($tradingDate . ' 09:15:00', 'Asia/Kolkata');
        $sessionCutoff = Carbon::parse($tradingDate . ' 11:00:00', 'Asia/Kolkata');
        $effectiveEnd = $nowIst->lt($sessionCutoff) ? $nowIst->copy() : $sessionCutoff->copy();

        $expectedIntervals = array_values(array_filter(
            $this->getSessionIntervals($tradingDate),
            fn (array $interval) => $interval['end']->lte($effectiveEnd)
        ));

        if (empty($expectedIntervals)) {
            $session->update([
                'candle_collection_status' => 'WAITING',
                'latest_candle_status' => 'Waiting for first 09:15-09:20 candle completion',
            ]);

            return [
                'completed' => true,
                'stop_reason' => null,
                'cooldown_remaining_seconds' => 0.0,
                'opening_window_complete' => false,
                'stored' => 0,
                'skipped_existing' => 0,
                'skipped_incomplete' => 0,
                'missing_symbols' => [],
                'errors' => [],
                'latest_candle_end' => null,
            ];
        }

        $session->update(['candle_collection_status' => 'RUNNING']);

        $constituents = $this->universeManager->getFnoConstituents();

        // Preload existing complete 5-minute candle timestamps for this trading date in one query
        $existingStartsBySymbol = [];
        $existingRows = IntradayCandle::where('trading_date', $tradingDate)
            ->where('is_complete', true)
            ->get(['symbol', 'candle_start_at']);

        foreach ($existingRows as $row) {
            $sym = strtoupper(trim((string) $row->symbol));
            if ($sym === '' || $row->candle_start_at === null) {
                continue;
            }
            $ts = $row->candle_start_at->copy()->timezone('Asia/Kolkata')->getTimestamp();
            $existingStartsBySymbol[$sym][$ts] = true;
        }

        // Determine per-symbol earliest missing expected interval so completed symbols make zero API calls
        $plan = [];
        $symbolsNeedingFetch = [];
        $latestExpectedEnd = $expectedIntervals[count($expectedIntervals) - 1]['end']->copy();

        foreach ($constituents as $constituent) {
            $symbol = strtoupper(trim((string) $constituent->symbol));
            if ($symbol === '') {
                continue;
            }

            $existingMap = $existingStartsBySymbol[$symbol] ?? [];
            $earliestMissingStart = null;
            foreach ($expectedIntervals as $interval) {
                if (!isset($existingMap[$interval['start']->getTimestamp()])) {
                    $earliestMissingStart = $interval['start']->copy();
                    break;
                }
            }

            $plan[] = [
                'constituent' => $constituent,
                'symbol' => $symbol,
                'earliest_missing_start' => $earliestMissingStart,
            ];

            if ($earliestMissingStart !== null) {
                $symbolsNeedingFetch[] = $symbol;
            }
        }

        $budgetMode = ($softBudgetSeconds !== null || $hardTimeoutSeconds !== null);
        $maxSingleBlocking = null;
        if ($injectedCandles === null && $hardTimeoutSeconds !== null && !empty($symbolsNeedingFetch)) {
            $maxSingleBlocking = $this->provider->getMaxSingleRequestBlockingSeconds();
            if (!is_finite($maxSingleBlocking) || $maxSingleBlocking <= 0.0) {
                throw new IncompleteInitializationException(
                    "Unable to verify Groww provider maximum single-request blocking duration for {$tradingDate}."
                );
            }

            if ($hardTimeoutSeconds < ($maxSingleBlocking + $safetyMarginSeconds)) {
                throw new IncompleteInitializationException(
                    sprintf(
                        'Cycle hard timeout (%ss) is below Groww worst-case request blocking (%ss) + safety margin (%ss).',
                        (string) $hardTimeoutSeconds,
                        (string) $maxSingleBlocking,
                        (string) $safetyMarginSeconds
                    )
                );
            }
        }

        if ($injectedCandles === null && !empty($symbolsNeedingFetch)) {
            $this->provider->preloadGrowwSymbols($symbolsNeedingFetch, 'CASH', 'NSE');
        }

        $stored = 0;
        $skippedExisting = 0;
        $skippedIncomplete = 0;
        $missingSymbols = [];
        $delayedSymbols = [];
        $errors = [];
        $latestCandleEnd = null;
        $stoppedEarly = false;
        $stopReason = null;
        $cooldownRemaining = 0.0;

        foreach ($plan as $entry) {
            if ($heartbeat !== null) {
                $heartbeat();
            }

            $constituent = $entry['constituent'];
            $symbol = $entry['symbol'];
            /** @var Carbon|null $earliestMissingStart */
            $earliestMissingStart = $entry['earliest_missing_start'];

            if ($earliestMissingStart === null) {
                $skippedExisting++;
                if ($latestCandleEnd === null || $latestExpectedEnd->gt($latestCandleEnd)) {
                    $latestCandleEnd = $latestExpectedEnd->copy();
                }
                continue;
            }

            $elapsed = max(0.0, (float) $nowFn() - $startedAt);

            if ($softBudgetSeconds !== null && $elapsed >= $softBudgetSeconds) {
                $stoppedEarly = true;
                $stopReason = 'SOFT_BUDGET_EXCEEDED';
                break;
            }

            if ($hardTimeoutSeconds !== null && $maxSingleBlocking !== null && ($hardTimeoutSeconds - $elapsed) < ($maxSingleBlocking + $safetyMarginSeconds)) {
                $stoppedEarly = true;
                $stopReason = 'INSUFFICIENT_TIME_MARGIN';
                break;
            }

            if ($injectedCandles === null && $budgetMode) {
                $cooldownRem = $this->provider->getCooldownRemainingSeconds();
                if (
                    $cooldownRem > 12.0
                    || ($cooldownRem > 0.0 && $softBudgetSeconds !== null && ($elapsed + $cooldownRem) >= $softBudgetSeconds)
                    || ($cooldownRem > 0.0 && $hardTimeoutSeconds !== null && $maxSingleBlocking !== null && ($hardTimeoutSeconds - $elapsed - $cooldownRem) < ($maxSingleBlocking + $safetyMarginSeconds))
                ) {
                    $stoppedEarly = true;
                    $stopReason = 'RATE_LIMITED';
                    $cooldownRemaining = $cooldownRem;
                    break;
                }
            }

            $stockName = $constituent->stock?->company_name ?: $symbol;

            if ($injectedCandles !== null) {
                $rawList = $injectedCandles[$symbol] ?? [];
                $candles = [];
                foreach ($rawList as $raw) {
                    $parsed = $this->provider->normalizeRawCandle($raw, 5);
                    if ($parsed !== null) {
                        $candles[] = $parsed;
                    }
                }
            } else {
                $res = $heartbeat !== null
                    ? $this->provider->fetch5MinuteCandles($symbol, $earliestMissingStart, $effectiveEnd, $heartbeat)
                    : $this->provider->fetch5MinuteCandles($symbol, $earliestMissingStart, $effectiveEnd);
                if ($heartbeat !== null) {
                    $heartbeat();
                }
                if (!$res['success']) {
                    if (($res['status'] ?? '') === 'AUTH_REQUIRED') {
                        $errors[$symbol] = $res['message'];
                        $missingSymbols[] = $symbol;
                        $stoppedEarly = true;
                        $stopReason = 'AUTH_REQUIRED';
                        $this->logger->warning('AUTH', "Stopping 5-minute candle collection immediately on AUTH_REQUIRED for {$symbol}: {$res['message']}", [
                            'stage' => 'INTRADAY_CANDLE_COLLECTION',
                            'summary' => ['trading_date' => $tradingDate, 'symbol' => $symbol],
                        ]);
                        break;
                    }

                    if ($budgetMode && ($res['status'] ?? '') === 'RATE_LIMITED') {
                        $stoppedEarly = true;
                        $stopReason = 'RATE_LIMITED';
                        $cooldownRemaining = max(1.0, $this->provider->getCooldownRemainingSeconds());
                        break;
                    }

                    $errors[$symbol] = $res['message'];
                    $missingSymbols[] = $symbol;
                    continue;
                }
                $candles = $res['candles'];
            }

            $foundCompletedForSymbol = !empty($existingStartsBySymbol[$symbol]);
            $symbolLatestEnd = null;

            foreach ($candles as $candle) {
                $start = $candle['candle_start_at']->copy()->timezone('Asia/Kolkata');
                $end = $candle['candle_end_at']->copy()->timezone('Asia/Kolkata');

                if ($start->toDateString() !== $tradingDate) {
                    continue;
                }

                if ($start->lt($sessionOpen) || $end->gt($sessionCutoff)) {
                    continue;
                }

                // Strictly align to 5-minute grid (09:15, 09:20, ..., 10:55) with exact 5-minute span
                if (($start->minute % 5) !== 0 || $start->second !== 0 || ($end->getTimestamp() - $start->getTimestamp()) !== 300) {
                    continue;
                }

                // Do not evaluate or persist incomplete candles
                if ($end->gt($effectiveEnd) || $end->gt($nowIst)) {
                    $skippedIncomplete++;
                    continue;
                }

                $startTs = $start->getTimestamp();
                if (isset($existingStartsBySymbol[$symbol][$startTs])) {
                    $foundCompletedForSymbol = true;
                    if ($symbolLatestEnd === null || $end->gt($symbolLatestEnd)) {
                        $symbolLatestEnd = $end->copy();
                    }
                    if ($latestCandleEnd === null || $end->gt($latestCandleEnd)) {
                        $latestCandleEnd = $end->copy();
                    }
                    continue;
                }

                if ($heartbeat !== null) {
                    $heartbeat();
                }

                $created = IntradayCandle::firstOrCreate(
                    [
                        'trading_date' => $tradingDate,
                        'symbol' => $symbol,
                        'candle_start_at' => $start->copy()->timezone(config('app.timezone', 'UTC')),
                    ],
                    [
                        'intraday_session_id' => $session->id,
                        'stock_id' => $constituent->stock_id,
                        'stock_name' => $stockName,
                        'candle_end_at' => $end,
                        'interval_minutes' => 5,
                        'open' => $candle['open'],
                        'high' => $candle['high'],
                        'low' => $candle['low'],
                        'close' => $candle['close'],
                        'volume' => $candle['volume'],
                        'is_complete' => true,
                        'source' => 'GROWW_HISTORICAL_5MIN',
                    ]
                );

                if ($created->wasRecentlyCreated) {
                    $stored++;
                }

                $existingStartsBySymbol[$symbol][$startTs] = true;
                $foundCompletedForSymbol = true;
                if ($symbolLatestEnd === null || $end->gt($symbolLatestEnd)) {
                    $symbolLatestEnd = $end->copy();
                }
                if ($latestCandleEnd === null || $end->gt($latestCandleEnd)) {
                    $latestCandleEnd = $end->copy();
                }
            }

            if (!$foundCompletedForSymbol) {
                $missingSymbols[] = $symbol;
            } elseif (!isset($existingStartsBySymbol[$symbol][$latestExpectedEnd->copy()->subMinutes(5)->getTimestamp()])) {
                $delayedSymbols[] = $symbol;
            }
        }

        // Verify whether all required 09:15-09:25 candles exist across F&O constituents once 09:25 has elapsed
        $ts0915 = Carbon::parse($tradingDate . ' 09:15:00', 'Asia/Kolkata')->getTimestamp();
        $ts0920 = Carbon::parse($tradingDate . ' 09:20:00', 'Asia/Kolkata')->getTimestamp();
        $time0925 = Carbon::parse($tradingDate . ' 09:25:00', 'Asia/Kolkata');
        $openingWindowComplete = !$stoppedEarly && empty($errors) && $nowIst->gte($time0925);

        if ($openingWindowComplete && $injectedCandles === null) {
            foreach ($plan as $entry) {
                $sym = $entry['symbol'];
                if (!isset($existingStartsBySymbol[$sym][$ts0915]) || !isset($existingStartsBySymbol[$sym][$ts0920])) {
                    $openingWindowComplete = false;
                    break;
                }
            }
        }

        $statusLabel = $latestCandleEnd
            ? 'Collected through ' . $latestCandleEnd->format('H:i') . ' IST'
            : 'No completed candles available yet';

        if ($heartbeat !== null) {
            $heartbeat();
        }

        $collectionStatus = ($stoppedEarly || !empty($errors)) ? 'PARTIAL' : 'COMPLETED';
        $session->update([
            'candle_collection_status' => $collectionStatus,
            'latest_candle_status' => $stoppedEarly ? "{$statusLabel} (Paused: {$stopReason})" : $statusLabel,
        ]);

        if (!empty($errors)) {
            $this->logger->warning('INTRADAY_DATA', 'Candle collection completed with API errors', [
                'stage' => 'INTRADAY_CANDLE_COLLECTION',
                'summary' => [
                    'trading_date' => $tradingDate,
                    'stored' => $stored,
                    'errors_count' => count($errors),
                ],
            ]);
        }

        return [
            'completed' => !$stoppedEarly,
            'stop_reason' => $stopReason,
            'cooldown_remaining_seconds' => $cooldownRemaining,
            'opening_window_complete' => $openingWindowComplete,
            'stored' => $stored,
            'skipped_existing' => $skippedExisting,
            'skipped_incomplete' => $skippedIncomplete,
            'missing_symbols' => $missingSymbols,
            'delayed_symbols' => $delayedSymbols,
            'errors' => $errors,
            'latest_candle_end' => $latestCandleEnd,
        ];
    }
}
