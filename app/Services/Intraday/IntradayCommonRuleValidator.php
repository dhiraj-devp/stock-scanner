<?php

namespace App\Services\Intraday;

use App\Models\IntradayCandle;
use App\Models\IntradayPreviousDayLevel;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class IntradayCommonRuleValidator
{
    /**
     * Validate all shared intraday strategy rules for a stock up to the confirmation candle:
     * A. Market direction must be BULLISH or BEARISH.
     * B. First candle (09:15-09:20) color must match direction (GREEN for BULLISH, RED for BEARISH).
     * C. First candle CLOSE must break strictly above previous day HIGH (BULLISH) or below LOW (BEARISH).
     * D. First candle is exempt from touch restriction; EVERY candle after first candle up through
     *    the confirmation candle must NOT touch previous day's HIGH or LOW (low <= level <= high).
     * E. Confirmation candle must be completely closed (is_complete === true).
     *
     * @param Collection<int, IntradayCandle> $orderedCandles Candles for the symbol sorted by candle_start_at asc
     * @return array{passed: bool, reason: ?string, first_candle: ?IntradayCandle}
     */
    public function validate(
        string $marketDirection,
        ?IntradayPreviousDayLevel $prevLevels,
        Collection $orderedCandles,
        IntradayCandle $confirmationCandle,
        string $tradingDate
    ): array {
        if (!in_array($marketDirection, ['BULLISH', 'BEARISH'], true)) {
            return [
                'passed' => false,
                'reason' => "Market direction '{$marketDirection}' is not directional (must be BULLISH or BEARISH).",
                'first_candle' => null,
            ];
        }

        if (!$confirmationCandle->is_complete) {
            return [
                'passed' => false,
                'reason' => 'Confirmation candle is incomplete and cannot be evaluated.',
                'first_candle' => null,
            ];
        }

        if ($prevLevels === null || $prevLevels->previous_high <= 0 || $prevLevels->previous_low <= 0 || $prevLevels->previous_high < $prevLevels->previous_low) {
            return [
                'passed' => false,
                'reason' => 'Previous trading day High/Low levels are unavailable or invalid.',
                'first_candle' => null,
            ];
        }

        $firstStart = Carbon::parse($tradingDate . ' 09:15:00', 'Asia/Kolkata');
        /** @var IntradayCandle|null $firstCandle */
        $firstCandle = $orderedCandles->first(function (IntradayCandle $c) use ($firstStart) {
            return $c->candle_start_at->copy()->timezone('Asia/Kolkata')->equalTo($firstStart);
        });

        if (!$firstCandle || !$firstCandle->is_complete) {
            return [
                'passed' => false,
                'reason' => 'First 5-minute candle (09:15-09:20) is missing or incomplete.',
                'first_candle' => null,
            ];
        }

        // B & C: First candle color and previous-day breakout
        if ($marketDirection === 'BULLISH') {
            if (!$firstCandle->isGreen()) {
                return [
                    'passed' => false,
                    'reason' => 'First 5-minute candle is not GREEN for BULLISH market.',
                    'first_candle' => $firstCandle,
                ];
            }

            if (!($firstCandle->close > $prevLevels->previous_high)) {
                return [
                    'passed' => false,
                    'reason' => sprintf(
                        'First candle close (%.4f) is not strictly greater than previous day HIGH (%.4f).',
                        $firstCandle->close,
                        $prevLevels->previous_high
                    ),
                    'first_candle' => $firstCandle,
                ];
            }
        } else {
            if (!$firstCandle->isRed()) {
                return [
                    'passed' => false,
                    'reason' => 'First 5-minute candle is not RED for BEARISH market.',
                    'first_candle' => $firstCandle,
                ];
            }

            if (!($firstCandle->close < $prevLevels->previous_low)) {
                return [
                    'passed' => false,
                    'reason' => sprintf(
                        'First candle close (%.4f) is not strictly lower than previous day LOW (%.4f).',
                        $firstCandle->close,
                        $prevLevels->previous_low
                    ),
                    'first_candle' => $firstCandle,
                ];
            }
        }

        // D & E: Enforce previous-day level touch restriction for every completed candle strictly after the first candle
        // up through and including the confirmation candle (without imposing artificial contiguity across strategies).
        $confStart = $confirmationCandle->candle_start_at->copy()->timezone('Asia/Kolkata');
        $prevHigh = (float) $prevLevels->previous_high;
        $prevLow = (float) $prevLevels->previous_low;

        foreach ($orderedCandles as $candle) {
            if (!$candle->is_complete) {
                continue;
            }

            $cStart = $candle->candle_start_at->copy()->timezone('Asia/Kolkata');
            if ($cStart->lte($firstStart) || $cStart->gt($confStart)) {
                continue;
            }

            if (
                $candle->open <= 0
                || $candle->high <= 0
                || $candle->low <= 0
                || $candle->close <= 0
                || $candle->volume < 0
                || $candle->high < max($candle->open, $candle->close)
                || $candle->low > min($candle->open, $candle->close)
            ) {
                return [
                    'passed' => false,
                    'reason' => 'Invalid OHLCV candle values detected during common rule validation.',
                    'first_candle' => $firstCandle,
                ];
            }

            if ($candle->touchesLevel($prevHigh)) {
                return [
                    'passed' => false,
                    'reason' => sprintf(
                        'Candle %s touched previous day HIGH (%.4f) within range [%.4f, %.4f].',
                        $cStart->format('H:i'),
                        $prevHigh,
                        $candle->low,
                        $candle->high
                    ),
                    'first_candle' => $firstCandle,
                ];
            }

            if ($candle->touchesLevel($prevLow)) {
                return [
                    'passed' => false,
                    'reason' => sprintf(
                        'Candle %s touched previous day LOW (%.4f) within range [%.4f, %.4f].',
                        $cStart->format('H:i'),
                        $prevLow,
                        $candle->low,
                        $candle->high
                    ),
                    'first_candle' => $firstCandle,
                ];
            }
        }

        return [
            'passed' => true,
            'reason' => null,
            'first_candle' => $firstCandle,
        ];
    }

    /**
     * Build Groww source audit provenance stored on persisted signals.
     *
     * @return array<string, mixed>
     */
    public function buildGrowwAuditMetadata(IntradayCandle $candle, ?IntradayPreviousDayLevel $prevLevels): array
    {
        return [
            'candle_id' => $candle->id,
            'candle_source' => $candle->source ?: 'GROWW_HISTORICAL_5MIN',
            'candle_start_at' => $candle->candle_start_at?->copy()->timezone('Asia/Kolkata')->toIso8601String(),
            'candle_end_at' => $candle->candle_end_at?->copy()->timezone('Asia/Kolkata')->toIso8601String(),
            'previous_day_level_id' => $prevLevels?->id,
            'previous_day_source' => $prevLevels?->source ?: 'GROWW_HISTORICAL_1DAY',
            'previous_trading_date' => $prevLevels?->previous_trading_date,
            'previous_day_retrieved_at' => $prevLevels?->retrieved_at?->copy()->timezone('Asia/Kolkata')->toIso8601String(),
        ];
    }
}
