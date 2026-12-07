<?php

namespace App\Services\StockScanner;

use App\Models\Stock;

class CommonStockCalculator
{
    /**
     * Calculate common stocks across Method 1, Method 2, and Method 3 results.
     *
     * @param array $method1Candidates Selected candidates from Method 1
     * @param array $method2Candidates Selected candidates from Method 2
     * @param array $method3Candidates Selected candidates from Method 3
     * @return array
     */
    public function calculate(array $method1Candidates, array $method2Candidates, array $method3Candidates): array
    {
        // Extract distinct selected symbols from each method
        $m1Selected = $this->extractDistinctSelectedSymbols($method1Candidates);
        $m2Selected = $this->extractDistinctSelectedSymbols($method2Candidates);
        $m3Selected = $this->extractDistinctSelectedSymbols($method3Candidates);

        // Union of all selected symbols
        $allSymbols = array_unique(array_merge(
            array_keys($m1Selected),
            array_keys($m2Selected),
            array_keys($m3Selected)
        ));

        $anyTwo = [];
        $allThree = [];

        foreach ($allSymbols as $symbol) {
            $hasM1 = isset($m1Selected[$symbol]);
            $hasM2 = isset($m2Selected[$symbol]);
            $hasM3 = isset($m3Selected[$symbol]);

            $supportingCount = ($hasM1 ? 1 : 0) + ($hasM2 ? 1 : 0) + ($hasM3 ? 1 : 0);

            // Retrieve stock info and sectors
            $stock = Stock::with('sectors')->where('symbol', $symbol)->first();
            $companyName = $stock ? $stock->company_name : $symbol;
            $sectorNames = $stock ? $stock->sectors->pluck('name')->implode(', ') : '-';

            // Gather candidate price / oi changes from whichever method selected it
            $sampleCand = $m1Selected[$symbol] ?? ($m2Selected[$symbol] ?? $m3Selected[$symbol]);

            $entry = [
                'symbol' => $symbol,
                'company_name' => $companyName,
                'method_1_selected' => $hasM1,
                'method_2_selected' => $hasM2,
                'method_3_selected' => $hasM3,
                'supporting_methods_count' => $supportingCount,
                'sector_membership' => $sectorNames,
                'price_change_percentage' => $sampleCand['price_change_percentage'] ?? null,
                'oi_change_percentage' => $sampleCand['oi_change_percentage'] ?? null,
            ];

            if ($supportingCount >= 2) {
                $anyTwo[] = $entry;
            }

            if ($supportingCount >= 3) {
                $allThree[] = $entry;
            }
        }

        // Sort by supporting count descending, then symbol ascending
        usort($anyTwo, function ($a, $b) {
            if ($b['supporting_methods_count'] !== $a['supporting_methods_count']) {
                return $b['supporting_methods_count'] <=> $a['supporting_methods_count'];
            }
            return strcmp($a['symbol'], $b['symbol']);
        });

        usort($allThree, fn ($a, $b) => strcmp($a['symbol'], $b['symbol']));

        return [
            'any_two_methods' => $anyTwo,
            'all_three_methods' => $allThree,
            'any_two_count' => count($anyTwo),
            'all_three_count' => count($allThree),
        ];
    }

    protected function extractDistinctSelectedSymbols(array $candidates): array
    {
        $selected = [];
        foreach ($candidates as $cand) {
            if (!empty($cand['selected'])) {
                $sym = $cand['symbol'] ?? ($cand['stock']['symbol'] ?? null);
                if (!$sym && !empty($cand['stock_id'])) {
                    $st = Stock::find($cand['stock_id']);
                    $sym = $st ? $st->symbol : null;
                }
                if (!$sym) {
                    continue;
                }
                // Deduplicate within the same method
                if (!isset($selected[$sym])) {
                    $selected[$sym] = $cand;
                }
            }
        }
        return $selected;
    }
}
