<?php

namespace App\Services\Intraday;

use App\Models\IntradayPreviousDayLevel;
use App\Models\IntradayTradingSession;
use App\Models\MarketHoliday;
use App\Services\MarketData\UniverseManager;
use App\Services\StockScanner\ScannerLogger;
use Carbon\Carbon;

class PreviousTradingDayLevelService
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
     * Fetch and persist previous actual NSE trading day High and Low for all F&O constituents.
     *
     * @param array<string, array>|null $injectedDailyCandles Optional keyed daily candles for testing
     * @return array{completed: bool, stop_reason: ?string, cooldown_remaining_seconds: float, total: int, stored: int, skipped_existing: int, missing: array<int, string>, errors: array<string, string>}
     */
    public function syncForSession(
        IntradayTradingSession $session,
        ?array $injectedDailyCandles = null,
        ?callable $heartbeat = null
    ): array {
        if ($heartbeat !== null) {
            $heartbeat();
        }

        $symbols = $this->universeManager->getFnoConstituents()
            ->pluck('symbol')
            ->map(fn ($s) => strtoupper(trim((string) $s)))
            ->filter()
            ->unique()
            ->values()
            ->all();

        return $this->syncSymbolsForSession($session, $symbols, $injectedDailyCandles, $heartbeat);
    }

    /**
     * Fetch and persist previous actual NSE trading day High and Low for a bounded list of symbols.
     * Enforces optional soft time budget, hard-timeout safety margin against Groww's worst-case
     * single-request duration, and shared 429 cooldown avoidance before each Groww request.
     *
     * @param array<int, string> $symbols
     * @param array<string, array>|null $injectedDailyCandles
     * @return array{completed: bool, stop_reason: ?string, cooldown_remaining_seconds: float, total: int, stored: int, skipped_existing: int, missing: array<int, string>, errors: array<string, string>}
     */
    public function syncSymbolsForSession(
        IntradayTradingSession $session,
        array $symbols,
        ?array $injectedDailyCandles = null,
        ?callable $heartbeat = null,
        ?float $softBudgetSeconds = null,
        ?float $hardTimeoutSeconds = null,
        float $safetyMarginSeconds = 15.0,
        ?callable $clockSeconds = null,
        ?float $startedAtSeconds = null
    ): array {
        if ($heartbeat !== null) {
            $heartbeat();
        }

        $nowFn = $clockSeconds ?? static fn (): float => microtime(true);
        $startedAt = $startedAtSeconds ?? (float) $nowFn();

        $tradingDate = Carbon::parse($session->trading_date, 'Asia/Kolkata')->toDateString();
        $targetSymbols = array_values(array_unique(array_filter(array_map(
            fn ($s) => strtoupper(trim((string) $s)),
            $symbols
        ))));

        $existingSymbols = IntradayPreviousDayLevel::where('trading_date', $tradingDate)
            ->where('previous_high', '>', 0)
            ->where('previous_low', '>', 0)
            ->whereColumn('previous_high', '>=', 'previous_low')
            ->whereNotNull('previous_trading_date')
            ->where('previous_trading_date', '<', $tradingDate)
            ->pluck('symbol')
            ->mapWithKeys(fn ($s) => [strtoupper(trim((string) $s)) => true])
            ->all();

        $pendingSymbols = array_values(array_filter(
            $targetSymbols,
            fn (string $sym) => !isset($existingSymbols[$sym])
        ));

        if (empty($pendingSymbols)) {
            return [
                'completed' => true,
                'stop_reason' => null,
                'cooldown_remaining_seconds' => 0.0,
                'total' => count($targetSymbols),
                'stored' => 0,
                'skipped_existing' => count($targetSymbols),
                'missing' => [],
                'errors' => [],
                'transient_errors' => [],
                'payload_errors' => [],
                'empty_candle_symbols' => [],
                'missing_instruments' => [],
                'no_data_symbols' => [],
            ];
        }

        $maxSingleBlocking = null;
        if ($hardTimeoutSeconds !== null) {
            $maxSingleBlocking = $this->provider->getMaxSingleRequestBlockingSeconds();
            if (!is_finite($maxSingleBlocking) || $maxSingleBlocking <= 0.0) {
                throw new IncompleteInitializationException(
                    "Unable to verify Groww provider maximum single-request blocking duration for {$tradingDate}."
                );
            }

            if ($hardTimeoutSeconds < ($maxSingleBlocking + $safetyMarginSeconds)) {
                throw new IncompleteInitializationException(
                    sprintf(
                        'Chunk hard timeout (%ss) is below Groww worst-case request blocking (%ss) + safety margin (%ss).',
                        (string) $hardTimeoutSeconds,
                        (string) $maxSingleBlocking,
                        (string) $safetyMarginSeconds
                    )
                );
            }
        }

        $lookbackStart = Carbon::parse($tradingDate, 'Asia/Kolkata')->subDays(14)->setTime(9, 0, 0);
        $lookbackEnd = Carbon::parse($tradingDate, 'Asia/Kolkata')->subDay()->setTime(23, 59, 59);

        $constituentsBySymbol = $this->universeManager->getFnoConstituents()
            ->keyBy(fn ($c) => strtoupper(trim((string) $c->symbol)));

        if ($injectedDailyCandles === null) {
            $this->provider->preloadGrowwSymbols($pendingSymbols, 'CASH', 'NSE');
        }

        $holidaySet = MarketHoliday::where('is_trading_holiday', true)
            ->whereBetween('holiday_date', [$lookbackStart->toDateString(), $tradingDate])
            ->pluck('holiday_date')
            ->mapWithKeys(fn ($d) => [Carbon::parse($d, 'Asia/Kolkata')->toDateString() => true])
            ->all();

        $stored = 0;
        $skippedExisting = 0;
        $missing = [];
        $errors = [];
        $transientErrors = [];
        $payloadErrors = [];
        $emptyCandleSymbols = [];
        $missingInstruments = [];
        $noDataSymbols = [];
        $budgetMode = ($softBudgetSeconds !== null || $hardTimeoutSeconds !== null);

        $baseResult = function (bool $completed, ?string $stopReason, float $cooldownRem) use (
            $targetSymbols,
            &$stored,
            &$skippedExisting,
            &$missing,
            &$errors,
            &$transientErrors,
            &$payloadErrors,
            &$emptyCandleSymbols,
            &$missingInstruments,
            &$noDataSymbols
        ): array {
            return [
                'completed' => $completed,
                'stop_reason' => $stopReason,
                'cooldown_remaining_seconds' => $cooldownRem,
                'total' => count($targetSymbols),
                'stored' => $stored,
                'skipped_existing' => $skippedExisting,
                'missing' => $missing,
                'errors' => $errors,
                'transient_errors' => $transientErrors,
                'payload_errors' => $payloadErrors,
                'empty_candle_symbols' => $emptyCandleSymbols,
                'missing_instruments' => $missingInstruments,
                'no_data_symbols' => $noDataSymbols,
            ];
        };

        foreach ($targetSymbols as $symbol) {
            if ($heartbeat !== null) {
                $heartbeat();
            }

            if (isset($existingSymbols[$symbol])) {
                $skippedExisting++;
                continue;
            }

            $elapsed = max(0.0, (float) $nowFn() - $startedAt);

            if ($softBudgetSeconds !== null && $elapsed >= $softBudgetSeconds) {
                return $baseResult(false, 'SOFT_BUDGET_EXCEEDED', 0.0);
            }

            if ($hardTimeoutSeconds !== null && ($hardTimeoutSeconds - $elapsed) < ($maxSingleBlocking + $safetyMarginSeconds)) {
                return $baseResult(false, 'INSUFFICIENT_TIME_MARGIN', 0.0);
            }

            if ($injectedDailyCandles === null && $budgetMode) {
                $cooldownRem = $this->provider->getCooldownRemainingSeconds();
                if (
                    $cooldownRem > 12.0
                    || ($cooldownRem > 0.0 && $softBudgetSeconds !== null && ($elapsed + $cooldownRem) >= $softBudgetSeconds)
                    || ($cooldownRem > 0.0 && $hardTimeoutSeconds !== null && ($hardTimeoutSeconds - $elapsed - $cooldownRem) < ($maxSingleBlocking + $safetyMarginSeconds))
                ) {
                    return $baseResult(false, 'RATE_LIMITED', $cooldownRem);
                }
            }

            if ($injectedDailyCandles !== null) {
                $rawList = $injectedDailyCandles[$symbol] ?? [];
                $candles = [];
                foreach ($rawList as $raw) {
                    $parsed = $this->provider->normalizeRawCandle($raw, 1440);
                    if ($parsed !== null) {
                        $candles[] = $parsed;
                    }
                }
            } else {
                $res = $heartbeat !== null
                    ? $this->provider->fetchDailyCandles($symbol, $lookbackStart, $lookbackEnd, $heartbeat)
                    : $this->provider->fetchDailyCandles($symbol, $lookbackStart, $lookbackEnd);
                if ($heartbeat !== null) {
                    $heartbeat();
                }
                if (!$res['success']) {
                    $resStatus = (string) ($res['status'] ?? 'ERROR');

                    if ($resStatus === 'AUTH_REQUIRED') {
                        $errors[$symbol] = $res['message'];
                        $this->logger->warning('AUTH', "Stopping previous-day sync immediately on AUTH_REQUIRED for {$symbol}: {$res['message']}", [
                            'stage' => 'INTRADAY_PREV_DAY_LEVELS',
                            'summary' => ['trading_date' => $tradingDate, 'symbol' => $symbol],
                        ]);

                        return $baseResult(false, 'AUTH_REQUIRED', 0.0);
                    }

                    // HTTP 429 must NEVER be treated as missing historical data regardless of caller mode
                    if ($resStatus === 'RATE_LIMITED') {
                        $cooldownRem = max(1.0, $this->provider->getCooldownRemainingSeconds());

                        return $baseResult(false, 'RATE_LIMITED', $cooldownRem);
                    }

                    $errors[$symbol] = $res['message'];
                    $missing[] = $symbol;

                    if (in_array($resStatus, ['MISSING_INSTRUMENT', 'INVALID_SYMBOL'], true)) {
                        $missingInstruments[] = $symbol;
                    } elseif (in_array($resStatus, ['INVALID_PAYLOAD', 'INVALID_CANDLE_DATA'], true)) {
                        $payloadErrors[$symbol] = $res['message'];
                    } else {
                        // Retryable HTTP 5xx, timeouts, and network failures
                        $transientErrors[$symbol] = $res['message'];
                    }
                    continue;
                }
                $candles = $res['candles'];
            }

            if (empty($candles)) {
                $emptyCandleSymbols[] = $symbol;
                $errors[$symbol] = 'Groww historical endpoint returned empty candles array.';
                $missing[] = $symbol;
                continue;
            }

            $previousCandle = $this->selectPreviousTradingDayCandle($candles, $tradingDate, $holidaySet);
            if ($previousCandle === null) {
                $noDataSymbols[] = $symbol;
                $missing[] = $symbol;
                continue;
            }

            $prevHigh = (float) ($previousCandle['high'] ?? 0.0);
            $prevLow = (float) ($previousCandle['low'] ?? 0.0);
            if ($prevHigh <= 0.0 || $prevLow <= 0.0 || $prevHigh < $prevLow) {
                $payloadErrors[$symbol] = 'Selected daily candle has invalid high/low bounds.';
                $missing[] = $symbol;
                continue;
            }

            $constituent = $constituentsBySymbol->get($symbol);

            IntradayPreviousDayLevel::updateOrCreate(
                [
                    'trading_date' => $tradingDate,
                    'symbol' => $symbol,
                ],
                [
                    'intraday_session_id' => $session->id,
                    'stock_id' => $constituent?->stock_id,
                    'previous_trading_date' => $previousCandle['candle_start_at']->toDateString(),
                    'previous_high' => $prevHigh,
                    'previous_low' => $prevLow,
                    'source' => 'GROWW_HISTORICAL_1DAY',
                    'retrieved_at' => Carbon::now('Asia/Kolkata'),
                ]
            );

            $existingSymbols[$symbol] = true;
            $stored++;
        }

        if (!empty($missing)) {
            $this->logger->warning('INTRADAY_DATA', 'Incomplete previous trading day levels for ' . count($missing) . ' F&O symbol(s)', [
                'stage' => 'INTRADAY_PREV_DAY_LEVELS',
                'summary' => [
                    'trading_date' => $tradingDate,
                    'missing_count' => count($missing),
                    'transient_errors_count' => count($transientErrors),
                    'payload_errors_count' => count($payloadErrors),
                    'empty_candles_count' => count($emptyCandleSymbols),
                    'missing_instruments_count' => count($missingInstruments),
                    'no_data_count' => count($noDataSymbols),
                    'errors_count' => count($errors),
                ],
            ]);
        }

        return $baseResult(true, null, 0.0);
    }

    /**
     * Select the latest valid NSE daily candle strictly before trading_date (excluding weekends & holidays).
     *
     * @param array<string, mixed>|null $holidaySet Preloaded YYYY-MM-DD => true holiday lookup map
     */
    protected function selectPreviousTradingDayCandle(array $candles, string $tradingDate, ?array $holidaySet = null): ?array
    {
        $eligible = [];

        foreach ($candles as $candle) {
            $candleDate = $candle['candle_start_at']->copy()->timezone('Asia/Kolkata');
            $candleDateStr = $candleDate->toDateString();

            if ($candleDateStr >= $tradingDate) {
                continue;
            }

            $isHoliday = $holidaySet !== null
                ? isset($holidaySet[$candleDateStr])
                : MarketHoliday::isHoliday($candleDateStr);

            if ($candleDate->isWeekend() || $isHoliday) {
                continue;
            }

            $high = (float) ($candle['high'] ?? 0.0);
            $low = (float) ($candle['low'] ?? 0.0);
            if ($high <= 0.0 || $low <= 0.0 || $high < $low) {
                continue;
            }

            $eligible[] = $candle;
        }

        if (empty($eligible)) {
            return null;
        }

        usort($eligible, fn ($a, $b) => $b['candle_start_at']->timestamp <=> $a['candle_start_at']->timestamp);

        return $eligible[0];
    }
}
