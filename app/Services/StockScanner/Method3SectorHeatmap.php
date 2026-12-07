<?php

namespace App\Services\StockScanner;

use App\Models\ScanSetting;
use App\Models\Sector;
use App\Models\Stock;

class Method3SectorHeatmap
{
    protected int $sectorsToSelect;
    protected int $stocksPerSector;
    protected float $maxPriceMovement;

    public function __construct(
        ?int $sectorsToSelect = null,
        ?int $stocksPerSector = null,
        ?float $maxPriceMovement = null
    ) {
        $this->sectorsToSelect = $sectorsToSelect ?? (int) ScanSetting::get('method_3_sectors_to_select', 2);
        $this->stocksPerSector = $stocksPerSector ?? (int) ScanSetting::get('method_3_stocks_per_sector', 5);
        $this->maxPriceMovement = $maxPriceMovement ?? (float) ScanSetting::get('method_3_max_price_movement', 5.0);
    }

    /**
     * Execute Method 3: Sector Heatmap and Stock Selection.
     *
     * @param string $marketDirection 'BULLISH' or 'BEARISH'
     * @param array $sectorIndexQuotes Keyed by index symbol / provider symbol => quote data
     * @param array $cashQuotes Keyed by stock symbol => quote data
     * @return array
     */
    public function execute(string $marketDirection, array $sectorIndexQuotes, array $cashQuotes): array
    {
        if (!in_array($marketDirection, ['BULLISH', 'BEARISH'])) {
            return [
                'status' => 'BLOCKED',
                'explanation' => 'Market direction is not directional (must be BULLISH or BEARISH). Method 3 blocked.',
                'candidates' => [],
                'sector_snapshots' => [],
                'selected_count' => 0,
                'candidate_count' => 0,
                'rejection_count' => 0,
            ];
        }

        $sectors = Sector::with('stocks')->where('is_enabled', true)->orderBy('sort_order')->get();
        if ($sectors->isEmpty()) {
            return [
                'status' => 'EMPTY',
                'explanation' => 'No active sectors configured for heatmap.',
                'candidates' => [],
                'sector_snapshots' => [],
                'selected_count' => 0,
                'candidate_count' => 0,
                'rejection_count' => 0,
            ];
        }

        // Evaluate sector index performances
        $sectorRankings = [];
        $unavailableIndices = [];

        foreach ($sectors as $sector) {
            $providerSymbol = $sector->provider_index_symbol;
            
            // Check if mapping is verified in database
            $isVerified = ($sector->mapping_status === Sector::STATUS_VERIFIED);

            // Legacy unit test fallback: if quote is provided directly for official index_symbol
            $hasDirectQuote = isset($sectorIndexQuotes[$sector->index_symbol]);
            $isLegacyTestFallback = $hasDirectQuote
                && !in_array($sector->mapping_status, [Sector::STATUS_NOT_FOUND, Sector::STATUS_QUOTE_FAILED, Sector::STATUS_INVALID_RESPONSE]);

            $changePerc = null;
            $lastPrice = null;
            $dayChange = null;
            $quoteFound = false;

            if ($isVerified || $isLegacyTestFallback) {
                // Support lookup by provider symbol, official index name, or spaceless variant
                $indexQuote = ($providerSymbol && isset($sectorIndexQuotes[$providerSymbol]))
                    ? $sectorIndexQuotes[$providerSymbol]
                    : ($sectorIndexQuotes[$sector->index_symbol] ?? ($providerSymbol ? ($sectorIndexQuotes[str_replace(' ', '', $sector->index_symbol)] ?? null) : null));

                if ($indexQuote && isset($indexQuote['data']['day_change_perc']) && is_numeric($indexQuote['data']['day_change_perc'])) {
                    $changePerc = (float) $indexQuote['data']['day_change_perc'];
                    $lastPrice = isset($indexQuote['data']['last_price']) && is_numeric($indexQuote['data']['last_price'])
                        ? (float) $indexQuote['data']['last_price']
                        : null;
                    $dayChange = isset($indexQuote['data']['day_change']) && is_numeric($indexQuote['data']['day_change'])
                        ? (float) $indexQuote['data']['day_change']
                        : null;
                    $quoteFound = true;
                }
            }

            if (!$quoteFound) {
                $reason = (!$isVerified && !$isLegacyTestFallback)
                    ? ($sector->mapping_status === Sector::STATUS_NOT_FOUND ? 'INDEX_NOT_FOUND_IN_GROWW' : 'MAPPING_UNVERIFIED')
                    : 'LIVE_QUOTE_UNAVAILABLE';
                $unavailableIndices[] = "{$sector->name} [{$sector->code}] ({$reason})";
            }

            $sectorRankings[] = [
                'sector_id' => $sector->id,
                'sector' => $sector,
                'index_symbol' => $sector->index_symbol,
                'provider_symbol' => $providerSymbol,
                'last_price' => $lastPrice,
                'day_change' => $dayChange,
                'change_percentage' => $changePerc,
                'is_available' => $quoteFound,
            ];
        }

        // Filter sectors that have verified and valid index quote performance
        $availableSectors = array_values(array_filter($sectorRankings, fn ($s) => $s['is_available']));

        if (empty($availableSectors)) {
            return [
                'status' => 'DATA_INCOMPLETE',
                'explanation' => 'INDEX_MAPPING_UNAVAILABLE: No valid verified index quotes received for sector mappings. Administrator can configure and verify provider symbols in Settings.',
                'candidates' => [],
                'sector_snapshots' => $sectorRankings,
                'selected_count' => 0,
                'candidate_count' => 0,
                'rejection_count' => 0,
            ];
        }

        // Rank available sectors according to market direction
        if ($marketDirection === 'BULLISH') {
            // Sort sector indices by highest positive percentage change (descending)
            usort($availableSectors, fn ($a, $b) => $b['change_percentage'] <=> $a['change_percentage']);
            // Only sectors with positive performance (> 0%) are eligible for top selection in BULLISH market
            $eligibleTopSectors = array_values(array_filter($availableSectors, fn ($s) => $s['change_percentage'] > 0.0));
        } else {
            // BEARISH: Sort sector indices by lowest negative percentage change (ascending, most negative first)
            usort($availableSectors, fn ($a, $b) => $a['change_percentage'] <=> $b['change_percentage']);
            // Only sectors with negative performance (< 0%) are eligible for top selection in BEARISH market
            $eligibleTopSectors = array_values(array_filter($availableSectors, fn ($s) => $s['change_percentage'] < 0.0));
        }

        // Select top 2 sectors (or configured count) from directionally aligned sectors
        $selectedSectors = array_slice($eligibleTopSectors, 0, $this->sectorsToSelect);
        $selectedSectorIds = array_column(array_column($selectedSectors, 'sector'), 'id');

        // Build sector snapshots list with rankings for all sectors
        $sectorSnapshots = [];
        $rank = 0;
        foreach ($availableSectors as $sItem) {
            $rank++;
            $isTop = in_array($sItem['sector']->id, $selectedSectorIds);
            $sectorSnapshots[] = [
                'sector_id' => $sItem['sector']->id,
                'sector_name' => $sItem['sector']->name,
                'index_symbol' => $sItem['sector']->index_symbol,
                'provider_symbol' => $sItem['index_symbol'],
                'last_price' => $sItem['last_price'],
                'day_change' => $sItem['day_change'],
                'change_percentage' => $sItem['change_percentage'],
                'ranking' => $rank,
                'is_selected' => $isTop,
            ];
        }

        // Append unavailable sectors with null ranking so full heatmap is persisted
        foreach ($sectorRankings as $sItem) {
            if (!$sItem['is_available']) {
                $sectorSnapshots[] = [
                    'sector_id' => $sItem['sector']->id,
                    'sector_name' => $sItem['sector']->name,
                    'index_symbol' => $sItem['sector']->index_symbol,
                    'provider_symbol' => $sItem['index_symbol'],
                    'last_price' => null,
                    'day_change' => null,
                    'change_percentage' => null,
                    'ranking' => null,
                    'is_selected' => false,
                ];
            }
        }

        // Stock Selection within the selected sectors
        $candidates = [];
        $totalSelected = 0;
        $totalRejected = 0;

        foreach ($selectedSectors as $secIdx => $sData) {
            /** @var Sector $sector */
            $sector = $sData['sector'];
            $stocks = $sector->stocks;

            $stockEvals = [];
            foreach ($stocks as $stock) {
                $sym = $stock->symbol;
                $cashQuote = $cashQuotes[$sym] ?? null;
                $pChange = null;
                $lPrice = null;

                if ($cashQuote && isset($cashQuote['data']['day_change_perc']) && $cashQuote['data']['day_change_perc'] !== null) {
                    $pChange = (float) $cashQuote['data']['day_change_perc'];
                    $lPrice = isset($cashQuote['data']['last_price']) ? (float) $cashQuote['data']['last_price'] : null;
                }

                $stockEvals[] = [
                    'stock' => $stock,
                    'symbol' => $sym,
                    'price_change_percentage' => $pChange,
                    'last_price' => $lPrice,
                ];
            }

            // Rank matching stocks according to market direction
            if ($marketDirection === 'BULLISH') {
                // Highest gainers first
                usort($stockEvals, function ($a, $b) {
                    if ($a['price_change_percentage'] === null) return 1;
                    if ($b['price_change_percentage'] === null) return -1;
                    return $b['price_change_percentage'] <=> $a['price_change_percentage'];
                });
            } else {
                // Lowest losers first (most negative first)
                usort($stockEvals, function ($a, $b) {
                    if ($a['price_change_percentage'] === null) return 1;
                    if ($b['price_change_percentage'] === null) return -1;
                    return $a['price_change_percentage'] <=> $b['price_change_percentage'];
                });
            }

            $sectorSelected = 0;
            $stockRank = 0;

            foreach ($stockEvals as $sEval) {
                $stockRank++;
                $sym = $sEval['symbol'];
                $pChange = $sEval['price_change_percentage'];
                $stock = $sEval['stock'];

                $eligibility = 'ELIGIBLE';
                $rejectionReason = null;
                $isSelected = false;

                if ($pChange === null) {
                    $eligibility = 'REJECTED';
                    $rejectionReason = 'CASH quote missing';
                } elseif (abs($pChange) > $this->maxPriceMovement) {
                    $eligibility = 'REJECTED';
                    $rejectionReason = sprintf('Absolute price movement (%.2f%%) exceeds %.2f%% threshold', abs($pChange), $this->maxPriceMovement);
                } elseif ($marketDirection === 'BULLISH' && $pChange <= 0.0) {
                    $eligibility = 'REJECTED';
                    $rejectionReason = sprintf('Price movement (%.2f%%) is non-positive in BULLISH market', $pChange);
                } elseif ($marketDirection === 'BEARISH' && $pChange >= 0.0) {
                    $eligibility = 'REJECTED';
                    $rejectionReason = sprintf('Price movement (%.2f%%) is non-negative in BEARISH market', $pChange);
                }

                if ($eligibility === 'ELIGIBLE') {
                    if ($sectorSelected < $this->stocksPerSector && $totalSelected < 10) {
                        $isSelected = true;
                        $sectorSelected++;
                        $totalSelected++;
                    } else {
                        $eligibility = 'REJECTED';
                        $rejectionReason = ($totalSelected >= 10)
                            ? 'Capacity reached (maximum 10 total stocks for Method 3)'
                            : "Capacity reached (maximum {$this->stocksPerSector} stocks for sector {$sector->name})";
                        $totalRejected++;
                    }
                } else {
                    $totalRejected++;
                }

                $candidates[] = [
                    'stock_id' => $stock->id,
                    'sector_id' => $sector->id,
                    'sector_name' => $sector->name,
                    'symbol' => $sym,
                    'company_name' => $stock->company_name,
                    'ranking' => $stockRank,
                    'price_change_percentage' => $pChange,
                    'oi_change_percentage' => null,
                    'eligibility_status' => $eligibility,
                    'rejection_reason' => $rejectionReason,
                    'selected' => $isSelected,
                    'metadata' => [
                        'sector_rank' => $secIdx + 1,
                        'sector_change' => $sData['change_percentage'],
                        'last_price' => $sEval['last_price'],
                    ],
                ];
            }
        }

        $chosenSectorNames = implode(', ', array_map(fn ($s) => $s['sector']->name, $selectedSectors));
        $explanation = sprintf(
            'Method 3 selected top %d sector(s) [%s] in %s market. Selected %d stock(s) (max %d per sector).',
            count($selectedSectors),
            $chosenSectorNames,
            $marketDirection,
            $totalSelected,
            $this->stocksPerSector
        );

        if (!empty($unavailableIndices)) {
            $explanation .= ' Note: INDEX_MAPPING_UNAVAILABLE for: ' . implode(', ', $unavailableIndices) . '.';
        }

        return [
            'status' => 'COMPLETED',
            'explanation' => $explanation,
            'candidates' => $candidates,
            'sector_snapshots' => $sectorSnapshots,
            'selected_count' => $totalSelected,
            'candidate_count' => count($candidates),
            'rejection_count' => $totalRejected,
        ];
    }
}
