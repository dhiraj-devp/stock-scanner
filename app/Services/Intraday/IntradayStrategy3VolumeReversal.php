<?php

namespace App\Services\Intraday;

use App\Models\IntradayCandle;
use App\Models\IntradayPreviousDayLevel;
use App\Models\IntradaySignal;
use App\Models\IntradayTradingSession;
use App\Services\MarketData\MarketDataService;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class IntradayStrategy3VolumeReversal
{
    protected IntradayCommonRuleValidator $validator;

    public function __construct(?IntradayCommonRuleValidator $validator = null)
    {
        $this->validator = $validator ?? new IntradayCommonRuleValidator();
    }

    /**
     * Evaluate Strategy 3 (Volume-Based Reversal) starting at 09:30 AM through 11:00 AM IST.
     * Initial period 09:15-09:30 only applies common rules; no signals before 09:30 AM.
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

        $strategy3Start = Carbon::parse($tradingDate . ' 09:30:00', 'Asia/Kolkata');
        $cutoffAt = Carbon::parse($tradingDate . ' 11:00:00', 'Asia/Kolkata');

        // No Strategy 3 signals before 09:30 AM (first Strategy 3 candle is 09:30-09:35, closing at 09:35)
        if ($nowIst->lt($strategy3Start->copy()->addMinutes(5))) {
            $session->update(['strategy_3_status' => 'WAITING']);
            return [
                'status' => 'WAITING',
                'signals_created' => 0,
                'total_signals' => 0,
                'message' => 'Initial period 09:15-09:30 active; Strategy 3 monitoring starts at 09:30 AM.',
            ];
        }

        $direction = (string) $session->market_direction;
        if (!in_array($direction, ['BULLISH', 'BEARISH'], true)) {
            $session->update(['strategy_3_status' => 'BLOCKED']);
            return [
                'status' => 'BLOCKED',
                'signals_created' => 0,
                'total_signals' => 0,
                'message' => "Market direction '{$direction}' is not directional. Strategy 3 blocked.",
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

                if ($heartbeat !== null) {
                    $heartbeat();
                }

                $signal = IntradaySignal::firstOrCreate(
                    [
                        'trading_date' => $tradingDate,
                        'symbol' => $symbol,
                        'strategy_code' => IntradaySignal::STRATEGY_3,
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
                        'historical_min_volume' => $hit['historical_min_volume'],
                        'metadata' => array_merge($hit['metadata'], [
                            'groww_audit' => $this->validator->buildGrowwAuditMetadata($confCandle, $prevLevels),
                        ]),
                    ]
                );

                if ($signal->wasRecentlyCreated) {
                    $signalsCreated++;
                }
            }
        }

        $totalSignals = IntradaySignal::where('trading_date', $tradingDate)
            ->where('strategy_code', IntradaySignal::STRATEGY_3)
            ->count();

        if ($heartbeat !== null) {
            $heartbeat();
        }

        $status = $nowIst->gte($cutoffAt)
            ? ($totalSignals > 0 ? 'COMPLETED' : 'NO_SIGNALS_FOUND')
            : 'RUNNING';

        $session->update(['strategy_3_status' => $status]);

        return [
            'status' => $status,
            'signals_created' => $signalsCreated,
            'total_signals' => $totalSignals,
            'message' => "Strategy 3 processed: {$totalSignals} total volume-reversal signal(s).",
        ];
    }

    /**
     * Find all qualifying Strategy 3 occurrences for a single symbol.
     *
     * @param Collection<int, IntradayCandle> $orderedCandles
     * @return array<int, array{confirmation_candle: IntradayCandle, historical_min_volume: int, metadata: array}>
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

        $sessionOpen = Carbon::parse($tradingDate . ' 09:15:00', 'Asia/Kolkata');
        $strategy3Start = Carbon::parse($tradingDate . ' 09:30:00', 'Asia/Kolkata');
        $cutoffEnd = Carbon::parse($tradingDate . ' 11:00:00', 'Asia/Kolkata');

        $indexedByTs = [];
        foreach ($orderedCandles as $c) {
            if ($c->is_complete) {
                $indexedByTs[$c->candle_start_at->copy()->timezone('Asia/Kolkata')->timestamp] = $c;
            }
        }

        $hits = [];

        foreach ($orderedCandles as $confCandle) {
            if (!$confCandle->is_complete) {
                continue;
            }

            $confStart = $confCandle->candle_start_at->copy()->timezone('Asia/Kolkata');
            $confEnd = $confCandle->candle_end_at->copy()->timezone('Asia/Kolkata');

            // No Strategy 3 signals before 09:30 AM or after 11:00 AM cutoff
            if ($confStart->lt($strategy3Start) || $confEnd->gt($cutoffEnd)) {
                continue;
            }

            // Reversal color check: RED for BULLISH, GREEN for BEARISH
            if ($marketDirection === 'BULLISH' && !$confCandle->isRed()) {
                continue;
            }
            if ($marketDirection === 'BEARISH' && !$confCandle->isGreen()) {
                continue;
            }

            // Verify all prior 5-minute intervals from 09:15 up to confStart are present and complete
            // so missing data cannot falsely qualify a candle as lowest volume.
            $priorCandles = [];
            $cursor = $sessionOpen->copy();
            $missingPrior = false;
            while ($cursor->lt($confStart)) {
                $prior = $indexedByTs[$cursor->timestamp] ?? null;
                if (!$prior) {
                    $missingPrior = true;
                    break;
                }
                $priorCandles[] = $prior;
                $cursor->addMinutes(5);
            }

            if ($missingPrior || count($priorCandles) < 3) {
                continue;
            }

            // Find minimum volume across ALL previously completed candles since market open (including first 3)
            $priorMinVolume = min(array_map(fn (IntradayCandle $c) => (int) $c->volume, $priorCandles));

            // Strict less-than: equal volume does NOT qualify
            if (!((int) $confCandle->volume < $priorMinVolume)) {
                continue;
            }

            // Common rules must pass (first candle breakout + no touch after first candle up through confirmation)
            $common = $this->validator->validate($marketDirection, $prevLevels, $orderedCandles, $confCandle, $tradingDate);
            if (!$common['passed']) {
                continue;
            }

            $hits[] = [
                'confirmation_candle' => $confCandle,
                'historical_min_volume' => $priorMinVolume,
                'metadata' => [
                    'prior_candles_compared' => count($priorCandles),
                    'prior_min_volume' => $priorMinVolume,
                    'strictly_lower_volume_verified' => true,
                ],
            ];
        }

        return $hits;
    }
}
