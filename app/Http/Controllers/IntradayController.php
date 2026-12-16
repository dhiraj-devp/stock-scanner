<?php

namespace App\Http\Controllers;

use App\Models\IntradayAutomationLog;
use App\Models\IntradayCandle;
use App\Models\IntradaySelectionSnapshot;
use App\Models\IntradaySignal;
use App\Models\IntradayTradingSession;
use App\Models\ScanSetting;
use App\Models\StockScan;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class IntradayController extends Controller
{
    public function index(Request $request): View
    {
        $payload = $this->buildViewData($request);
        return view('intraday.index', $payload);
    }

    public function status(Request $request): JsonResponse
    {
        $data = $this->buildViewData($request);

        return response()->json([
            'success' => true,
            'trading_date' => $data['tradingDate'],
            'monitoring_time_ist' => $data['monitoringTimeIst'],
            'session' => $data['session'],
            'snapshot' => $data['snapshot'],
            'scheduled_scans' => $data['scheduledScans'],
            'automation_logs' => $data['automationLogs'],
            'counts' => $data['counts'],
            'matched_signals' => $data['matchedSignals']->values(),
            'other_signals' => $data['otherSignals']->values(),
        ]);
    }

    protected function buildViewData(Request $request): array
    {
        $nowIst = Carbon::now('Asia/Kolkata');
        $tradingDate = $request->filled('date')
            ? Carbon::parse((string) $request->input('date'), 'Asia/Kolkata')->toDateString()
            : $nowIst->toDateString();

        $session = IntradayTradingSession::with('directionSourceScan')
            ->where('trading_date', $tradingDate)
            ->first();

        $snapshot = IntradaySelectionSnapshot::with(['stockScan', 'items'])
            ->where('trading_date', $tradingDate)
            ->first();

        $scheduledScans = StockScan::whereDate('scan_date', $tradingDate)
            ->where('scan_type', 'cron')
            ->whereIn('scheduled_slot', ['09:20', '09:25', '09:30'])
            ->orderBy('scheduled_slot')
            ->get()
            ->keyBy('scheduled_slot');

        $automationLogs = IntradayAutomationLog::where('trading_date', $tradingDate)
            ->latest('id')
            ->limit(25)
            ->get();

        $signalsQuery = IntradaySignal::with(['matches'])
            ->where('trading_date', $tradingDate)
            ->orderBy('confirmation_candle_start_at')
            ->orderBy('symbol');

        if ($request->filled('strategy')) {
            $signalsQuery->where('strategy_code', strtoupper((string) $request->input('strategy')));
        }

        if ($request->filled('direction')) {
            $signalsQuery->where('market_direction', strtoupper((string) $request->input('direction')));
        }

        if ($request->filled('confirmation_time')) {
            $timeInput = trim((string) $request->input('confirmation_time'));
            $signalsQuery->whereTime('confirmation_candle_start_at', '>=', $timeInput . ':00')
                ->whereTime('confirmation_candle_start_at', '<=', $timeInput . ':59');
        }

        if ($request->filled('method')) {
            $methodNum = (int) $request->input('method');
            $signalsQuery->whereHas('matches', fn ($q) => $q->where('method_number', $methodNum));
        }

        $allFilteredSignals = $signalsQuery->get();

        // Filter out confirmation time in PHP if SQLite/driver timezone differences occur
        if ($request->filled('confirmation_time')) {
            $targetTime = trim((string) $request->input('confirmation_time'));
            $allFilteredSignals = $allFilteredSignals->filter(function (IntradaySignal $sig) use ($targetTime) {
                return $sig->confirmation_candle_start_at->copy()->timezone('Asia/Kolkata')->format('H:i') === $targetTime
                    || $sig->confirmation_candle_end_at->copy()->timezone('Asia/Kolkata')->format('H:i') === $targetTime;
            })->values();
        }

        $matchedSignals = $allFilteredSignals->filter(fn (IntradaySignal $s) => $s->matches->isNotEmpty())->values();
        $otherSignals = $allFilteredSignals->filter(fn (IntradaySignal $s) => $s->matches->isEmpty())->values();

        // Unfiltered session totals
        $totalQualifyingCount = IntradaySignal::where('trading_date', $tradingDate)->count();
        $totalMatchedCount = IntradaySignal::where('trading_date', $tradingDate)->where('is_matched', true)->count();
        $distinctQualifyingStocks = IntradaySignal::where('trading_date', $tradingDate)->distinct('symbol')->count('symbol');
        $distinctMatchedStocks = IntradaySignal::where('trading_date', $tradingDate)->where('is_matched', true)->distinct('symbol')->count('symbol');
        $candlesStoredCount = IntradayCandle::where('trading_date', $tradingDate)->count();

        $confirmationTimes = IntradaySignal::where('trading_date', $tradingDate)
            ->orderBy('confirmation_candle_start_at')
            ->get()
            ->map(fn (IntradaySignal $s) => $s->confirmation_candle_start_at->copy()->timezone('Asia/Kolkata')->format('H:i'))
            ->unique()
            ->values();

        return [
            'tradingDate' => $tradingDate,
            'monitoringTimeIst' => $nowIst->format('d M Y, h:i:s A') . ' IST',
            'session' => $session,
            'snapshot' => $snapshot,
            'scheduledScans' => $scheduledScans,
            'automationLogs' => $automationLogs,
            'matchedSignals' => $matchedSignals,
            'otherSignals' => $otherSignals,
            'confirmationTimes' => $confirmationTimes,
            'counts' => [
                'qualifying_signals' => $totalQualifyingCount,
                'matched_signals' => $totalMatchedCount,
                'qualifying_stocks' => $distinctQualifyingStocks,
                'matched_stocks' => $distinctMatchedStocks,
                'candles_stored' => $candlesStoredCount,
            ],
            'filters' => [
                'date' => $tradingDate,
                'strategy' => $request->input('strategy'),
                'direction' => $request->input('direction'),
                'confirmation_time' => $request->input('confirmation_time'),
                'method' => $request->input('method'),
            ],
            'strategy1Formula' => ScanSetting::get('intraday_strategy1_combined_formula', 'PENDING_CONFIRMATION'),
            'directionMode' => ScanSetting::get('intraday_market_direction_mode', 'SYNC_SCHEDULED_SCANS_LOCK_0930'),
        ];
    }
}
