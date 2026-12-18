<?php

namespace App\Jobs\Intraday;

use App\Jobs\Intraday\Middleware\RenewableWithoutOverlapping;
use App\Models\IntradayAutomationLog;
use App\Models\IntradayTradingSession;
use App\Services\Intraday\IncompleteInitializationException;
use App\Services\Intraday\IntradaySessionManager;
use App\Services\Intraday\RenewableLock;
use Carbon\Carbon;
use DateTime;
use Illuminate\Bus\Batch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Bus;
use Throwable;

class InitializeIntradaySessionJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $maxExceptions = 3;
    public int $timeout = 180;
    public int $uniqueFor = 300;

    public string $tradingDate;
    protected ?RenewableLock $overlapLease = null;

    public function __construct(?string $tradingDate = null)
    {
        $this->tradingDate = $tradingDate ?: Carbon::now('Asia/Kolkata')->toDateString();
        $this->onQueue('intraday');
    }

    public function uniqueId(): string
    {
        return 'intraday_init_' . $this->tradingDate;
    }

    public function retryUntil(): DateTime
    {
        return now()->addMinutes(10);
    }

    public function setOverlapLease(?RenewableLock $lease): void
    {
        $this->overlapLease = $lease;
    }

    public function middleware(): array
    {
        return [
            (new RenewableWithoutOverlapping('intraday_init_' . $this->tradingDate))->shared()->releaseAfter(10)->expireAfter(210),
        ];
    }

    public function backoff(): array
    {
        return [15, 30];
    }

    public function handle(IntradaySessionManager $sessionManager): void
    {
        $now = Carbon::now('Asia/Kolkata');
        $dateStr = $this->tradingDate;

        $tradingDayCheck = $sessionManager->isValidTradingDay($dateStr);
        if (!$tradingDayCheck['valid']) {
            $session = $sessionManager->initializeSession($dateStr);
            IntradayAutomationLog::create([
                'intraday_session_id' => $session->id,
                'trading_date' => $dateStr,
                'job_type' => 'INTRADAY_SESSION_INIT',
                'scheduled_slot' => '09:15',
                'scheduled_time' => Carbon::parse($dateStr . ' 09:15:00', 'Asia/Kolkata'),
                'actual_start_at' => $now,
                'completed_at' => Carbon::now('Asia/Kolkata'),
                'status' => 'SKIPPED',
                'retry_count' => max(0, $this->attempts() - 1),
                'error_message' => $session->status_reason,
            ]);
            return;
        }

        if (IntradaySessionManager::hasActiveInitializationBatch($dateStr)) {
            return;
        }

        $log = IntradayAutomationLog::create([
            'trading_date' => $dateStr,
            'job_type' => 'INTRADAY_SESSION_INIT',
            'scheduled_slot' => '09:15',
            'scheduled_time' => Carbon::parse($dateStr . ' 09:15:00', 'Asia/Kolkata'),
            'actual_start_at' => $now,
            'status' => 'RUNNING',
            'retry_count' => max(0, $this->attempts() - 1),
        ]);

        try {
            if ($this->overlapLease !== null && $this->overlapLease->canRenew()) {
                $this->overlapLease->renewOrFail();
            }

            $prep = $sessionManager->prepareChunkedInitialization($dateStr);
            $session = $prep['session'];
            $log->update(['intraday_session_id' => $session->id]);

            if ($prep['required_count'] === 0) {
                if (!in_array($session->session_status, [
                    IntradayTradingSession::STATUS_COMPLETED,
                    IntradayTradingSession::STATUS_SKIPPED,
                ], true)) {
                    $session->update([
                        'session_status' => IntradayTradingSession::STATUS_FAILED,
                        'status_reason' => $prep['reason'],
                        'error_message' => $prep['reason'],
                    ]);
                }

                throw new IncompleteInitializationException($prep['reason']);
            }

            if ($prep['levels_ready']) {
                if (!in_array($session->session_status, [
                    IntradayTradingSession::STATUS_COMPLETED,
                    IntradayTradingSession::STATUS_SKIPPED,
                ], true)) {
                    $session->update([
                        'session_status' => IntradayTradingSession::STATUS_RUNNING,
                        'started_at' => $session->started_at ?? $now,
                        'status_reason' => null,
                        'error_message' => null,
                    ]);
                }

                IntradaySessionManager::clearInitializationBatchMarker($dateStr);
                $log->update([
                    'status' => 'COMPLETED',
                    'completed_at' => Carbon::now('Asia/Kolkata'),
                    'error_message' => null,
                    'payload' => [
                        'total_chunks' => 0,
                        'missing_at_start' => 0,
                        'present_count' => $prep['present_count'],
                        'required_count' => $prep['required_count'],
                    ],
                ]);
                return;
            }

            $chunks = array_chunk($prep['missing_symbols'], SyncPreviousDayLevelsChunkJob::CHUNK_SIZE);
            $logId = $log->id;
            $chunkJobs = [];

            foreach ($chunks as $chunkIndex => $chunkSymbols) {
                $chunkJobs[] = new SyncPreviousDayLevelsChunkJob($dateStr, $chunkSymbols, $chunkIndex, $logId);
            }

            $chunkCount = count($chunkJobs);
            $missingCount = count($prep['missing_symbols']);

            Bus::batch($chunkJobs)
                ->name("intraday_init_{$dateStr}")
                ->onQueue('intraday')
                ->allowFailures()
                ->before(static function (Batch $batch) use ($dateStr, $logId, $chunkCount, $missingCount): void {
                    IntradaySessionManager::markInitializationBatchActive(
                        $dateStr,
                        $batch->id,
                        IntradaySessionManager::INIT_BATCH_MARKER_TTL_SECONDS
                    );
                    IntradayAutomationLog::where('id', $logId)->update([
                        'payload' => [
                            'batch_id' => $batch->id,
                            'chunk_size' => SyncPreviousDayLevelsChunkJob::CHUNK_SIZE,
                            'total_chunks' => $chunkCount,
                            'missing_at_start' => $missingCount,
                        ],
                    ]);
                })
                ->finally(static function (Batch $batch) use ($dateStr, $logId): void {
                    app(IntradaySessionManager::class)->completeBatchInitialization($dateStr, $batch, $logId);
                })
                ->dispatch();
        } catch (Throwable $e) {
            $log->update([
                'status' => 'FAILED',
                'completed_at' => Carbon::now('Asia/Kolkata'),
                'error_message' => $e->getMessage(),
            ]);
            throw $e;
        }
    }
}
