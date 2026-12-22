
<?php

namespace App\Services\MarketData;

use App\Models\IntradayCandle;
use App\Models\IntradayPreviousDayLevel;
use App\Models\MarketInstrument;
use App\Models\ScanSetting;
use App\Models\Stock;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Centralized Market Data Service establishing Groww as the primary source of truth
 * for instrument mappings, quotes, previous-day OHLC levels, and 5-minute OHLCV candles.
 */
class MarketDataService
{
    protected GrowwMarketDataProvider $growwProvider;

    /** @var array<string, string> */
    protected array $preloadedGrowwSymbols = [];

    /** @var array<string, int|null> */
    protected array $preloadedStockIds = [];

    public function __construct(?GrowwMarketDataProvider $growwProvider = null)
    {
        $this->growwProvider = $growwProvider ?? app(GrowwMarketDataProvider::class);
    }

    public function getProvider(): GrowwMarketDataProvider
    {
        return $this->growwProvider;
    }

    public function checkTokenStatus(?callable $heartbeat = null): array
    {
        return $this->growwProvider->checkTokenStatus($heartbeat);
    }

    public function getMaxSingleRequestBlockingSeconds(): float
    {
        return $this->growwProvider->getMaxSingleRequestBlockingSeconds();
    }

    public function getCooldownRemainingSeconds(?float $nowOverride = null): float
    {
        return $this->growwProvider->getRateLimiter()->getCooldownRemainingSeconds($nowOverride);
    }

    /**
     * Preload Groww symbol mappings in batch to avoid N+1 MarketInstrument lookups.
     *
     * @param array<int, string> $tradingSymbols
     */
    public function preloadGrowwSymbols(array $tradingSymbols, string $segment = 'CASH', string $exchange = 'NSE'): void
    {
        $clean = array_values(array_unique(array_filter(array_map(
            fn ($s) => strtoupper(trim((string) $s)),
            $tradingSymbols
        ))));

        if (empty($clean)) {
            return;
        }

        $rows = MarketInstrument::where('exchange', $exchange)
            ->where('segment', $segment)
            ->where('is_active', true)
            ->whereIn('trading_symbol', $clean)
            ->get(['trading_symbol', 'groww_symbol']);

        $mapped = [];
        foreach ($rows as $row) {
            $sym = strtoupper(trim((string) $row->trading_symbol));
            if ($sym === '' || isset($mapped[$sym])) {
                continue;
            }

            $groww = trim((string) ($row->groww_symbol ?? ''));
            if ($groww !== '') {
                $mapped[$sym] = $groww;
            }
        }

        foreach ($clean as $sym) {
            $cacheKey = "{$exchange}|{$segment}|{$sym}";
            $this->preloadedGrowwSymbols[$cacheKey] = $mapped[$sym] ?? '';
        }
    }

    /**
     * Resolve Groww's verified API groww_symbol from market_instruments.
     */
    public function resolveGrowwSymbol(string $tradingSymbol, string $segment = 'CASH', string $exchange = 'NSE'): string
    {
        return $this->resolveInstrumentMapping($tradingSymbol, $segment, $exchange)['groww_symbol'];
    }

    /**
     * Resolve a verified active Groww instrument mapping.
     *
     * @return array{success: bool, status: string, groww_symbol: string, message: ?string}
     */
    public function resolveInstrumentMapping(string $tradingSymbol, string $segment = 'CASH', string $exchange = 'NSE'): array
    {
        $cleanSymbol = strtoupper(trim($tradingSymbol));

        if ($cleanSymbol === '' || str_contains($cleanSymbol, ' ')) {
            return [
                'success' => false,
                'status' => 'INVALID_SYMBOL',
                'groww_symbol' => '',
                'message' => 'Cannot resolve Groww historical symbol for empty or invalid input.',
            ];
        }

        $cacheKey = "{$exchange}|{$segment}|{$cleanSymbol}";

        if (array_key_exists($cacheKey, $this->preloadedGrowwSymbols)) {
            $cached = $this->preloadedGrowwSymbols[$cacheKey];

            if ($cached !== '') {
                return [
                    'success' => true,
                    'status' => 'OK',
                    'groww_symbol' => $cached,
                    'message' => null,
                ];
            }

            return [
                'success' => false,
                'status' => 'MISSING_INSTRUMENT',
                'groww_symbol' => '',
                'message' => "Missing active Groww instrument mapping in market_instruments for {$exchange}:{$segment}:{$cleanSymbol}. Run scanner:sync-instruments.",
            ];
        }

        $instrument = MarketInstrument::where('exchange', $exchange)
            ->where('segment', $segment)
            ->where('is_active', true)
            ->where('trading_symbol', $cleanSymbol)
            ->first(['groww_symbol']);

        $resolved = $instrument ? trim((string) ($instrument->groww_symbol ?? '')) : '';

        $this->preloadedGrowwSymbols[$cacheKey] = $resolved;

        if ($resolved !== '') {
            return [
                'success' => true,
                'status' => 'OK',
                'groww_symbol' => $resolved,
                'message' => null,
            ];
        }

        return [
            'success' => false,
            'status' => 'MISSING_INSTRUMENT',
            'groww_symbol' => '',
            'message' => "Missing active Groww instrument mapping in market_instruments for {$exchange}:{$segment}:{$cleanSymbol}. Run scanner:sync-instruments.",
        ];
    }

    /**
     * Resolve internal Stock IDs for a list of trading symbols in one query.
     *
     * @param array<int, string> $tradingSymbols
     * @return array<string, int>
     */
    public function resolveStockIds(array $tradingSymbols): array
    {
        $clean = array_values(array_unique(array_filter(array_map(
            fn ($s) => strtoupper(trim((string) $s)),
            $tradingSymbols
        ))));

        if (empty($clean)) {
            return [];
        }

        $missing = array_values(array_filter(
            $clean,
            fn (string $s) => !array_key_exists($s, $this->preloadedStockIds)
        ));

        if (!empty($missing)) {
            $rows = Stock::whereIn('symbol', $missing)->pluck('id', 'symbol');

            foreach ($missing as $sym) {
                $id = $rows->get($sym);
                $this->preloadedStockIds[$sym] = $id !== null ? (int) $id : null;
            }
        }

        $resolved = [];

        foreach ($clean as $sym) {
            if (!empty($this->preloadedStockIds[$sym])) {
                $resolved[$sym] = $this->preloadedStockIds[$sym];
            }
        }

        return $resolved;
    }

    /**
     * Fetch and validate a live Groww quote.
     */
    public function fetchQuote(
        string $symbol,
        string $segment = 'CASH',
        string $exchange = 'NSE',
        ?int $scanId = null,
        ?callable $heartbeat = null,
        bool $enforceFreshness = false
    ): array {
        $cleanSymbol = strtoupper(trim($symbol));

        if ($cleanSymbol === '') {
            return [
                'success' => false,
                'status' => 'INVALID_SYMBOL',
                'status_code' => 400,
                'message' => 'Blank symbol rejected before querying Groww quote endpoint.',
                'data' => null,
            ];
        }

        $response = $heartbeat !== null
            ? $this->growwProvider->getQuote($cleanSymbol, $segment, $exchange, $scanId, $heartbeat)
            : $this->growwProvider->getQuote($cleanSymbol, $segment, $exchange, $scanId);

        if (empty($response['success']) || !is_array($response['data'] ?? null)) {
            return $response;
        }

        $validation = $this->validateNormalizedQuote($response['data'], null, null, $enforceFreshness);
        $response['data'] = $validation['data'];

        if (!$validation['valid']) {
            return [
                'success' => false,
                'status' => $validation['status'],
                'status_code' => $response['status_code'] ?? 422,
                'message' => $validation['message'],
                'data' => null,
            ];
        }

        return $response;
    }

    /**
     * Batch fetch and validate live Groww quotes.
     *
     * @param array<int, string> $symbols
     */
    public function fetchQuotes(
        array $symbols,
        string $segment = 'CASH',
        string $exchange = 'NSE',
        ?int $scanId = null,
        ?callable $heartbeat = null,
        bool $enforceFreshness = false
    ): array {
        $uniqueSymbols = array_values(array_unique(array_filter(array_map(
            fn ($s) => strtoupper(trim((string) $s)),
            $symbols
        ))));

        $results = [];

        foreach ($uniqueSymbols as $symbol) {
            if ($heartbeat !== null) {
                $heartbeat();
            }

            $res = $this->fetchQuote(
                $symbol,
                $segment,
                $exchange,
                $scanId,
                $heartbeat,
                $enforceFreshness
            );

            $results[$symbol] = $res;

            if (($res['status'] ?? '') === 'AUTH_REQUIRED') {
                break;
            }
        }

        return $results;
    }

    /**
     * Validate quote fields against strict sanity and freshness thresholds.
     */
    public function validateNormalizedQuote(
        array $quoteData,
        ?Carbon $referenceTimeIst = null,
        ?int $maxDataAgeMinutes = null,
        bool $enforceFreshness = false
    ): array {
        $maxAge = $maxDataAgeMinutes ?? max(1, (int) ScanSetting::get('max_data_age_minutes', 15));

        $nowIst = ($referenceTimeIst ?? Carbon::now('Asia/Kolkata'))
            ->copy()
            ->timezone('Asia/Kolkata');

        $lastPrice = $quoteData['last_price'] ?? null;

        if (
            $lastPrice !== null
            && (!is_numeric($lastPrice) || !is_finite((float) $lastPrice) || (float) $lastPrice <= 0.0)
        ) {
            $quoteData['is_valid_coverage'] = false;

            return [
                'valid' => false,
                'status' => 'INVALID_PAYLOAD',
                'message' => 'Groww quote contained non-positive or non-finite last_price.',
                'data' => $quoteData,
            ];
        }

        $rawTimestamp = $quoteData['last_trade_time'] ?? null;

        $hasRawTimestamp = $rawTimestamp !== null && trim((string) $rawTimestamp) !== '';

        $quoteTime = $hasRawTimestamp ? $this->parseQuoteTimestamp($rawTimestamp) : null;

        $isFutureTimestamp = $quoteTime !== null && $quoteTime->gt($nowIst->copy()->addMinutes(2));

        if ($enforceFreshness) {
            if (!$hasRawTimestamp) {
                $quoteData['quote_timestamp'] = null;
                $quoteData['quote_age_minutes'] = null;
                $quoteData['is_stale'] = true;
                $quoteData['is_valid_coverage'] = false;

                return [
                    'valid' => false,
                    'status' => 'MISSING_QUOTE_TIMESTAMP',
                    'message' => 'Groww quote freshness cannot be verified: last_trade_time is missing.',
                    'data' => $quoteData,
                ];
            }

            if ($quoteTime === null || $isFutureTimestamp) {
                $quoteData['quote_timestamp'] = null;
                $quoteData['quote_age_minutes'] = null;
                $quoteData['is_stale'] = true;
                $quoteData['is_valid_coverage'] = false;

                return [
                    'valid' => false,
                    'status' => 'INVALID_QUOTE_TIMESTAMP',
                    'message' => 'Groww quote freshness cannot be verified: last_trade_time is invalid or in the future.',
                    'data' => $quoteData,
                ];
            }
        }

        $validTimestamp = ($quoteTime !== null && !$isFutureTimestamp) ? $quoteTime : null;

        $ageMinutes = $validTimestamp !== null
            ? max(0.0, ($nowIst->getTimestamp() - $validTimestamp->getTimestamp()) / 60.0)
            : null;

        $isStale = $ageMinutes !== null && $ageMinutes > (float) $maxAge;

        $quoteData['quote_timestamp'] = $validTimestamp?->toIso8601String();
        $quoteData['quote_age_minutes'] = $ageMinutes !== null ? round($ageMinutes, 2) : null;
        $quoteData['is_stale'] = $isStale;

        if ($enforceFreshness && $isStale) {
            $quoteData['is_valid_coverage'] = false;

            return [
                'valid' => false,
                'status' => 'STALE_DATA',
                'message' => sprintf(
                    'Groww quote is stale (age %.2f min exceeds max_data_age_minutes=%d).',
                    (float) $ageMinutes,
                    $maxAge
                ),
                'data' => $quoteData,
            ];
        }

        return [
            'valid' => true,
            'status' => 'OK',
            'message' => null,
            'data' => $quoteData,
        ];
    }

    /**
     * Fetch and normalize 5-minute OHLCV candles from Groww API.
     */
    public function fetch5MinuteCandles(
        string $tradingSymbol,
        Carbon $startIst,
        Carbon $endIst,
        ?callable $heartbeat = null
    ): array {
        $mapping = $this->resolveInstrumentMapping($tradingSymbol, 'CASH', 'NSE');

        if (!$mapping['success']) {
            return [
                'success' => false,
                'status' => $mapping['status'],
                'message' => (string) $mapping['message'],
                'candles' => [],
                'rejected_invalid_candles' => 0,
            ];
        }

        $growwSymbol = $mapping['groww_symbol'];

        $windowStartIst = $startIst->copy()->timezone('Asia/Kolkata');
        $windowEndIst = $endIst->copy()->timezone('Asia/Kolkata');

        $response = $heartbeat !== null
            ? $this->growwProvider->getHistoricalCandles(
                $growwSymbol,
                $windowStartIst->format('Y-m-d H:i:s'),
                $windowEndIst->format('Y-m-d H:i:s'),
                '5minute',
                'CASH',
                'NSE',
                null,
                $heartbeat
            )
            : $this->growwProvider->getHistoricalCandles(
                $growwSymbol,
                $windowStartIst->format('Y-m-d H:i:s'),
                $windowEndIst->format('Y-m-d H:i:s'),
                '5minute',
                'CASH',
                'NSE'
            );

        if (empty($response['success'])) {
            return [
                'success' => false,
                'status' => $response['status'] ?? 'ERROR',
                'message' => $response['message'] ?? 'Failed to fetch 5-minute historical candles.',
                'candles' => [],
                'rejected_invalid_candles' => 0,
            ];
        }

        if (!array_key_exists('candles', $response) || !is_array($response['candles'])) {
            return [
                'success' => false,
                'status' => 'INVALID_PAYLOAD',
                'message' => 'Groww 5-minute historical response missing valid candles array.',
                'candles' => [],
                'rejected_invalid_candles' => 0,
            ];
        }

        $normalized = [];
        $rejectedInvalid = 0;

        foreach ($response['candles'] as $rawCandle) {
            $parsed = $this->normalizeRawCandle($rawCandle, 5);

            if (
                $parsed === null
                || !$this->matchesRequestedIntervalTimestamp($parsed, 5, $windowStartIst, $windowEndIst)
            ) {
                $rejectedInvalid++;
                continue;
            }

            $normalized[] = $parsed;
        }

        if (!empty($response['candles']) && empty($normalized)) {
            return [
                'success' => false,
                'status' => 'INVALID_CANDLE_DATA',
                'message' => "All {$rejectedInvalid} returned 5-minute candle(s) failed validation for {$growwSymbol}.",
                'candles' => [],
                'rejected_invalid_candles' => $rejectedInvalid,
            ];
        }

        return [
            'success' => true,
            'status' => 'OK',
            'message' => 'Fetched ' . count($normalized) . ' valid 5-minute candle(s).',
            'candles' => $normalized,
            'rejected_invalid_candles' => $rejectedInvalid,
        ];
    }

    /**
     * Fetch and normalize daily candles for previous trading day High/Low lookup.
     */
    public function fetchDailyCandles(
        string $tradingSymbol,
        Carbon $startIst,
        Carbon $endIst,
        ?callable $heartbeat = null
    ): array {
        $mapping = $this->resolveInstrumentMapping($tradingSymbol, 'CASH', 'NSE');

        if (!$mapping['success']) {
            return [
                'success' => false,
                'status' => $mapping['status'],
                'message' => (string) $mapping['message'],
                'candles' => [],
                'rejected_invalid_candles' => 0,
            ];
        }

        $growwSymbol = $mapping['groww_symbol'];

        $windowStartIst = $startIst->copy()->timezone('Asia/Kolkata');
        $windowEndIst = $endIst->copy()->timezone('Asia/Kolkata');

        $response = $heartbeat !== null
            ? $this->growwProvider->getHistoricalCandles(
                $growwSymbol,
                $windowStartIst->format('Y-m-d H:i:s'),
                $windowEndIst->format('Y-m-d H:i:s'),
                '1day',
                'CASH',
                'NSE',
                null,
                $heartbeat
            )
            : $this->growwProvider->getHistoricalCandles(
                $growwSymbol,
                $windowStartIst->format('Y-m-d H:i:s'),
                $windowEndIst->format('Y-m-d H:i:s'),
                '1day',
                'CASH',
                'NSE'
            );

        if (empty($response['success'])) {
            return [
                'success' => false,
                'status' => $response['status'] ?? 'ERROR',
                'message' => $response['message'] ?? 'Failed to fetch daily historical candles.',
                'candles' => [],
                'rejected_invalid_candles' => 0,
            ];
        }

        if (!array_key_exists('candles', $response) || !is_array($response['candles'])) {
            return [
                'success' => false,
                'status' => 'INVALID_PAYLOAD',
                'message' => 'Groww daily historical response missing valid candles array.',
                'candles' => [],
                'rejected_invalid_candles' => 0,
            ];
        }

        $normalized = [];
        $rejectedInvalid = 0;

        foreach ($response['candles'] as $rawCandle) {
            $parsed = $this->normalizeRawCandle($rawCandle, 1440);

            if (
                $parsed === null
                || !$this->matchesRequestedIntervalTimestamp($parsed, 1440, $windowStartIst, $windowEndIst)
            ) {
                $rejectedInvalid++;
                continue;
            }

            $normalized[] = $parsed;
        }

        if (!empty($response['candles']) && empty($normalized)) {
            return [
                'success' => false,
                'status' => 'INVALID_CANDLE_DATA',
                'message' => "All {$rejectedInvalid} returned daily candle(s) failed validation for {$growwSymbol}.",
                'candles' => [],
                'rejected_invalid_candles' => $rejectedInvalid,
            ];
        }

        return [
            'success' => true,
            'status' => 'OK',
            'message' => 'Fetched ' . count($normalized) . ' daily candle(s).',
            'candles' => $normalized,
            'rejected_invalid_candles' => $rejectedInvalid,
        ];
    }

    /**
     * Validate that a normalized candle timestamp matches the requested interval
     * granularity and query bounds.
     */
    protected function matchesRequestedIntervalTimestamp(
        array $candle,
        int $intervalMinutes,
        Carbon $windowStartIst,
        Carbon $windowEndIst
    ): bool {
        /** @var Carbon $start */
        $start = $candle['candle_start_at']->copy()->timezone('Asia/Kolkata');

        /** @var Carbon $end */
        $end = $candle['candle_end_at']->copy()->timezone('Asia/Kolkata');

        if (($end->getTimestamp() - $start->getTimestamp()) !== ($intervalMinutes * 60)) {
            return false;
        }

        if ($intervalMinutes === 5) {
            if (($start->minute % 5) !== 0 || $start->second !== 0) {
                return false;
            }

            $minStart = $windowStartIst->copy()->startOfMinute();

            return $start->gte($minStart) && $start->lte($windowEndIst);
        }

        if ($intervalMinutes === 1440) {
            $candleDate = $start->toDateString();

            return $candleDate >= $windowStartIst->toDateString()
                && $candleDate <= $windowEndIst->toDateString()
                && $start->second === 0;
        }

        return $start->gte($windowStartIst) && $start->lte($windowEndIst);
    }

    /**
     * Normalize Groww [timestamp, open, high, low, close, volume] candle.
     *
     * Daily candles may have a null open price. This is permitted only
     * for daily candles because previous-day level calculations require
     * high and low, not open.
     *
     * Five-minute candles still require complete OHLCV.
     */
    public function normalizeRawCandle(mixed $rawCandle, int $intervalMinutes = 5): ?array
    {
        if (!is_array($rawCandle) || $intervalMinutes <= 0) {
            return null;
        }

        $timestamp = $rawCandle[0] ?? $rawCandle['timestamp'] ?? $rawCandle['start_time'] ?? null;
        $open = $rawCandle[1] ?? $rawCandle['open'] ?? null;
        $high = $rawCandle[2] ?? $rawCandle['high'] ?? null;
        $low = $rawCandle[3] ?? $rawCandle['low'] ?? null;
        $close = $rawCandle[4] ?? $rawCandle['close'] ?? null;
        $volume = $rawCandle[5] ?? $rawCandle['volume'] ?? null;

        $allowMissingOpen = $intervalMinutes === 1440;
        $hasOpen = $open !== null && $open !== '';

        if (
            $timestamp === null
            || $timestamp === ''
            || (!$allowMissingOpen && !$hasOpen)
            || ($hasOpen && !is_numeric($open))
            || !is_numeric($high)
            || !is_numeric($low)
            || !is_numeric($close)
            || !is_numeric($volume)
        ) {
            return null;
        }

        $openF = $hasOpen ? (float) $open : null;
        $highF = (float) $high;
        $lowF = (float) $low;
        $closeF = (float) $close;
        $volumeF = (float) $volume;

        if (
            ($openF !== null && !is_finite($openF))
            || !is_finite($highF)
            || !is_finite($lowF)
            || !is_finite($closeF)
            || !is_finite($volumeF)
        ) {
            return null;
        }

        if (
            ($openF !== null && $openF <= 0.0)
            || $highF <= 0.0
            || $lowF <= 0.0
            || $closeF <= 0.0
            || $volumeF < 0.0
        ) {
            return null;
        }

        // Validate geometry without inventing a missing daily open.
        $referenceHigh = $openF !== null ? max($openF, $closeF) : $closeF;
        $referenceLow = $openF !== null ? min($openF, $closeF) : $closeF;

        if (
            $highF < $referenceHigh
            || $lowF > $referenceLow
            || $highF < $lowF
        ) {
            return null;
        }

        $volumeI = (int) round($volumeF);

        try {
            if (is_numeric($timestamp)) {
                $ts = (int) $timestamp;

                if ($ts <= 0) {
                    return null;
                }

                if ($ts > 9999999999) {
                    $ts = (int) floor($ts / 1000);
                }

                $startAt = Carbon::createFromTimestamp($ts, 'Asia/Kolkata');
            } else {
                $startAt = Carbon::parse(
                    (string) $timestamp,
                    'Asia/Kolkata'
                )->timezone('Asia/Kolkata');
            }
        } catch (Throwable) {
            return null;
        }

        return [
            'candle_start_at' => $startAt,
            'candle_end_at' => $startAt->copy()->addMinutes($intervalMinutes),
            'open' => $openF,
            'high' => $highF,
            'low' => $lowF,
            'close' => $closeF,
            'volume' => $volumeI,
        ];
    }

    /**
     * Load synchronized, validated completed 5-minute candles and previous trading-day levels
     * once per evaluation cycle so Strategies 1, 2, and 3 share the exact same dataset.
     *
     * @return array{
     *     candles_by_symbol: Collection<string, Collection<int, IntradayCandle>>,
     *     prev_levels_by_symbol: Collection<string, IntradayPreviousDayLevel>
     * }
     */
    public function loadIntradaySessionSnapshot(string $tradingDate, Carbon $effectiveCutoffIst): array
    {
        $cutoffFormatted = $effectiveCutoffIst
            ->copy()
            ->timezone(config('app.timezone', 'UTC'))
            ->format('Y-m-d H:i:s');

        $candlesBySymbol = IntradayCandle::where('trading_date', $tradingDate)
            ->where('is_complete', true)
            ->where('interval_minutes', 5)
            ->where('candle_end_at', '<=', $cutoffFormatted)
            ->orderBy('candle_start_at')
            ->get()
            ->filter(function (IntradayCandle $candle): bool {
                return $candle->open > 0
                    && $candle->high > 0
                    && $candle->low > 0
                    && $candle->close > 0
                    && $candle->volume >= 0
                    && $candle->high >= max($candle->open, $candle->close)
                    && $candle->low <= min($candle->open, $candle->close);
            })
            ->groupBy(fn (IntradayCandle $c) => strtoupper(trim((string) $c->symbol)));

        $prevLevelsBySymbol = IntradayPreviousDayLevel::where('trading_date', $tradingDate)
            ->get()
            ->filter(function (IntradayPreviousDayLevel $level): bool {
                return $level->previous_high > 0
                    && $level->previous_low > 0
                    && $level->previous_high >= $level->previous_low;
            })
            ->keyBy(fn (IntradayPreviousDayLevel $l) => strtoupper(trim((string) $l->symbol)));

        return [
            'candles_by_symbol' => $candlesBySymbol,
            'prev_levels_by_symbol' => $prevLevelsBySymbol,
        ];
    }

    protected function parseQuoteTimestamp(mixed $rawTimestamp): ?Carbon
    {
        if ($rawTimestamp === null || $rawTimestamp === '') {
            return null;
        }

        try {
            if (is_numeric($rawTimestamp)) {
                $ts = (int) $rawTimestamp;

                if ($ts <= 0) {
                    return null;
                }

                if ($ts > 9999999999) {
                    $ts = (int) floor($ts / 1000);
                }

                return Carbon::createFromTimestamp($ts, 'Asia/Kolkata');
            }

            return Carbon::parse(
                (string) $rawTimestamp,
                'Asia/Kolkata'
            )->timezone('Asia/Kolkata');
        } catch (Throwable) {
            return null;
        }
    }
}
