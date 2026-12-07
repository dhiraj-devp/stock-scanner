<?php

namespace App\Services\StockScanner;

use App\Models\ScanSetting;
use App\Models\Stock;

class Method2FnoGainersLosers
{
    protected int $finalSelectedCount;
    protected float $maxPriceMovement;

    public function __construct(
        ?int $finalSelectedCount = null,
        ?float $maxPriceMovement = null
    ) {
        $this->finalSelectedCount = $finalSelectedCount ?? (int) ScanSetting::get('method_2_final_selected', 5);
        $this->maxPriceMovement = $maxPriceMovement ?? (float) ScanSetting::get('method_2_max_price_movement', 5.0);
    }

    /**
     * Execute Method 2: F&O Top Gainers and Losers.
     *
     * @param string $marketDirection 'BULLISH' or 'BEARISH'
     * @param array $fnoSymbols Eligible F&O underlying stock symbols
     * @param array $cashQuotes Keyed by symbol => quote data (reused from breadth scan)
     * @return array
     */
    public function execute(string $marketDirection, array $fnoSymbols, array $cashQuotes): array
    {
        if (!in_array($marketDirection, ['BULLISH', 'BEARISH'])) {
            return [
                'status' => 'BLOCKED',
                'explanation' => 'Market direction is not directional (must be BULLISH or BEARISH). Method 2 blocked.',
                'candidates' => [],
                'selected_count' => 0,
                'candidate_count' => 0,
                'rejection_count' => 0,
            ];
        }

        $uniqueSymbols = array_values(array_unique(array_filter($fnoSymbols)));

        $stocksWithQuotes = [];
        foreach ($uniqueSymbols as $symbol) {
            $quote = $cashQuotes[$symbol] ?? null;
            if ($quote && isset($quote['data']['day_change_perc']) && $quote['data']['day_change_perc'] !== null) {
                $stocksWithQuotes[] = [
                    'symbol' => $symbol,
                    'price_change_percentage' => (float) $quote['data']['day_change_perc'],
                    'last_price' => isset($quote['data']['last_price']) ? (float) $quote['data']['last_price'] : null,
                ];
            }
        }

        if (empty($stocksWithQuotes)) {
            return [
                'status' => 'EMPTY',
                'explanation' => 'No valid F&O underlying quotes available for ranking.',
                'candidates' => [],
                'selected_count' => 0,
                'candidate_count' => 0,
                'rejection_count' => 0,
            ];
        }

        // Sorting based on market direction
        if ($marketDirection === 'BULLISH') {
            // Sort highest percentage gainers first (descending)
            usort($stocksWithQuotes, fn ($a, $b) => $b['price_change_percentage'] <=> $a['price_change_percentage']);
        } else {
            // BEARISH: Sort lowest percentage losers first (ascending, most negative first)
            usort($stocksWithQuotes, fn ($a, $b) => $a['price_change_percentage'] <=> $b['price_change_percentage']);
        }

        $candidates = [];
        $selectedCount = 0;
        $rejectionCount = 0;
        $rank = 0;

        foreach ($stocksWithQuotes as $item) {
            $rank++;
            $symbol = $item['symbol'];
            $changePerc = $item['price_change_percentage'];

            $stock = Stock::where('symbol', $symbol)->first();
            $sector = $stock ? $stock->sectors()->first() : null;

            $eligibility = 'ELIGIBLE';
            $rejectionReason = null;
            $isSelected = false;

            // Check direction agreement
            if ($marketDirection === 'BULLISH' && $changePerc <= 0.0) {
                $eligibility = 'REJECTED';
                $rejectionReason = sprintf('Stock price change (%.2f%%) is non-positive in BULLISH market', $changePerc);
            } elseif ($marketDirection === 'BEARISH' && $changePerc >= 0.0) {
                $eligibility = 'REJECTED';
                $rejectionReason = sprintf('Stock price change (%.2f%%) is non-negative in BEARISH market', $changePerc);
            } elseif (abs($changePerc) > $this->maxPriceMovement) {
                // Check <= 5% absolute price change filter
                $eligibility = 'REJECTED';
                $rejectionReason = sprintf('Absolute price movement (%.2f%%) exceeds %.2f%% threshold', abs($changePerc), $this->maxPriceMovement);
            }

            if ($eligibility === 'ELIGIBLE') {
                if ($selectedCount < $this->finalSelectedCount) {
                    $isSelected = true;
                    $selectedCount++;
                } else {
                    $eligibility = 'REJECTED';
                    $rejectionReason = "Capacity reached (maximum {$this->finalSelectedCount} selections for Method 2)";
                }
            }

            if (!$isSelected) {
                $rejectionCount++;
            }

            $candidates[] = [
                'stock_id' => $stock ? $stock->id : null,
                'sector_id' => $sector ? $sector->id : null,
                'symbol' => $symbol,
                'company_name' => $stock ? $stock->company_name : $symbol,
                'ranking' => $rank,
                'price_change_percentage' => $changePerc,
                'oi_change_percentage' => null,
                'eligibility_status' => $eligibility,
                'rejection_reason' => $rejectionReason,
                'selected' => $isSelected,
                'metadata' => [
                    'last_price' => $item['last_price'],
                ],
            ];

            // If we have selected up to the maximum count and inspected enough candidates for the report
            if ($selectedCount >= $this->finalSelectedCount && count($candidates) >= 15) {
                break;
            }
        }

        $explanation = sprintf(
            'Method 2 evaluated %d F&O stocks for %s momentum. Selected %d stock(s) with price change <= %.2f%%.',
            count($candidates),
            $marketDirection,
            $selectedCount,
            $this->maxPriceMovement
        );

        return [
            'status' => 'COMPLETED',
            'explanation' => $explanation,
            'candidates' => $candidates,
            'selected_count' => $selectedCount,
            'candidate_count' => count($candidates),
            'rejection_count' => $rejectionCount,
        ];
    }
}
