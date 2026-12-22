<?php

namespace App\Jobs\Intraday;

use App\Jobs\Intraday\Middleware\RenewableWithoutOverlapping;
use App\Models\IntradayAutomationLog;
use App\Models\IntradayTradingSession;
use App\Services\Intraday\IncompleteInitializationException;
use App\Services\Intraday\IntradaySessionManager;
use App\Services\Intraday\PreviousTradingDayLevelService;
use App\Services\Intraday\RenewableLock;
use Carbon\Carbon;
use DateTime;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class SyncPreviousDayLevelsChunkJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const CHUNK_SIZE = 25;
    public const SOFT_BUDGET_SECONDS = 60;
    public const SAFETY_MARGIN_SECONDS = 15;

    /**
     * Allow genuine retries per chunk (e.g., transient 5xx); soft-budget and cooldown
     * releases call $this->release() directly and never consume $maxExceptions.
     */
    public int $maxExceptions = 5;

    /**
     * Must remain strictly below production worker timeout (--timeout=240) and
     * allow soft budget (60s) + max single Groww call (146s) + safety margin (15s).
     */
    public int $timeout = 230;

    public string $tradingDate;

    /** @var array<int, string> */
    public array $symbols;

    public int $chunkIndex;
    public ?int $automationLogId;

    protected ?RenewableLock $overlapLease = null;

    /**
     * @param array<int, string> $symbols
     */
    public function __construct(
        string $tradingDate,
        array $symbols,
        int $chunkIndex,
        ?int $automationLogId = null
    ) {
        $this->tradingDate = Carbon::parse($tradingDate, 'Asia/Kolkata')->toDateString();
        $this->symbols = array_values(array_unique(array_filter(array_map(
            fn ($s) => strtoupper(trim((string) $s)),
            $symbols
        ))));
        $this->chunkIndex = $chunkIndex;
        $this->automationLogId = $automationLogId;
        $this->onQueue('intraday');
    }

    public function retryUntil(): DateTime
    {
        return now()->addMinutes(60);
    }

    public function setOverlapLease(?RenewableLock $lease): void
    {
        $this->overlapLease = $lease;
    }

    public function middleware(): array
    {
        return [
            // Overlap expiry (260s) > job timeout (230s) and < DB_QUEUE_RETRY_AFTER (420s)
            (new RenewableWithoutOverlapping("intraday_init_chunk_{$this->tradingDate}_{$this->chunkIndex}"))
                ->shared()
                ->releaseAfter(10)
                ->expireAfter(260),
        ];
    }

    public function backoff(): array
    {
        return [15, 30, 60, 120];
    }

    public function handle(
        IntradaySessionManager $sessionManager,
        PreviousTradingDayLevelService $levelService
    ): void {
        $jobStartedAt = microtime(true);

        if ($this->batch()?->cancelled()) {
            return;
        }

        $tradingDayCheck = $sessionManager->isValidTradingDay($this->tradingDate);
        if (!$tradingDayCheck['valid']) {
            return;
        }

        $session = IntradayTradingSession::where('trading_date', $this->tradingDate)->first();
        if (!$session) {
            throw new IncompleteInitializationException(
                "Intraday session record missing for {$this->tradingDate} during chunk {$this->chunkIndex}."
            );
        }

        $batchId = (string) ($this->batchId ?? '');
        $heartbeat = function () use ($batchId): void {
            if ($this->overlapLease !== null && $this->overlapLease->canRenew()) {
                $this->overlapLease->renewOrFail();
            }
            if ($batchId !== '') {
                IntradaySessionManager::markInitializationBatchActive(
                    $this->tradingDate,
                    $batchId,
                    IntradaySessionManager::INIT_BATCH_MARKER_TTL_SECONDS
                );
            }
        };

        $heartbeat();

        try {
            $result = $levelService->syncSymbolsForSession(
                $session,
                $this->symbols,
                null,
                $heartbeat,
                (float) self::SOFT_BUDGET_SECONDS,
                (float) $this->timeout,
                (float) self::SAFETY_MARGIN_SECONDS,
                null,
                $jobStartedAt
            );

            if (!$result['completed']) {
                if (($result['stop_reason'] ?? '') === 'AUTH_REQUIRED') {
                    throw new IncompleteInitializationException(
                        "Initialization chunk {$this->chunkIndex} for {$this->tradingDate} aborted on Groww authentication error (AUTH_REQUIRED)."
                    );
                }

                $cooldownRem = (float) ($result['cooldown_remaining_seconds'] ?? 0.0);
                $delay = ($result['stop_reason'] ?? '') === 'RATE_LIMITED'
                    ? max(2, min(300, (int) ceil($cooldownRem) + 1))
                    : 2;

                if ($batchId !== '') {
                    IntradaySessionManager::markInitializationBatchActive(
                        $this->tradingDate,
                        $batchId,
                        max(IntradaySessionManager::INIT_BATCH_MARKER_TTL_SECONDS, $delay + 120)
                    );
                }

                if ($this->job !== null) {
                    // Release cleanly without consuming $maxExceptions
                    $this->release($delay);
                    return;
                }

                throw new IncompleteInitializationException(
                    "Initialization chunk {$this->chunkIndex} paused ({$result['stop_reason']}) outside queue worker context."
                );
            }

            if (!empty($result['missing'])) {
                $reasons = [];
                if (!empty($result['transient_errors'])) {
                    $syms = implode(', ', array_slice(array_keys($result['transient_errors']), 0, 5));
                    $reasons[] = count($result['transient_errors']) . " transient API/network error(s) [{$syms}]";
                }
                if (!empty($result['payload_errors'])) {
                    $syms = implode(', ', array_slice(array_keys($result['payload_errors']), 0, 5));
                    $reasons[] = count($result['payload_errors']) . " malformed/invalid candle payload(s) [{$syms}]";
                }
                if (!empty($result['empty_candle_symbols'])) {
                    $syms = implode(', ', array_slice($result['empty_candle_symbols'], 0, 5));
                    $reasons[] = count($result['empty_candle_symbols']) . " empty historical candle response(s) [{$syms}]";
                }
                if (!empty($result['missing_instruments'])) {
                    $syms = implode(', ', array_slice($result['missing_instruments'], 0, 5));
                    $reasons[] = count($result['missing_instruments']) . " missing instrument mapping(s) [{$syms}]";
                }
                if (!empty($result['no_data_symbols'])) {
                    $syms = implode(', ', array_slice($result['no_data_symbols'], 0, 5));
                    $reasons[] = count($result['no_data_symbols']) . " symbol(s) with no eligible prior trading day candle [{$syms}]";
                }

                $detail = !empty($reasons)
                    ? implode('; ', $reasons)
                    : (count($result['missing']) . ' symbol(s) [' . implode(', ', array_slice($result['missing'], 0, 5)) . ']');

                throw new IncompleteInitializationException(
                    "Chunk {$this->chunkIndex} for {$this->tradingDate} failed for {$detail}."
                );
            }
        } catch (Throwable $e) {
            if ($batchId !== '') {
                IntradaySessionManager::markInitializationBatchActive(
                    $this->tradingDate,
                    $batchId,
                    IntradaySessionManager::INIT_BATCH_MARKER_TTL_SECONDS
                );
            }
            if ($this->automationLogId) {
                IntradayAutomationLog::where('id', $this->automationLogId)->update([
                    'error_message' => $e->getMessage(),
                ]);
            }
            throw $e;
        }
    }
}
