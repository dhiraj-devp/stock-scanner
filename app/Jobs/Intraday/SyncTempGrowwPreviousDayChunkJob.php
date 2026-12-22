<?php

namespace App\Jobs\Intraday;

use App\Jobs\Intraday\Middleware\RenewableWithoutOverlapping;
use App\Models\TempGrowwPrevDaySyncItem;
use App\Models\TempGrowwPrevDaySyncRun;
use App\Services\Intraday\RenewableLock;
use App\Services\Intraday\TempGrowwPreviousDaySyncService;
use DateTime;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

class SyncTempGrowwPreviousDayChunkJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const SOFT_BUDGET_SECONDS = 60;

    public const SAFETY_MARGIN_SECONDS = 15;

    /**
     * Bounded retries for transient API/network failures; soft-budget and
     * HTTP 429 cooldown releases call $this->release() without burning maxExceptions.
     */
    public int $maxExceptions = 5;

    /**
     * Strictly below worker timeout (--timeout=240) with room for Groww waits.
     */
    public int $timeout = 230;

    public int $runId;

    /** @var array<int, string> */
    public array $symbols;

    public int $chunkIndex;

    protected ?RenewableLock $overlapLease = null;

    /**
     * @param  array<int, string>  $symbols
     */
    public function __construct(int $runId, array $symbols, int $chunkIndex)
    {
        $this->runId = $runId;
        $this->symbols = array_values(array_unique(array_filter(array_map(
            fn ($s) => strtoupper(trim((string) $s)),
            $symbols
        ))));
        $this->chunkIndex = $chunkIndex;
        $this->onQueue('intraday');
    }

    public function retryUntil(): DateTime
    {
        return now()->addMinutes(45);
    }

    public function setOverlapLease(?RenewableLock $lease): void
    {
        $this->overlapLease = $lease;
    }

    public function middleware(): array
    {
        return [
            (new RenewableWithoutOverlapping("temp_groww_prev_day_sync_chunk_{$this->runId}_{$this->chunkIndex}"))
                ->shared()
                ->releaseAfter(10)
                ->expireAfter(260),
        ];
    }

    /**
     * Bounded exponential backoff (seconds) for transient worker retries.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [5, 15, 30, 60];
    }

    public function handle(TempGrowwPreviousDaySyncService $syncService): void
    {
        $jobStartedAt = microtime(true);

        if ($this->batch()?->cancelled()) {
            return;
        }

        $heartbeat = function (): void {
            if ($this->overlapLease !== null && $this->overlapLease->canRenew()) {
                $this->overlapLease->renewOrFail();
            }
        };

        $heartbeat();

        $result = $syncService->processChunk(
            runId: $this->runId,
            symbols: $this->symbols,
            heartbeat: $heartbeat,
            softBudgetSeconds: (float) self::SOFT_BUDGET_SECONDS,
            hardTimeoutSeconds: (float) $this->timeout,
            safetyMarginSeconds: (float) self::SAFETY_MARGIN_SECONDS,
            clockSeconds: null,
            startedAtSeconds: $jobStartedAt
        );

        if (! $result['completed']) {
            $cooldownRem = (float) ($result['cooldown_remaining_seconds'] ?? 0.0);
            $delay = $result['stop_reason'] === 'RATE_LIMITED'
                ? max(2, min(300, (int) ceil($cooldownRem) + 1))
                : 5;

            if ($this->job !== null) {
                $this->release($delay);

                return;
            }

            throw new RuntimeException(
                "Temp Groww previous-day sync chunk {$this->chunkIndex} paused ({$result['stop_reason']})."
            );
        }

        // Only retry on transient errors (5xx, timeouts, retryable auth); permanent errors are already recorded in staging.
        if (! empty($result['transient_errors'])) {
            $syms = implode(', ', array_slice(array_keys($result['transient_errors']), 0, 5));
            throw new RuntimeException(
                "Temp Groww previous-day sync chunk {$this->chunkIndex} encountered transient failure(s) for [{$syms}]."
            );
        }
    }

    public function failed(?Throwable $exception = null): void
    {
        $msg = $exception ? substr($exception->getMessage(), 0, 500) : 'Chunk job exceeded retry budget.';
        $pending = TempGrowwPrevDaySyncItem::where('sync_run_id', $this->runId)
            ->whereIn('symbol', $this->symbols)
            ->where('status', TempGrowwPrevDaySyncItem::STATUS_PENDING)
            ->get();

        foreach ($pending as $item) {
            $item->update([
                'status' => TempGrowwPrevDaySyncItem::STATUS_FAILED,
                'error_reason' => $item->error_reason ?: $msg,
            ]);
        }

        $run = TempGrowwPrevDaySyncRun::find($this->runId);
        if ($run) {
            app(TempGrowwPreviousDaySyncService::class)->refreshRunCounts($run);
        }
    }
}
