<?php

namespace App\Jobs\Intraday;

use App\Models\IntradayAutomationLog;
use App\Services\MarketData\GrowwMarketDataProvider;
use App\Services\StockScanner\ScannerLogger;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

class RefreshGrowwTokenJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 60;
    public int $uniqueFor = 300;

    public string $tradingDate;

    public function __construct(?string $tradingDate = null)
    {
        $this->tradingDate = $tradingDate ?: Carbon::now('Asia/Kolkata')->toDateString();
        $this->onQueue('intraday');
    }

    public function uniqueId(): string
    {
        return 'groww_refresh_token_' . $this->tradingDate;
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [15, 30];
    }

    public function handle(GrowwMarketDataProvider $provider, ScannerLogger $logger): void
    {
        $nowIst = Carbon::now('Asia/Kolkata');

        $log = IntradayAutomationLog::create([
            'trading_date' => $this->tradingDate,
            'job_type' => 'GROWW_TOKEN_REFRESH',
            'scheduled_slot' => '09:05',
            'scheduled_time' => Carbon::parse($this->tradingDate . ' 09:05:00', 'Asia/Kolkata'),
            'actual_start_at' => $nowIst,
            'status' => 'RUNNING',
            'retry_count' => max(0, $this->attempts() - 1),
        ]);

        try {
            // Always clear any stale in-memory token state so latest persisted DB credentials are read
            $provider->refreshCredentialsFromStore();
            $status = $provider->checkTokenStatus();

            if (!empty($status['valid'])) {
                $log->update([
                    'status' => 'COMPLETED',
                    'completed_at' => Carbon::now('Asia/Kolkata'),
                    'error_message' => null,
                    'payload' => [
                        'auth_status' => $status['status'] ?? 'VALID',
                        'error_category' => null,
                        'message' => (string) ($status['message'] ?? 'Token valid.'),
                    ],
                ]);
                return;
            }

            $safeMessage = (string) $logger->redactSensitiveData(
                (string) ($status['message'] ?? 'Groww token refresh failed.')
            );
            $isRetryable = !empty($status['retryable']);
            $errorCategory = $status['error_category'] ?? null;

            $logger->warning('AUTH', "Proactive 09:05 Groww token refresh failed: {$safeMessage}", [
                'stage' => 'TOKEN_REFRESH',
                'summary' => [
                    'trading_date' => $this->tradingDate,
                    'error_category' => $errorCategory,
                    'retryable' => $isRetryable,
                    'attempt' => $this->attempts(),
                ],
            ]);

            if ($isRetryable && $this->job !== null && $this->attempts() < $this->tries) {
                $log->update([
                    'status' => 'RETRYING',
                    'completed_at' => Carbon::now('Asia/Kolkata'),
                    'error_message' => $safeMessage,
                    'payload' => [
                        'auth_status' => $status['status'] ?? 'AUTH_REQUIRED',
                        'error_category' => $errorCategory,
                        'retryable' => true,
                    ],
                ]);
                throw new RuntimeException($safeMessage);
            }

            $log->update([
                'status' => 'FAILED',
                'completed_at' => Carbon::now('Asia/Kolkata'),
                'error_message' => $safeMessage,
                'payload' => [
                    'auth_status' => $status['status'] ?? 'AUTH_REQUIRED',
                    'error_category' => $errorCategory,
                    'retryable' => $isRetryable,
                ],
            ]);
        } catch (Throwable $e) {
            if ($log->status === 'RUNNING') {
                $safeMessage = (string) $logger->redactSensitiveData((string) $e->getMessage());
                $log->update([
                    'status' => 'FAILED',
                    'completed_at' => Carbon::now('Asia/Kolkata'),
                    'error_message' => $safeMessage,
                ]);
            }
            throw $e;
        }
    }
}
