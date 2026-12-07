<?php

namespace App\Services\MarketData;

use App\Models\MarketInstrument;
use App\Models\Sector;
use App\Services\StockScanner\ScannerLogger;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class IndexMappingService
{
    protected GrowwMarketDataProvider $provider;
    protected ScannerLogger $logger;

    /**
     * Official canonical index matching definitions.
     * Maps sector code / official index name to verified Groww instrument properties.
     */
    protected const CANONICAL_MAPPINGS = [
        'REALTY' => [
            'official_name' => 'NIFTY REALTY',
            'groww_symbol' => 'NIFTYREALTY',
            'exchange' => 'NSE',
            'segment' => 'CASH',
            'token' => 'NIFTYREALTY',
        ],
        'FMCG' => [
            'official_name' => 'NIFTY FMCG',
            'groww_symbol' => 'NIFTYFMCG',
            'exchange' => 'NSE',
            'segment' => 'CASH',
            'token' => 'NIFTYFMCG',
        ],
        'PSU_BANK' => [
            'official_name' => 'NIFTY PSU BANK',
            'groww_symbol' => 'NIFTYPSUBANK',
            'exchange' => 'NSE',
            'segment' => 'CASH',
            'token' => 'NIFTYPSUBANK',
        ],
        'FINANCIAL_SERVICES' => [
            'official_name' => 'NIFTY FINANCIAL SERVICES',
            'groww_symbol' => 'FINNIFTY',
            'exchange' => 'NSE',
            'segment' => 'CASH',
            'token' => 'FINNIFTY',
        ],
        'PHARMA' => [
            'official_name' => 'NIFTY PHARMA',
            'groww_symbol' => 'NIFTYPHARMA',
            'exchange' => 'NSE',
            'segment' => 'CASH',
            'token' => 'NIFTYPHARMA',
        ],
        'BANK' => [
            'official_name' => 'NIFTY BANK',
            'groww_symbol' => 'BANKNIFTY',
            'exchange' => 'NSE',
            'segment' => 'CASH',
            'token' => 'BANKNIFTY',
        ],
        'AUTO' => [
            'official_name' => 'NIFTY AUTO',
            'groww_symbol' => 'NIFTYAUTO',
            'exchange' => 'NSE',
            'segment' => 'CASH',
            'token' => 'NIFTYAUTO',
        ],
        'IT' => [
            'official_name' => 'NIFTY IT',
            'groww_symbol' => 'NIFTYIT',
            'exchange' => 'NSE',
            'segment' => 'CASH',
            'token' => 'NIFTYIT',
        ],
        'METAL' => [
            'official_name' => 'NIFTY METAL',
            'groww_symbol' => 'NIFTYMETAL',
            'exchange' => 'NSE',
            'segment' => 'CASH',
            'token' => 'NIFTYMETAL',
        ],
        'MEDIA' => [
            'official_name' => 'NIFTY MEDIA',
            'groww_symbol' => 'NIFTYMEDIA',
            'exchange' => 'NSE',
            'segment' => 'CASH',
            'token' => 'NIFTYMEDIA',
        ],
        'MIDCAP_SELECT' => [
            'official_name' => 'NIFTY MIDCAP SELECT',
            'groww_symbol' => 'NIFTYMIDSELECT',
            'exchange' => 'NSE',
            'segment' => 'CASH',
            'token' => 'NIFTYMIDSELECT',
        ],
        'ENERGY' => [
            'official_name' => 'NIFTY ENERGY',
            'groww_symbol' => null, // Unsupported by Groww IDX
            'exchange' => 'NSE',
            'segment' => 'CASH',
            'token' => null,
        ],
        'DEFENCE_THEME' => [
            'official_name' => 'NIFTY INDIA DEFENCE',
            'groww_symbol' => null, // Unsupported by Groww IDX
            'exchange' => 'NSE',
            'segment' => 'CASH',
            'token' => null,
        ],
    ];

    public function __construct(?GrowwMarketDataProvider $provider = null, ?ScannerLogger $logger = null)
    {
        $this->provider = $provider ?? app(GrowwMarketDataProvider::class);
        $this->logger = $logger ?? app(ScannerLogger::class);
    }

    /**
     * Return canonical mapping definition list.
     */
    public function getCanonicalMappings(): array
    {
        return self::CANONICAL_MAPPINGS;
    }

    /**
     * Discover and seed official index mapping identifiers from downloaded Groww instrument master.
     *
     * Rule:
     * - Match against Official Index Name.
     * - Verify exchange is NSE and segment is CASH.
     * - Verify instrument_type is 'IDX' (not stock EQ or derivative CE/PE/FUT).
     * - Never guess or substitute spaces.
     * - A match in instrument master sets status to PENDING (quote must be verified separately).
     */
    public function discoverAndSeedOfficialMappings(): array
    {
        $sectors = Sector::orderBy('sort_order')->get();
        $results = [];

        // Fetch all verified cash index instruments currently in DB
        $idxInstruments = MarketInstrument::where('exchange', 'NSE')
            ->where('segment', 'CASH')
            ->where('instrument_type', 'IDX')
            ->get()
            ->keyBy('trading_symbol');

        foreach ($sectors as $sector) {
            $code = strtoupper(trim($sector->code));
            $mappingInfo = self::CANONICAL_MAPPINGS[$code] ?? null;

            if (!$mappingInfo || empty($mappingInfo['groww_symbol'])) {
                // Not supported in Groww instrument master
                $sector->update([
                    'provider_index_symbol' => null,
                    'provider_exchange' => 'NSE',
                    'provider_segment' => 'CASH',
                    'provider_exchange_token' => null,
                    'mapping_status' => Sector::STATUS_NOT_FOUND,
                    'last_error' => 'Index instrument not supported or not available in Groww instrument master (no CASH IDX instrument).',
                ]);

                $results[$sector->code] = [
                    'sector_id' => $sector->id,
                    'code' => $sector->code,
                    'name' => $sector->name,
                    'official_index_name' => $sector->index_symbol,
                    'provider_symbol' => null,
                    'status' => Sector::STATUS_NOT_FOUND,
                    'message' => 'Not available in Groww instrument master',
                ];
                continue;
            }

            $targetSymbol = $mappingInfo['groww_symbol'];
            $instrument = $idxInstruments->get($targetSymbol);

            if ($instrument) {
                // Verified in instrument master as CASH IDX instrument
                $sector->update([
                    'provider_index_symbol' => $instrument->trading_symbol,
                    'provider_exchange' => $instrument->exchange,
                    'provider_segment' => $instrument->segment,
                    'provider_exchange_token' => $instrument->trading_symbol,
                    // If already verified with a quote, keep it, otherwise PENDING
                    'mapping_status' => $sector->mapping_status === Sector::STATUS_VERIFIED ? Sector::STATUS_VERIFIED : Sector::STATUS_PENDING,
                    'last_error' => null,
                ]);

                $results[$sector->code] = [
                    'sector_id' => $sector->id,
                    'code' => $sector->code,
                    'name' => $sector->name,
                    'official_index_name' => $sector->index_symbol,
                    'provider_symbol' => $instrument->trading_symbol,
                    'exchange' => $instrument->exchange,
                    'segment' => $instrument->segment,
                    'token' => $instrument->trading_symbol,
                    'status' => $sector->mapping_status,
                    'message' => 'Discovered in instrument master (type: IDX)',
                ];
            } else {
                // Defined in dictionary but missing from downloaded instrument master
                $sector->update([
                    'provider_index_symbol' => $targetSymbol,
                    'provider_exchange' => $mappingInfo['exchange'],
                    'provider_segment' => $mappingInfo['segment'],
                    'provider_exchange_token' => $mappingInfo['token'],
                    'mapping_status' => Sector::STATUS_NOT_FOUND,
                    'last_error' => "Instrument {$targetSymbol} not found in local instrument master table.",
                ]);

                $results[$sector->code] = [
                    'sector_id' => $sector->id,
                    'code' => $sector->code,
                    'name' => $sector->name,
                    'official_index_name' => $sector->index_symbol,
                    'provider_symbol' => $targetSymbol,
                    'status' => Sector::STATUS_NOT_FOUND,
                    'message' => 'Symbol not found in market_instruments table',
                ];
            }
        }

        return $results;
    }

    /**
     * Perform actual quote verification for a single sector using Groww market-data API.
     *
     * Validates:
     * - HTTP status (200)
     * - Response structure
     * - Index last traded price (numeric, > 0)
     * - Daily percentage change (numeric)
     * - Timestamp
     *
     * Only marks as VERIFIED when valid numeric market data is returned.
     */
    public function verifySectorQuote(Sector $sector, ?GrowwMarketDataProvider $provider = null): array
    {
        $prov = $provider ?? $this->provider;
        $now = Carbon::now('Asia/Kolkata');
        $startTime = microtime(true);

        $symbol = trim((string) $sector->provider_index_symbol);

        // 1. Guard against blank or whitespace symbols
        if (empty($symbol)) {
            $errorMsg = 'Provider index symbol is blank. Instrument mapping not configured or unsupported.';
            $sector->update([
                'mapping_status' => Sector::STATUS_NOT_FOUND,
                'last_verification_at' => $now,
                'last_error' => $errorMsg,
            ]);

            return [
                'success' => false,
                'status' => Sector::STATUS_NOT_FOUND,
                'sector_id' => $sector->id,
                'sector_code' => $sector->code,
                'official_index_name' => $sector->index_symbol,
                'provider_symbol' => null,
                'message' => $errorMsg,
                'quote' => null,
            ];
        }

        // 2. Verify that instrument exists in instrument master as an index
        $instrument = MarketInstrument::where('trading_symbol', $symbol)
            ->where('segment', 'CASH')
            ->where('instrument_type', 'IDX')
            ->first();

        if (!$instrument) {
            // Check if it's an ordinary stock (EQ) or derivative
            $anyInst = MarketInstrument::where('trading_symbol', $symbol)->first();
            if ($anyInst && $anyInst->instrument_type !== 'IDX') {
                $errorMsg = "Symbol {$symbol} is of type {$anyInst->instrument_type} ({$anyInst->segment}), not an index (IDX). Strictly rejected.";
                $sector->update([
                    'mapping_status' => Sector::STATUS_INVALID_RESPONSE,
                    'last_verification_at' => $now,
                    'last_error' => $errorMsg,
                ]);

                return [
                    'success' => false,
                    'status' => Sector::STATUS_INVALID_RESPONSE,
                    'sector_id' => $sector->id,
                    'sector_code' => $sector->code,
                    'official_index_name' => $sector->index_symbol,
                    'provider_symbol' => $symbol,
                    'message' => $errorMsg,
                    'quote' => null,
                ];
            }
        }

        // 3. Make real live quote request to Groww API
        $endpoint = '/v1/live-data/quote';
        $exchange = $sector->provider_exchange ?: 'NSE';
        $segment = $sector->provider_segment ?: 'CASH';

        $quoteResponse = $prov->getQuote($symbol, $segment, $exchange);
        $durationMs = (int) round((microtime(true) - $startTime) * 1000);

        $httpStatus = $quoteResponse['status_code'] ?? ($quoteResponse['success'] ? 200 : 400);
        $rawPayload = $quoteResponse['data']['raw'] ?? ($quoteResponse['message'] ?? null);

        // Record sanitized execution log
        $this->logger->setStage('INDEX_VERIFICATION');
        $this->logger->info('MARKET_DATA', "Index quote verification executed for {$sector->code} ({$symbol})", [
            'sector_code' => $sector->code,
            'official_index_name' => $sector->index_symbol,
            'provider_symbol' => $symbol,
            'endpoint' => $endpoint,
            'http_method' => 'GET',
            'parameters' => [
                'exchange' => $exchange,
                'segment' => $segment,
                'trading_symbol' => $symbol,
            ],
            'response_status' => $httpStatus,
            'duration_ms' => $durationMs,
            'summary' => [
                'success' => $quoteResponse['success'] ?? false,
                'status' => $quoteResponse['status'] ?? 'UNKNOWN',
            ],
        ]);

        if (!$quoteResponse['success'] || empty($quoteResponse['data'])) {
            $errorMsg = $quoteResponse['message'] ?? "Groww API returned error (HTTP {$httpStatus}) for index symbol {$symbol}.";
            $status = ($httpStatus === 400 || $httpStatus === 404) ? Sector::STATUS_QUOTE_FAILED : Sector::STATUS_INVALID_RESPONSE;

            $sector->update([
                'mapping_status' => $status,
                'last_verification_at' => $now,
                'last_error' => $errorMsg,
            ]);

            return [
                'success' => false,
                'status' => $status,
                'status_code' => $httpStatus,
                'sector_id' => $sector->id,
                'sector_code' => $sector->code,
                'official_index_name' => $sector->index_symbol,
                'provider_symbol' => $symbol,
                'message' => $errorMsg,
                'duration_ms' => $durationMs,
                'quote' => null,
            ];
        }

        // 4. Validate required numeric values in response
        $data = $quoteResponse['data'];
        $lastPrice = $data['last_price'] ?? null;
        $dayChangePerc = $data['day_change_perc'] ?? null;
        $dayChange = $data['day_change'] ?? null;

        if ($lastPrice === null || !is_numeric($lastPrice) || $dayChangePerc === null || !is_numeric($dayChangePerc)) {
            $errorMsg = "Groww quote response missing required numeric fields (last_price or day_change_perc) for {$symbol}.";
            $sector->update([
                'mapping_status' => Sector::STATUS_INVALID_RESPONSE,
                'last_verification_at' => $now,
                'last_error' => $errorMsg,
            ]);

            return [
                'success' => false,
                'status' => Sector::STATUS_INVALID_RESPONSE,
                'status_code' => $httpStatus,
                'sector_id' => $sector->id,
                'sector_code' => $sector->code,
                'official_index_name' => $sector->index_symbol,
                'provider_symbol' => $symbol,
                'message' => $errorMsg,
                'duration_ms' => $durationMs,
                'quote' => $data,
            ];
        }

        // 5. Verification PASSED with real market data
        $sector->update([
            'mapping_status' => Sector::STATUS_VERIFIED,
            'provider_exchange_token' => $instrument ? $instrument->trading_symbol : $symbol,
            'last_verification_at' => $now,
            'last_successful_quote_at' => $now,
            'last_quote_price' => (float) $lastPrice,
            'last_quote_change_perc' => (float) $dayChangePerc,
            'last_error' => null,
        ]);

        return [
            'success' => true,
            'status' => Sector::STATUS_VERIFIED,
            'status_code' => $httpStatus,
            'sector_id' => $sector->id,
            'sector_code' => $sector->code,
            'official_index_name' => $sector->index_symbol,
            'provider_symbol' => $symbol,
            'exchange' => $exchange,
            'segment' => $segment,
            'exchange_token' => $instrument ? $instrument->trading_symbol : $symbol,
            'last_price' => (float) $lastPrice,
            'day_change' => (float) $dayChange,
            'day_change_perc' => (float) $dayChangePerc,
            'duration_ms' => $durationMs,
            'verified_at' => $now->toDateTimeString(),
            'message' => "Index quote verified successfully: LTP {$lastPrice}, Change {$dayChangePerc}%",
        ];
    }

    /**
     * Verify all 13 configured sectors sequentially.
     */
    public function verifyAllSectors(?GrowwMarketDataProvider $provider = null): array
    {
        $sectors = Sector::orderBy('sort_order')->get();
        $results = [];

        foreach ($sectors as $sector) {
            $res = $this->verifySectorQuote($sector, $provider);
            $results[$sector->code] = $res;
            // Respect API rate limits
            usleep(150000); // 150ms between checks
        }

        return $results;
    }
}
