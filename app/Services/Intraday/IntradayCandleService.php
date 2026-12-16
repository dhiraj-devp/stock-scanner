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
     * Never stores incomplete candles or approximates OHLCV from LTP.
     *
     * @param array<string, array>|null $injectedCandles Optional keyed candles for automated tests
     * @return array{stored: int, skipped_incomplete: int, missing_symbols: array<int, string>, errors: array<string, string>, latest_candle_end: ?Carbon}
     */
    public function collectCompletedCandles(
        IntradayTradingSession $session,
        ?Carbon $asOfIst = null,
        ?array $injectedCandles = null,
        ?callable $heartbeat = null
    ): array {
        if ($heartbeat !== null) {
            $heartbeat();
        }
        $tradingDate = Carbon::parse($session->trading_date, 'Asia/Kolkata')->toDateString();
        $nowIst = ($asOfIst ?? Carbon::now('Asia/Kolkata'))->copy()->timezone('Asia/Kolkata');

        $sessionOpen = Carbon::parse($tradingDate . ' 09:15:00', 'Asia/Kolkata');
        $sessionCutoff = Carbon::parse($tradingDate . ' 11:00:00', 'Asia/Kolkata');
        $effectiveEnd = $nowIst->lt($sessionCutoff) ? $nowIst->copy() : $sessionCutoff->copy();

        if ($effectiveEnd->lt($sessionOpen->copy()->addMinutes(5))) {
            $session->update([
                'candle_collection_status' => 'WAITING',
                'latest_candle_status' => 'Waiting for first 09:15-09:20 candle completion',
            ]);

            return [
                'stored' => 0,
                'skipped_incomplete' => 0,
                'missing_symbols' => [],
                'errors' => [],
                'latest_candle_end' => null,
            ];
        }

        $session->update(['candle_collection_status' => 'RUNNING']);

        $constituents = $this->universeManager->getFnoConstituents();
        $stored = 0;
        $skippedIncomplete = 0;
        $missingSymbols = [];
        $errors = [];
        $latestCandleEnd = null;

        foreach ($constituents as $constituent) {
            if ($heartbeat !== null) {
                $heartbeat();
            }

            $symbol = strtoupper(trim((string) $constituent->symbol));
            if ($symbol === '') {
                continue;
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
                    ? $this->provider->fetch5MinuteCandles($symbol, $sessionOpen, $effectiveEnd, $heartbeat)
                    : $this->provider->fetch5MinuteCandles($symbol, $sessionOpen, $effectiveEnd);
                if ($heartbeat !== null) {
                    $heartbeat();
                }
                if (!$res['success']) {
                    $errors[$symbol] = $res['message'];
                    $missingSymbols[] = $symbol;
                    continue;
                }
                $candles = $res['candles'];
            }

            $foundCompletedForSymbol = false;

            foreach ($candles as $candle) {
                $start = $candle['candle_start_at']->copy()->timezone('Asia/Kolkata');
                $end = $candle['candle_end_at']->copy()->timezone('Asia/Kolkata');

                if ($start->toDateString() !== $tradingDate) {
                    continue;
                }

                if ($start->lt($sessionOpen) || $end->gt($sessionCutoff)) {
                    continue;
                }

                // Strictly align to 5-minute grid (09:15, 09:20, ..., 10:55)
                if (($start->minute % 5) !== 0 || $start->second !== 0) {
                    continue;
                }

                // Do not evaluate or persist incomplete candles
                if ($end->gt($effectiveEnd)) {
                    $skippedIncomplete++;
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

                $foundCompletedForSymbol = true;
                if ($latestCandleEnd === null || $end->gt($latestCandleEnd)) {
                    $latestCandleEnd = $end->copy();
                }
            }

            if (!$foundCompletedForSymbol) {
                $missingSymbols[] = $symbol;
            }
        }

        $statusLabel = $latestCandleEnd
            ? 'Collected through ' . $latestCandleEnd->format('H:i') . ' IST'
            : 'No completed candles available yet';

        if ($heartbeat !== null) {
            $heartbeat();
        }

        $session->update([
            'candle_collection_status' => empty($errors) ? 'COMPLETED' : 'PARTIAL',
            'latest_candle_status' => $statusLabel,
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
            'stored' => $stored,
            'skipped_incomplete' => $skippedIncomplete,
            'missing_symbols' => $missingSymbols,
            'errors' => $errors,
            'latest_candle_end' => $latestCandleEnd,
        ];
    }
}
