<?php

namespace App\Services\MarketData;

use App\Models\ScanSetting;

class MarketBreadthCalculator
{
    protected float $unchangedTolerance;
    protected bool $excludeUnchanged;
    protected float $minCoveragePercentage;

    public function __construct(
        ?float $unchangedTolerance = null,
        ?bool $excludeUnchanged = null,
        ?float $minCoveragePercentage = null
    ) {
        $this->unchangedTolerance = $unchangedTolerance ?? (float) ScanSetting::get('unchanged_tolerance_percentage', 0.0);
        $this->excludeUnchanged = $excludeUnchanged ?? (bool) ScanSetting::get('exclude_unchanged', true);
        $this->minCoveragePercentage = $minCoveragePercentage ?? (float) ScanSetting::get('min_data_coverage_percentage', 100.0);
    }

    /**
     * Calculate breadth metrics for a universe of stocks and their retrieved quotes.
     *
     * @param array $universeSymbols List of canonical symbols expected in universe
     * @param array $quotes Keyed by symbol => quote data array
     * @return array
     */
    public function calculate(array $universeSymbols, array $quotes): array
    {
        $totalConstituents = count($universeSymbols);
        $validRecords = 0;
        $advances = 0;
        $declines = 0;
        $unchanged = 0;

        $missingSymbols = [];
        $snapshots = [];

        foreach ($universeSymbols as $symbol) {
            $quote = $quotes[$symbol] ?? null;

            // Check validity of quote and day_change_perc
            if (!$quote || !isset($quote['data']) || !is_array($quote['data']) || !isset($quote['data']['day_change_perc']) || $quote['data']['day_change_perc'] === null) {
                $missingSymbols[] = [
                    'symbol' => $symbol,
                    'reason' => (!$quote || !isset($quote['data'])) ? 'NO_RESPONSE' : 'MISSING_DAY_CHANGE_PERC',
                ];
                $snapshots[] = [
                    'symbol' => $symbol,
                    'last_price' => null,
                    'day_change' => null,
                    'change_percentage' => null,
                    'direction' => 'INVALID',
                ];
                continue;
            }

            $validRecords++;
            $data = $quote['data'];
            $changePerc = (float) $data['day_change_perc'];
            $lastPrice = isset($data['last_price']) ? (float) $data['last_price'] : null;
            $dayChange = isset($data['day_change']) ? (float) $data['day_change'] : null;

            // Exact classification based on tolerance
            if ($changePerc > $this->unchangedTolerance) {
                $direction = 'ADVANCE';
                $advances++;
            } elseif ($changePerc < -$this->unchangedTolerance) {
                $direction = 'DECLINE';
                $declines++;
            } else {
                $direction = 'UNCHANGED';
                $unchanged++;
            }

            $snapshots[] = [
                'symbol' => $symbol,
                'last_price' => $lastPrice,
                'day_change' => $dayChange,
                'change_percentage' => $changePerc,
                'direction' => $direction,
            ];
        }

        // Coverage calculation
        $coveragePercentage = $totalConstituents > 0
            ? ($validRecords / $totalConstituents) * 100.0
            : 0.0;

        $coveragePassed = ($coveragePercentage >= $this->minCoveragePercentage);

        // Directional total (denominator)
        // Part 8: UNCHANGED STOCKS MUST BE EXCLUDED FROM THE RATIO DENOMINATOR
        $directionalTotal = $advances + $declines;

        if ($directionalTotal > 0) {
            // Never round before calculating
            $advancePercentage = ($advances / $directionalTotal) * 100.0;
            $declinePercentage = ($declines / $directionalTotal) * 100.0;
        } else {
            $advancePercentage = 0.0;
            $declinePercentage = 0.0;
        }

        return [
            'total_constituents' => $totalConstituents,
            'valid_records' => $validRecords,
            'advances' => $advances,
            'declines' => $declines,
            'unchanged' => $unchanged,
            'directional_total' => $directionalTotal,
            'advance_percentage' => $advancePercentage,
            'decline_percentage' => $declinePercentage,
            'coverage_percentage' => $coveragePercentage,
            'coverage_passed' => $coveragePassed,
            'missing_symbols' => $missingSymbols,
            'snapshots' => $snapshots,
        ];
    }
}
