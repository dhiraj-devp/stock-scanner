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
     * @return array{total: int, stored: int, missing: array<int, string>, errors: array<string, string>}
     */
    public function syncForSession(
        IntradayTradingSession $session,
        ?array $injectedDailyCandles = null,
        ?callable $heartbeat = null
    ): array {
        if ($heartbeat !== null) {
            $heartbeat();
        }
        $tradingDate = Carbon::parse($session->trading_date, 'Asia/Kolkata')->toDateString();
        $constituents = $this->universeManager->getFnoConstituents();

        $lookbackStart = Carbon::parse($tradingDate, 'Asia/Kolkata')->subDays(14)->setTime(9, 0, 0);
        $lookbackEnd = Carbon::parse($tradingDate, 'Asia/Kolkata')->subDay()->setTime(23, 59, 59);

        $existingSymbols = IntradayPreviousDayLevel::where('trading_date', $tradingDate)
            ->pluck('symbol')
            ->flip()
            ->all();

        $stored = 0;
        $missing = [];
        $errors = [];

        foreach ($constituents as $constituent) {
            if ($heartbeat !== null) {
                $heartbeat();
            }

            $symbol = strtoupper(trim((string) $constituent->symbol));
            if ($symbol === '' || isset($existingSymbols[$symbol])) {
                continue;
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
                    $errors[$symbol] = $res['message'];
                    $missing[] = $symbol;
                    continue;
                }
                $candles = $res['candles'];
            }

            $previousCandle = $this->selectPreviousTradingDayCandle($candles, $tradingDate);
            if ($previousCandle === null) {
                $missing[] = $symbol;
                continue;
            }

            IntradayPreviousDayLevel::updateOrCreate(
                [
                    'trading_date' => $tradingDate,
                    'symbol' => $symbol,
                ],
                [
                    'intraday_session_id' => $session->id,
                    'stock_id' => $constituent->stock_id,
                    'previous_trading_date' => $previousCandle['candle_start_at']->toDateString(),
                    'previous_high' => $previousCandle['high'],
                    'previous_low' => $previousCandle['low'],
                    'source' => 'GROWW_HISTORICAL_1DAY',
                    'retrieved_at' => Carbon::now('Asia/Kolkata'),
                ]
            );

            $stored++;
        }

        if (!empty($missing)) {
            $this->logger->warning('INTRADAY_DATA', 'Missing previous trading day levels for ' . count($missing) . ' F&O symbols', [
                'stage' => 'INTRADAY_PREV_DAY_LEVELS',
                'summary' => ['trading_date' => $tradingDate, 'missing_count' => count($missing), 'errors_count' => count($errors)],
            ]);
        }

        return [
            'total' => $constituents->count(),
            'stored' => $stored,
            'missing' => $missing,
            'errors' => $errors,
        ];
    }

    /**
     * Select the latest valid NSE daily candle strictly before trading_date (excluding weekends & holidays).
     */
    protected function selectPreviousTradingDayCandle(array $candles, string $tradingDate): ?array
    {
        $eligible = [];

        foreach ($candles as $candle) {
            $candleDate = $candle['candle_start_at']->copy()->timezone('Asia/Kolkata');
            $candleDateStr = $candleDate->toDateString();

            if ($candleDateStr >= $tradingDate) {
                continue;
            }

            if ($candleDate->isWeekend() || MarketHoliday::isHoliday($candleDateStr)) {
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
