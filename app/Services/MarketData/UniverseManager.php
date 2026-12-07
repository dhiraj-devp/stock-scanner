<?php

namespace App\Services\MarketData;

use App\Models\MarketInstrument;
use App\Models\MarketUniverse;
use App\Models\Stock;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Throwable;

class UniverseManager
{
    /**
     * Get active Nifty 50 constituents.
     */
    public function getNifty50Constituents(): Collection
    {
        return MarketUniverse::with('stock')
            ->where('universe_type', 'NIFTY50')
            ->where('is_active', true)
            ->get();
    }

    /**
     * Get active F&O equity underlying constituents.
     */
    public function getFnoConstituents(): Collection
    {
        return MarketUniverse::with('stock')
            ->where('universe_type', 'FNO')
            ->where('is_active', true)
            ->get();
    }

    /**
     * Synchronize the F&O equity universe from the Groww instrument master.
     * Rules:
     * - NSE exchange only
     * - FNO segment
     * - Identify underlying_symbol
     * - Require an actual matching NSE CASH equity instrument
     * - Exclude index derivatives (e.g. NIFTY, BANKNIFTY, FINNIFTY, MIDCPNIFTY, etc.)
     * - Deduplicate by underlying stock symbol
     * - Exclude expired contracts (expiry_date >= today)
     */
    public function syncFnoUniverseFromInstruments(): array
    {
        $today = Carbon::today('Asia/Kolkata')->toDateString();

        // 1. Get all distinct active NSE CASH equity trading symbols
        $cashEquities = MarketInstrument::where('exchange', 'NSE')
            ->where('segment', 'CASH')
            ->where('is_active', true)
            ->pluck('trading_symbol')
            ->map(fn ($s) => strtoupper(trim($s)))
            ->flip()
            ->all();

        // 2. Index derivative symbols to strictly exclude
        $knownIndexSymbols = [
            'NIFTY', 'BANKNIFTY', 'FINNIFTY', 'MIDCPNIFTY', 'NIFTYNXT50',
            'INDIAVIX', 'SENSEX', 'BANKEX', 'MIDCAP',
        ];

        // 3. Query distinct underlying symbols from active NSE FNO non-expired contracts
        $query = MarketInstrument::where('exchange', 'NSE')
            ->where('segment', 'FNO')
            ->where('is_active', true)
            ->whereNotNull('underlying_symbol')
            ->where(function ($q) use ($today) {
                $q->whereNull('expiry_date')->orWhere('expiry_date', '>=', $today);
            });

        $underlyings = $query->distinct()->pluck('underlying_symbol')->map(fn ($s) => strtoupper(trim($s)))->unique();

        $eligibleUnderlyings = [];
        $now = Carbon::now('Asia/Kolkata');

        foreach ($underlyings as $symbol) {
            // Exclude known index derivatives
            if (in_array($symbol, $knownIndexSymbols)) {
                continue;
            }

            // Must have a matching NSE CASH equity instrument
            // If cash instruments table has records, verify match; otherwise accept valid non-index symbol
            if (!empty($cashEquities) && !isset($cashEquities[$symbol])) {
                continue;
            }

            $eligibleUnderlyings[] = $symbol;

            $stock = Stock::firstOrCreate(
                ['symbol' => $symbol],
                ['company_name' => $symbol, 'is_active' => true]
            );

            MarketUniverse::updateOrCreate(
                [
                    'universe_type' => 'FNO',
                    'symbol' => $symbol,
                ],
                [
                    'stock_id' => $stock->id,
                    'effective_date' => $today,
                    'source' => 'GROWW_INSTRUMENTS',
                    'is_active' => true,
                    'metadata' => [
                        'last_synced_at' => $now->toIso8601String(),
                    ],
                ]
            );
        }

        // Deactivate FNO universe records no longer present in eligible list if any exist
        if (!empty($eligibleUnderlyings)) {
            MarketUniverse::where('universe_type', 'FNO')
                ->whereNotIn('symbol', $eligibleUnderlyings)
                ->update(['is_active' => false]);
        }

        return [
            'success' => true,
            'eligible_count' => count($eligibleUnderlyings),
            'underlyings' => $eligibleUnderlyings,
        ];
    }

    /**
     * Import official Nifty 50 constituent CSV file.
     */
    public function importNifty50Csv(string $filePath): array
    {
        if (!file_exists($filePath)) {
            return ['success' => false, 'message' => "File not found: {$filePath}"];
        }

        $handle = fopen($filePath, 'r');
        if (!$handle) {
            return ['success' => false, 'message' => "Unable to read file: {$filePath}"];
        }

        $headers = fgetcsv($handle);
        if (!$headers) {
            fclose($handle);
            return ['success' => false, 'message' => 'Empty CSV file.'];
        }

        $colMap = [];
        foreach ($headers as $i => $h) {
            $colMap[strtolower(trim($h))] = $i;
        }

        $symbolKey = null;
        foreach (['symbol', 'trading_symbol', 'ticker', 'company_symbol'] as $k) {
            if (isset($colMap[$k])) {
                $symbolKey = $colMap[$k];
                break;
            }
        }

        if ($symbolKey === null) {
            fclose($handle);
            return ['success' => false, 'message' => 'CSV missing Symbol column.'];
        }

        $companyKey = null;
        foreach (['company_name', 'company name', 'name', 'security_name'] as $k) {
            if (isset($colMap[$k])) {
                $companyKey = $colMap[$k];
                break;
            }
        }

        $imported = [];
        $today = Carbon::today('Asia/Kolkata')->toDateString();

        while (($row = fgetcsv($handle)) !== false) {
            $sym = strtoupper(trim($row[$symbolKey] ?? ''));
            if (empty($sym)) {
                continue;
            }
            $cName = $companyKey !== null && isset($row[$companyKey]) ? trim($row[$companyKey]) : $sym;

            $stock = Stock::updateOrCreate(
                ['symbol' => $sym],
                ['company_name' => $cName, 'is_active' => true]
            );

            MarketUniverse::updateOrCreate(
                [
                    'universe_type' => 'NIFTY50',
                    'symbol' => $sym,
                ],
                [
                    'stock_id' => $stock->id,
                    'effective_date' => $today,
                    'source' => 'NIFTY_INDICES_CSV',
                    'is_active' => true,
                ]
            );

            $imported[] = $sym;
        }

        fclose($handle);

        // Deactivate members not in the imported list
        if (count($imported) > 0) {
            MarketUniverse::where('universe_type', 'NIFTY50')
                ->whereNotIn('symbol', $imported)
                ->update(['is_active' => false]);
        }

        return [
            'success' => true,
            'message' => 'Imported ' . count($imported) . ' Nifty 50 constituents.',
            'count' => count($imported),
            'symbols' => $imported,
        ];
    }
}
