<?php

namespace App\Services\Intraday;

use App\Models\IntradayCandle;
use App\Models\IntradayPreviousDayLevel;
use App\Models\IntradaySignal;
use App\Models\IntradayTradingSession;
use App\Models\ScanSetting;
use App\Services\MarketData\MarketDataService;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class IntradayStrategy1FirstCandleBreakout
{
    public const FORMULA_PENDING = 'PENDING_CONFIRMATION';
    public const FORMULA_NET_C1_OPEN_TO_C2_CLOSE = 'NET_C1_OPEN_TO_C2_CLOSE';
    public const FORMULA_SUM_OF_CANDLE_MOVES = 'SUM_OF_CANDLE_MOVES';

    protected IntradayCommonRuleValidator $validator;
    protected string $combinedFormulaMode;
    protected float $maxCombinedMovePct;
    protected float $maxSecondCandleMovePct;

    public function __construct(
        ?IntradayCommonRuleValidator $validator = null,
        ?string $combinedFormulaMode = null,
        ?float $maxCombinedMovePct = null,
        ?float $maxSecondCandleMovePct = null
    ) {
        $this->validator = $validator ?? new IntradayCommonRuleValidator();
        $this->combinedFormulaMode = $combinedFormulaMode ?? (string) ScanSetting::get('intraday_strategy1_combined_formula', self::FORMULA_PENDING);
        $this->maxCombinedMovePct = $maxCombinedMovePct ?? (float) ScanSetting::get('intraday_strategy1_max_combined_move_pct', 2.5);
        $this->maxSecondCandleMovePct = $maxSecondCandleMovePct ?? (float) ScanSetting::get('intraday_strategy1_max_second_candle_move_pct', 1.0);
    }

    /**
     * Evaluate Strategy 1 (First-Candle Breakout) for the session after the 09:20-09:25 second candle closes.
     * Remains retryable (WAITING) if required 09:15-09:25 candle collection is still incomplete.
     *
     * @return array{status: string, signals_created: int, evaluated: int, message: string, rejections: array<string, string>}
     */
    public function evaluateSession(
        IntradayTradingSession $session,
        ?Carbon $asOfIst = null,
        ?callable $heartbeat = null,
        bool $collectionIncomplete = false,
        ?Collection $preloadedCandlesBySymbol = null,
        ?Collection $preloadedPrevLevelsBySymbol = null
    ): array
    {
        if ($heartbeat !== null) {
            $heartbeat();
        }
        $tradingDate = Carbon::parse($session->trading_date, 'Asia/Kolkata')->toDateString();
        $nowIst = ($asOfIst ?? Carbon::now('Asia/Kolkata'))->copy()->timezone('Asia/Kolkata');

        $secondStart = Carbon::parse($tradingDate . ' 09:20:00', 'Asia/Kolkata');
        $secondEnd = Carbon::parse($tradingDate . ' 09:25:00', 'Asia/Kolkata');

        if ($nowIst->lt($secondEnd)) {
            $session->update(['strategy_1_status' => 'WAITING']);
            return [
                'status' => 'WAITING',
                'signals_created' => 0,
                'evaluated' => 0,
                'message' => 'Waiting for second 5-minute candle (09:20-09:25) to close.',
                'rejections' => [],
            ];
        }

        // Strategy 1 produces one final daily qualifying list after 09:25 AM.
        if (in_array($session->strategy_1_status, ['COMPLETED', 'NO_SIGNALS_FOUND'], true)) {
            return [
                'status' => $session->strategy_1_status,
                'signals_created' => 0,
                'evaluated' => 0,
                'message' => 'Strategy 1 already finalized for this trading session.',
                'rejections' => [],
            ];
        }

        $direction = (string) $session->market_direction;
        if (!in_array($direction, ['BULLISH', 'BEARISH'], true)) {
            $session->update(['strategy_1_status' => 'BLOCKED']);
            return [
                'status' => 'BLOCKED',
                'signals_created' => 0,
                'evaluated' => 0,
                'message' => "Market direction '{$direction}' is not directional. Strategy 1 blocked.",
                'rejections' => [],
            ];
        }

        // Explicit guard: do not fabricate the 2.5% combined movement formula if client has not confirmed it.
        if (!in_array($this->combinedFormulaMode, [self::FORMULA_NET_C1_OPEN_TO_C2_CLOSE, self::FORMULA_SUM_OF_CANDLE_MOVES], true)) {
            $session->update(['strategy_1_status' => 'AWAITING_RULE_CONFIRMATION']);
            return [
                'status' => 'AWAITING_RULE_CONFIRMATION',
                'signals_created' => 0,
                'evaluated' => 0,
                'message' => 'Strategy 1 combined 2.5% movement formula requires client confirmation (NET_C1_OPEN_TO_C2_CLOSE vs SUM_OF_CANDLE_MOVES).',
                'rejections' => [],
            ];
        }

        if ($preloadedCandlesBySymbol !== null && $preloadedPrevLevelsBySymbol !== null) {
            $candlesBySymbol = $preloadedCandlesBySymbol;
            $prevLevelsBySymbol = $preloadedPrevLevelsBySymbol;
        } else {
            $snapshot = app(MarketDataService::class)->loadIntradaySessionSnapshot($tradingDate, $secondEnd);
            $candlesBySymbol = $snapshot['candles_by_symbol'];
            $prevLevelsBySymbol = $snapshot['prev_levels_by_symbol'];
        }

        $signalsCreated = 0;
        $evaluated = 0;
        $rejections = [];

        foreach ($candlesBySymbol as $symbol => $symbolCandles) {
            if ($heartbeat !== null) {
                $heartbeat();
            }
            $evaluated++;
            $eval = $this->evaluateSymbol(
                $direction,
                $prevLevelsBySymbol->get($symbol),
                $symbolCandles,
                $tradingDate
            );

            if (!$eval['qualified']) {
                $rejections[$symbol] = $eval['reason'] ?? 'Did not qualify';
                continue;
            }

            /** @var IntradayCandle $secondCandle */
            $secondCandle = $eval['confirmation_candle'];
            $prevLevelsForSymbol = $prevLevelsBySymbol->get($symbol);
            $signalMeta = array_merge($eval['metadata'], [
                'groww_audit' => $this->validator->buildGrowwAuditMetadata($secondCandle, $prevLevelsForSymbol),
            ]);

            if ($heartbeat !== null) {
                $heartbeat();
            }

            $signal = IntradaySignal::firstOrCreate(
                [
                    'trading_date' => $tradingDate,
                    'symbol' => $symbol,
                    'strategy_code' => IntradaySignal::STRATEGY_1,
                    'confirmation_candle_start_at' => $secondCandle->candle_start_at->copy()->timezone(config('app.timezone', 'UTC')),
                ],
                [
                    'intraday_session_id' => $session->id,
                    'stock_id' => $secondCandle->stock_id,
                    'stock_name' => $secondCandle->stock_name ?: $symbol,
                    'market_direction' => $direction,
                    'confirmation_candle_end_at' => $secondCandle->candle_end_at,
                    'confirmation_high' => $secondCandle->high,
                    'confirmation_low' => $secondCandle->low,
                    'confirmation_volume' => $secondCandle->volume,
                    'metadata' => $signalMeta,
                ]
            );

            if ($signal->wasRecentlyCreated) {
                $signalsCreated++;
            }
        }

        $totalSignals = IntradaySignal::where('trading_date', $tradingDate)
            ->where('strategy_code', IntradaySignal::STRATEGY_1)
            ->count();

        if ($heartbeat !== null) {
            $heartbeat();
        }

        if ($collectionIncomplete) {
            $session->update(['strategy_1_status' => 'WAITING']);

            return [
                'status' => 'WAITING',
                'signals_created' => $signalsCreated,
                'evaluated' => $evaluated,
                'message' => "Strategy 1 remains WAITING (09:15-09:25 candle collection incomplete; {$totalSignals} signal(s) persisted so far).",
                'rejections' => $rejections,
            ];
        }

        $finalStatus = $totalSignals > 0 ? 'COMPLETED' : 'NO_SIGNALS_FOUND';
        $session->update(['strategy_1_status' => $finalStatus]);

        return [
            'status' => $finalStatus,
            'signals_created' => $signalsCreated,
            'evaluated' => $evaluated,
            'message' => "Strategy 1 finalized after 09:25 AM: {$totalSignals} qualifying stock(s).",
            'rejections' => $rejections,
        ];
    }

    /**
     * Evaluate Strategy 1 rules for a single stock's ordered candles.
     *
     * @param Collection<int, IntradayCandle> $orderedCandles
     * @return array{qualified: bool, reason: ?string, confirmation_candle: ?IntradayCandle, metadata: array}
     */
    public function evaluateSymbol(
        string $marketDirection,
        ?IntradayPreviousDayLevel $prevLevels,
        Collection $orderedCandles,
        string $tradingDate
    ): array {
        $secondStart = Carbon::parse($tradingDate . ' 09:20:00', 'Asia/Kolkata');

        /** @var IntradayCandle|null $secondCandle */
        $secondCandle = $orderedCandles->first(function (IntradayCandle $c) use ($secondStart) {
            return $c->candle_start_at->copy()->timezone('Asia/Kolkata')->equalTo($secondStart);
        });

        if (!$secondCandle || !$secondCandle->is_complete) {
            return [
                'qualified' => false,
                'reason' => 'Second candle (09:20-09:25) missing or incomplete.',
                'confirmation_candle' => null,
                'metadata' => [],
            ];
        }

        $common = $this->validator->validate($marketDirection, $prevLevels, $orderedCandles, $secondCandle, $tradingDate);
        if (!$common['passed']) {
            return [
                'qualified' => false,
                'reason' => $common['reason'],
                'confirmation_candle' => null,
                'metadata' => [],
            ];
        }

        /** @var IntradayCandle $firstCandle */
        $firstCandle = $common['first_candle'];

        // Second candle color must confirm direction
        if ($marketDirection === 'BULLISH' && !$secondCandle->isGreen()) {
            return [
                'qualified' => false,
                'reason' => 'Second candle (09:20-09:25) is not GREEN for BULLISH setup.',
                'confirmation_candle' => null,
                'metadata' => [],
            ];
        }

        if ($marketDirection === 'BEARISH' && !$secondCandle->isRed()) {
            return [
                'qualified' => false,
                'reason' => 'Second candle (09:20-09:25) is not RED for BEARISH setup.',
                'confirmation_candle' => null,
                'metadata' => [],
            ];
        }

        // Second candle open-to-close % movement must not exceed 1.0%
        $secondMovePct = (abs($secondCandle->close - $secondCandle->open) / $secondCandle->open) * 100.0;
        if (($secondMovePct - $this->maxSecondCandleMovePct) > 1e-9) {
            return [
                'qualified' => false,
                'reason' => sprintf(
                    'Second candle open-to-close movement (%.4f%%) exceeds %.2f%% limit.',
                    $secondMovePct,
                    $this->maxSecondCandleMovePct
                ),
                'confirmation_candle' => null,
                'metadata' => [],
            ];
        }

        // Combined open-to-close % movement check using explicitly confirmed formula
        $combinedMovePct = $this->computeCombinedMovementPercentage($firstCandle, $secondCandle);
        if ($combinedMovePct === null) {
            return [
                'qualified' => false,
                'reason' => 'Combined 2.5% movement formula is unconfirmed.',
                'confirmation_candle' => null,
                'metadata' => [],
            ];
        }

        if (($combinedMovePct - $this->maxCombinedMovePct) > 1e-9) {
            return [
                'qualified' => false,
                'reason' => sprintf(
                    'Combined first-two-candle movement (%.4f%%) exceeds %.2f%% limit (%s).',
                    $combinedMovePct,
                    $this->maxCombinedMovePct,
                    $this->combinedFormulaMode
                ),
                'confirmation_candle' => null,
                'metadata' => [],
            ];
        }

        return [
            'qualified' => true,
            'reason' => null,
            'confirmation_candle' => $secondCandle,
            'metadata' => [
                'formula_mode' => $this->combinedFormulaMode,
                'combined_move_pct' => round($combinedMovePct, 4),
                'second_candle_move_pct' => round($secondMovePct, 4),
                'first_candle_close' => $firstCandle->close,
                'previous_day_high' => $prevLevels?->previous_high,
                'previous_day_low' => $prevLevels?->previous_low,
            ],
        ];
    }

    public function computeCombinedMovementPercentage(IntradayCandle $firstCandle, IntradayCandle $secondCandle): ?float
    {
        if ($firstCandle->open <= 0 || $secondCandle->open <= 0) {
            return null;
        }

        return match ($this->combinedFormulaMode) {
            self::FORMULA_NET_C1_OPEN_TO_C2_CLOSE => (abs($secondCandle->close - $firstCandle->open) / $firstCandle->open) * 100.0,
            self::FORMULA_SUM_OF_CANDLE_MOVES => (
                (abs($firstCandle->close - $firstCandle->open) / $firstCandle->open) * 100.0
                + (abs($secondCandle->close - $secondCandle->open) / $secondCandle->open) * 100.0
            ),
            default => null,
        };
    }
}
