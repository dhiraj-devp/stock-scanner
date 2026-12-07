<?php

namespace App\Services\StockScanner;

use App\Models\MarketInstrument;
use App\Models\ScanSetting;
use App\Models\Sector;
use App\Models\Stock;
use App\Services\MarketData\GrowwMarketDataProvider;
use Carbon\Carbon;

class Method1OiSpurts
{
    protected int $initialCandidatesCount;
    protected int $finalSelectedCount;
    protected float $maxPriceMovement;
    protected bool $replaceRejected;

    public function __construct(
        ?int $initialCandidatesCount = null,
        ?int $finalSelectedCount = null,
        ?float $maxPriceMovement = null,
        ?bool $replaceRejected = null
    ) {
        $this->initialCandidatesCount = $initialCandidatesCount ?? (int) ScanSetting::get('method_1_initial_candidates', 5);
        $this->finalSelectedCount = $finalSelectedCount ?? (int) ScanSetting::get('method_1_final_selected', $this->initialCandidatesCount);
        $this->maxPriceMovement = $maxPriceMovement ?? (float) ScanSetting::get('method_1_max_price_movement', 5.0);
        $this->replaceRejected = $replaceRejected ?? (bool) ScanSetting::get('method_1_replace_rejected', false);
    }

    /**
     * Execute Method 1: OI Spurts.
     *
     * @param string $marketDirection 'BULLISH' or 'BEARISH'
     * @param array $cashQuotes Keyed by underlying symbol => quote details
     * @param array|null $preloadedContractOi Optional contract OI data array for testing / batch retrieval
     * @return array
     */
    public function execute(
        string $marketDirection,
        array $cashQuotes,
        ?array $preloadedContractOi = null,
        ?GrowwMarketDataProvider $provider = null
    ): array {
        if (!in_array($marketDirection, ['BULLISH', 'BEARISH'])) {
            return [
                'status' => 'BLOCKED',
                'explanation' => 'Market direction is not directional (must be BULLISH or BEARISH). Method 1 blocked.',
                'candidates' => [],
                'selected_count' => 0,
                'candidate_count' => 0,
                'rejection_count' => 0,
            ];
        }

        // Universe: Only the configured 13 sector groups
        $sectorStocks = $this->resolveEligibleSectorSymbols();

        if (empty($sectorStocks)) {
            return [
                'status' => 'EMPTY',
                'explanation' => 'No active sector stocks found in the 13 configured groups.',
                'candidates' => [],
                'selected_count' => 0,
                'candidate_count' => 0,
                'rejection_count' => 0,
            ];
        }

        // Aggregate OI by underlying stock
        $aggregatedOiByStock = [];

        if ($preloadedContractOi !== null) {
            // Use preloaded contract OI array
            // Format: [ ['underlying_symbol' => '...', 'oi_day_change' => ..., 'previous_open_interest' => ..., 'open_interest' => ..., 'is_expired' => false], ... ]
            $today = Carbon::today('Asia/Kolkata')->toDateString();
            $seenContracts = [];
            foreach ($preloadedContractOi as $contract) {
                $underlying = strtoupper(trim((string) ($contract['underlying_symbol'] ?? '')));
                if (!in_array($underlying, $sectorStocks, true)) {
                    continue;
                }
                if (!empty($contract['is_expired'])) {
                    continue;
                }
                if (!empty($contract['expiry_date']) && $contract['expiry_date'] < $today) {
                    continue;
                }

                $tradingSymbol = strtoupper(trim((string) ($contract['trading_symbol'] ?? '')));
                if ($tradingSymbol !== '') {
                    if (isset($seenContracts[$tradingSymbol])) {
                        continue;
                    }
                    $seenContracts[$tradingSymbol] = true;
                }

                $prevOi = (float) ($contract['previous_open_interest'] ?? 0.0);
                $oiChange = $this->extractOiChange($contract, $prevOi);

                if (!isset($aggregatedOiByStock[$underlying])) {
                    $aggregatedOiByStock[$underlying] = [
                        'sum_oi_change' => 0.0,
                        'sum_prev_oi' => 0.0,
                        'contracts_count' => 0,
                    ];
                }

                $aggregatedOiByStock[$underlying]['sum_oi_change'] += $oiChange;
                $aggregatedOiByStock[$underlying]['sum_prev_oi'] += $prevOi;
                $aggregatedOiByStock[$underlying]['contracts_count']++;
            }
        } else {
            // First check if CASH quotes already provide underlying OI data
            if ($this->hasCashOi($cashQuotes, $sectorStocks)) {
                foreach ($sectorStocks as $stockSymbol) {
                    if (!isset($cashQuotes[$stockSymbol]['data'])) {
                        continue;
                    }
                    $qData = $cashQuotes[$stockSymbol]['data'];
                    $prevOi = (float) ($qData['previous_open_interest'] ?? 0.0);
                    $oiChange = $this->extractOiChange($qData, $prevOi);
                    if ($prevOi > 0 || $oiChange != 0.0) {
                        $aggregatedOiByStock[$stockSymbol] = [
                            'sum_oi_change' => $oiChange,
                            'sum_prev_oi' => $prevOi,
                            'contracts_count' => 1,
                        ];
                    }
                }
            } else {
                $contracts = $this->resolveEligibleContracts($sectorStocks);

                if (empty($contracts)) {
                    return [
                        'status' => 'DATA_INCOMPLETE',
                        'explanation' => 'No active derivative instruments found for the 13 sector stocks. Sync Groww instrument master.',
                        'candidates' => [],
                        'selected_count' => 0,
                        'candidate_count' => 0,
                        'rejection_count' => 0,
                    ];
                }

                // In live execution, contract-level OI fields are fetched via Groww quotes
                if ($provider !== null) {
                    foreach ($contracts as $contract) {
                        $sym = $contract['trading_symbol'];
                        $quoteRes = $provider->getQuote($sym, 'FNO', 'NSE');
                        if ($quoteRes['success'] && isset($quoteRes['data'])) {
                            $qData = $quoteRes['data'];
                            $underlying = $contract['underlying_symbol'];
                            $prevOi = (float) ($qData['previous_open_interest'] ?? 0.0);
                            $oiChange = $this->extractOiChange($qData, $prevOi);

                            if (!isset($aggregatedOiByStock[$underlying])) {
                                $aggregatedOiByStock[$underlying] = [
                                    'sum_oi_change' => 0.0,
                                    'sum_prev_oi' => 0.0,
                                    'contracts_count' => 0,
                                ];
                            }
                            $aggregatedOiByStock[$underlying]['sum_oi_change'] += $oiChange;
                            $aggregatedOiByStock[$underlying]['sum_prev_oi'] += $prevOi;
                            $aggregatedOiByStock[$underlying]['contracts_count']++;
                        }
                    }
                }
            }
        }

        // Calculate Aggregated OI Change % for each stock:
        // SUM(oi_day_change) / SUM(previous_open_interest) * 100
        $rankedList = [];
        foreach ($aggregatedOiByStock as $symbol => $data) {
            $sumPrevOi = $data['sum_prev_oi'];
            $sumOiChange = $data['sum_oi_change'];

            if ($sumPrevOi > 0) {
                $oiChangePerc = ($sumOiChange / $sumPrevOi) * 100.0;
            } else {
                $oiChangePerc = 0.0;
            }

            $rankedList[] = [
                'symbol' => $symbol,
                'oi_change_percentage' => $oiChangePerc,
                'sum_oi_change' => $sumOiChange,
                'sum_prev_oi' => $sumPrevOi,
                'contracts_count' => $data['contracts_count'],
            ];
        }

        if (empty($rankedList)) {
            return [
                'status' => 'DATA_INCOMPLETE',
                'explanation' => 'No valid derivative OI contracts could be aggregated for 13 sector stocks.',
                'candidates' => [],
                'selected_count' => 0,
                'candidate_count' => 0,
                'rejection_count' => 0,
            ];
        }

        // 1. Sort distinct stocks by aggregated OI change percentage, highest first (deterministic tie-break by symbol)
        usort($rankedList, fn ($a, $b) => ($b['oi_change_percentage'] <=> $a['oi_change_percentage']) ?: strcmp($a['symbol'], $b['symbol']));

        // 2. Select initial top 5 BEFORE applying price-direction filters (never replace rejected Top 5 with Rank 6+)
        $initialTop = array_slice($rankedList, 0, $this->initialCandidatesCount);

        $topSymbols = array_column($initialTop, 'symbol');
        $stocksBySymbol = Stock::with('sectors')
            ->whereIn('symbol', $topSymbols)
            ->get()
            ->keyBy(fn ($s) => strtoupper(trim((string) $s->symbol)));

        $candidates = [];
        $selectedCount = 0;
        $rejectionCount = 0;

        foreach ($initialTop as $idx => $item) {
            $rank = $idx + 1;
            $symbol = $item['symbol'];
            $oiChangePerc = $item['oi_change_percentage'];

            $cashQuote = $cashQuotes[$symbol] ?? null;
            $priceChangePerc = null;
            if ($cashQuote && isset($cashQuote['data']['day_change_perc']) && is_numeric($cashQuote['data']['day_change_perc'])) {
                $priceChangePerc = (float) $cashQuote['data']['day_change_perc'];
            }

            $stock = $stocksBySymbol->get($symbol);
            $sector = $stock ? $stock->sectors->firstWhere('is_enabled', true) ?? $stock->sectors->first() : null;

            $eligibility = 'ELIGIBLE';
            $rejectionReason = null;
            $isSelected = false;

            // 3. Apply price movement filter
            if ($priceChangePerc === null) {
                $eligibility = 'REJECTED';
                $rejectionReason = 'Underlying CASH equity price quote missing';
            } elseif (abs($priceChangePerc) > $this->maxPriceMovement) {
                // 4. Reject stocks whose absolute daily price movement > configured threshold (default 5%)
                $eligibility = 'REJECTED';
                $rejectionReason = sprintf('Absolute price movement (%.2f%%) exceeds %.2f%% maximum threshold', abs($priceChangePerc), $this->maxPriceMovement);
            } elseif ($marketDirection === 'BULLISH' && $priceChangePerc <= 0.0) {
                // 6. Bullish market: eligible stocks must have strictly positive price movement (> 0)
                $eligibility = 'REJECTED';
                $rejectionReason = sprintf('Price movement (%.2f%%) is non-positive in BULLISH market', $priceChangePerc);
            } elseif ($marketDirection === 'BEARISH' && $priceChangePerc >= 0.0) {
                // 7. Bearish market: eligible stocks must have strictly negative price movement (< 0)
                $eligibility = 'REJECTED';
                $rejectionReason = sprintf('Price movement (%.2f%%) is non-negative in BEARISH market', $priceChangePerc);
            }

            // 8. Select all eligible stocks in original OI ranking order (up to finalSelectedCount)
            if ($eligibility === 'ELIGIBLE') {
                if ($selectedCount < $this->finalSelectedCount) {
                    $isSelected = true;
                    $selectedCount++;
                } else {
                    $eligibility = 'REJECTED';
                    $rejectionReason = "Capacity reached (maximum {$this->finalSelectedCount} selections for Method 1)";
                    $rejectionCount++;
                }
            } else {
                $rejectionCount++;
            }

            $candidates[] = [
                'stock_id' => $stock ? $stock->id : null,
                'sector_id' => $sector ? $sector->id : null,
                'symbol' => $symbol,
                'company_name' => $stock ? $stock->company_name : $symbol,
                'ranking' => $rank,
                'oi_change_percentage' => $oiChangePerc,
                'price_change_percentage' => $priceChangePerc,
                'eligibility_status' => $eligibility,
                'rejection_reason' => $rejectionReason,
                'selected' => $isSelected,
                'metadata' => [
                    'sum_oi_change' => $item['sum_oi_change'],
                    'sum_prev_oi' => $item['sum_prev_oi'],
                    'contracts_count' => $item['contracts_count'],
                ],
            ];
        }

        $explanation = sprintf(
            'Method 1 evaluated top %d OI spurts candidates in %s market. %d stock(s) selected, %d rejected.',
            count($initialTop),
            $marketDirection,
            $selectedCount,
            $rejectionCount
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

    /**
     * Resolve unique uppercase symbols belonging to enabled configured sectors.
     */
    public function resolveEligibleSectorSymbols(): array
    {
        return Stock::whereHas('sectors', function ($q) {
            $q->where('is_enabled', true);
        })
            ->pluck('symbol')
            ->map(fn ($s) => strtoupper(trim((string) $s)))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Check whether cached CASH quotes already contain underlying OI fields.
     */
    public function hasCashOi(array $cashQuotes, array $sectorStocks): bool
    {
        foreach ($sectorStocks as $stockSymbol) {
            if (
                isset($cashQuotes[$stockSymbol]['data']['previous_open_interest'])
                && (float) $cashQuotes[$stockSymbol]['data']['previous_open_interest'] > 0
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve nearest active non-expired F&O stock future contract per eligible sector stock.
     * Supports Groww 'FUT' instrument_type as well as legacy 'FUTSTK' tags.
     */
    public function resolveEligibleContracts(?array $sectorStocks = null): array
    {
        $sectorStocks = $sectorStocks ?? $this->resolveEligibleSectorSymbols();
        if (empty($sectorStocks)) {
            return [];
        }

        $today = Carbon::today('Asia/Kolkata')->toDateString();

        $contracts = MarketInstrument::where('exchange', 'NSE')
            ->where('segment', 'FNO')
            ->whereIn('instrument_type', ['FUT', 'FUTSTK'])
            ->whereIn('underlying_symbol', $sectorStocks)
            ->where(function ($q) use ($today) {
                $q->whereNull('expiry_date')->orWhere('expiry_date', '>=', $today);
            })
            ->where('is_active', true)
            ->orderBy('expiry_date', 'asc')
            ->get()
            ->unique(fn ($c) => strtoupper(trim((string) $c->underlying_symbol)));

        if ($contracts->isEmpty()) {
            $contracts = MarketInstrument::where('exchange', 'NSE')
                ->where('segment', 'FNO')
                ->whereIn('underlying_symbol', $sectorStocks)
                ->where(function ($q) use ($today) {
                    $q->whereNull('expiry_date')->orWhere('expiry_date', '>=', $today);
                })
                ->where('is_active', true)
                ->orderBy('expiry_date', 'asc')
                ->get()
                ->unique(fn ($c) => strtoupper(trim((string) $c->underlying_symbol)));
        }

        return $contracts->map(function ($c) {
            return [
                'trading_symbol' => trim((string) $c->trading_symbol),
                'underlying_symbol' => strtoupper(trim((string) $c->underlying_symbol)),
                'expiry_date' => $c->expiry_date ? $c->expiry_date->toDateString() : null,
            ];
        })->values()->all();
    }

    /**
     * Compute OI change in consistent units (lots).
     * Groww's raw oi_day_change is scaled by (lot_size / 100) while open_interest and previous_open_interest are in lots,
     * so (open_interest - previous_open_interest) is always used when both are present, falling back to oi_day_change only when open_interest is absent.
     */
    public function extractOiChange(array $data, float $prevOi): float
    {
        if (
            isset($data['open_interest'], $data['previous_open_interest'])
            && is_numeric($data['open_interest'])
            && is_numeric($data['previous_open_interest'])
        ) {
            return (float) $data['open_interest'] - (float) $data['previous_open_interest'];
        }

        if (isset($data['oi_day_change']) && is_numeric($data['oi_day_change'])) {
            return (float) $data['oi_day_change'];
        }

        return 0.0;
    }
}
