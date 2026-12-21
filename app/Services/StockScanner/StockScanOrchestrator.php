<?php

namespace App\Services\StockScanner;

use App\Models\MarketInstrument;
use App\Models\MarketUniverse;
use App\Models\ScanBreadthSnapshot;
use App\Models\ScanCandidate;
use App\Models\ScanLock;
use App\Models\ScanMethodResult;
use App\Models\ScanSetting;
use App\Models\Sector;
use App\Models\SectorSnapshot;
use App\Models\Stock;
use App\Models\StockScan;
use App\Services\Intraday\RecoveryLockException;
use App\Services\MarketData\GrowwMarketDataProvider;
use App\Services\MarketData\MarketBreadthCalculator;
use App\Services\MarketData\MarketDataService;
use App\Services\MarketData\MarketDirectionResolver;
use App\Services\MarketData\UniverseManager;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class StockScanOrchestrator
{
    protected GrowwMarketDataProvider $provider;
    protected MarketDataService $marketDataService;
    protected UniverseManager $universeManager;
    protected MarketBreadthCalculator $breadthCalculator;
    protected MarketDirectionResolver $directionResolver;
    protected Method1OiSpurts $method1;
    protected Method2FnoGainersLosers $method2;
    protected Method3SectorHeatmap $method3;
    protected CommonStockCalculator $commonCalculator;
    protected ScannerLogger $logger;
    /** @var callable|null */
    protected $activeScanHeartbeat = null;

    public function __construct(
        ?GrowwMarketDataProvider $provider = null,
        ?UniverseManager $universeManager = null,
        ?MarketBreadthCalculator $breadthCalculator = null,
        ?MarketDirectionResolver $directionResolver = null,
        ?Method1OiSpurts $method1 = null,
        ?Method2FnoGainersLosers $method2 = null,
        ?Method3SectorHeatmap $method3 = null,
        ?CommonStockCalculator $commonCalculator = null,
        ?ScannerLogger $logger = null,
        ?MarketDataService $marketDataService = null
    ) {
        $this->logger = $logger ?? app(ScannerLogger::class);
        $this->provider = $provider ?? new GrowwMarketDataProvider(null, null, $this->logger);
        $this->marketDataService = $marketDataService ?? new MarketDataService($this->provider);
        $this->universeManager = $universeManager ?? new UniverseManager();
        $this->breadthCalculator = $breadthCalculator ?? new MarketBreadthCalculator();
        $this->directionResolver = $directionResolver ?? new MarketDirectionResolver();
        $this->method1 = $method1 ?? new Method1OiSpurts();
        $this->method2 = $method2 ?? new Method2FnoGainersLosers();
        $this->method3 = $method3 ?? new Method3SectorHeatmap();
        $this->commonCalculator = $commonCalculator ?? new CommonStockCalculator();
    }

    /**
     * Start a new scan: creates StockScan record in STAGE_1_INITIALIZATION and acquires lock.
     */
    public function startScan(string $scanType = 'manual', int $lockTtlSeconds = 600): StockScan
    {
        $now = Carbon::now('Asia/Kolkata');
        $scanDate = $now->toDateString();
        $scanRef = 'SCAN-' . $now->format('Ymd-His') . '-' . strtoupper(Str::random(4));
        $lockKey = 'stock_scanner_scan';

        // Check scan lock (prevent concurrent executions)
        if (!ScanLock::acquire($lockKey, $scanRef, $lockTtlSeconds)) {
            $blockedScan = StockScan::create([
                'scan_reference' => $scanRef,
                'scan_date' => $scanDate,
                'scan_type' => $scanType,
                'scan_status' => 'blocked',
                'execution_stage' => StockScan::STAGE_13_COMPLETED,
                'market_direction' => 'INVALID',
                'final_market_reason' => 'Another scan execution is currently in progress. Concurrent scan blocked by database lock.',
                'started_at' => $now,
                'completed_at' => $now,
            ]);

            $this->logger->warning('SYSTEM', "Concurrent scan blocked by lock for ref {$scanRef}", [
                'scan_id' => $blockedScan->id,
                'stage' => StockScan::STAGE_1_INITIALIZATION,
            ]);

            return $blockedScan;
        }

        $scan = StockScan::create([
            'scan_reference' => $scanRef,
            'scan_date' => $scanDate,
            'scan_type' => $scanType,
            'scan_status' => 'running',
            'execution_stage' => StockScan::STAGE_1_INITIALIZATION,
            'current_batch' => 0,
            'total_batches' => 0,
            'processed_symbols_count' => 0,
            'total_symbols_count' => 0,
            'stage_details' => [
                'stages_completed' => [],
                'batch_size' => 20,
            ],
            'started_at' => $now,
            'provider_name' => 'Groww',
        ]);

        $this->logger->setScanId($scan->id);
        $this->logger->info('SYSTEM', "Scan initialized: {$scanRef}", [
            'scan_id' => $scan->id,
            'stage' => StockScan::STAGE_1_INITIALIZATION,
        ]);

        return $scan;
    }

    /**
     * Execute the next stage or chunk of the state machine.
     * Each call runs bounded work well within the 60s execution limit (targeting <= 15s).
     */
    public function processNextStage(
        StockScan $scan,
        ?array $injectedQuotes = null,
        ?array $injectedSectorIndexQuotes = null,
        ?array $injectedContractOi = null
    ): array {
        $this->logger->setScanId($scan->id);
        $lockKey = 'stock_scanner_scan';

        // If scan is already finalized, return status immediately
        if (in_array($scan->scan_status, ['completed', 'failed', 'blocked']) && $scan->execution_stage === StockScan::STAGE_13_COMPLETED) {
            return $this->formatStatusResponse($scan, 'Scan already completed');
        }

        try {
            switch ($scan->execution_stage) {
                case StockScan::STAGE_1_INITIALIZATION:
                    return $this->handleStage1Initialization($scan);

                case StockScan::STAGE_2_AUTH_VALIDATION:
                    return $this->handleStage2AuthValidation($scan, $injectedQuotes !== null);

                case StockScan::STAGE_3_UNIVERSE_VALIDATION:
                    return $this->handleStage3UniverseValidation($scan);

                case StockScan::STAGE_4_MARKET_DATA_COLLECTION:
                    return $this->handleStage4MarketDataCollection($scan, $injectedQuotes, $injectedSectorIndexQuotes);

                case StockScan::STAGE_5_NIFTY_BREADTH:
                    return $this->handleStage5NiftyBreadth($scan);

                case StockScan::STAGE_6_FNO_BREADTH:
                    return $this->handleStage6FnoBreadth($scan);

                case StockScan::STAGE_7_MARKET_DIRECTION:
                    return $this->handleStage7MarketDirection($scan);

                case StockScan::STAGE_8_METHOD_1:
                    return $this->handleStage8Method1($scan, $injectedContractOi);

                case StockScan::STAGE_9_METHOD_2:
                    return $this->handleStage9Method2($scan);

                case StockScan::STAGE_10_METHOD_3:
                    return $this->handleStage10Method3($scan);

                case StockScan::STAGE_11_COMMON_STOCKS:
                    return $this->handleStage11CommonStocks($scan);

                case StockScan::STAGE_12_FINAL_PERSISTENCE:
                    return $this->handleStage12FinalPersistence($scan);

                case StockScan::STAGE_13_COMPLETED:
                default:
                    return $this->formatStatusResponse($scan, 'Scan completed');
            }
        } catch (RecoveryLockException $e) {
            $scan->update([
                'scan_status' => 'failed',
                'error_message' => $e->getMessage(),
                'completed_at' => Carbon::now('Asia/Kolkata'),
            ]);

            $this->logger->error('SYSTEM', "Stage {$scan->execution_stage} aborted on lock loss: {$e->getMessage()}", [
                'exception' => $e,
                'stage' => $scan->execution_stage,
            ]);

            ScanLock::release($lockKey, $scan->scan_reference);

            throw $e;
        } catch (Throwable $e) {
            $scan->update([
                'scan_status' => 'failed',
                'error_message' => $e->getMessage() . "\n" . $e->getTraceAsString(),
                'completed_at' => Carbon::now('Asia/Kolkata'),
            ]);

            $this->logger->error('SYSTEM', "Stage {$scan->execution_stage} failed: {$e->getMessage()}", [
                'exception' => $e,
                'stage' => $scan->execution_stage,
            ]);

            ScanLock::release($lockKey, $scan->scan_reference);

            return $this->formatStatusResponse($scan, 'Stage failed: ' . $e->getMessage(), false);
        }
    }

    /**
     * STAGE 1: INITIALIZATION
     */
    protected function handleStage1Initialization(StockScan $scan): array
    {
        $this->logger->setStage(StockScan::STAGE_1_INITIALIZATION);
        $this->logger->info('SYSTEM', 'Beginning initialization and validating lock');

        $this->recordCompletedStage($scan, StockScan::STAGE_1_INITIALIZATION);
        $scan->update([
            'execution_stage' => StockScan::STAGE_2_AUTH_VALIDATION,
        ]);

        return $this->formatStatusResponse($scan, 'Initialization completed. Ready for Authentication Validation.');
    }

    /**
     * STAGE 2: AUTHENTICATION VALIDATION
     */
    protected function handleStage2AuthValidation(StockScan $scan, bool $isTestingWithMocks = false): array
    {
        $this->logger->setStage(StockScan::STAGE_2_AUTH_VALIDATION);

        if (!$isTestingWithMocks) {
            $tokenCheck = $this->activeScanHeartbeat !== null
                ? $this->provider->checkTokenStatus($this->activeScanHeartbeat)
                : $this->provider->checkTokenStatus();
            if (!$tokenCheck['valid']) {
                $scan->update([
                    'scan_status' => 'blocked',
                    'execution_stage' => StockScan::STAGE_13_COMPLETED,
                    'market_direction' => 'INVALID',
                    'final_market_reason' => 'Groww Authentication Required: ' . $tokenCheck['message'],
                    'error_message' => $tokenCheck['message'],
                    'completed_at' => Carbon::now('Asia/Kolkata'),
                ]);

                $this->logger->warning('AUTH', "Authentication failed: {$tokenCheck['message']}", [
                    'stage' => StockScan::STAGE_2_AUTH_VALIDATION,
                ]);

                ScanLock::release('stock_scanner_scan', $scan->scan_reference);

                return $this->formatStatusResponse($scan, 'Authentication required: ' . $tokenCheck['message'], false);
            }
            $this->logger->info('AUTH', 'Groww Bearer token validated successfully');
        }

        $this->recordCompletedStage($scan, StockScan::STAGE_2_AUTH_VALIDATION);
        $scan->update([
            'execution_stage' => StockScan::STAGE_3_UNIVERSE_VALIDATION,
        ]);

        return $this->formatStatusResponse($scan, 'Authentication validated. Ready for Universe Validation.');
    }

    /**
     * STAGE 3: UNIVERSE VALIDATION
     */
    protected function handleStage3UniverseValidation(StockScan $scan): array
    {
        $this->logger->setStage(StockScan::STAGE_3_UNIVERSE_VALIDATION);

        // 1. Nifty 50
        $niftyConstituents = $this->universeManager->getNifty50Constituents();
        if ($niftyConstituents->isEmpty()) {
            $msg = 'NIFTY 50 constituent membership is not configured. Import Nifty 50 constituents to proceed.';
            $scan->update([
                'scan_status' => 'blocked',
                'execution_stage' => StockScan::STAGE_13_COMPLETED,
                'market_direction' => 'INVALID',
                'final_market_reason' => $msg,
                'error_message' => $msg,
                'completed_at' => Carbon::now('Asia/Kolkata'),
            ]);
            ScanLock::release('stock_scanner_scan', $scan->scan_reference);
            return $this->formatStatusResponse($scan, $msg, false);
        }
        $niftySymbols = $niftyConstituents->pluck('symbol')->all();

        // 2. F&O Universe
        $fnoConstituents = $this->universeManager->getFnoConstituents();
        if ($fnoConstituents->isEmpty()) {
            $this->universeManager->syncFnoUniverseFromInstruments();
            $fnoConstituents = $this->universeManager->getFnoConstituents();
        }
        $fnoSymbols = $fnoConstituents->pluck('symbol')->all();

        if (empty($fnoSymbols)) {
            $msg = 'F&O equity underlying universe is empty. Sync the Groww instrument master to populate active F&O underlyings.';
            $scan->update([
                'scan_status' => 'blocked',
                'execution_stage' => StockScan::STAGE_13_COMPLETED,
                'market_direction' => 'INVALID',
                'final_market_reason' => $msg,
                'error_message' => $msg,
                'completed_at' => Carbon::now('Asia/Kolkata'),
            ]);
            ScanLock::release('stock_scanner_scan', $scan->scan_reference);
            return $this->formatStatusResponse($scan, $msg, false);
        }

        // 3. 13 Sector stocks
        $sectorStocks = Stock::whereHas('sectors', fn ($q) => $q->where('is_enabled', true))
            ->pluck('symbol')
            ->all();

        // 4. Verified Sector index symbols
        $sectorIndexSymbols = Sector::where('is_enabled', true)
            ->whereNotNull('provider_index_symbol')
            ->where('mapping_status', Sector::STATUS_VERIFIED)
            ->pluck('provider_index_symbol')
            ->filter()
            ->all();

        // Deduplicate all underlying symbols and append index symbols
        $allUnique = array_values(array_unique(array_merge(
            $niftySymbols,
            $fnoSymbols,
            $sectorStocks,
            $sectorIndexSymbols
        )));

        $batchSize = 20; // 20 symbols per batch ~ 10-12s
        $totalSymbols = count($allUnique);
        $totalBatches = (int) ceil($totalSymbols / $batchSize);

        $details = $scan->stage_details ?? [];
        $details['symbols_queue'] = $allUnique;
        $details['nifty_symbols'] = $niftySymbols;
        $details['fno_symbols'] = $fnoSymbols;
        $details['sector_stocks'] = $sectorStocks;
        $details['sector_index_symbols'] = $sectorIndexSymbols;
        $details['batch_size'] = $batchSize;

        $this->recordCompletedStage($scan, StockScan::STAGE_3_UNIVERSE_VALIDATION);

        $scan->update([
            'execution_stage' => StockScan::STAGE_4_MARKET_DATA_COLLECTION,
            'current_batch' => 0,
            'total_batches' => $totalBatches,
            'processed_symbols_count' => 0,
            'total_symbols_count' => $totalSymbols,
            'stage_details' => $details,
        ]);

        $this->logger->info('SYSTEM', "Universe validated: {$totalSymbols} unique symbols queued across {$totalBatches} batches", [
            'summary' => [
                'nifty_count' => count($niftySymbols),
                'fno_count' => count($fnoSymbols),
                'sector_stocks_count' => count($sectorStocks),
                'sector_indices_count' => count($sectorIndexSymbols),
                'total_unique' => $totalSymbols,
                'total_batches' => $totalBatches,
            ],
        ]);

        return $this->formatStatusResponse($scan, "Universes validated: {$totalSymbols} symbols queued in {$totalBatches} batches.");
    }

    /**
     * STAGE 4: MARKET DATA COLLECTION (Sub-chunked)
     */
    protected function handleStage4MarketDataCollection(
        StockScan $scan,
        ?array $injectedQuotes = null,
        ?array $injectedSectorIndexQuotes = null
    ): array {
        $this->logger->setStage(StockScan::STAGE_4_MARKET_DATA_COLLECTION);
        $details = $scan->stage_details ?? [];
        $queue = $details['symbols_queue'] ?? [];
        $batchSize = $details['batch_size'] ?? 20;
        $currentBatch = $scan->current_batch;
        $totalBatches = $scan->total_batches;

        // If testing with injected quotes, store them all immediately
        if ($injectedQuotes !== null) {
            $allQuotes = array_merge($injectedQuotes, $injectedSectorIndexQuotes ?? []);
            $this->saveCachedQuotes($scan->id, $allQuotes);

            $this->recordCompletedStage($scan, StockScan::STAGE_4_MARKET_DATA_COLLECTION);
            $scan->update([
                'execution_stage' => StockScan::STAGE_5_NIFTY_BREADTH,
                'current_batch' => $totalBatches,
                'processed_symbols_count' => count($queue),
            ]);

            return $this->formatStatusResponse($scan, 'Market data collection completed via mock quotes.');
        }

        // Check if all batches are already finished
        if ($currentBatch >= $totalBatches || empty($queue)) {
            $this->recordCompletedStage($scan, StockScan::STAGE_4_MARKET_DATA_COLLECTION);
            $scan->update([
                'execution_stage' => StockScan::STAGE_5_NIFTY_BREADTH,
            ]);
            return $this->formatStatusResponse($scan, 'Market data collection finished. Moving to Nifty Breadth.');
        }

        // Extract next batch of symbols
        $batchSymbols = array_slice($queue, $currentBatch * $batchSize, $batchSize);
        $batchNumber = $currentBatch + 1;

        $this->logger->info('API_REQUEST', "Fetching Batch {$batchNumber}/{$totalBatches} (" . count($batchSymbols) . " symbols)", [
            'batch_number' => $batchNumber,
            'symbols' => $batchSymbols,
        ]);

        // Fetch quotes through centralized MarketDataService (validates OHLC/LTP sanity and auth short-circuit;
        // enforceFreshness=false preserves live index quotes where Groww omits last_trade_time)
        $batchQuotes = $this->activeScanHeartbeat !== null
            ? $this->marketDataService->fetchQuotes($batchSymbols, 'CASH', 'NSE', $scan->id, $this->activeScanHeartbeat, false)
            : $this->marketDataService->fetchQuotes($batchSymbols, 'CASH', 'NSE', $scan->id, null, false);

        // Save batch quotes to persistent disk cache
        $this->saveCachedQuotes($scan->id, $batchQuotes);

        foreach ($batchQuotes as $qRes) {
            if (($qRes['status'] ?? '') === 'AUTH_REQUIRED') {
                $msg = 'Groww Authentication Required: ' . ($qRes['message'] ?? 'Bearer token rejected during market data collection.');
                $scan->update([
                    'scan_status' => 'blocked',
                    'execution_stage' => StockScan::STAGE_13_COMPLETED,
                    'market_direction' => 'INVALID',
                    'final_market_reason' => $msg,
                    'error_message' => $msg,
                    'completed_at' => Carbon::now('Asia/Kolkata'),
                ]);

                $this->logger->warning('AUTH', $msg, [
                    'stage' => StockScan::STAGE_4_MARKET_DATA_COLLECTION,
                ]);

                ScanLock::release('stock_scanner_scan', $scan->scan_reference);

                return $this->formatStatusResponse($scan, $msg, false);
            }
        }

        $nextBatch = $currentBatch + 1;
        $processedCount = min(count($queue), $nextBatch * $batchSize);
        $isLastBatch = ($nextBatch >= $totalBatches);

        if ($isLastBatch) {
            $this->recordCompletedStage($scan, StockScan::STAGE_4_MARKET_DATA_COLLECTION);
            $scan->update([
                'current_batch' => $nextBatch,
                'processed_symbols_count' => $processedCount,
                'execution_stage' => StockScan::STAGE_5_NIFTY_BREADTH,
            ]);
            return $this->formatStatusResponse($scan, "Batch {$batchNumber}/{$totalBatches} completed. All market data collected.");
        }

        $scan->update([
            'current_batch' => $nextBatch,
            'processed_symbols_count' => $processedCount,
        ]);

        return $this->formatStatusResponse($scan, "Batch {$batchNumber}/{$totalBatches} completed ({$processedCount}/" . count($queue) . " symbols).");
    }

    /**
     * STAGE 5: NIFTY BREADTH
     */
    protected function handleStage5NiftyBreadth(StockScan $scan): array
    {
        $this->logger->setStage(StockScan::STAGE_5_NIFTY_BREADTH);
        $details = $scan->stage_details ?? [];
        $niftySymbols = $details['nifty_symbols'] ?? $this->universeManager->getNifty50Constituents()->pluck('symbol')->all();
        $quotes = $this->getCachedQuotes($scan->id);

        $niftyBreadth = $this->breadthCalculator->calculate($niftySymbols, $quotes);

        // Persist Nifty breadth snapshots
        $this->persistBreadthSnapshots($scan->id, 'NIFTY50', $niftyBreadth['snapshots']);

        $details['nifty_breadth'] = $niftyBreadth;
        $scan->stage_details = $details;

        $scan->update([
            'nifty_advances' => $niftyBreadth['advances'],
            'nifty_declines' => $niftyBreadth['declines'],
            'nifty_unchanged' => $niftyBreadth['unchanged'],
            'nifty_advance_percentage' => $niftyBreadth['advance_percentage'],
            'nifty_decline_percentage' => $niftyBreadth['decline_percentage'],
            'execution_stage' => StockScan::STAGE_6_FNO_BREADTH,
        ]);

        $this->recordCompletedStage($scan, StockScan::STAGE_5_NIFTY_BREADTH);

        $this->logger->info('BREADTH', "Nifty Breadth: {$niftyBreadth['advances']} Adv ({$niftyBreadth['advance_percentage']}%), {$niftyBreadth['declines']} Dec ({$niftyBreadth['decline_percentage']}%)", [
            'summary' => $niftyBreadth,
        ]);

        return $this->formatStatusResponse($scan, 'Nifty 50 breadth calculated successfully.');
    }

    /**
     * STAGE 6: F&O BREADTH
     */
    protected function handleStage6FnoBreadth(StockScan $scan): array
    {
        $this->logger->setStage(StockScan::STAGE_6_FNO_BREADTH);
        $details = $scan->stage_details ?? [];
        $fnoSymbols = $details['fno_symbols'] ?? $this->universeManager->getFnoConstituents()->pluck('symbol')->all();
        $quotes = $this->getCachedQuotes($scan->id);

        $fnoBreadth = $this->breadthCalculator->calculate($fnoSymbols, $quotes);

        // Persist F&O breadth snapshots
        $this->persistBreadthSnapshots($scan->id, 'FNO', $fnoBreadth['snapshots']);

        $details['fno_breadth'] = $fnoBreadth;
        $scan->stage_details = $details;

        $scan->update([
            'fno_advances' => $fnoBreadth['advances'],
            'fno_declines' => $fnoBreadth['declines'],
            'fno_unchanged' => $fnoBreadth['unchanged'],
            'fno_advance_percentage' => $fnoBreadth['advance_percentage'],
            'fno_decline_percentage' => $fnoBreadth['decline_percentage'],
            'execution_stage' => StockScan::STAGE_7_MARKET_DIRECTION,
        ]);

        $this->recordCompletedStage($scan, StockScan::STAGE_6_FNO_BREADTH);

        $this->logger->info('BREADTH', "F&O Breadth: {$fnoBreadth['advances']} Adv ({$fnoBreadth['advance_percentage']}%), {$fnoBreadth['declines']} Dec ({$fnoBreadth['decline_percentage']}%)", [
            'summary' => $fnoBreadth,
        ]);

        return $this->formatStatusResponse($scan, 'F&O breadth calculated successfully.');
    }

    /**
     * STAGE 7: MARKET DIRECTION (Global 60:40 Gate)
     */
    protected function handleStage7MarketDirection(StockScan $scan): array
    {
        $this->logger->setStage(StockScan::STAGE_7_MARKET_DIRECTION);
        $details = $scan->stage_details ?? [];

        $niftyBreadth = $details['nifty_breadth'] ?? [
            'advances' => $scan->nifty_advances,
            'declines' => $scan->nifty_declines,
            'unchanged' => $scan->nifty_unchanged,
            'directional_total' => $scan->nifty_advances + $scan->nifty_declines,
            'advance_percentage' => (float) $scan->nifty_advance_percentage,
            'decline_percentage' => (float) $scan->nifty_decline_percentage,
            'coverage_percentage' => 100.0,
            'coverage_passed' => true,
        ];

        $fnoBreadth = $details['fno_breadth'] ?? [
            'advances' => $scan->fno_advances,
            'declines' => $scan->fno_declines,
            'unchanged' => $scan->fno_unchanged,
            'directional_total' => $scan->fno_advances + $scan->fno_declines,
            'advance_percentage' => (float) $scan->fno_advance_percentage,
            'decline_percentage' => (float) $scan->fno_decline_percentage,
            'coverage_percentage' => 100.0,
            'coverage_passed' => true,
        ];

        $directionResult = $this->directionResolver->resolve($niftyBreadth, $fnoBreadth);

        $scan->update([
            'market_direction' => $directionResult['final_direction'],
            'nifty_direction' => $directionResult['nifty_direction'],
            'nifty_condition_status' => $directionResult['nifty_status'],
            'fno_direction' => $directionResult['fno_direction'],
            'fno_condition_status' => $directionResult['fno_status'],
            'final_market_reason' => $directionResult['reason'],
        ]);

        $this->recordCompletedStage($scan, StockScan::STAGE_7_MARKET_DIRECTION);

        $this->logger->info('STRATEGY', "Market Direction resolved: {$directionResult['final_direction']} ({$directionResult['reason']})", [
            'summary' => $directionResult,
        ]);

        // MANDATORY GLOBAL GATE
        if (!$directionResult['gate_passed']) {
            // Record BLOCKED status for all 3 selection methods
            for ($m = 1; $m <= 3; $m++) {
                ScanMethodResult::create([
                    'stock_scan_id' => $scan->id,
                    'method_number' => $m,
                    'status' => 'BLOCKED',
                    'selected_count' => 0,
                    'candidate_count' => 0,
                    'rejection_count' => 0,
                    'explanation' => "Market direction is {$directionResult['final_direction']}. Method {$m} is blocked by mandatory market-direction gate.",
                ]);
            }

            // Calculate overall coverage and complete
            $this->finalizeScanStats($scan);
            $scan->update([
                'scan_status' => 'completed',
                'execution_stage' => StockScan::STAGE_13_COMPLETED,
                'completed_at' => Carbon::now('Asia/Kolkata'),
            ]);

            ScanLock::release('stock_scanner_scan', $scan->scan_reference);

            return $this->formatStatusResponse($scan, "Market direction is {$directionResult['final_direction']}. Scan completed with methods blocked.");
        }

        // Gate PASSED -> Transition to Method 1
        $scan->update([
            'execution_stage' => StockScan::STAGE_8_METHOD_1,
        ]);

        return $this->formatStatusResponse($scan, "Market direction is {$directionResult['final_direction']} (Gate Passed). Proceeding to Method 1.");
    }

    /**
     * STAGE 8: METHOD 1 (OI Spurts)
     * Collects near-month F&O OI quotes in bounded sub-batches so live scans never hit 60s timeout.
     */
    protected function handleStage8Method1(StockScan $scan, ?array $injectedContractOi = null): array
    {
        $this->logger->setStage(StockScan::STAGE_8_METHOD_1);
        $quotes = $this->getCachedQuotes($scan->id);
        $details = $scan->stage_details ?? [];

        if ($injectedContractOi !== null) {
            $m1Result = $this->method1->execute($scan->market_direction, $quotes, $injectedContractOi, $this->provider);
        } else {
            $sectorStocks = $this->method1->resolveEligibleSectorSymbols();
            if ($this->method1->hasCashOi($quotes, $sectorStocks)) {
                $m1Result = $this->method1->execute($scan->market_direction, $quotes, null, $this->provider);
            } else {
                if (!array_key_exists('method1_fno_queue', $details)) {
                    $contracts = $this->method1->resolveEligibleContracts($sectorStocks);
                    $details['method1_fno_queue'] = $contracts;
                    $details['method1_fno_batch'] = 0;
                    $details['method1_fno_total_batches'] = (int) ceil(count($contracts) / 20);
                    $details['method1_contract_oi'] = [];
                    $scan->stage_details = $details;
                    $scan->save();
                }

                $fnoQueue = $details['method1_fno_queue'] ?? [];
                $fnoBatch = (int) ($details['method1_fno_batch'] ?? 0);
                $fnoTotalBatches = (int) ($details['method1_fno_total_batches'] ?? 0);

                if ($fnoBatch < $fnoTotalBatches && !empty($fnoQueue)) {
                    $batchSize = 20;
                    $chunk = array_slice($fnoQueue, $fnoBatch * $batchSize, $batchSize);
                    $collected = $details['method1_contract_oi'] ?? [];

                    foreach ($chunk as $contract) {
                        if ($this->activeScanHeartbeat !== null) {
                            ($this->activeScanHeartbeat)();
                        }
                        $quoteRes = $this->activeScanHeartbeat !== null
                            ? $this->marketDataService->fetchQuote($contract['trading_symbol'], 'FNO', 'NSE', $scan->id, $this->activeScanHeartbeat)
                            : $this->marketDataService->fetchQuote($contract['trading_symbol'], 'FNO', 'NSE', $scan->id);
                        if ($this->activeScanHeartbeat !== null) {
                            ($this->activeScanHeartbeat)();
                        }
                        if (($quoteRes['status'] ?? '') === 'AUTH_REQUIRED') {
                            $msg = 'Groww Authentication Required: ' . ($quoteRes['message'] ?? 'Bearer token rejected during Method 1 OI collection.');
                            $scan->update([
                                'scan_status' => 'blocked',
                                'execution_stage' => StockScan::STAGE_13_COMPLETED,
                                'market_direction' => 'INVALID',
                                'final_market_reason' => $msg,
                                'error_message' => $msg,
                                'completed_at' => Carbon::now('Asia/Kolkata'),
                            ]);

                            $this->logger->warning('AUTH', $msg, [
                                'stage' => StockScan::STAGE_8_METHOD_1,
                            ]);

                            ScanLock::release('stock_scanner_scan', $scan->scan_reference);

                            return $this->formatStatusResponse($scan, $msg, false);
                        }
                        if ($quoteRes['success'] && isset($quoteRes['data'])) {
                            $qData = $quoteRes['data'];
                            $prevOi = (float) ($qData['previous_open_interest'] ?? 0.0);
                            $collected[] = [
                                'underlying_symbol' => $contract['underlying_symbol'],
                                'trading_symbol' => $contract['trading_symbol'],
                                'oi_day_change' => $this->method1->extractOiChange($qData, $prevOi),
                                'previous_open_interest' => $prevOi,
                                'open_interest' => isset($qData['open_interest']) ? (float) $qData['open_interest'] : null,
                                'expiry_date' => $contract['expiry_date'] ?? null,
                            ];
                        }
                    }

                    $nextBatch = $fnoBatch + 1;
                    $details['method1_fno_batch'] = $nextBatch;
                    $details['method1_contract_oi'] = $collected;
                    $scan->stage_details = $details;
                    $scan->save();

                    if ($nextBatch < $fnoTotalBatches) {
                        $this->logger->info('API_REQUEST', "Method 1 OI Batch {$nextBatch}/{$fnoTotalBatches} collected (" . count($collected) . " contracts)");
                        return $this->formatStatusResponse($scan, "Method 1 OI batch {$nextBatch}/{$fnoTotalBatches} collected (" . count($collected) . " contracts).");
                    }
                }

                $m1Result = empty($fnoQueue)
                    ? $this->method1->execute($scan->market_direction, $quotes, null, $this->provider)
                    : $this->method1->execute($scan->market_direction, $quotes, $details['method1_contract_oi'] ?? [], null);
            }
        }

        $this->persistMethodResult($scan->id, 1, $m1Result);

        $this->recordCompletedStage($scan, StockScan::STAGE_8_METHOD_1);
        $scan->update([
            'execution_stage' => StockScan::STAGE_9_METHOD_2,
        ]);

        $this->logger->info('STRATEGY', "Method 1 (OI Spurts) evaluated: {$m1Result['selected_count']} selected", [
            'summary' => [
                'selected_count' => $m1Result['selected_count'],
                'candidate_count' => $m1Result['candidate_count'],
            ],
        ]);

        return $this->formatStatusResponse($scan, "Method 1 completed ({$m1Result['selected_count']} stocks selected). Moving to Method 2.");
    }

    /**
     * STAGE 9: METHOD 2 (F&O Gainers & Losers)
     */
    protected function handleStage9Method2(StockScan $scan): array
    {
        $this->logger->setStage(StockScan::STAGE_9_METHOD_2);
        $details = $scan->stage_details ?? [];
        $fnoSymbols = $details['fno_symbols'] ?? $this->universeManager->getFnoConstituents()->pluck('symbol')->all();
        $quotes = $this->getCachedQuotes($scan->id);

        $m2Result = $this->method2->execute($scan->market_direction, $fnoSymbols, $quotes);
        $this->persistMethodResult($scan->id, 2, $m2Result);

        $this->recordCompletedStage($scan, StockScan::STAGE_9_METHOD_2);
        $scan->update([
            'execution_stage' => StockScan::STAGE_10_METHOD_3,
        ]);

        $this->logger->info('STRATEGY', "Method 2 evaluated: {$m2Result['selected_count']} selected", [
            'summary' => [
                'selected_count' => $m2Result['selected_count'],
                'candidate_count' => $m2Result['candidate_count'],
            ],
        ]);

        return $this->formatStatusResponse($scan, "Method 2 completed ({$m2Result['selected_count']} stocks selected). Moving to Method 3.");
    }

    /**
     * STAGE 10: METHOD 3 (Sector Heatmap)
     */
    protected function handleStage10Method3(StockScan $scan): array
    {
        $this->logger->setStage(StockScan::STAGE_10_METHOD_3);
        $quotes = $this->getCachedQuotes($scan->id);

        $m3Result = $this->method3->execute($scan->market_direction, $quotes, $quotes);
        $this->persistMethodResult($scan->id, 3, $m3Result);
        $this->persistSectorSnapshots($scan->id, $m3Result['sector_snapshots'] ?? []);

        $this->recordCompletedStage($scan, StockScan::STAGE_10_METHOD_3);
        $scan->update([
            'execution_stage' => StockScan::STAGE_11_COMMON_STOCKS,
        ]);

        $this->logger->info('STRATEGY', "Method 3 evaluated: {$m3Result['selected_count']} selected", [
            'summary' => [
                'selected_count' => $m3Result['selected_count'],
                'candidate_count' => $m3Result['candidate_count'],
            ],
        ]);

        return $this->formatStatusResponse($scan, "Method 3 completed ({$m3Result['selected_count']} stocks selected). Moving to Common Stocks.");
    }

    /**
     * STAGE 11: COMMON STOCKS CALCULATION
     */
    protected function handleStage11CommonStocks(StockScan $scan): array
    {
        $this->logger->setStage(StockScan::STAGE_11_COMMON_STOCKS);

        $m1Candidates = ScanCandidate::with('stock')->where('stock_scan_id', $scan->id)->where('method_number', 1)->get()->toArray();
        $m2Candidates = ScanCandidate::with('stock')->where('stock_scan_id', $scan->id)->where('method_number', 2)->get()->toArray();
        $m3Candidates = ScanCandidate::with('stock')->where('stock_scan_id', $scan->id)->where('method_number', 3)->get()->toArray();

        $commonResult = $this->commonCalculator->calculate($m1Candidates, $m2Candidates, $m3Candidates);

        $details = $scan->stage_details ?? [];
        $details['common_stocks'] = [
            'any_two_count' => $commonResult['any_two_count'],
            'all_three_count' => $commonResult['all_three_count'],
        ];

        $this->recordCompletedStage($scan, StockScan::STAGE_11_COMMON_STOCKS);

        $scan->update([
            'stage_details' => $details,
            'execution_stage' => StockScan::STAGE_12_FINAL_PERSISTENCE,
        ]);

        $this->logger->info('STRATEGY', "Common stocks calculated: {$commonResult['any_two_count']} in Any 2, {$commonResult['all_three_count']} in All 3", [
            'summary' => $details['common_stocks'],
        ]);

        return $this->formatStatusResponse($scan, "Common stocks calculated ({$commonResult['any_two_count']} Any 2, {$commonResult['all_three_count']} All 3). Moving to final persistence.");
    }

    /**
     * STAGE 12: FINAL PERSISTENCE
     */
    protected function handleStage12FinalPersistence(StockScan $scan): array
    {
        $this->logger->setStage(StockScan::STAGE_12_FINAL_PERSISTENCE);

        $this->finalizeScanStats($scan);
        $this->recordCompletedStage($scan, StockScan::STAGE_12_FINAL_PERSISTENCE);

        $scan->update([
            'scan_status' => 'completed',
            'execution_stage' => StockScan::STAGE_13_COMPLETED,
            'completed_at' => Carbon::now('Asia/Kolkata'),
        ]);

        ScanLock::release('stock_scanner_scan', $scan->scan_reference);

        $this->logger->info('SYSTEM', "Scan completed successfully: {$scan->scan_reference}", [
            'summary' => [
                'market_direction' => $scan->market_direction,
                'data_coverage' => $scan->data_coverage_percentage,
            ],
        ]);

        return $this->formatStatusResponse($scan, 'Scan finished and saved successfully.');
    }

    /**
     * Resume / retry an interrupted or failed scan.
     */
    public function retryScan(StockScan $scan): array
    {
        $lockKey = 'stock_scanner_scan';

        if (!ScanLock::acquire($lockKey, $scan->scan_reference, 600)) {
            return $this->formatStatusResponse($scan, 'Cannot retry: Another scan lock is active.', false);
        }

        $scan->update([
            'scan_status' => 'running',
            'error_message' => null,
            'retry_count' => $scan->retry_count + 1,
            'resumed_at' => Carbon::now('Asia/Kolkata'),
        ]);

        $this->logger->info('SYSTEM', "Resumed scan {$scan->scan_reference} from stage {$scan->execution_stage} (Retry #{$scan->retry_count})", [
            'scan_id' => $scan->id,
            'stage' => $scan->execution_stage,
        ]);

        return $this->formatStatusResponse($scan, "Scan resumed at {$scan->execution_stage}. Ready to continue.");
    }

    /**
     * Synchronous execution method for CLI and automated test suite.
     */
    public function execute(
        string $scanType = 'manual',
        ?array $injectedQuotes = null,
        ?array $injectedSectorIndexQuotes = null,
        ?array $injectedContractOi = null,
        int $lockTtlSeconds = 600,
        ?callable $heartbeat = null
    ): StockScan {
        $scan = $this->startScan($scanType, $lockTtlSeconds);

        if ($scan->scan_status === 'blocked') {
            return $scan;
        }

        $this->activeScanHeartbeat = function () use ($scan, $lockTtlSeconds, $heartbeat): void {
            if ($heartbeat !== null) {
                $heartbeat();
            }

            if (!ScanLock::renew('stock_scanner_scan', $scan->scan_reference, $lockTtlSeconds)) {
                throw new RecoveryLockException(
                    "Lost ScanLock ownership during scan execution ({$scan->scan_reference})."
                );
            }
        };

        try {
            while ($scan->scan_status === 'running' && $scan->execution_stage !== StockScan::STAGE_13_COMPLETED) {
                ($this->activeScanHeartbeat)();
                $res = $this->processNextStage($scan, $injectedQuotes, $injectedSectorIndexQuotes, $injectedContractOi);
                $scan->refresh();

                if (!$res['success'] || in_array($scan->scan_status, ['failed', 'blocked'])) {
                    break;
                }
            }
        } finally {
            $this->activeScanHeartbeat = null;
            ScanLock::release('stock_scanner_scan', $scan->scan_reference);
        }

        return $scan;
    }

    /**
     * Finalize overall data coverage and timestamps.
     */
    protected function finalizeScanStats(StockScan $scan): void
    {
        $quotes = $this->getCachedQuotes($scan->id);
        $details = $scan->stage_details ?? [];
        $niftySymbols = $details['nifty_symbols'] ?? [];
        $fnoSymbols = $details['fno_symbols'] ?? [];

        $allUniverse = array_unique(array_merge($niftySymbols, $fnoSymbols));
        $totalUniverseCount = count($allUniverse);
        $validCount = 0;

        foreach ($allUniverse as $s) {
            if (isset($quotes[$s]['data']['day_change_perc']) && $quotes[$s]['data']['day_change_perc'] !== null) {
                $validCount++;
            }
        }

        $coverage = $totalUniverseCount > 0 ? round(($validCount / $totalUniverseCount) * 100.0, 4) : 0.0;

        $scan->update([
            'data_coverage_percentage' => $coverage,
            'data_retrieved_at' => Carbon::now('Asia/Kolkata'),
        ]);
    }

    /**
     * Record a stage as completed in stage_details JSON.
     */
    protected function recordCompletedStage(StockScan $scan, string $stage): void
    {
        $details = $scan->stage_details ?? [];
        $completed = $details['stages_completed'] ?? [];
        if (!in_array($stage, $completed)) {
            $completed[] = $stage;
        }
        $details['stages_completed'] = $completed;
        $scan->stage_details = $details;
    }

    /**
     * Format a uniform JSON status response for web polling.
     */
    public function formatStatusResponse(StockScan $scan, string $message, bool $success = true): array
    {
        $details = $scan->stage_details ?? [];
        $completedStages = $details['stages_completed'] ?? [];

        $stagesList = [];
        $allStageKeys = array_keys(StockScan::STAGES);
        $currentIdx = array_search($scan->execution_stage, $allStageKeys);

        foreach (StockScan::STAGES as $key => $title) {
            $stageStatus = 'pending';
            if (in_array($key, $completedStages)) {
                $stageStatus = 'done';
            } elseif ($scan->execution_stage === $key) {
                if ($scan->scan_status === 'failed') {
                    $stageStatus = 'failed';
                } elseif ($scan->scan_status === 'blocked') {
                    $stageStatus = 'blocked';
                } else {
                    $stageStatus = 'in_progress';
                }
            }

            $stagesList[] = [
                'stage_key' => $key,
                'title' => $title,
                'status' => $stageStatus,
            ];
        }

        // Calculate progress percentage
        $progressPct = 0;
        if ($scan->scan_status === 'completed') {
            $progressPct = 100;
        } elseif ($scan->execution_stage === StockScan::STAGE_4_MARKET_DATA_COLLECTION && $scan->total_batches > 0) {
            // Stage 4 accounts for roughly 15% to 50% of overall work
            $batchProgress = $scan->current_batch / $scan->total_batches;
            $progressPct = (int) round(15 + ($batchProgress * 35));
        } elseif ($scan->execution_stage === StockScan::STAGE_8_METHOD_1 && !empty($details['method1_fno_total_batches'])) {
            $m1Ratio = min(1.0, ((int) ($details['method1_fno_batch'] ?? 0)) / (int) $details['method1_fno_total_batches']);
            $progressPct = (int) round(54 + ($m1Ratio * 7));
        } else {
            $progressPct = (int) round((max(0, (int) $currentIdx) / count(StockScan::STAGES)) * 100);
        }

        return [
            'success' => $success,
            'message' => $message,
            'scan_id' => $scan->id,
            'scan_reference' => $scan->scan_reference,
            'scan_status' => $scan->scan_status,
            'execution_stage' => $scan->execution_stage,
            'stage_label' => StockScan::STAGES[$scan->execution_stage] ?? $scan->execution_stage,
            'current_batch' => $scan->current_batch,
            'total_batches' => $scan->total_batches,
            'processed_symbols' => $scan->processed_symbols_count,
            'total_symbols' => $scan->total_symbols_count,
            'progress_percentage' => min(100, $progressPct),
            'is_completed' => in_array($scan->scan_status, ['completed', 'failed', 'blocked']) && $scan->execution_stage === StockScan::STAGE_13_COMPLETED,
            'market_direction' => $scan->market_direction,
            'error_message' => $scan->error_message,
            'stages' => $stagesList,
        ];
    }

    /**
     * Cache quotes on local disk for the given scan.
     */
    public function getCachedQuotes(int $scanId): array
    {
        $path = "scan_cache/{$scanId}_quotes.json";
        if (Storage::disk('local')->exists($path)) {
            $content = Storage::disk('local')->get($path);
            return json_decode($content, true) ?: [];
        }
        return [];
    }

    public function saveCachedQuotes(int $scanId, array $quotes): void
    {
        $path = "scan_cache/{$scanId}_quotes.json";
        $existing = $this->getCachedQuotes($scanId);
        $merged = array_merge($existing, $quotes);
        Storage::disk('local')->put($path, json_encode($merged));
    }

    protected function persistBreadthSnapshots(int $scanId, string $universeType, array $snapshots): void
    {
        $batch = [];
        $now = Carbon::now('Asia/Kolkata');

        $symbols = array_column($snapshots, 'symbol');
        $stocks = Stock::whereIn('symbol', $symbols)->pluck('id', 'symbol')->all();

        foreach ($snapshots as $snap) {
            $batch[] = [
                'stock_scan_id' => $scanId,
                'universe_type' => $universeType,
                'stock_id' => $stocks[$snap['symbol']] ?? null,
                'symbol' => $snap['symbol'],
                'last_price' => $snap['last_price'],
                'day_change' => $snap['day_change'],
                'change_percentage' => $snap['change_percentage'],
                'direction' => $snap['direction'],
                'retrieved_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (count($batch) >= 100) {
                ScanBreadthSnapshot::insert($batch);
                $batch = [];
            }
        }

        if (count($batch) > 0) {
            ScanBreadthSnapshot::insert($batch);
        }
    }

    protected function persistMethodResult(int $scanId, int $methodNumber, array $result): void
    {
        ScanMethodResult::updateOrCreate(
            [
                'stock_scan_id' => $scanId,
                'method_number' => $methodNumber,
            ],
            [
                'status' => $result['status'],
                'selected_count' => $result['selected_count'],
                'candidate_count' => $result['candidate_count'],
                'rejection_count' => $result['rejection_count'],
                'explanation' => $result['explanation'],
            ]
        );

        // Delete any existing candidates for this scan and method to ensure idempotency on retry
        ScanCandidate::where('stock_scan_id', $scanId)
            ->where('method_number', $methodNumber)
            ->delete();

        $now = Carbon::now('Asia/Kolkata');
        $batch = [];

        foreach ($result['candidates'] as $cand) {
            $stockId = $cand['stock_id'];
            if (!$stockId && !empty($cand['symbol'])) {
                $st = Stock::where('symbol', $cand['symbol'])->first();
                $stockId = $st ? $st->id : null;
            }

            if (!$stockId) {
                continue;
            }

            $batch[] = [
                'stock_scan_id' => $scanId,
                'method_number' => $methodNumber,
                'stock_id' => $stockId,
                'sector_id' => $cand['sector_id'] ?? null,
                'ranking' => $cand['ranking'] ?? 0,
                'price_change_percentage' => $cand['price_change_percentage'] ?? null,
                'oi_change_percentage' => $cand['oi_change_percentage'] ?? null,
                'eligibility_status' => $cand['eligibility_status'] ?? 'ELIGIBLE',
                'rejection_reason' => $cand['rejection_reason'] ?? null,
                'selected' => !empty($cand['selected']),
                'metadata' => isset($cand['metadata']) ? json_encode($cand['metadata']) : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if (!empty($batch)) {
            ScanCandidate::insert($batch);
        }
    }

    protected function persistSectorSnapshots(int $scanId, array $snapshots): void
    {
        // Delete any existing snapshots for this scan to ensure idempotency on retry
        SectorSnapshot::where('stock_scan_id', $scanId)->delete();

        $now = Carbon::now('Asia/Kolkata');
        $batch = [];

        foreach ($snapshots as $snap) {
            $sectorId = $snap['sector_id'] ?? (isset($snap['sector']) && is_object($snap['sector']) ? $snap['sector']->id : null);
            $batch[] = [
                'stock_scan_id' => $scanId,
                'sector_id' => $sectorId,
                'index_symbol' => $snap['index_symbol'] ?? '',
                'last_price' => $snap['last_price'] ?? null,
                'day_change' => $snap['day_change'] ?? null,
                'change_percentage' => $snap['change_percentage'] ?? null,
                'ranking' => $snap['ranking'] ?? null,
                'is_selected' => !empty($snap['is_selected']),
                'retrieved_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if (!empty($batch)) {
            SectorSnapshot::insert($batch);
        }
    }
}
