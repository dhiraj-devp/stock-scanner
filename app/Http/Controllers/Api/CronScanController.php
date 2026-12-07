<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CronExecutionLog;
use App\Models\MarketHoliday;
use App\Models\ScanSetting;
use App\Models\StockScan;
use App\Services\MarketData\GrowwMarketDataProvider;
use App\Services\StockScanner\StockScanOrchestrator;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CronScanController extends Controller
{
    protected StockScanOrchestrator $orchestrator;
    protected GrowwMarketDataProvider $provider;

    public function __construct(StockScanOrchestrator $orchestrator, GrowwMarketDataProvider $provider)
    {
        $this->orchestrator = $orchestrator;
        $this->provider = $provider;
    }

    public function handle(Request $request): JsonResponse
    {
        $now = Carbon::now('Asia/Kolkata');
        $today = $now->toDateString();
        $ip = $request->ip();

        // 1. Validate authentication token using constant-time comparison
        $configuredToken = config('services.scanner.cron_token', env('SCANNER_CRON_TOKEN'));
        $receivedToken = $request->header('X-Cron-Token');

        if (empty($configuredToken) || empty($receivedToken) || !hash_equals((string) $configuredToken, (string) $receivedToken)) {
            return response()->json([
                'status' => 'UNAUTHORIZED',
                'scan_reference' => null,
                'scan_id' => null,
                'market_direction' => null,
                'scan_status' => 'blocked',
                'message' => 'Unauthorized: Invalid or missing X-Cron-Token header.',
            ], 401);
        }

        // 2. Check weekday (Monday = 1, Friday = 5)
        if ($now->isWeekend()) {
            $reason = 'Weekend: Indian equity markets are closed on Saturday and Sunday.';
            CronExecutionLog::create([
                'execution_date' => $today,
                'trigger_time' => $now,
                'status' => 'SKIPPED',
                'skip_reason' => $reason,
                'ip_address' => $ip,
                'response_payload' => ['reason' => $reason],
            ]);

            return response()->json([
                'status' => 'SKIPPED',
                'scan_reference' => null,
                'scan_id' => null,
                'market_direction' => null,
                'scan_status' => 'skipped',
                'message' => $reason,
            ]);
        }

        // 3. Check NSE market holiday list
        $holiday = MarketHoliday::whereDate('holiday_date', $today)->where('is_trading_holiday', true)->first();
        if ($holiday) {
            $reason = "NSE Trading Holiday: {$holiday->description}.";
            CronExecutionLog::create([
                'execution_date' => $today,
                'trigger_time' => $now,
                'status' => 'SKIPPED',
                'skip_reason' => $reason,
                'ip_address' => $ip,
                'response_payload' => ['holiday' => $holiday->description],
            ]);

            return response()->json([
                'status' => 'SKIPPED',
                'scan_reference' => null,
                'scan_id' => null,
                'market_direction' => null,
                'scan_status' => 'skipped',
                'message' => $reason,
            ]);
        }

        // 4. Prevent duplicate execution for the same trading date
        $existingCompletedCronScan = StockScan::whereDate('scan_date', $today)
            ->where('scan_type', 'cron')
            ->where('scan_status', 'completed')
            ->first();

        if ($existingCompletedCronScan) {
            $reason = "Duplicate scheduled scan prevented: Scan [{$existingCompletedCronScan->scan_reference}] already completed for {$today}.";
            CronExecutionLog::create([
                'execution_date' => $today,
                'trigger_time' => $now,
                'status' => 'SKIPPED',
                'skip_reason' => $reason,
                'stock_scan_id' => $existingCompletedCronScan->id,
                'ip_address' => $ip,
                'response_payload' => ['existing_scan_reference' => $existingCompletedCronScan->scan_reference],
            ]);

            return response()->json([
                'status' => 'SKIPPED',
                'scan_reference' => $existingCompletedCronScan->scan_reference,
                'scan_id' => $existingCompletedCronScan->id,
                'market_direction' => $existingCompletedCronScan->market_direction,
                'scan_status' => $existingCompletedCronScan->scan_status,
                'message' => $reason,
            ]);
        }

        // 5. Validate Groww credentials
        $tokenCheck = $this->provider->checkTokenStatus();
        if (!$tokenCheck['valid']) {
            $reason = 'AUTH_REQUIRED: ' . $tokenCheck['message'];
            CronExecutionLog::create([
                'execution_date' => $today,
                'trigger_time' => $now,
                'status' => 'FAILED',
                'skip_reason' => $reason,
                'ip_address' => $ip,
                'response_payload' => ['error' => $reason],
            ]);

            return response()->json([
                'status' => 'AUTH_REQUIRED',
                'scan_reference' => null,
                'scan_id' => null,
                'market_direction' => null,
                'scan_status' => 'blocked',
                'message' => $reason,
            ], 422);
        }

        // 6. Execute central orchestrator
        $scan = $this->orchestrator->execute('cron');

        $isSuccess = in_array($scan->scan_status, ['completed']);
        $logStatus = $isSuccess ? 'SUCCESS' : 'FAILED';

        CronExecutionLog::create([
            'execution_date' => $today,
            'trigger_time' => $now,
            'status' => $logStatus,
            'skip_reason' => $scan->error_message,
            'stock_scan_id' => $scan->id,
            'ip_address' => $ip,
            'response_payload' => [
                'scan_reference' => $scan->scan_reference,
                'market_direction' => $scan->market_direction,
                'scan_status' => $scan->scan_status,
            ],
        ]);

        return response()->json([
            'status' => $isSuccess ? 'SUCCESS' : 'FAILED',
            'scan_reference' => $scan->scan_reference,
            'scan_id' => $scan->id,
            'market_direction' => $scan->market_direction,
            'scan_status' => $scan->scan_status,
            'message' => $scan->final_market_reason ?: 'Scan execution completed.',
        ]);
    }
}
