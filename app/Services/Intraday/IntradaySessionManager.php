<?php

namespace App\Services\Intraday;

use App\Console\Commands\IntradayRecover;
use App\Models\IntradayAutomationLog;
use App\Models\IntradayPreviousDayLevel;
use App\Models\IntradaySelectionSnapshot;
use App\Models\IntradaySelectionSnapshotItem;
use App\Models\IntradayTradingSession;
use App\Models\MarketHoliday;
use App\Models\ScanCandidate;
use App\Models\ScanLock;
use App\Models\ScanSetting;
use App\Models\StockScan;
use App\Services\MarketData\UniverseManager;
use App\Services\StockScanner\ScannerLogger;
use App\Services\StockScanner\StockScanOrchestrator;
use Carbon\Carbon;
use Illuminate\Cache\NoLock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class IntradaySessionManager
{
    public const VALID_SLOTS = ['09:20', '09:25', '09:30'];

    public const DIRECTION_MODE_SYNC_0930 = 'SYNC_SCHEDULED_SCANS_LOCK_0930';
    public const DIRECTION_MODE_FIXED_0920 = 'FIXED_FIRST_SCAN_0920';
    public const DIRECTION_MODE_REFRESH_5MIN = 'REFRESH_EVERY_5_MIN';

    protected PreviousTradingDayLevelService $levelService;
    protected ScannerLogger $logger;
    protected UniverseManager $universeManager;

    public function __construct(
        ?PreviousTradingDayLevelService $levelService = null,
        ?ScannerLogger $logger = null,
        ?UniverseManager $universeManager = null
    ) {
        $this->levelService = $levelService ?? app(PreviousTradingDayLevelService::class);
        $this->logger = $logger ?? app(ScannerLogger::class);
        $this->universeManager = $universeManager ?? app(UniverseManager::class);
    }

    /**
     * Check if a given IST date is a valid NSE trading day (Mon-Fri and not in market_holidays).
     */
    public function isValidTradingDay(string|Carbon $date): array
    {
        $dt = ($date instanceof Carbon ? $date->copy() : Carbon::parse($date, 'Asia/Kolkata'))->timezone('Asia/Kolkata');
        $dateStr = $dt->toDateString();

        if ($dt->isWeekend()) {
            return ['valid' => false, 'reason' => "Weekend ({$dt->englishDayOfWeek}): NSE markets closed."];
        }

        $holiday = MarketHoliday::whereDate('holiday_date', $dateStr)->where('is_trading_holiday', true)->first();
        if ($holiday) {
            return ['valid' => false, 'reason' => "NSE Trading Holiday: {$holiday->description}."];
        }

        return ['valid' => true, 'reason' => null];
    }

    /**
     * Initialize (or return existing) intraday trading session for the given trading date and sync previous day levels.
     */
    public function initializeSession(
        ?string $tradingDate = null,
        ?array $injectedDailyCandles = null,
        ?callable $heartbeat = null
    ): IntradayTradingSession {
        if ($heartbeat !== null) {
            $heartbeat();
        }
        $now = Carbon::now('Asia/Kolkata');
        $dateStr = $tradingDate ?: $now->toDateString();
        $directionMode = (string) ScanSetting::get('intraday_market_direction_mode', self::DIRECTION_MODE_SYNC_0930);

        $tradingDayCheck = $this->isValidTradingDay($dateStr);
        if (!$tradingDayCheck['valid']) {
            return IntradayTradingSession::updateOrCreate(
                ['trading_date' => $dateStr],
                [
                    'session_status' => IntradayTradingSession::STATUS_SKIPPED,
                    'direction_mode' => $directionMode,
                    'status_reason' => $tradingDayCheck['reason'],
                    'strategy_1_status' => 'SKIPPED',
                    'strategy_2_status' => 'SKIPPED',
                    'strategy_3_status' => 'SKIPPED',
                    'matching_status' => 'SKIPPED',
                ]
            );
        }

        $session = IntradayTradingSession::firstOrCreate(
            ['trading_date' => $dateStr],
            [
                'session_status' => IntradayTradingSession::STATUS_WAITING,
                'direction_mode' => $directionMode,
            ]
        );

        if ($heartbeat !== null) {
            $this->levelService->syncForSession($session, $injectedDailyCandles, $heartbeat);
        } else {
            $this->levelService->syncForSession($session, $injectedDailyCandles);
        }

        $check = $this->checkInitializationPrerequisite($dateStr, $session->fresh(), false);
        if (!$check['levels_ready']) {
            if ($session->session_status !== IntradayTradingSession::STATUS_COMPLETED) {
                $session->update([
                    'session_status' => IntradayTradingSession::STATUS_FAILED,
                    'status_reason' => $check['reason'],
                    'error_message' => $check['reason'],
                ]);
            }

            throw new IncompleteInitializationException($check['reason']);
        }

        if ($session->session_status !== IntradayTradingSession::STATUS_COMPLETED) {
            $session->update([
                'session_status' => IntradayTradingSession::STATUS_RUNNING,
                'started_at' => $session->started_at ?? $now,
                'status_reason' => null,
                'error_message' => null,
            ]);
        }

        return $session->fresh();
    }

    /**
     * Check whether previous trading-day levels exist for every active F&O constituent (and session state if required).
     *
     * @return array{ready: bool, levels_ready: bool, required_count: int, present_count: int, missing_symbols: array<int, string>, session: ?IntradayTradingSession, reason: string}
     */
    public function checkInitializationPrerequisite(
        string $tradingDate,
        ?IntradayTradingSession $session = null,
        bool $requireActiveSessionStatus = true
    ): array {
        $dateStr = Carbon::parse($tradingDate, 'Asia/Kolkata')->toDateString();
        $session ??= IntradayTradingSession::where('trading_date', $dateStr)->first();

        $requiredSymbols = $this->universeManager->getFnoConstituents()
            ->pluck('symbol')
            ->map(fn ($s) => strtoupper(trim((string) $s)))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $existingSymbols = IntradayPreviousDayLevel::where('trading_date', $dateStr)
            ->pluck('symbol')
            ->map(fn ($s) => strtoupper(trim((string) $s)))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $missing = array_values(array_diff($requiredSymbols, $existingSymbols));
        $levelsReady = !empty($requiredSymbols) && empty($missing);

        $sessionReady = !$requireActiveSessionStatus
            || ($session !== null && in_array($session->session_status, [
                IntradayTradingSession::STATUS_RUNNING,
                IntradayTradingSession::STATUS_COMPLETED,
            ], true));

        $ready = $levelsReady && $sessionReady;

        $reason = '';
        if (!$ready) {
            if (empty($requiredSymbols)) {
                $reason = "Session initialization incomplete for {$dateStr}: F&O universe has no active symbols.";
            } elseif (!empty($missing)) {
                $sample = implode(', ', array_slice($missing, 0, 5));
                $suffix = count($missing) > 5 ? ' (+' . (count($missing) - 5) . ' more)' : '';
                $reason = "Session initialization incomplete for {$dateStr}: missing previous trading-day levels for " . count($missing) . " F&O symbol(s) [{$sample}{$suffix}]. Retry after initialization completes.";
            } elseif ($session === null) {
                $reason = "Session for {$dateStr} has not been initialized yet. Retry after initialization completes.";
            } else {
                $reason = "Session for {$dateStr} is not initialized (status: {$session->session_status}). Retry after initialization completes.";
            }
        }

        return [
            'ready' => $ready,
            'levels_ready' => $levelsReady,
            'required_count' => count($requiredSymbols),
            'present_count' => count($existingSymbols),
            'missing_symbols' => $missing,
            'session' => $session,
            'reason' => $reason,
        ];
    }

    /**
     * Enforce that the trading session and all required previous-day levels are initialized before execution.
     * Never invokes initializeSession() or syncForSession().
     *
     * @throws IncompleteInitializationException
     */
    public function requireInitializedSession(string $tradingDate, bool $allowHolidaySkip = false): IntradayTradingSession
    {
        $dateStr = Carbon::parse($tradingDate, 'Asia/Kolkata')->toDateString();

        if ($allowHolidaySkip) {
            $tradingDayCheck = $this->isValidTradingDay($dateStr);
            if (!$tradingDayCheck['valid']) {
                $directionMode = (string) ScanSetting::get('intraday_market_direction_mode', self::DIRECTION_MODE_SYNC_0930);
                return IntradayTradingSession::updateOrCreate(
                    ['trading_date' => $dateStr],
                    [
                        'session_status' => IntradayTradingSession::STATUS_SKIPPED,
                        'direction_mode' => $directionMode,
                        'status_reason' => $tradingDayCheck['reason'],
                        'strategy_1_status' => 'SKIPPED',
                        'strategy_2_status' => 'SKIPPED',
                        'strategy_3_status' => 'SKIPPED',
                        'matching_status' => 'SKIPPED',
                    ]
                );
            }
        }

        $check = $this->checkInitializationPrerequisite($dateStr, null, true);
        if (!$check['ready'] || $check['session'] === null) {
            throw new IncompleteInitializationException($check['reason']);
        }

        return $check['session'];
    }

    /**
     * Detect whether the shared initialization overlap lock is currently held for $tradingDate.
     */
    public static function isInitializationLockHeld(string $tradingDate): bool
    {
        $dateStr = Carbon::parse($tradingDate, 'Asia/Kolkata')->toDateString();
        $lock = Cache::lock(IntradayRecover::INIT_OVERLAP_KEY_PREFIX . $dateStr, 5);
        if ($lock instanceof NoLock) {
            return false;
        }

        if ($lock->get()) {
            $lock->release();
            return false;
        }

        return true;
    }

    /**
     * Assert previous-day levels for a given session are complete before candle/strategy evaluation.
     *
     * @throws IncompleteInitializationException
     */
    public function assertPreviousDayLevelsReady(IntradayTradingSession $session): void
    {
        $dateStr = Carbon::parse($session->trading_date, 'Asia/Kolkata')->toDateString();
        $check = $this->checkInitializationPrerequisite($dateStr, $session, true);
        if (!$check['ready']) {
            throw new IncompleteInitializationException($check['reason']);
        }
    }

    /**
     * Execute one of the three scheduled stock-selection slots (09:20, 09:25, 09:30) safely.
     * Preserves existing StockScan, ScanLock, and creates an immutable snapshot at 09:30.
     *
     * @return array{status: string, message: string, stock_scan: ?StockScan, snapshot: ?IntradaySelectionSnapshot}
     */
    public function runScheduledStockSelection(
        string $slot,
        ?string $tradingDate = null,
        ?StockScanOrchestrator $orchestrator = null,
        ?array $injectedQuotes = null,
        ?array $injectedSectorIndexQuotes = null,
        ?array $injectedContractOi = null,
        int $lockWaitSeconds = 120,
        ?callable $heartbeat = null
    ): array {
        if (!in_array($slot, self::VALID_SLOTS, true)) {
            throw new \InvalidArgumentException("Invalid scheduled stock-selection slot '{$slot}'. Allowed: 09:20, 09:25, 09:30.");
        }

        $now = Carbon::now('Asia/Kolkata');
        $dateStr = $tradingDate ?: $now->toDateString();
        $scheduledTime = Carbon::parse("{$dateStr} {$slot}:00", 'Asia/Kolkata');

        $tradingDayCheck = $this->isValidTradingDay($dateStr);
        if (!$tradingDayCheck['valid']) {
            IntradayAutomationLog::create([
                'trading_date' => $dateStr,
                'job_type' => 'STOCK_SELECTION_SCAN',
                'scheduled_slot' => $slot,
                'scheduled_time' => $scheduledTime,
                'actual_start_at' => $now,
                'completed_at' => $now,
                'status' => 'SKIPPED',
                'error_message' => $tradingDayCheck['reason'],
            ]);

            return [
                'status' => 'SKIPPED',
                'message' => $tradingDayCheck['reason'],
                'stock_scan' => null,
                'snapshot' => null,
            ];
        }

        // Prevent duplicate completed execution for this (trading_date, scheduled_slot)
        $existingCompleted = StockScan::whereDate('scan_date', $dateStr)
            ->where('scan_type', 'cron')
            ->where('scheduled_slot', $slot)
            ->where('scan_status', 'completed')
            ->first();

        if ($existingCompleted) {
            $session = IntradayTradingSession::where('trading_date', $dateStr)->first();
            if ($session && empty($session->market_direction)) {
                $this->syncSessionDirectionFromScan($session, $existingCompleted, $slot);
            }

            $snapshot = $slot === '09:30'
                ? $this->ensureImmutableFinalSnapshot($dateStr, $existingCompleted, $session)
                : null;

            return [
                'status' => 'ALREADY_COMPLETED',
                'message' => "Scheduled scan for {$dateStr} slot {$slot} already completed ({$existingCompleted->scan_reference}).",
                'stock_scan' => $existingCompleted,
                'snapshot' => $snapshot,
            ];
        }

        // Serialize against any active ScanLock without weakening concurrency protection
        $waitDeadline = time() + max(0, $lockWaitSeconds);
        while (ScanLock::isActive('stock_scanner_scan')) {
            if ($lockWaitSeconds <= 0 || time() >= $waitDeadline) {
                throw new ScanLockBusyException(
                    "Timed out waiting for active ScanLock before scheduled slot {$slot}. Please retry once the active scan completes."
                );
            }
            if ($heartbeat !== null) {
                $heartbeat();
            }
            sleep(2);
        }

        if ($heartbeat !== null) {
            $heartbeat();
        }

        try {
            $session = $this->requireInitializedSession($dateStr, false);
        } catch (IncompleteInitializationException $e) {
            IntradayAutomationLog::create([
                'intraday_session_id' => IntradayTradingSession::where('trading_date', $dateStr)->value('id'),
                'trading_date' => $dateStr,
                'job_type' => 'STOCK_SELECTION_SCAN',
                'scheduled_slot' => $slot,
                'scheduled_time' => $scheduledTime,
                'actual_start_at' => Carbon::now('Asia/Kolkata'),
                'completed_at' => Carbon::now('Asia/Kolkata'),
                'status' => 'FAILED',
                'error_message' => $e->getMessage(),
            ]);
            throw $e;
        }
        $autoLog = IntradayAutomationLog::create([
            'intraday_session_id' => $session->id,
            'trading_date' => $dateStr,
            'job_type' => 'STOCK_SELECTION_SCAN',
            'scheduled_slot' => $slot,
            'scheduled_time' => $scheduledTime,
            'actual_start_at' => Carbon::now('Asia/Kolkata'),
            'status' => 'RUNNING',
        ]);

        try {
            $orch = $orchestrator ?? app(StockScanOrchestrator::class);
            // Match scheduled ScanLock TTL (330s) to RunScheduledStockScanJob overlap expiry (< DB_QUEUE_RETRY_AFTER=420s)
            $scan = $heartbeat !== null
                ? $orch->execute('cron', $injectedQuotes, $injectedSectorIndexQuotes, $injectedContractOi, 330, $heartbeat)
                : $orch->execute('cron', $injectedQuotes, $injectedSectorIndexQuotes, $injectedContractOi, 330);

            $scan->update([
                'scan_date' => $dateStr,
                'scheduled_slot' => $slot,
                'scheduled_at' => $scheduledTime,
            ]);

            if ($scan->scan_status !== 'completed') {
                $autoLog->update([
                    'stock_scan_id' => $scan->id,
                    'status' => strtoupper((string) $scan->scan_status),
                    'completed_at' => Carbon::now('Asia/Kolkata'),
                    'error_message' => $scan->error_message ?: $scan->final_market_reason,
                ]);

                return [
                    'status' => strtoupper((string) $scan->scan_status),
                    'message' => $scan->error_message ?: ($scan->final_market_reason ?: "Scan ended with status {$scan->scan_status}"),
                    'stock_scan' => $scan,
                    'snapshot' => null,
                ];
            }

            // Sync intraday market direction from scheduled StockScan according to mode
            $this->syncSessionDirectionFromScan($session, $scan, $slot);

            // Create immutable 09:30 snapshot on Run 3
            $snapshot = null;
            if ($slot === '09:30') {
                if ($heartbeat !== null) {
                    $heartbeat();
                }
                $snapshot = $this->ensureImmutableFinalSnapshot($dateStr, $scan, $session);
            }

            $autoLog->update([
                'stock_scan_id' => $scan->id,
                'status' => 'COMPLETED',
                'completed_at' => Carbon::now('Asia/Kolkata'),
                'payload' => [
                    'scan_reference' => $scan->scan_reference,
                    'market_direction' => $scan->market_direction,
                    'snapshot_id' => $snapshot?->id,
                ],
            ]);

            return [
                'status' => 'COMPLETED',
                'message' => "Scheduled scan slot {$slot} completed ({$scan->scan_reference}).",
                'stock_scan' => $scan,
                'snapshot' => $snapshot,
            ];
        } catch (Throwable $e) {
            $autoLog->update([
                'status' => 'FAILED',
                'completed_at' => Carbon::now('Asia/Kolkata'),
                'error_message' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Create the immutable 09:30 stock-selection snapshot once per trading date.
     * Never overwrites an existing immutable snapshot.
     */
    public function ensureImmutableFinalSnapshot(
        string $tradingDate,
        StockScan $scan,
        ?IntradayTradingSession $session = null
    ): IntradaySelectionSnapshot {
        return DB::transaction(function () use ($tradingDate, $scan, $session) {
            $existing = IntradaySelectionSnapshot::where('trading_date', $tradingDate)->first();
            if ($existing) {
                return $existing;
            }

            $sessionId = $session?->id ?? IntradayTradingSession::where('trading_date', $tradingDate)->value('id');

            $snapshot = IntradaySelectionSnapshot::create([
                'intraday_session_id' => $sessionId,
                'trading_date' => $tradingDate,
                'stock_scan_id' => $scan->id,
                'scheduled_slot' => '09:30',
                'market_direction' => $scan->market_direction,
                'is_immutable' => true,
                'locked_at' => Carbon::now('Asia/Kolkata'),
                'metadata' => [
                    'scan_reference' => $scan->scan_reference,
                    'final_market_reason' => $scan->final_market_reason,
                ],
            ]);

            $selectedCandidates = ScanCandidate::with(['stock', 'sector'])
                ->where('stock_scan_id', $scan->id)
                ->where('selected', true)
                ->get();

            foreach ($selectedCandidates as $cand) {
                $sym = strtoupper(trim((string) ($cand->stock?->symbol ?? '')));
                if ($sym === '') {
                    continue;
                }

                IntradaySelectionSnapshotItem::firstOrCreate(
                    [
                        'snapshot_id' => $snapshot->id,
                        'symbol' => $sym,
                        'method_number' => $cand->method_number,
                    ],
                    [
                        'stock_id' => $cand->stock_id,
                        'company_name' => $cand->stock?->company_name ?: $sym,
                        'sector_id' => $cand->sector_id,
                        'sector_name' => $cand->sector?->name,
                        'ranking' => $cand->ranking,
                        'price_change_percentage' => $cand->price_change_percentage,
                        'oi_change_percentage' => $cand->oi_change_percentage,
                    ]
                );
            }

            return $snapshot->load('items');
        });
    }

    protected function syncSessionDirectionFromScan(IntradayTradingSession $session, StockScan $scan, string $slot): void
    {
        $mode = $session->direction_mode ?: (string) ScanSetting::get('intraday_market_direction_mode', self::DIRECTION_MODE_SYNC_0930);

        if ($mode === self::DIRECTION_MODE_FIXED_0920 && !empty($session->market_direction) && $slot !== '09:20') {
            return;
        }

        // If snapshot already locked at 09:30, keep direction locked unless REFRESH_EVERY_5_MIN is explicitly configured
        if ($mode !== self::DIRECTION_MODE_REFRESH_5MIN && IntradaySelectionSnapshot::where('trading_date', $session->trading_date)->exists() && $slot !== '09:30') {
            return;
        }

        $session->update([
            'market_direction' => $scan->market_direction,
            'direction_source_scan_id' => $scan->id,
        ]);
    }
}
