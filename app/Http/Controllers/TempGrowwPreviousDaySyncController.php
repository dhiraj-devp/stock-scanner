<?php

namespace App\Http\Controllers;

use App\Services\Intraday\TempGrowwPreviousDaySyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class TempGrowwPreviousDaySyncController extends Controller
{
    public function start(Request $request, TempGrowwPreviousDaySyncService $syncService): JsonResponse
    {
        $res = $syncService->startRun('ADMIN_BUTTON', $request->user()?->id);
        $statusPayload = $syncService->getLatestStatusPayload();

        $httpCode = $res['already_running'] ? 409 : ($res['started'] ? 202 : 422);

        return response()->json([
            'success' => $res['started'],
            'already_running' => $res['already_running'],
            'status' => $res['status'],
            'message' => $res['message'],
            'run' => $res['run'] ?? $statusPayload['run'],
            'table_count' => $statusPayload['table_count'],
        ], $httpCode);
    }

    public function status(TempGrowwPreviousDaySyncService $syncService): JsonResponse
    {
        $payload = $syncService->getLatestStatusPayload();

        return response()->json([
            'success' => true,
            'active_run_exists' => $payload['active_run_exists'],
            'table_count' => $payload['table_count'],
            'run' => $payload['run'],
        ]);
    }

    public function cronTrigger(Request $request, TempGrowwPreviousDaySyncService $syncService): JsonResponse
    {
        if (! config('services.groww_temp_prev_day_sync.enabled', false)) {
            return response()->json([
                'success' => false,
                'status' => 'DISABLED',
                'message' => 'Temporary Groww previous-day sync endpoint is disabled.',
            ], 403);
        }

        $configuredSecret = trim((string) (config('services.groww_temp_prev_day_sync.cron_secret') ?? ''));
        $providedSecret = (string) ($request->header('X-Cron-Secret') ?? '');

        if ($configuredSecret === '' || $providedSecret === '' || ! hash_equals($configuredSecret, $providedSecret)) {
            Log::warning('Rejected unauthorized temporary Groww previous-day sync cron request.', [
                'ip' => $request->ip(),
            ]);

            return response()->json([
                'success' => false,
                'status' => 'FORBIDDEN',
                'message' => 'Forbidden: invalid or missing X-Cron-Secret header.',
            ], 403);
        }

        $res = $syncService->startRun('CRON_URL');
        $run = $res['run'];

        if ($res['already_running']) {
            return response()->json([
                'success' => true,
                'already_running' => true,
                'status' => 'ALREADY_RUNNING',
                'message' => $res['message'],
                'run_uuid' => $run['run_uuid'] ?? null,
                'run_status' => $run['status'] ?? null,
            ], 200);
        }

        if (! $res['started']) {
            return response()->json([
                'success' => false,
                'already_running' => false,
                'status' => $res['status'],
                'message' => $res['message'],
                'run_uuid' => $run['run_uuid'] ?? null,
            ], 422);
        }

        return response()->json([
            'success' => true,
            'already_running' => false,
            'status' => $res['status'],
            'message' => $res['message'],
            'run_uuid' => $run['run_uuid'] ?? null,
            'total_symbols' => $run['total_symbols'] ?? 0,
            'trading_date' => $run['trading_date'] ?? null,
            'previous_trading_date' => $run['previous_trading_date'] ?? null,
        ], 202);
    }
}
