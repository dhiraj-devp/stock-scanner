<?php

namespace App\Http\Controllers;

use App\Models\ScannerExecutionLog;
use App\Models\StockScan;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LogViewerController extends Controller
{
    public function index(): View
    {
        $recentScans = StockScan::latest('id')->limit(20)->get(['id', 'scan_reference', 'scan_date', 'scan_status', 'market_direction']);
        $categories = [
            'API_REQUEST' => 'API Request',
            'AUTH' => 'Authentication',
            'RATE_LIMIT' => 'Rate Limiting',
            'BREADTH' => 'Breadth Calculation',
            'STRATEGY' => 'Strategy Execution',
            'SYSTEM' => 'System & State',
            'TIMEOUT' => 'Timeouts',
        ];

        $levels = ['DEBUG', 'INFO', 'WARNING', 'ERROR', 'CRITICAL'];

        return view('logs.index', [
            'recentScans' => $recentScans,
            'categories' => $categories,
            'levels' => $levels,
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $query = ScannerExecutionLog::with('scan:id,scan_reference,scan_status')
            ->latest('id');

        if ($request->filled('scan_id')) {
            $query->where('scan_id', $request->query('scan_id'));
        }

        if ($request->filled('log_level')) {
            $query->where('log_level', strtoupper($request->query('log_level')));
        }

        if ($request->filled('log_category')) {
            $query->where('log_category', strtoupper($request->query('log_category')));
        }

        if ($request->filled('symbol')) {
            $query->where('symbol', strtoupper(trim($request->query('symbol'))));
        }

        if ($request->filled('search')) {
            $search = '%' . trim($request->query('search')) . '%';
            $query->where(function ($q) use ($search) {
                $q->where('message', 'like', $search)
                    ->orWhere('endpoint', 'like', $search)
                    ->orWhere('symbol', 'like', $search)
                    ->orWhere('exception_message', 'like', $search);
            });
        }

        if ($request->filled('since_id')) {
            $query->where('id', '>', (int) $request->query('since_id'));
        }

        $perPage = min(200, (int) $request->query('per_page', 50));
        $logs = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $logs->items(),
            'current_page' => $logs->currentPage(),
            'last_page' => $logs->lastPage(),
            'total' => $logs->total(),
            'latest_id' => $logs->items()[0]->id ?? null,
        ]);
    }

    public function clear(Request $request): JsonResponse
    {
        if ($request->filled('scan_id')) {
            ScannerExecutionLog::where('scan_id', $request->input('scan_id'))->delete();
            $msg = "Logs for scan #{$request->input('scan_id')} cleared successfully.";
        } else {
            ScannerExecutionLog::truncate();
            $msg = 'All scanner execution logs cleared successfully.';
        }

        return response()->json([
            'success' => true,
            'message' => $msg,
        ]);
    }

    public function download(Request $request, string $type): StreamedResponse|Response
    {
        $query = ScannerExecutionLog::latest('id');

        if ($request->filled('scan_id')) {
            $query->where('scan_id', $request->query('scan_id'));
        }
        if ($request->filled('log_level')) {
            $query->where('log_level', strtoupper($request->query('log_level')));
        }
        if ($request->filled('log_category')) {
            $query->where('log_category', strtoupper($request->query('log_category')));
        }

        $logs = $query->limit(2000)->get();
        $timestamp = Carbon::now('Asia/Kolkata')->format('Y-m-d_His');

        if (strtolower($type) === 'json') {
            $filename = "scanner_logs_{$timestamp}.json";
            return response()->streamDownload(function () use ($logs) {
                echo json_encode($logs, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            }, $filename, ['Content-Type' => 'application/json']);
        }

        $filename = "scanner_logs_{$timestamp}.log";
        return response()->streamDownload(function () use ($logs) {
            foreach ($logs as $log) {
                $time = $log->created_at ? $log->created_at->toIso8601String() : '';
                $scanRef = $log->scan ? $log->scan->scan_reference : ($log->scan_id ? "Scan#{$log->scan_id}" : 'GLOBAL');
                $line = sprintf(
                    "[%s] [%s] [%s] [%s] [%s] %s\n",
                    $time,
                    $log->log_level,
                    $log->log_category,
                    $scanRef,
                    $log->execution_stage,
                    $log->message
                );
                if ($log->endpoint) {
                    $line .= sprintf("    Endpoint: %s %s (HTTP %s, %dms)\n", $log->http_method, $log->endpoint, (string)$log->response_status, (int)$log->duration_ms);
                }
                if ($log->response_payload) {
                    $line .= "    Response: " . substr(str_replace("\n", " ", $log->response_payload), 0, 300) . "\n";
                }
                if ($log->exception_message) {
                    $line .= "    Exception: " . $log->exception_message . "\n";
                }
                echo $line . "\n";
            }
        }, $filename, ['Content-Type' => 'text/plain']);
    }
}
