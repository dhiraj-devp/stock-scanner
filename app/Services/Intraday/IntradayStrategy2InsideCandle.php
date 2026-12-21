<?php

namespace App\Services\Intraday;

use App\Models\IntradayCandle;
use App\Models\IntradayPreviousDayLevel;
use App\Models\IntradaySignal;
use App\Models\IntradayTradingSession;
use App\Services\MarketData\MarketDataService;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class IntradayStrategy2InsideCandle
{
    protected IntradayCommonRuleValidator $validator;

    public function __construct(?IntradayCommonRuleValidator $validator = null)
    {
        $this->validator = $validator ?? new IntradayCommonRuleValidator();
    }

    /**
     * Evaluate Strategy 2 (Inside-Candle Confirmation) across all completed 5-minute candles
     * from 09:20-09:25 through 11:00 AM IST.
     *
     * @return array{status: string, signals_created: int, total_signals: int, message: string}
     */
    public function evaluateSession(
        IntradayTradingSession $session,
        ?Carbon $asOfIst = null,
        ?callable $heartbeat = null,
        ?Collection $preloadedCandlesBySymbol = null,
        ?Collection $preloadedPrevLevelsBySymbol = null
    ): array
    {
        if ($heartbeat !== null) {
            $heartbeat();
        }
        $tradingDate = Carbon::parse($session->trading_date, 'Asia/Kolkata')->toDateString();
        $nowIst = ($asOfIst ?? Carbon::now('Asia/Kolkata'))->copy()->timezone('Asia/Kolkata');

        $startAt = Carbon::parse($tradingDate . ' 09:20:00', 'Asia/Kolkata');
        $cutoffAt = Carbon::parse($tradingDate . ' 11:00:00', 'Asia/Kolkata');

        if ($nowIst->lt($startAt->copy()->addMinutes(5))) {
            $session->update(['strategy_2_status' => 'WAITING']);
            return [
                'status' => 'WAITING',
                'signals_created' => 0,
                'total_signals' => 0,
                'message' => 'Waiting for 09:20-09:25 candle completion.',
            ];
        }

        $direction = (string) $session->market_direction;
        if (!in_array($direction, ['BULLISH', 'BEARISH'], true)) {
            $session->update(['strategy_2_status' => 'BLOCKED']);
            return [
                'status' => 'BLOCKED',
                'signals_created' => 0,
                'total_signals' => 0,
                'message' => "Market direction '{$direction}' is not directional. Strategy 2 blocked.",
            ];
        }

        $effectiveCutoff = $nowIst->lt($cutoffAt) ? $nowIst->copy() : $cutoffAt->copy();

        if ($preloadedCandlesBySymbol !== null && $preloadedPrevLevelsBySymbol !== null) {
            $candlesBySymbol = $preloadedCandlesBySymbol;
            $prevLevelsBySymbol = $preloadedPrevLevelsBySymbol;
        } else {
            $snapshot = app(MarketDataService::class)->loadIntradaySessionSnapshot($tradingDate, $effectiveCutoff);
            $candlesBySymbol = $snapshot['candles_by_symbol'];
            $prevLevelsBySymbol = $snapshot['prev_levels_by_symbol'];
        }

        $signalsCreated = 0;

        foreach ($candlesBySymbol as $symbol => $symbolCandles) {
            if ($heartbeat !== null) {
                $heartbeat();
            }
            $prevLevels = $prevLevelsBySymbol->get($symbol);
            $qualifyingList = $this->evaluateSymbol($direction, $prevLevels, $symbolCandles, $tradingDate);

            foreach ($qualifyingList as $hit) {
                /** @var IntradayCandle $confCandle */
                $confCandle = $hit['confirmation_candle'];
                /** @var IntradayCandle $prevCandle */
                $prevCandle = $hit['previous_candle'];

                if ($heartbeat !== null) {
                    $heartbeat();
                }

                $signal = IntradaySignal::firstOrCreate(
                    [
                        'trading_date' => $tradingDate,
                        'symbol' => $symbol,
                        'strategy_code' => IntradaySignal::STRATEGY_2,
                        'confirmation_candle_start_at' => $confCandle->candle_start_at->copy()->timezone(config('app.timezone', 'UTC')),
                    ],
                    [
                        'intraday_session_id' => $session->id,
                        'stock_id' => $confCandle->stock_id,
                        'stock_name' => $confCandle->stock_name ?: $symbol,
                        'market_direction' => $direction,
                        'confirmation_candle_end_at' => $confCandle->candle_end_at,
                        'confirmation_high' => $confCandle->high,
                        'confirmation_low' => $confCandle->low,
                        'confirmation_volume' => $confCandle->volume,
                        'previous_candle_volume' => $prevCandle->volume,
                        'metadata' => [
                            'previous_candle_start' => $prevCandle->candle_start_at->copy()->timezone('Asia/Kolkata')->format('H:i'),
                            'previous_candle_high' => $prevCandle->high,
                            'previous_candle_low' => $prevCandle->low,
                            'groww_audit' => $this->validator->buildGrowwAuditMetadata($confCandle, $prevLevels),
                        ],
                    ]
                );

                if ($signal->wasRecentlyCreated) {
                    $signalsCreated++;
                }
            }
        }

        $totalSignals = IntradaySignal::where('trading_date', $tradingDate)
            ->where('strategy_code', IntradaySignal::STRATEGY_2)
            ->count();

        if ($heartbeat !== null) {
            $heartbeat();
        }

        $status = $nowIst->gte($cutoffAt)
            ? ($totalSignals > 0 ? 'COMPLETED' : 'NO_SIGNALS_FOUND')
            : 'RUNNING';

        $session->update(['strategy_2_status' => $status]);

        return [
            'status' => $status,
            'signals_created' => $signalsCreated,
            'total_signals' => $totalSignals,
            'message' => "Strategy 2 processed: {$totalSignals} total inside-candle signal(s).",
        ];
    }

    /**
     * Find all qualifying Strategy 2 occurrences for a single symbol.
     *
     * @param Collection<int, IntradayCandle> $orderedCandles
     * @return array<int, array{confirmation_candle: IntradayCandle, previous_candle: IntradayCandle}>
     */
    public function evaluateSymbol(
        string $marketDirection,
        ?IntradayPreviousDayLevel $prevLevels,
        Collection $orderedCandles,
        string $tradingDate
    ): array {
        if (!in_array($marketDirection, ['BULLISH', 'BEARISH'], true) || $prevLevels === null) {
            return [];
        }

        $firstStart = Carbon::parse($tradingDate . ' 09:15:00', 'Asia/Kolkata');
        $cutoffEnd = Carbon::parse($tradingDate . ' 11:00:00', 'Asia/Kolkata');

        $indexedByTimestamp = [];
        foreach ($orderedCandles as $candle) {
            if (!$candle->is_complete) {
                continue;
            }
            $ts = $candle->candle_start_at->copy()->timezone('Asia/Kolkata')->timestamp;
            $indexedByTimestamp[$ts] = $candle;
        }

        $hits = [];

        foreach ($orderedCandles as $confCandle) {
            if (!$confCandle->is_complete) {
                continue;
            }

            $confStart = $confCandle->candle_start_at->copy()->timezone('Asia/Kolkata');
            $confEnd = $confCandle->candle_end_at->copy()->timezone('Asia/Kolkata');

            // Must be strictly after the first 09:15-09:20 candle and within 11:00 cutoff
            if ($confStart->lte($firstStart) || $confEnd->gt($cutoffEnd)) {
                continue;
            }

            // Immediately preceding 5-minute candle must exist and be complete
            $expectedPrevTs = $confStart->copy()->subMinutes(5)->timestamp;
            /** @var IntradayCandle|null $prevCandle */
            $prevCandle = $indexedByTimestamp[$expectedPrevTs] ?? null;
            if (!$prevCandle) {
                continue;
            }

            // Direction & reversal color rules
            if ($marketDirection === 'BULLISH') {
                if (!$prevCandle->isGreen() || !$confCandle->isRed()) {
                    continue;
                }
            } else {
                if (!$prevCandle->isRed() || !$confCandle->isGreen()) {
                    continue;
                }
            }

            // Strict inside-candle bounds: conf HIGH < prev HIGH and conf LOW > prev LOW
            if (!($confCandle->high < $prevCandle->high && $confCandle->low > $prevCandle->low)) {
                continue;
            }

            // Strict lower volume: conf volume < prev volume
            if (!($confCandle->volume < $prevCandle->volume)) {
                continue;
            }

            // Apply all common rules (first candle breakout + no touch after first candle up through confirmation)
            $common = $this->validator->validate($marketDirection, $prevLevels, $orderedCandles, $confCandle, $tradingDate);
            if (!$common['passed']) {
                continue;
            }

            $hits[] = [
                'confirmation_candle' => $confCandle,
                'previous_candle' => $prevCandle,
            ];
        }

        return $hits;
    }
}
