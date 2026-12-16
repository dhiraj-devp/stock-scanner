<?php

namespace App\Services\Intraday;

use App\Models\IntradaySelectionSnapshot;
use App\Models\IntradaySignal;
use App\Models\IntradaySignalMatch;
use App\Models\IntradayTradingSession;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class IntradayStockMatchingService
{
    /**
     * Match all qualifying intraday signals for the trading date against
     * the immutable final 09:30 stock-selection snapshot.
     *
     * @return array{status: string, matched_signals: int, total_signals: int, message: string}
     */
    public function matchSession(IntradayTradingSession $session, ?callable $heartbeat = null): array
    {
        if ($heartbeat !== null) {
            $heartbeat();
        }
        $tradingDate = Carbon::parse($session->trading_date, 'Asia/Kolkata')->toDateString();

        $snapshot = IntradaySelectionSnapshot::with('items')
            ->where('trading_date', $tradingDate)
            ->first();

        if (!$snapshot) {
            $session->update(['matching_status' => 'WAITING_FOR_0930_SNAPSHOT']);
            return [
                'status' => 'WAITING_FOR_0930_SNAPSHOT',
                'matched_signals' => 0,
                'total_signals' => IntradaySignal::where('trading_date', $tradingDate)->count(),
                'message' => 'Waiting for final 09:30 AM stock-selection snapshot before matching.',
            ];
        }

        $itemsBySymbol = [];
        foreach ($snapshot->items as $item) {
            $sym = strtoupper(trim((string) $item->symbol));
            if ($sym === '') {
                continue;
            }
            $itemsBySymbol[$sym][] = $item;
        }

        $signals = IntradaySignal::where('trading_date', $tradingDate)->get();
        $matchedSignalCount = 0;

        DB::transaction(function () use ($signals, $itemsBySymbol, $snapshot, &$matchedSignalCount) {
            foreach ($signals as $signal) {
                $sym = strtoupper(trim((string) $signal->symbol));
                $matchingItems = $itemsBySymbol[$sym] ?? [];

                if (empty($matchingItems)) {
                    if ($signal->is_matched) {
                        $signal->update(['is_matched' => false]);
                    }
                    continue;
                }

                foreach ($matchingItems as $item) {
                    IntradaySignalMatch::firstOrCreate(
                        [
                            'intraday_signal_id' => $signal->id,
                            'method_number' => $item->method_number,
                        ],
                        [
                            'snapshot_id' => $snapshot->id,
                            'snapshot_item_id' => $item->id,
                            'stock_scan_id' => $snapshot->stock_scan_id,
                            'symbol' => $sym,
                        ]
                    );
                }

                if (!$signal->is_matched) {
                    $signal->update(['is_matched' => true]);
                }
                $matchedSignalCount++;
            }
        });

        $session->update(['matching_status' => 'COMPLETED']);

        if ($heartbeat !== null) {
            $heartbeat();
        }

        return [
            'status' => 'COMPLETED',
            'matched_signals' => $matchedSignalCount,
            'total_signals' => $signals->count(),
            'message' => "Matched {$matchedSignalCount} of {$signals->count()} qualifying intraday signal(s) against 09:30 snapshot.",
        ];
    }
}
