<?php

namespace App\Jobs\Intraday;

use App\Models\IntradayAutomationLog;
use App\Services\Intraday\IntradaySessionFinalizer;
use App\Services\Intraday\IntradaySessionManager;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Throwable;

class FinalizeIntradaySessionJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 240;
    public int $uniqueFor = 300;

    public string $tradingDate;

    public function __construct(?string $tradingDate = null)
    {
        $this->tradingDate = $tradingDate ?: Carbon::now('Asia/Kolkata')->toDateString();
        $this->onQueue('intraday');
    }

    public function uniqueId(): string
    {
        return 'intraday_finalize_' . $this->tradingDate;
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('intraday_cycle_' . $this->tradingDate))->releaseAfter(10)->expireAfter(240),
        ];
    }

    public function backoff(): array
    {
        return [15, 30];
    }

    public function handle(IntradaySessionManager $sessionManager, IntradaySessionFinalizer $finalizer): void
    {
        $session = $sessionManager->initializeSession($this->tradingDate);
        $log = IntradayAutomationLog::create([
            'intraday_session_id' => $session->id,
            'trading_date' => $this->tradingDate,
            'job_type' => 'INTRADAY_SESSION_FINALIZE',
            'scheduled_slot' => '11:00',
            'scheduled_time' => Carbon::parse($this->tradingDate . ' 11:00:00', 'Asia/Kolkata'),
            'actual_start_at' => Carbon::now('Asia/Kolkata'),
            'status' => 'RUNNING',
            'retry_count' => max(0, $this->attempts() - 1),
        ]);

        try {
            $result = $finalizer->finalize($session);
            $log->update([
                'status' => $result['status'] === 'SKIPPED' ? 'SKIPPED' : 'COMPLETED',
                'completed_at' => Carbon::now('Asia/Kolkata'),
                'payload' => ['final_status' => $result['status']],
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
