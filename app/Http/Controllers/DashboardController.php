<?php

namespace App\Http\Controllers;

use App\Models\ScanSetting;
use App\Models\StockScan;
use App\Services\StockScanner\CommonStockCalculator;
use App\Services\StockScanner\StockScanOrchestrator;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    protected StockScanOrchestrator $orchestrator;
    protected CommonStockCalculator $commonCalculator;

    public function __construct(StockScanOrchestrator $orchestrator, CommonStockCalculator $commonCalculator)
    {
        $this->orchestrator = $orchestrator;
        $this->commonCalculator = $commonCalculator;
    }

    public function index(Request $request): View
    {
        $scanId = $request->query('scan_id');
        $scan = null;

        if ($scanId) {
            $scan = StockScan::with(['breadthSnapshots', 'candidates.stock', 'candidates.sector', 'methodResults', 'sectorSnapshots.sector'])->find($scanId);
        }

        if (!$scan) {
            $scan = StockScan::with(['breadthSnapshots', 'candidates.stock', 'candidates.sector', 'methodResults', 'sectorSnapshots.sector'])->latest('id')->first();
        }

        $growwStatus = ScanSetting::get('groww_last_connection_status', 'DISCONNECTED');
        $lastSuccessfulConn = ScanSetting::get('groww_last_successful_connection');

        $method1Candidates = [];
        $method2Candidates = [];
        $method3Candidates = [];
        $commonStocks = ['any_two_methods' => [], 'all_three_methods' => []];

        if ($scan && in_array($scan->market_direction, ['BULLISH', 'BEARISH'])) {
            $allCandidates = $scan->candidates;

            $method1Candidates = $allCandidates->where('method_number', 1)->values();
            $method2Candidates = $allCandidates->where('method_number', 2)->values();
            $method3Candidates = $allCandidates->where('method_number', 3)->values();

            // Transform into calculator format
            $m1SelectedArray = $method1Candidates->where('selected', true)->map(fn ($c) => [
                'symbol' => $c->stock ? $c->stock->symbol : '',
                'selected' => true,
                'price_change_percentage' => $c->price_change_percentage,
                'oi_change_percentage' => $c->oi_change_percentage,
            ])->all();

            $m2SelectedArray = $method2Candidates->where('selected', true)->map(fn ($c) => [
                'symbol' => $c->stock ? $c->stock->symbol : '',
                'selected' => true,
                'price_change_percentage' => $c->price_change_percentage,
            ])->all();

            $m3SelectedArray = $method3Candidates->where('selected', true)->map(fn ($c) => [
                'symbol' => $c->stock ? $c->stock->symbol : '',
                'selected' => true,
                'price_change_percentage' => $c->price_change_percentage,
            ])->all();

            $commonStocks = $this->commonCalculator->calculate($m1SelectedArray, $m2SelectedArray, $m3SelectedArray);
        }

        $hasKey = !empty(ScanSetting::getEncrypted('groww_api_key'));
        $hasSecret = !empty(ScanSetting::getEncrypted('groww_api_secret'));
        $hasToken = !empty(ScanSetting::getEncrypted('groww_access_token'));

        return view('dashboard.index', [
            'scan' => $scan,
            'growwStatus' => $growwStatus,
            'lastSuccessfulConn' => $lastSuccessfulConn,
            'hasKey' => $hasKey,
            'hasSecret' => $hasSecret,
            'hasToken' => $hasToken,
            'method1Candidates' => $method1Candidates,
            'method2Candidates' => $method2Candidates,
            'method3Candidates' => $method3Candidates,
            'commonStocks' => $commonStocks,
        ]);
    }

    /**
     * Chunked scan start endpoint (POST /scan/start).
     */
    public function startScan(Request $request): JsonResponse
    {
        $scan = $this->orchestrator->startScan('manual');
        $status = $this->orchestrator->formatStatusResponse($scan, 'Scan initialized');

        return response()->json($status);
    }

    /**
     * Process next stage or batch chunk (POST /scan/{scan}/process-next).
     */
    public function processNext(Request $request, StockScan $scan): JsonResponse
    {
        $result = $this->orchestrator->processNextStage($scan);
        return response()->json($result);
    }

    /**
     * Retrieve live status for a scan (GET /scan/{scan}/status).
     */
    public function scanStatus(Request $request, StockScan $scan): JsonResponse
    {
        $status = $this->orchestrator->formatStatusResponse($scan, 'Status retrieved');
        return response()->json($status);
    }

    /**
     * Retry an interrupted or failed scan (POST /scan/{scan}/retry).
     */
    public function retryScan(Request $request, StockScan $scan): JsonResponse
    {
        $result = $this->orchestrator->retryScan($scan);
        return response()->json($result);
    }

    /**
     * Synchronous run fallback for legacy links and CLI/curl (POST /scan/run).
     */
    public function runScan(): RedirectResponse
    {
        $scan = $this->orchestrator->execute('manual');

        if ($scan->scan_status === 'blocked') {
            return redirect()->route('dashboard', ['scan_id' => $scan->id])
                ->with('error', "Scan blocked: {$scan->final_market_reason}");
        }

        if ($scan->scan_status === 'failed') {
            return redirect()->route('dashboard', ['scan_id' => $scan->id])
                ->with('error', "Scan failed: {$scan->error_message}");
        }

        return redirect()->route('dashboard', ['scan_id' => $scan->id])
            ->with('success', "Scan [{$scan->scan_reference}] completed successfully. Market Direction: {$scan->market_direction}.");
    }

    public function showScan(int $id): View
    {
        $scan = StockScan::with(['breadthSnapshots', 'candidates.stock', 'candidates.sector', 'methodResults', 'sectorSnapshots.sector'])->findOrFail($id);

        $growwStatus = ScanSetting::get('groww_last_connection_status', 'DISCONNECTED');
        $lastSuccessfulConn = ScanSetting::get('groww_last_successful_connection');

        $method1Candidates = [];
        $method2Candidates = [];
        $method3Candidates = [];
        $commonStocks = ['any_two_methods' => [], 'all_three_methods' => []];

        if (in_array($scan->market_direction, ['BULLISH', 'BEARISH'])) {
            $allCandidates = $scan->candidates;

            $method1Candidates = $allCandidates->where('method_number', 1)->values();
            $method2Candidates = $allCandidates->where('method_number', 2)->values();
            $method3Candidates = $allCandidates->where('method_number', 3)->values();

            $m1SelectedArray = $method1Candidates->where('selected', true)->map(fn ($c) => [
                'symbol' => $c->stock ? $c->stock->symbol : '',
                'selected' => true,
                'price_change_percentage' => $c->price_change_percentage,
                'oi_change_percentage' => $c->oi_change_percentage,
            ])->all();

            $m2SelectedArray = $method2Candidates->where('selected', true)->map(fn ($c) => [
                'symbol' => $c->stock ? $c->stock->symbol : '',
                'selected' => true,
                'price_change_percentage' => $c->price_change_percentage,
            ])->all();

            $m3SelectedArray = $method3Candidates->where('selected', true)->map(fn ($c) => [
                'symbol' => $c->stock ? $c->stock->symbol : '',
                'selected' => true,
                'price_change_percentage' => $c->price_change_percentage,
            ])->all();

            $commonStocks = $this->commonCalculator->calculate($m1SelectedArray, $m2SelectedArray, $m3SelectedArray);
        }

        return view('dashboard.index', [
            'scan' => $scan,
            'isHistorical' => true,
            'growwStatus' => $growwStatus,
            'lastSuccessfulConn' => $lastSuccessfulConn,
            'method1Candidates' => $method1Candidates,
            'method2Candidates' => $method2Candidates,
            'method3Candidates' => $method3Candidates,
            'commonStocks' => $commonStocks,
        ]);
    }
}
