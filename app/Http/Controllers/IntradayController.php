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
        $validated = $request->validate([
            'date' => ['nullable', 'date'],
            'strategy' => ['nullable', 'string'],
            'direction' => ['nullable', 'string'],
            'confirmation_time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'method' => ['nullable', 'integer', 'in:1,2,3'],
        ]);

        $nowIst = Carbon::now('Asia/Kolkata');
        $tradingDate = !empty($validated['date'])
            ? Carbon::parse((string) $validated['date'], 'Asia/Kolkata')->toDateString()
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

        if (!empty($validated['strategy'])) {
            $signalsQuery->where('strategy_code', strtoupper((string) $validated['strategy']));
        }

        if (!empty($validated['direction'])) {
            $signalsQuery->where('market_direction', strtoupper((string) $validated['direction']));
        }

        if (!empty($validated['confirmation_time'])) {
            $targetTime = trim((string) $validated['confirmation_time']);
            $appTz = config('app.timezone', 'UTC');
            $rangeStart = Carbon::createFromFormat('Y-m-d H:i:s', "{$tradingDate} {$targetTime}:00", 'Asia/Kolkata')
                ->timezone($appTz)
                ->format('Y-m-d H:i:s');
            $rangeEnd = Carbon::createFromFormat('Y-m-d H:i:s', "{$tradingDate} {$targetTime}:59", 'Asia/Kolkata')
                ->timezone($appTz)
                ->format('Y-m-d H:i:s');

            $signalsQuery->where(function ($q) use ($rangeStart, $rangeEnd) {
                $q->whereBetween('confirmation_candle_start_at', [$rangeStart, $rangeEnd])
                    ->orWhereBetween('confirmation_candle_end_at', [$rangeStart, $rangeEnd]);
            });
        }

        if (!empty($validated['method'])) {
            $methodNum = (int) $validated['method'];
            $signalsQuery->whereHas('matches', fn ($q) => $q->where('method_number', $methodNum));
        }

        $allFilteredSignals = $signalsQuery->get();

        $matchedSignals = $allFilteredSignals->filter(fn (IntradaySignal $s) => $s->matches->isNotEmpty())->values();
        $otherSignals = $allFilteredSignals->filter(fn (IntradaySignal $s) => $s->matches->isEmpty())->values();

        // Unfiltered session totals
        $totalQualifyingCount = IntradaySignal::where('trading_date', $tradingDate)->count();
        $totalMatchedCount = IntradaySignal::where('trading_date', $tradingDate)->where('is_matched', true)->count();
        $distinctQualifyingStocks = IntradaySignal::where('trading_date', $tradingDate)->distinct('symbol')->count('symbol');
        $distinctMatchedStocks = IntradaySignal::where('trading_date', $tradingDate)->where('is_matched', true)->distinct('symbol')->count('symbol');
        $candlesStoredCount = IntradayCandle::where('trading_date', $tradingDate)->count();

        $confirmationTimes = IntradaySignal::query()
            ->select('confirmation_candle_start_at')
            ->where('trading_date', $tradingDate)
            ->distinct()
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
