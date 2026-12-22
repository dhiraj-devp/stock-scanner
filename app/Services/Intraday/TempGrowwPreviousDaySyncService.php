<?php

namespace App\Services\Intraday;

use App\Jobs\Intraday\SyncTempGrowwPreviousDayChunkJob;
use App\Models\IntradayPreviousDayLevel;
use App\Models\IntradayTradingSession;
use App\Models\MarketHoliday;
use App\Models\TempGrowwPrevDaySyncItem;
use App\Models\TempGrowwPrevDaySyncRun;
use App\Services\MarketData\GrowwMarketDataProvider;
use App\Services\MarketData\MarketDataService;
use App\Services\MarketData\UniverseManager;
use App\Services\StockScanner\ScannerLogger;
use Carbon\Carbon;
use Illuminate\Bus\Batch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class TempGrowwPreviousDaySyncService
{
    public const CHUNK_SIZE = 25;

    public const DISPATCH_LOCK_KEY = 'temp_groww_prev_day_sync_dispatch_lock';

    protected UniverseManager $universeManager;

    protected MarketDataService $marketDataService;

    protected GrowwMarketDataProvider $growwProvider;

    protected ScannerLogger $logger;

    public function __construct(
        ?UniverseManager $universeManager = null,
        ?MarketDataService $marketDataService = null,
        ?GrowwMarketDataProvider $growwProvider = null,
        ?ScannerLogger $logger = null
    ) {
        $this->universeManager = $universeManager ?? app(UniverseManager::class);
        $this->growwProvider = $growwProvider ?? app(GrowwMarketDataProvider::class);
        $this->marketDataService = $marketDataService ?? new MarketDataService($this->growwProvider);
        $this->logger = $logger ?? app(ScannerLogger::class);
    }

    /**
     * Resolve the exact expected previous NSE trading date strictly before $tradingDate,
     * skipping Saturdays, Sundays, and configured NSE trading holidays.
     *
     * @param  array<string, bool>|null  $holidaySet
     */
    public function resolveExpectedPreviousTradingDate(string $tradingDate, ?array $holidaySet = null): string
    {
        $baseDate = Carbon::parse($tradingDate, 'Asia/Kolkata')->startOfDay();
        $holidays = $holidaySet ?? $this->loadHolidaySetBefore($baseDate->toDateString());

        $cursor = $baseDate->copy()->subDay();
        for ($i = 0; $i < 30; $i++) {
            $dateStr = $cursor->toDateString();
            if (! $cursor->isWeekend() && ! isset($holidays[$dateStr])) {
                return $dateStr;
            }
            $cursor->subDay();
        }

        throw new RuntimeException("Unable to resolve a valid previous NSE trading date within 30 days before {$baseDate->toDateString()}.");
    }

    /**
     * Dispatch a fresh chunked synchronization run if no run is currently active.
     * Only worker jobs perform data fetching and atomic table replacement.
     *
     * @return array{started: bool, already_running: bool, status: string, message: string, run: ?array<string, mixed>}
     */
    public function startRun(
        string $triggerSource,
        ?int $userId = null,
        ?string $tradingDate = null
    ): array {
        $lock = Cache::lock(self::DISPATCH_LOCK_KEY, 15);
        if (! $lock->get()) {
            $active = $this->getLatestActiveRun();

            return [
                'started' => false,
                'already_running' => true,
                'status' => 'ALREADY_RUNNING',
                'message' => 'A previous-day synchronization dispatch is already in progress.',
                'run' => $active ? $this->formatRunSummary($active) : null,
            ];
        }

        try {
            $activeRun = $this->reconcileAndFindActiveRun();
            if ($activeRun !== null) {
                return [
                    'started' => false,
                    'already_running' => true,
                    'status' => 'ALREADY_RUNNING',
                    'message' => "Synchronization run [{$activeRun->run_uuid}] is already {$activeRun->status}.",
                    'run' => $this->formatRunSummary($activeRun),
                ];
            }

            $nowIst = Carbon::now('Asia/Kolkata');
            $resolvedTradingDate = $tradingDate
                ? Carbon::parse($tradingDate, 'Asia/Kolkata')->toDateString()
                : $nowIst->toDateString();

            $constituents = $this->universeManager->getFnoConstituents();
            $symbolStockIds = [];
            foreach ($constituents as $constituent) {
                $sym = strtoupper(trim((string) ($constituent->symbol ?? '')));
                if ($sym === '' || array_key_exists($sym, $symbolStockIds)) {
                    continue;
                }
                $symbolStockIds[$sym] = $constituent->stock_id ? (int) $constituent->stock_id : null;
            }

            if (empty($symbolStockIds)) {
                return [
                    'started' => false,
                    'already_running' => false,
                    'status' => 'FAILED',
                    'message' => 'No active F&O stocks found in market_universes. Existing previous-day levels preserved.',
                    'run' => null,
                ];
            }

            $expectedPreviousDate = $this->resolveExpectedPreviousTradingDate($resolvedTradingDate);
            $symbols = array_keys($symbolStockIds);

            $run = TempGrowwPrevDaySyncRun::create([
                'run_uuid' => (string) Str::uuid(),
                'trigger_source' => strtoupper(trim($triggerSource)),
                'triggered_by_user_id' => $userId,
                'trading_date' => $resolvedTradingDate,
                'previous_trading_date' => $expectedPreviousDate,
                'status' => TempGrowwPrevDaySyncRun::STATUS_QUEUED,
                'total_symbols' => count($symbols),
                'success_count' => 0,
                'failed_count' => 0,
                'pending_count' => count($symbols),
                'committed_count' => 0,
                'started_at' => $nowIst,
            ]);

            $insertNow = $nowIst->copy()->timezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i:s');
            $stagingRows = [];
            foreach ($symbolStockIds as $sym => $stockId) {
                $stagingRows[] = [
                    'sync_run_id' => $run->id,
                    'trading_date' => $resolvedTradingDate,
                    'stock_id' => $stockId,
                    'symbol' => $sym,
                    'status' => TempGrowwPrevDaySyncItem::STATUS_PENDING,
                    'attempts' => 0,
                    'created_at' => $insertNow,
                    'updated_at' => $insertNow,
                ];
            }

            foreach (array_chunk($stagingRows, 100) as $chunkRows) {
                TempGrowwPrevDaySyncItem::insert($chunkRows);
            }

            $chunks = array_chunk($symbols, self::CHUNK_SIZE);
            $jobs = [];
            foreach ($chunks as $idx => $chunkSymbols) {
                $jobs[] = new SyncTempGrowwPreviousDayChunkJob($run->id, $chunkSymbols, $idx);
            }

            $runId = $run->id;
            $batch = Bus::batch($jobs)
                ->name("temp_groww_prev_day_sync_{$run->run_uuid}")
                ->onQueue('intraday')
                ->allowFailures()
                ->finally(function (Batch $batch) use ($runId): void {
                    app(self::class)->finalizeRun($runId, $batch);
                })
                ->dispatch();

            // Reload before writing batch_id in case sync queue driver already finalized the run inline
            $freshRun = $run->fresh();
            if ($freshRun !== null && empty($freshRun->batch_id)) {
                TempGrowwPrevDaySyncRun::where('id', $run->id)->update(['batch_id' => $batch->id]);
            }

            $latest = $run->fresh() ?? $run;

            return [
                'started' => true,
                'already_running' => false,
                'status' => $latest->status,
                'message' => "Queued Groww previous-day sync [{$latest->run_uuid}] for ".count($symbols).' active F&O symbol(s).',
                'run' => $this->formatRunSummary($latest),
            ];
        } finally {
            try {
                $lock->release();
            } catch (Throwable) {
                // Ignore lock cleanup errors
            }
        }
    }

    /**
     * Fetch, validate, and stage fresh 1-day Groww candles for a 25-symbol chunk.
     *
     * @param  array<int, string>  $symbols
     * @return array{
     *     completed: bool,
     *     stop_reason: ?string,
     *     cooldown_remaining_seconds: float,
     *     transient_errors: array<string, string>,
     *     permanent_errors: array<string, string>,
     *     processed_valid: int
     * }
     */
    public function processChunk(
        int $runId,
        array $symbols,
        ?callable $heartbeat = null,
        ?float $softBudgetSeconds = null,
        ?float $hardTimeoutSeconds = null,
        float $safetyMarginSeconds = 15.0,
        ?callable $clockSeconds = null,
        ?float $startedAtSeconds = null
    ): array {
        $run = TempGrowwPrevDaySyncRun::find($runId);
        if (! $run || in_array($run->status, [TempGrowwPrevDaySyncRun::STATUS_COMPLETED, TempGrowwPrevDaySyncRun::STATUS_FAILED], true)) {
            return [
                'completed' => true,
                'stop_reason' => null,
                'cooldown_remaining_seconds' => 0.0,
                'transient_errors' => [],
                'permanent_errors' => [],
                'processed_valid' => 0,
            ];
        }

        if ($run->status === TempGrowwPrevDaySyncRun::STATUS_QUEUED) {
            $run->update(['status' => TempGrowwPrevDaySyncRun::STATUS_RUNNING]);
        }

        $nowFn = $clockSeconds ?? static fn (): float => microtime(true);
        $startedAt = $startedAtSeconds ?? (float) $nowFn();
        $targetSymbols = array_values(array_unique(array_filter(array_map(
            fn ($s) => strtoupper(trim((string) $s)),
            $symbols
        ))));

        $items = TempGrowwPrevDaySyncItem::where('sync_run_id', $run->id)
            ->whereIn('symbol', $targetSymbols)
            ->get()
            ->keyBy(fn (TempGrowwPrevDaySyncItem $item) => strtoupper(trim((string) $item->symbol)));

        $pendingSymbols = [];
        foreach ($targetSymbols as $sym) {
            $item = $items->get($sym);
            if ($item && $item->status === TempGrowwPrevDaySyncItem::STATUS_PENDING) {
                $pendingSymbols[] = $sym;
            }
        }

        if (empty($pendingSymbols)) {
            return [
                'completed' => true,
                'stop_reason' => null,
                'cooldown_remaining_seconds' => 0.0,
                'transient_errors' => [],
                'permanent_errors' => [],
                'processed_valid' => 0,
            ];
        }

        $this->marketDataService->preloadGrowwSymbols($pendingSymbols, 'CASH', 'NSE');
        $tradingDate = Carbon::parse($run->trading_date, 'Asia/Kolkata')->toDateString();
        $expectedPreviousDate = $run->previous_trading_date
            ? Carbon::parse($run->previous_trading_date, 'Asia/Kolkata')->toDateString()
            : $this->resolveExpectedPreviousTradingDate($tradingDate);

        $holidaySet = $this->loadHolidaySetBefore($tradingDate);
        $windowStart = Carbon::parse($expectedPreviousDate, 'Asia/Kolkata')->subDays(7)->startOfDay();
        $windowEnd = Carbon::parse($tradingDate, 'Asia/Kolkata')->endOfDay();

        $maxSingleBlocking = $this->marketDataService->getMaxSingleRequestBlockingSeconds();
        $budgetMode = ($softBudgetSeconds !== null || $hardTimeoutSeconds !== null);

        $transientErrors = [];
        $permanentErrors = [];
        $processedValid = 0;
        $tokenRefreshedInChunk = false;

        foreach ($pendingSymbols as $symbol) {
            if ($heartbeat !== null) {
                $heartbeat();
            }

            $elapsed = max(0.0, (float) $nowFn() - $startedAt);

            if ($softBudgetSeconds !== null && $elapsed >= $softBudgetSeconds) {
                $this->refreshRunCounts($run);

                return [
                    'completed' => false,
                    'stop_reason' => 'SOFT_BUDGET_EXCEEDED',
                    'cooldown_remaining_seconds' => 0.0,
                    'transient_errors' => $transientErrors,
                    'permanent_errors' => $permanentErrors,
                    'processed_valid' => $processedValid,
                ];
            }

            if ($hardTimeoutSeconds !== null && ($hardTimeoutSeconds - $elapsed) < ($maxSingleBlocking + $safetyMarginSeconds)) {
                $this->refreshRunCounts($run);

                return [
                    'completed' => false,
                    'stop_reason' => 'INSUFFICIENT_TIME_MARGIN',
                    'cooldown_remaining_seconds' => 0.0,
                    'transient_errors' => $transientErrors,
                    'permanent_errors' => $permanentErrors,
                    'processed_valid' => $processedValid,
                ];
            }

            if ($budgetMode) {
                $cooldownRem = $this->marketDataService->getCooldownRemainingSeconds();
                if (
                    $cooldownRem > 0.5
                    || ($cooldownRem > 0.0 && $softBudgetSeconds !== null && ($elapsed + $cooldownRem) >= $softBudgetSeconds)
                    || ($cooldownRem > 0.0 && $hardTimeoutSeconds !== null && ($hardTimeoutSeconds - $elapsed - $cooldownRem) < ($maxSingleBlocking + $safetyMarginSeconds))
                ) {
                    $this->refreshRunCounts($run);

                    return [
                        'completed' => false,
                        'stop_reason' => 'RATE_LIMITED',
                        'cooldown_remaining_seconds' => $cooldownRem,
                        'transient_errors' => $transientErrors,
                        'permanent_errors' => $permanentErrors,
                        'processed_valid' => $processedValid,
                    ];
                }
            }

            /** @var TempGrowwPrevDaySyncItem $item */
            $item = $items->get($symbol);
            $item->attempts = $item->attempts + 1;

            $mapping = $this->marketDataService->resolveInstrumentMapping($symbol, 'CASH', 'NSE');
            if (! $mapping['success']) {
                $msg = $this->redact((string) ($mapping['message'] ?? "Missing Groww instrument mapping for {$symbol}."));
                $item->update([
                    'status' => TempGrowwPrevDaySyncItem::STATUS_FAILED,
                    'error_reason' => $msg,
                    'attempts' => $item->attempts,
                    'retrieved_at' => Carbon::now('Asia/Kolkata'),
                ]);
                $permanentErrors[$symbol] = $msg;

                continue;
            }

            $res = $this->marketDataService->fetchDailyCandles($symbol, $windowStart, $windowEnd, $heartbeat);
            if ($heartbeat !== null) {
                $heartbeat();
            }

            // Handle HTTP 401 / AUTH_REQUIRED using the existing Groww lock-protected token refresh flow
            if (! $res['success'] && ($res['status'] ?? '') === 'AUTH_REQUIRED' && ! $tokenRefreshedInChunk) {
                $tokenRefreshedInChunk = true;
                $this->growwProvider->refreshCredentialsFromStore();
                $tokenCheck = $this->growwProvider->checkTokenStatus($heartbeat);

                if (! empty($tokenCheck['valid'])) {
                    $res = $this->marketDataService->fetchDailyCandles($symbol, $windowStart, $windowEnd, $heartbeat);
                    if ($heartbeat !== null) {
                        $heartbeat();
                    }
                } else {
                    $authMsg = $this->redact((string) ($tokenCheck['message'] ?? 'Groww authentication required.'));
                    if (! empty($tokenCheck['retryable'])) {
                        $item->update([
                            'error_reason' => $authMsg,
                            'attempts' => $item->attempts,
                            'retrieved_at' => Carbon::now('Asia/Kolkata'),
                        ]);
                        $transientErrors[$symbol] = $authMsg;
                    } else {
                        $item->update([
                            'status' => TempGrowwPrevDaySyncItem::STATUS_FAILED,
                            'error_reason' => $authMsg,
                            'attempts' => $item->attempts,
                            'retrieved_at' => Carbon::now('Asia/Kolkata'),
                        ]);
                        $permanentErrors[$symbol] = $authMsg;
                    }

                    continue;
                }
            }

            if (! $res['success']) {
                $status = (string) ($res['status'] ?? 'ERROR');
                $msg = $this->redact((string) ($res['message'] ?? 'Unknown Groww API error.'));

                if ($status === 'RATE_LIMITED') {
                    $cooldownRem = max(1.0, $this->marketDataService->getCooldownRemainingSeconds());
                    $this->refreshRunCounts($run);

                    return [
                        'completed' => false,
                        'stop_reason' => 'RATE_LIMITED',
                        'cooldown_remaining_seconds' => $cooldownRem,
                        'transient_errors' => $transientErrors,
                        'permanent_errors' => $permanentErrors,
                        'processed_valid' => $processedValid,
                    ];
                }

                if (in_array($status, ['MISSING_INSTRUMENT', 'INVALID_SYMBOL', 'INVALID_PAYLOAD', 'INVALID_CANDLE_DATA', 'AUTH_REQUIRED'], true)) {
                    $item->update([
                        'status' => TempGrowwPrevDaySyncItem::STATUS_FAILED,
                        'error_reason' => $msg,
                        'attempts' => $item->attempts,
                        'retrieved_at' => Carbon::now('Asia/Kolkata'),
                    ]);
                    $permanentErrors[$symbol] = $msg;
                } else {
                    $item->update([
                        'error_reason' => $msg,
                        'attempts' => $item->attempts,
                        'retrieved_at' => Carbon::now('Asia/Kolkata'),
                    ]);
                    $transientErrors[$symbol] = $msg;
                }

                continue;
            }

            $validation = $this->validateCandleForPreviousDate(
                $symbol,
                $item->symbol,
                $res['candles'] ?? [],
                $tradingDate,
                $expectedPreviousDate,
                $holidaySet
            );

            if (! $validation['valid']) {
                $msg = (string) $validation['reason'];
                $item->update([
                    'status' => TempGrowwPrevDaySyncItem::STATUS_FAILED,
                    'error_reason' => $msg,
                    'attempts' => $item->attempts,
                    'retrieved_at' => Carbon::now('Asia/Kolkata'),
                ]);
                $permanentErrors[$symbol] = $msg;

                continue;
            }

            $candle = $validation['candle'];
            $item->update([
                'trading_date' => $tradingDate,
                'previous_trading_date' => $candle['candle_start_at']->copy()->timezone('Asia/Kolkata')->toDateString(),
                'previous_open' => $candle['open'],
                'previous_high' => (float) $candle['high'],
                'previous_low' => (float) $candle['low'],
                'previous_close' => (float) $candle['close'],
                'previous_volume' => isset($candle['volume']) ? (int) $candle['volume'] : null,
                'source' => 'GROWW_HISTORICAL_1DAY',
                'status' => TempGrowwPrevDaySyncItem::STATUS_VALID,
                'error_reason' => null,
                'attempts' => $item->attempts,
                'retrieved_at' => Carbon::now('Asia/Kolkata'),
            ]);
            $processedValid++;
        }

        $this->refreshRunCounts($run);

        return [
            'completed' => true,
            'stop_reason' => null,
            'cooldown_remaining_seconds' => 0.0,
            'transient_errors' => $transientErrors,
            'permanent_errors' => $permanentErrors,
            'processed_valid' => $processedValid,
        ];
    }

    /**
     * Validate a full run's staged dataset and atomically replace intraday_previous_day_levels
     * inside a single transaction ONLY when 100% of active F&O symbols are valid.
     */
    public function finalizeRun(int $runId, ?Batch $batch = null): void
    {
        $lock = Cache::lock("temp_groww_prev_day_sync_finalize_{$runId}", 30);
        if (! $lock->get()) {
            return;
        }

        try {
            $run = TempGrowwPrevDaySyncRun::find($runId);
            if (! $run || in_array($run->status, [TempGrowwPrevDaySyncRun::STATUS_COMPLETED, TempGrowwPrevDaySyncRun::STATUS_FAILED], true)) {
                return;
            }

            // Convert any lingering PENDING staging records to FAILED once batch finishes
            TempGrowwPrevDaySyncItem::where('sync_run_id', $run->id)
                ->where('status', TempGrowwPrevDaySyncItem::STATUS_PENDING)
                ->get()
                ->each(function (TempGrowwPrevDaySyncItem $pendingItem): void {
                    $pendingItem->update([
                        'status' => TempGrowwPrevDaySyncItem::STATUS_FAILED,
                        'error_reason' => $pendingItem->error_reason ?: 'Synchronization chunk did not complete for this symbol.',
                    ]);
                });

            $this->refreshRunCounts($run);
            $run->refresh();

            $freshBatch = $batch?->fresh() ?? $batch;
            if ($freshBatch && ($freshBatch->cancelled() || $freshBatch->hasFailures()) && $run->failed_count === 0) {
                $run->update([
                    'status' => TempGrowwPrevDaySyncRun::STATUS_FAILED,
                    'error_message' => "Batch [{$freshBatch->id}] reported {$freshBatch->failedJobs} failed chunk(s). Existing previous-day levels preserved.",
                    'completed_at' => Carbon::now('Asia/Kolkata'),
                ]);

                return;
            }

            $validation = $this->validateStagedItemsForReplacement($run);
            if (! $validation['valid']) {
                $run->update([
                    'status' => TempGrowwPrevDaySyncRun::STATUS_FAILED,
                    'error_message' => $validation['reason'].' Existing previous-day levels preserved.',
                    'completed_at' => Carbon::now('Asia/Kolkata'),
                ]);

                $this->logger->warning('INTRADAY_DATA', "Temp Groww previous-day sync [{$run->run_uuid}] failed validation: {$validation['reason']}", [
                    'stage' => 'TEMP_GROWW_PREV_DAY_SYNC',
                    'summary' => [
                        'run_uuid' => $run->run_uuid,
                        'total' => $run->total_symbols,
                        'success_count' => $run->success_count,
                        'failed_count' => $run->failed_count,
                    ],
                ]);

                return;
            }

            $items = $validation['items'];
            $tradingDate = Carbon::parse($run->trading_date, 'Asia/Kolkata')->toDateString();
            $existingSession = IntradayTradingSession::where('trading_date', $tradingDate)->first();
            $appTz = config('app.timezone', 'UTC');
            $nowFormatted = Carbon::now('Asia/Kolkata')->timezone($appTz)->format('Y-m-d H:i:s');

            $insertRows = [];
            foreach ($items as $item) {
                $retrievedFormatted = $item->retrieved_at
                    ? Carbon::parse($item->retrieved_at, 'Asia/Kolkata')->timezone($appTz)->format('Y-m-d H:i:s')
                    : $nowFormatted;

                $insertRows[] = [
                    'intraday_session_id' => $existingSession?->id,
                    'trading_date' => $tradingDate,
                    'stock_id' => $item->stock_id,
                    'symbol' => strtoupper(trim((string) $item->symbol)),
                    'previous_trading_date' => Carbon::parse($item->previous_trading_date, 'Asia/Kolkata')->toDateString(),
                    'previous_high' => (float) $item->previous_high,
                    'previous_low' => (float) $item->previous_low,
                    'source' => $item->source ?: 'GROWW_HISTORICAL_1DAY',
                    'retrieved_at' => $retrievedFormatted,
                    'created_at' => $nowFormatted,
                    'updated_at' => $nowFormatted,
                ];
            }

            DB::transaction(function () use ($insertRows, $run): void {
                // Use transactional DELETE (never MySQL DDL TRUNCATE) so full replacement stays atomic
                IntradayPreviousDayLevel::query()->delete();

                foreach (array_chunk($insertRows, 100) as $chunk) {
                    IntradayPreviousDayLevel::insert($chunk);
                }

                $run->update([
                    'status' => TempGrowwPrevDaySyncRun::STATUS_COMPLETED,
                    'committed_count' => count($insertRows),
                    'error_message' => null,
                    'completed_at' => Carbon::now('Asia/Kolkata'),
                ]);
            });

            $this->logger->info('INTRADAY_DATA', "Temp Groww previous-day sync [{$run->run_uuid}] replaced table atomically with ".count($insertRows).' record(s).', [
                'stage' => 'TEMP_GROWW_PREV_DAY_SYNC',
                'summary' => [
                    'run_uuid' => $run->run_uuid,
                    'trading_date' => $tradingDate,
                    'previous_trading_date' => $run->previous_trading_date,
                    'committed_count' => count($insertRows),
                ],
            ]);
        } catch (Throwable $e) {
            $safeMsg = $this->redact($e->getMessage());
            TempGrowwPrevDaySyncRun::where('id', $runId)->update([
                'status' => TempGrowwPrevDaySyncRun::STATUS_FAILED,
                'error_message' => "Atomic replacement failed: {$safeMsg}. Existing previous-day levels preserved.",
                'completed_at' => Carbon::now('Asia/Kolkata'),
            ]);
            $this->logger->warning('INTRADAY_DATA', "Temp Groww previous-day sync [{$runId}] threw error during finalization: {$safeMsg}", [
                'stage' => 'TEMP_GROWW_PREV_DAY_SYNC',
            ]);
        } finally {
            try {
                $lock->release();
            } catch (Throwable) {
                // Ignore
            }
        }
    }

    /**
     * Strictly verify staged dataset completeness, uniqueness, date consistency, and OHLC sanity
     * before allowing full-table replacement.
     *
     * @param  array<int, string>|null  $requiredSymbolsOverride
     * @return array{valid: bool, reason: string, items: Collection<int, TempGrowwPrevDaySyncItem>}
     */
    public function validateStagedItemsForReplacement(
        TempGrowwPrevDaySyncRun $run,
        ?array $requiredSymbolsOverride = null
    ): array {
        $requiredSymbols = $requiredSymbolsOverride !== null
            ? array_values(array_unique(array_filter(array_map(fn ($s) => strtoupper(trim((string) $s)), $requiredSymbolsOverride))))
            : $this->universeManager->getFnoConstituents()
                ->pluck('symbol')
                ->map(fn ($s) => strtoupper(trim((string) $s)))
                ->filter()
                ->unique()
                ->values()
                ->all();

        if (empty($requiredSymbols)) {
            return ['valid' => false, 'reason' => 'Active F&O universe is empty.', 'items' => collect()];
        }

        $items = TempGrowwPrevDaySyncItem::where('sync_run_id', $run->id)
            ->orderBy('id')
            ->get();

        if ($items->isEmpty()) {
            return ['valid' => false, 'reason' => 'Staging dataset is empty.', 'items' => collect()];
        }

        $runTradingDate = Carbon::parse($run->trading_date, 'Asia/Kolkata')->toDateString();
        $expectedPrevDate = $run->previous_trading_date
            ? Carbon::parse($run->previous_trading_date, 'Asia/Kolkata')->toDateString()
            : null;

        $seen = [];
        foreach ($items as $item) {
            $sym = strtoupper(trim((string) $item->symbol));
            if ($sym === '') {
                return ['valid' => false, 'reason' => 'Staged row contains empty symbol.', 'items' => collect()];
            }
            if (isset($seen[$sym])) {
                return ['valid' => false, 'reason' => "Duplicate staged symbol detected: {$sym}.", 'items' => collect()];
            }
            $seen[$sym] = true;

            if ($item->status !== TempGrowwPrevDaySyncItem::STATUS_VALID) {
                return [
                    'valid' => false,
                    'reason' => "Staging contains incomplete/failed symbol [{$sym}] (status={$item->status}).",
                    'items' => collect(),
                ];
            }

            $itemDate = Carbon::parse($item->trading_date, 'Asia/Kolkata')->toDateString();
            if ($itemDate !== $runTradingDate) {
                return [
                    'valid' => false,
                    'reason' => "Inconsistent trading_date on [{$sym}] ({$itemDate} != {$runTradingDate}).",
                    'items' => collect(),
                ];
            }

            $itemPrevDate = $item->previous_trading_date
                ? Carbon::parse($item->previous_trading_date, 'Asia/Kolkata')->toDateString()
                : null;
            if ($itemPrevDate === null || $itemPrevDate >= $runTradingDate || ($expectedPrevDate !== null && $itemPrevDate !== $expectedPrevDate)) {
                return [
                    'valid' => false,
                    'reason' => "Invalid previous_trading_date on [{$sym}] ({$itemPrevDate}).",
                    'items' => collect(),
                ];
            }

            if (
                $item->previous_high === null
                || $item->previous_low === null
                || $item->previous_close === null
                || (float) $item->previous_high <= 0.0
                || (float) $item->previous_low <= 0.0
                || (float) $item->previous_close <= 0.0
                || (float) $item->previous_high < (float) $item->previous_low
                || ($item->previous_open !== null && (float) $item->previous_open <= 0.0)
            ) {
                return [
                    'valid' => false,
                    'reason' => "Invalid OHLC values on staged symbol [{$sym}].",
                    'items' => collect(),
                ];
            }
        }

        $missingRequired = array_values(array_diff($requiredSymbols, array_keys($seen)));
        if (! empty($missingRequired)) {
            $sample = implode(', ', array_slice($missingRequired, 0, 5));

            return [
                'valid' => false,
                'reason' => count($missingRequired)." required F&O symbol(s) missing from staging [{$sample}].",
                'items' => collect(),
            ];
        }

        if (count($seen) !== count($requiredSymbols)) {
            return [
                'valid' => false,
                'reason' => 'Staged symbol set does not match required active F&O universe.',
                'items' => collect(),
            ];
        }

        return [
            'valid' => true,
            'reason' => 'All staged records validated.',
            'items' => $items,
        ];
    }

    public function refreshRunCounts(TempGrowwPrevDaySyncRun $run): void
    {
        $counts = TempGrowwPrevDaySyncItem::where('sync_run_id', $run->id)
            ->selectRaw('status, COUNT(*) as cnt')
            ->groupBy('status')
            ->pluck('cnt', 'status');

        $valid = (int) ($counts[TempGrowwPrevDaySyncItem::STATUS_VALID] ?? 0);
        $failed = (int) ($counts[TempGrowwPrevDaySyncItem::STATUS_FAILED] ?? 0);
        $pending = (int) ($counts[TempGrowwPrevDaySyncItem::STATUS_PENDING] ?? 0);

        $run->update([
            'success_count' => $valid,
            'failed_count' => $failed,
            'pending_count' => $pending,
        ]);
    }

    public function getLatestStatusPayload(): array
    {
        $latest = TempGrowwPrevDaySyncRun::latest('id')->first();
        if ($latest !== null && in_array($latest->status, [TempGrowwPrevDaySyncRun::STATUS_QUEUED, TempGrowwPrevDaySyncRun::STATUS_RUNNING], true)) {
            $this->reconcileAndFindActiveRun();
            $latest = $latest->fresh();
        }

        return [
            'active_run_exists' => $latest !== null && in_array($latest->status, [TempGrowwPrevDaySyncRun::STATUS_QUEUED, TempGrowwPrevDaySyncRun::STATUS_RUNNING], true),
            'table_count' => IntradayPreviousDayLevel::count(),
            'run' => $latest ? $this->formatRunSummary($latest, true) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function formatRunSummary(TempGrowwPrevDaySyncRun $run, bool $includeFailures = false): array
    {
        $total = max(0, (int) $run->total_symbols);
        $done = (int) $run->success_count + (int) $run->failed_count;
        $progress = $total > 0 ? (int) min(100, round(($done / $total) * 100)) : 0;

        $payload = [
            'run_uuid' => $run->run_uuid,
            'trigger_source' => $run->trigger_source,
            'trading_date' => $run->trading_date,
            'previous_trading_date' => $run->previous_trading_date,
            'status' => $run->status,
            'total_symbols' => $total,
            'success_count' => (int) $run->success_count,
            'failed_count' => (int) $run->failed_count,
            'pending_count' => (int) $run->pending_count,
            'committed_count' => (int) $run->committed_count,
            'progress_percent' => $progress,
            'error_message' => $run->error_message,
            'started_at' => $run->started_at?->copy()->timezone('Asia/Kolkata')->format('Y-m-d H:i:s'),
            'completed_at' => $run->completed_at?->copy()->timezone('Asia/Kolkata')->format('Y-m-d H:i:s'),
        ];

        if ($includeFailures) {
            $payload['failed_items'] = TempGrowwPrevDaySyncItem::where('sync_run_id', $run->id)
                ->where('status', TempGrowwPrevDaySyncItem::STATUS_FAILED)
                ->orderBy('symbol')
                ->get(['symbol', 'error_reason', 'attempts'])
                ->map(fn (TempGrowwPrevDaySyncItem $item) => [
                    'symbol' => $item->symbol,
                    'error_reason' => $item->error_reason ?: 'Unknown error',
                    'attempts' => (int) $item->attempts,
                ])
                ->values()
                ->all();
        }

        return $payload;
    }

    /**
     * @param  array<int, array<string, mixed>>  $candles
     * @param  array<string, bool>  $holidaySet
     * @return array{valid: bool, candle?: array<string, mixed>, reason?: string}
     */
    protected function validateCandleForPreviousDate(
        string $requestedSymbol,
        string $stagedSymbol,
        array $candles,
        string $tradingDate,
        string $expectedPreviousDate,
        array $holidaySet
    ): array {
        if (strtoupper(trim($requestedSymbol)) !== strtoupper(trim($stagedSymbol))) {
            return ['valid' => false, 'reason' => "Symbol mismatch ({$requestedSymbol} != {$stagedSymbol})."];
        }

        if (empty($candles)) {
            return ['valid' => false, 'reason' => 'Groww historical endpoint returned empty candles array.'];
        }

        $matching = [];
        foreach ($candles as $candle) {
            if (! isset($candle['candle_start_at'])) {
                continue;
            }
            $candleDate = $candle['candle_start_at']->copy()->timezone('Asia/Kolkata');
            $candleDateStr = $candleDate->toDateString();

            if ($candleDateStr >= $tradingDate || $candleDate->isWeekend() || isset($holidaySet[$candleDateStr])) {
                continue;
            }

            if ($candleDateStr !== $expectedPreviousDate) {
                continue;
            }

            $open = $candle['open'] ?? null;
            $high = (float) ($candle['high'] ?? 0.0);
            $low = (float) ($candle['low'] ?? 0.0);
            $close = (float) ($candle['close'] ?? 0.0);

            if ($high <= 0.0 || $low <= 0.0 || $close <= 0.0 || $high < $low) {
                return ['valid' => false, 'reason' => "Invalid high/low/close values returned for {$expectedPreviousDate}."];
            }

            if ($open !== null && (float) $open <= 0.0) {
                return ['valid' => false, 'reason' => "Non-positive daily open value returned for {$expectedPreviousDate}."];
            }

            $matching[] = $candle;
        }

        if (empty($matching)) {
            return [
                'valid' => false,
                'reason' => "No valid daily candle found for expected previous trading date {$expectedPreviousDate}.",
            ];
        }

        usort($matching, fn ($a, $b) => $b['candle_start_at']->timestamp <=> $a['candle_start_at']->timestamp);

        return ['valid' => true, 'candle' => $matching[0]];
    }

    protected function getLatestActiveRun(): ?TempGrowwPrevDaySyncRun
    {
        return TempGrowwPrevDaySyncRun::whereIn('status', [
            TempGrowwPrevDaySyncRun::STATUS_QUEUED,
            TempGrowwPrevDaySyncRun::STATUS_RUNNING,
        ])->latest('id')->first();
    }

    protected function reconcileAndFindActiveRun(): ?TempGrowwPrevDaySyncRun
    {
        $active = $this->getLatestActiveRun();
        if (! $active) {
            return null;
        }

        if (! empty($active->batch_id)) {
            try {
                $batch = Bus::findBatch($active->batch_id);
                if ($batch && ($batch->finished() || $batch->cancelled())) {
                    $this->finalizeRun($active->id, $batch);
                    $fresh = $active->fresh();
                    if ($fresh && in_array($fresh->status, [TempGrowwPrevDaySyncRun::STATUS_COMPLETED, TempGrowwPrevDaySyncRun::STATUS_FAILED], true)) {
                        return null;
                    }
                }
            } catch (Throwable) {
                // Keep active state on transient inspection failure
            }
        }

        return $active;
    }

    /**
     * @return array<string, bool>
     */
    protected function loadHolidaySetBefore(string $tradingDate): array
    {
        return MarketHoliday::where('is_trading_holiday', true)
            ->whereDate('holiday_date', '<', $tradingDate)
            ->pluck('holiday_date')
            ->mapWithKeys(fn ($d) => [Carbon::parse($d, 'Asia/Kolkata')->toDateString() => true])
            ->all();
    }

    protected function redact(string $message): string
    {
        $redacted = $this->logger->redactSensitiveData($message);

        return is_string($redacted) ? $redacted : 'Sensitive error details redacted.';
    }
}
