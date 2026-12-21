<?php

namespace App\Services\Intraday;

use App\Services\MarketData\GrowwMarketDataProvider;
use App\Services\MarketData\MarketDataService;
use Carbon\Carbon;

/**
 * Intraday market-data facade delegating all Groww transport, instrument mapping,
 * and OHLCV validation to the centralized MarketDataService.
 */
class IntradayMarketDataProvider
{
    protected GrowwMarketDataProvider $growwProvider;
    protected MarketDataService $marketDataService;

    public function __construct(
        ?GrowwMarketDataProvider $growwProvider = null,
        ?MarketDataService $marketDataService = null
    ) {
        $this->growwProvider = $growwProvider ?? app(GrowwMarketDataProvider::class);
        $this->marketDataService = $marketDataService ?? new MarketDataService($this->growwProvider);
    }

    public function getMarketDataService(): MarketDataService
    {
        return $this->marketDataService;
    }

    public function checkTokenStatus(): array
    {
        return $this->marketDataService->checkTokenStatus();
    }

    public function getMaxSingleRequestBlockingSeconds(): float
    {
        return $this->marketDataService->getMaxSingleRequestBlockingSeconds();
    }

    public function getCooldownRemainingSeconds(): float
    {
        return $this->marketDataService->getCooldownRemainingSeconds();
    }

    /**
     * Preload Groww symbol mappings in a single query to avoid N+1 MarketInstrument lookups.
     *
     * @param array<int, string> $tradingSymbols
     */
    public function preloadGrowwSymbols(array $tradingSymbols, string $segment = 'CASH', string $exchange = 'NSE'): void
    {
        $this->marketDataService->preloadGrowwSymbols($tradingSymbols, $segment, $exchange);
    }

    /**
     * Resolve Groww's historical API groww_symbol (e.g., NSE-RELIANCE).
     */
    public function resolveGrowwSymbol(string $tradingSymbol, string $segment = 'CASH', string $exchange = 'NSE'): string
    {
        return $this->marketDataService->resolveGrowwSymbol($tradingSymbol, $segment, $exchange);
    }

    /**
     * Fetch and normalize 5-minute OHLCV candles for a trading symbol.
     *
     * @return array{success: bool, status: string, message: string, candles: array<int, array>, rejected_invalid_candles?: int}
     */
    public function fetch5MinuteCandles(
        string $tradingSymbol,
        Carbon $startIst,
        Carbon $endIst,
        ?callable $heartbeat = null
    ): array {
        return $this->marketDataService->fetch5MinuteCandles($tradingSymbol, $startIst, $endIst, $heartbeat);
    }

    /**
     * Fetch and normalize daily (1day) candles for previous trading day High/Low lookup.
     *
     * @return array{success: bool, status: string, message: string, candles: array<int, array>, rejected_invalid_candles?: int}
     */
    public function fetchDailyCandles(
        string $tradingSymbol,
        Carbon $startIst,
        Carbon $endIst,
        ?callable $heartbeat = null
    ): array {
        return $this->marketDataService->fetchDailyCandles($tradingSymbol, $startIst, $endIst, $heartbeat);
    }

    /**
     * Normalize Groww [timestamp, open, high, low, close, volume] array or associative candle object.
     * Strictly rejects incomplete/non-numeric/inconsistent OHLCV without fabricating values.
     */
    public function normalizeRawCandle(mixed $rawCandle, int $intervalMinutes = 5): ?array
    {
        return $this->marketDataService->normalizeRawCandle($rawCandle, $intervalMinutes);
    }
}
