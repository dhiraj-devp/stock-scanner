<?php

namespace App\Jobs\Intraday;

use App\Models\IntradayAutomationLog;
use App\Services\Intraday\IntradaySessionManager;
use App\Services\Intraday\IntradaySignalProcessor;
use Carbon\Carbon;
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

    public int $tries = 3;
    public int $timeout = 240;

    public string $tradingDate;
    public string $asOfTimeIst;

    public function __construct(?string $tradingDate = null, ?string $asOfTimeIst = null)
    {
        $now = Carbon::now('Asia/Kolkata');
        $this->tradingDate = $tradingDate ?: $now->toDateString();
        $this->asOfTimeIst = $asOfTimeIst ?: $now->format('Y-m-d H:i:s');
        $this->onQueue('intraday');
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('intraday_cycle_' . $this->tradingDate))->releaseAfter(10)->expireAfter(240),
        ];
    }

    public function backoff(): array
    {
        return [10, 30];
    }

    public function handle(IntradaySessionManager $sessionManager, IntradaySignalProcessor $processor): void
    {
        $asOf = Carbon::parse($this->asOfTimeIst, 'Asia/Kolkata');
        $slot = $asOf->format('H:i');

        $session = $sessionManager->initializeSession($this->tradingDate);

        $log = IntradayAutomationLog::create([
            'intraday_session_id' => $session->id,
            'trading_date' => $this->tradingDate,
            'job_type' => 'INTRADAY_CANDLE_AND_STRATEGY_CYCLE',
            'scheduled_slot' => $slot,
            'scheduled_time' => $asOf,
            'actual_start_at' => Carbon::now('Asia/Kolkata'),
            'status' => 'RUNNING',
            'retry_count' => max(0, $this->attempts() - 1),
        ]);

        try {
            $result = $processor->processCycle($session, $asOf);
            $log->update([
                'status' => $result['status'] === 'SKIPPED' ? 'SKIPPED' : 'COMPLETED',
                'completed_at' => Carbon::now('Asia/Kolkata'),
                'payload' => [
                    'stored_candles' => $result['candles']['stored'] ?? 0,
                    'strategy_1' => $result['strategy_1']['status'] ?? null,
                    'strategy_2' => $result['strategy_2']['status'] ?? null,
                    'strategy_3' => $result['strategy_3']['status'] ?? null,
                    'matching' => $result['matching']['status'] ?? null,
                ],
            ]);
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
