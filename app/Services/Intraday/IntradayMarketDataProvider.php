<?php

namespace App\Services\Intraday;

use App\Models\MarketInstrument;
use App\Services\MarketData\GrowwMarketDataProvider;
use Carbon\Carbon;
use Throwable;

class IntradayMarketDataProvider
{
    protected GrowwMarketDataProvider $growwProvider;

    /** @var array<string, string> */
    protected array $preloadedGrowwSymbols = [];

    public function __construct(?GrowwMarketDataProvider $growwProvider = null)
    {
        $this->growwProvider = $growwProvider ?? app(GrowwMarketDataProvider::class);
    }

    public function checkTokenStatus(): array
    {
        return $this->growwProvider->checkTokenStatus();
    }

    public function getMaxSingleRequestBlockingSeconds(): float
    {
        return $this->growwProvider->getMaxSingleRequestBlockingSeconds();
    }

    public function getCooldownRemainingSeconds(): float
    {
        return $this->growwProvider->getRateLimiter()->getCooldownRemainingSeconds();
    }

    /**
     * Preload Groww symbol mappings in a single query to avoid N+1 MarketInstrument lookups.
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

        $mapped = MarketInstrument::where('exchange', $exchange)
            ->where('segment', $segment)
            ->whereIn('trading_symbol', $clean)
            ->pluck('groww_symbol', 'trading_symbol');

        foreach ($clean as $sym) {
            $cacheKey = "{$exchange}|{$segment}|{$sym}";
            $raw = $mapped->get($sym);
            $this->preloadedGrowwSymbols[$cacheKey] = (!empty($raw)) ? trim((string) $raw) : "{$exchange}-{$sym}";
        }
    }

    /**
     * Resolve Groww's historical API groww_symbol (e.g., NSE-RELIANCE).
     */
    public function resolveGrowwSymbol(string $tradingSymbol, string $segment = 'CASH', string $exchange = 'NSE'): string
    {
        $cleanSymbol = strtoupper(trim($tradingSymbol));
        $cacheKey = "{$exchange}|{$segment}|{$cleanSymbol}";

        if (isset($this->preloadedGrowwSymbols[$cacheKey])) {
            return $this->preloadedGrowwSymbols[$cacheKey];
        }

        $instrument = MarketInstrument::where('exchange', $exchange)
            ->where('segment', $segment)
            ->where('trading_symbol', $cleanSymbol)
            ->first();

        if ($instrument && !empty($instrument->groww_symbol)) {
            return trim((string) $instrument->groww_symbol);
        }

        return "{$exchange}-{$cleanSymbol}";
    }

    /**
     * Fetch and normalize 5-minute OHLCV candles for a trading symbol.
     *
     * @return array{success: bool, status: string, message: string, candles: array<int, array>}
     */
    public function fetch5MinuteCandles(
        string $tradingSymbol,
        Carbon $startIst,
        Carbon $endIst,
        ?callable $heartbeat = null
    ): array {
        $growwSymbol = $this->resolveGrowwSymbol($tradingSymbol, 'CASH', 'NSE');

        $response = $heartbeat !== null
            ? $this->growwProvider->getHistoricalCandles(
                $growwSymbol,
                $startIst->copy()->timezone('Asia/Kolkata')->format('Y-m-d H:i:s'),
                $endIst->copy()->timezone('Asia/Kolkata')->format('Y-m-d H:i:s'),
                '5minute',
                'CASH',
                'NSE',
                null,
                $heartbeat
            )
            : $this->growwProvider->getHistoricalCandles(
                $growwSymbol,
                $startIst->copy()->timezone('Asia/Kolkata')->format('Y-m-d H:i:s'),
                $endIst->copy()->timezone('Asia/Kolkata')->format('Y-m-d H:i:s'),
                '5minute',
                'CASH',
                'NSE'
            );

        if (!$response['success']) {
            return [
                'success' => false,
                'status' => $response['status'] ?? 'ERROR',
                'message' => $response['message'] ?? 'Failed to fetch 5-minute historical candles.',
                'candles' => [],
            ];
        }

        $normalized = [];
        foreach ($response['candles'] as $rawCandle) {
            $parsed = $this->normalizeRawCandle($rawCandle, 5);
            if ($parsed !== null) {
                $normalized[] = $parsed;
            }
        }

        return [
            'success' => true,
            'status' => 'OK',
            'message' => 'Fetched ' . count($normalized) . ' valid 5-minute candle(s).',
            'candles' => $normalized,
        ];
    }

    /**
     * Fetch and normalize daily (1day) candles for previous trading day High/Low lookup.
     *
     * @return array{success: bool, status: string, message: string, candles: array<int, array>}
     */
    public function fetchDailyCandles(
        string $tradingSymbol,
        Carbon $startIst,
        Carbon $endIst,
        ?callable $heartbeat = null
    ): array {
        $growwSymbol = $this->resolveGrowwSymbol($tradingSymbol, 'CASH', 'NSE');

        $response = $heartbeat !== null
            ? $this->growwProvider->getHistoricalCandles(
                $growwSymbol,
                $startIst->copy()->timezone('Asia/Kolkata')->format('Y-m-d H:i:s'),
                $endIst->copy()->timezone('Asia/Kolkata')->format('Y-m-d H:i:s'),
                '1day',
                'CASH',
                'NSE',
                null,
                $heartbeat
            )
            : $this->growwProvider->getHistoricalCandles(
                $growwSymbol,
                $startIst->copy()->timezone('Asia/Kolkata')->format('Y-m-d H:i:s'),
                $endIst->copy()->timezone('Asia/Kolkata')->format('Y-m-d H:i:s'),
                '1day',
                'CASH',
                'NSE'
            );

        if (!$response['success']) {
            return [
                'success' => false,
                'status' => $response['status'] ?? 'ERROR',
                'message' => $response['message'] ?? 'Failed to fetch daily historical candles.',
                'candles' => [],
            ];
        }

        $normalized = [];
        foreach ($response['candles'] as $rawCandle) {
            $parsed = $this->normalizeRawCandle($rawCandle, 1440);
            if ($parsed !== null) {
                $normalized[] = $parsed;
            }
        }

        return [
            'success' => true,
            'status' => 'OK',
            'message' => 'Fetched ' . count($normalized) . ' daily candle(s).',
            'candles' => $normalized,
        ];
    }

    /**
     * Normalize Groww [timestamp, open, high, low, close, volume] array or associative candle object.
     * Strictly rejects incomplete/non-numeric OHLCV without fabricating values.
     */
    public function normalizeRawCandle(mixed $rawCandle, int $intervalMinutes = 5): ?array
    {
        if (!is_array($rawCandle)) {
            return null;
        }

        $timestamp = $rawCandle[0] ?? $rawCandle['timestamp'] ?? $rawCandle['start_time'] ?? null;
        $open = $rawCandle[1] ?? $rawCandle['open'] ?? null;
        $high = $rawCandle[2] ?? $rawCandle['high'] ?? null;
        $low = $rawCandle[3] ?? $rawCandle['low'] ?? null;
        $close = $rawCandle[4] ?? $rawCandle['close'] ?? null;
        $volume = $rawCandle[5] ?? $rawCandle['volume'] ?? null;

        if (
            $timestamp === null
            || !is_numeric($open)
            || !is_numeric($high)
            || !is_numeric($low)
            || !is_numeric($close)
            || !is_numeric($volume)
        ) {
            return null;
        }

        $openF = (float) $open;
        $highF = (float) $high;
        $lowF = (float) $low;
        $closeF = (float) $close;
        $volumeI = (int) $volume;

        if ($openF <= 0 || $highF <= 0 || $lowF <= 0 || $closeF <= 0 || $highF < $lowF || $volumeI < 0) {
            return null;
        }

        try {
            if (is_numeric($timestamp)) {
                $ts = (int) $timestamp;
                // Handle milliseconds vs seconds
                if ($ts > 9999999999) {
                    $ts = (int) floor($ts / 1000);
                }
                $startAt = Carbon::createFromTimestamp($ts, 'Asia/Kolkata');
            } else {
                $startAt = Carbon::parse((string) $timestamp, 'Asia/Kolkata')->timezone('Asia/Kolkata');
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
}
