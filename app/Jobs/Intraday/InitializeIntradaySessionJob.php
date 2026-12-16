<?php

namespace App\Jobs\Intraday;

use App\Models\IntradayAutomationLog;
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

class InitializeIntradaySessionJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 180;
    public int $uniqueFor = 300;

    public string $tradingDate;

    public function __construct(?string $tradingDate = null)
    {
        $this->tradingDate = $tradingDate ?: Carbon::now('Asia/Kolkata')->toDateString();
        $this->onQueue('intraday');
    }

    public function uniqueId(): string
    {
        return 'intraday_init_' . $this->tradingDate;
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('intraday_init_' . $this->tradingDate))->expireAfter(180),
        ];
    }

    public function backoff(): array
    {
        return [15, 30];
    }

    public function handle(IntradaySessionManager $sessionManager): void
    {
        $now = Carbon::now('Asia/Kolkata');
        $log = IntradayAutomationLog::create([
            'trading_date' => $this->tradingDate,
            'job_type' => 'INTRADAY_SESSION_INIT',
            'scheduled_slot' => '09:15',
            'scheduled_time' => Carbon::parse($this->tradingDate . ' 09:15:00', 'Asia/Kolkata'),
            'actual_start_at' => $now,
            'status' => 'RUNNING',
            'retry_count' => max(0, $this->attempts() - 1),
        ]);

        try {
            $session = $sessionManager->initializeSession($this->tradingDate);
            $log->update([
                'intraday_session_id' => $session->id,
                'status' => $session->session_status === 'SKIPPED' ? 'SKIPPED' : 'COMPLETED',
                'completed_at' => Carbon::now('Asia/Kolkata'),
                'error_message' => $session->status_reason,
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
