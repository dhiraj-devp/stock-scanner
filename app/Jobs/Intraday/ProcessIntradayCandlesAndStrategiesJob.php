<?php

namespace App\Jobs\Intraday;

use App\Jobs\Intraday\Middleware\RenewableWithoutOverlapping;
use App\Models\IntradayAutomationLog;
use App\Models\IntradayTradingSession;
use App\Services\Intraday\IncompleteInitializationException;
use App\Services\Intraday\IntradaySessionManager;
use App\Services\Intraday\IntradaySignalProcessor;
use App\Services\Intraday\RenewableLock;
use Carbon\Carbon;
use DateTime;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Throwable;

class ProcessIntradayCandlesAndStrategiesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $maxExceptions = 3;
    public int $timeout = 240;

    public string $tradingDate;
    public string $asOfTimeIst;
    protected ?RenewableLock $overlapLease = null;

    public function __construct(?string $tradingDate = null, ?string $asOfTimeIst = null)
    {
        $now = Carbon::now('Asia/Kolkata');
        $this->tradingDate = $tradingDate ?: $now->toDateString();
        $this->asOfTimeIst = $asOfTimeIst ?: $now->format('Y-m-d H:i:s');
        $this->onQueue('intraday');
    }

    public function retryUntil(): DateTime
    {
        return now()->addMinutes(15);
    }

    public function setOverlapLease(?RenewableLock $lease): void
    {
        $this->overlapLease = $lease;
    }

    public function middleware(): array
    {
        return [
            (new RenewableWithoutOverlapping('intraday_cycle_' . $this->tradingDate))->shared()->releaseAfter(10)->expireAfter(270),
        ];
    }

    public function backoff(): array
    {
        return [10, 30];
    }

    public function handle(IntradaySessionManager $sessionManager, IntradaySignalProcessor $processor): void
    {
        $jobStartedAt = microtime(true);
        $asOf = Carbon::parse($this->asOfTimeIst, 'Asia/Kolkata');
        $slot = $asOf->format('H:i');

        // Wait cleanly without consuming maxExceptions if initialization is actively running
        if ($this->job !== null && IntradaySessionManager::isInitializationLockHeld($this->tradingDate)) {
            $this->release(15);
            return;
        }

        $log = IntradayAutomationLog::create([
            'intraday_session_id' => IntradayTradingSession::where('trading_date', $this->tradingDate)->value('id'),
            'trading_date' => $this->tradingDate,
            'job_type' => 'INTRADAY_CANDLE_AND_STRATEGY_CYCLE',
            'scheduled_slot' => $slot,
            'scheduled_time' => $asOf,
            'actual_start_at' => Carbon::now('Asia/Kolkata'),
            'status' => 'RUNNING',
            'retry_count' => max(0, $this->attempts() - 1),
        ]);

        try {
            $session = $sessionManager->requireInitializedSession($this->tradingDate, true);
            $log->update(['intraday_session_id' => $session->id]);

            $heartbeat = ($this->overlapLease !== null && $this->overlapLease->canRenew())
                ? fn () => $this->overlapLease->renewOrFail()
                : null;

            $result = $processor->processCycle(
                $session,
                $asOf,
                null,
                null,
                $heartbeat,
                (float) $this->timeout,
                15.0,
                75.0,
                null,
                $jobStartedAt
            );

            if (($result['status'] ?? '') === 'PAUSED') {
                if (($result['stop_reason'] ?? '') === 'AUTH_REQUIRED') {
                    throw new \RuntimeException('Groww authentication required during intraday candle/strategy cycle.');
                }

                $cooldownRem = (float) ($result['cooldown_remaining_seconds'] ?? 0.0);
                $delay = ($result['stop_reason'] ?? '') === 'RATE_LIMITED'
                    ? max(2, min(120, (int) ceil($cooldownRem) + 1))
                    : 2;

                $log->update([
                    'status' => 'RETRYING',
                    'completed_at' => Carbon::now('Asia/Kolkata'),
                    'error_message' => "Candle collection paused ({$result['stop_reason']}); releasing for resume in {$delay}s.",
                    'payload' => [
                        'stop_reason' => $result['stop_reason'] ?? null,
                        'cooldown_remaining_seconds' => $cooldownRem,
                        'stored_candles' => $result['candles']['stored'] ?? 0,
                        'skipped_existing' => $result['candles']['skipped_existing'] ?? 0,
                    ],
                ]);

                if ($this->job !== null) {
                    $this->release($delay);
                }

                return;
            }

            $log->update([
                'status' => $result['status'] === 'SKIPPED' ? 'SKIPPED' : 'COMPLETED',
                'completed_at' => Carbon::now('Asia/Kolkata'),
                'payload' => [
                    'stored_candles' => $result['candles']['stored'] ?? 0,
                    'skipped_existing' => $result['candles']['skipped_existing'] ?? 0,
                    'strategy_1' => $result['strategy_1']['status'] ?? null,
                    'strategy_2' => $result['strategy_2']['status'] ?? null,
                    'strategy_3' => $result['strategy_3']['status'] ?? null,
                    'matching' => $result['matching']['status'] ?? null,
                ],
            ]);
        } catch (IncompleteInitializationException $e) {
            if ($this->job !== null && IntradaySessionManager::isInitializationLockHeld($this->tradingDate)) {
                $log->update([
                    'status' => 'RETRYING',
                    'completed_at' => Carbon::now('Asia/Kolkata'),
                    'error_message' => 'Waiting for active session initialization to finish.',
                ]);
                $this->release(15);
                return;
            }

            $log->update([
                'status' => 'FAILED',
                'completed_at' => Carbon::now('Asia/Kolkata'),
                'error_message' => $e->getMessage(),
            ]);
            throw $e;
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
