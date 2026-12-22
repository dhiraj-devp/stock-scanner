@extends('layouts.app')

@section('title', 'Intraday Signal Strategies')
@section('page_title', 'Intraday Signal Strategies & Stock Matching')

@section('content')
@php
    $statusBadge = function (?string $st): string {
        return match (strtoupper((string) $st)) {
            'COMPLETED' => 'badge-bullish',
            'RUNNING' => 'badge-outline',
            'FAILED', 'BLOCKED' => 'badge-bearish',
            'AWAITING_RULE_CONFIRMATION', 'PARTIAL', 'WAITING_FOR_0930_SNAPSHOT' => 'badge-invalid',
            default => 'badge-neutral',
        };
    };

    $formatStatusLabel = function (?string $st): string {
        return match (strtoupper((string) $st)) {
            'WAITING', '' => 'Waiting',
            'RUNNING' => 'Running',
            'COMPLETED' => 'Completed',
            'FAILED' => 'Failed',
            'NO_SIGNALS_FOUND' => 'No signals found',
            'AWAITING_RULE_CONFIRMATION' => 'Awaiting Rule Confirmation',
            'BLOCKED' => 'Blocked',
            'SKIPPED' => 'Skipped',
            default => ucwords(strtolower(str_replace('_', ' ', (string) $st))),
        };
    };

    $strategyLabel = function (string $code): string {
        return match ($code) {
            'STRATEGY_1' => 'Strategy 1: First-Candle Breakout',
            'STRATEGY_2' => 'Strategy 2: Inside-Candle Confirmation',
            'STRATEGY_3' => 'Strategy 3: Volume-Based Reversal',
            default => $code,
        };
    };

    $methodLabel = function (int $num): string {
        return match ($num) {
            1 => 'Method 1 (OI Spurts)',
            2 => 'Method 2 (F&O Momentum)',
            3 => 'Method 3 (Sector Heatmap)',
            default => "Method {$num}",
        };
    };
@endphp

@if($strategy1Formula === 'PENDING_CONFIRMATION')
<div class="alert alert-warning" style="margin-bottom:18px;">
    <strong>Rule Confirmation Pending (Strategy 1):</strong>
    The combined 2.5% two-candle movement formula for Strategy 1 is set to <code>PENDING_CONFIRMATION</code> so no client rule is fabricated. Strategies 2 &amp; 3 run normally.
</div>
@endif

<!-- Session Overview & Status Cards -->
<div class="card" style="margin-bottom:20px;">
    <div class="card-header">
        <div>
            <span class="card-title">Trading Session Overview ({{ $tradingDate }})</span>
            <div style="font-size:12px; color:var(--text-muted); margin-top:2px;">
                Monitoring Time: <strong id="intraday-monitoring-time">{{ $monitoringTimeIst }}</strong> &bull;
                Direction Mode: <code>{{ $directionMode }}</code>
            </div>
        </div>
        <div style="display:flex; gap:8px; align-items:center;">
            <span class="badge {{ $statusBadge($session->session_status ?? 'WAITING') }}" id="intraday-session-status">
                Session: {{ $formatStatusLabel($session->session_status ?? 'WAITING') }}
            </span>
            <span class="badge badge-{{ strtolower($session->market_direction ?? 'neutral') }}" id="intraday-market-direction">
                Direction: {{ $session->market_direction ?? 'PENDING' }}
            </span>
        </div>
    </div>

    <div class="card-body" style="padding:16px 20px;">
        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(175px, 1fr)); gap:14px; font-size:12.5px;">
            <div>
                <span style="color:var(--text-muted); display:block; font-size:11px;">STRATEGY 1 (09:20-09:25)</span>
                <span class="badge {{ $statusBadge($session->strategy_1_status ?? 'WAITING') }}" id="intraday-s1-status">
                    {{ $formatStatusLabel($session->strategy_1_status ?? 'WAITING') }}
                </span>
            </div>
            <div>
                <span style="color:var(--text-muted); display:block; font-size:11px;">STRATEGY 2 (09:20-11:00)</span>
                <span class="badge {{ $statusBadge($session->strategy_2_status ?? 'WAITING') }}" id="intraday-s2-status">
                    {{ $formatStatusLabel($session->strategy_2_status ?? 'WAITING') }}
                </span>
            </div>
            <div>
                <span style="color:var(--text-muted); display:block; font-size:11px;">STRATEGY 3 (09:30-11:00)</span>
                <span class="badge {{ $statusBadge($session->strategy_3_status ?? 'WAITING') }}" id="intraday-s3-status">
                    {{ $formatStatusLabel($session->strategy_3_status ?? 'WAITING') }}
                </span>
            </div>
            <div>
                <span style="color:var(--text-muted); display:block; font-size:11px;">CANDLE COLLECTION</span>
                <span class="badge {{ $statusBadge($session->candle_collection_status ?? 'WAITING') }}" id="intraday-candle-status">
                    {{ $formatStatusLabel($session->candle_collection_status ?? 'WAITING') }}
                </span>
                <div style="font-size:11px; color:var(--text-muted); margin-top:3px;" id="intraday-latest-candle">
                    {{ $session->latest_candle_status ?? 'No candles collected yet' }} ({{ $counts['candles_stored'] }} rows)
                </div>
            </div>
            <div>
                <span style="color:var(--text-muted); display:block; font-size:11px;">QUALIFYING STOCKS / SIGNALS</span>
                <strong style="font-size:16px;" id="intraday-qualifying-count">{{ $counts['qualifying_stocks'] }}</strong>
                <span style="color:var(--text-muted); font-size:11.5px;">({{ $counts['qualifying_signals'] }} signals)</span>
            </div>
            <div>
                <span style="color:var(--text-muted); display:block; font-size:11px;">MATCHED STOCKS (09:30 SNAPSHOT)</span>
                <strong style="font-size:16px; color:#059669;" id="intraday-matched-count">{{ $counts['matched_stocks'] }}</strong>
                <span style="color:var(--text-muted); font-size:11.5px;">({{ $counts['matched_signals'] }} signals)</span>
            </div>
        </div>
    </div>
</div>

@include('intraday.partials.temp-groww-sync-card')

<!-- Scheduled Stock-Selection Runs (09:20, 09:25, 09:30) & Snapshot Status -->
<div class="card" style="margin-bottom:20px;">
    <div class="card-header">
        <span class="card-title">Scheduled Stock-Selection Runs &amp; Immutable 09:30 Snapshot</span>
        @if($snapshot)
            <span class="badge badge-bullish">09:30 Snapshot Locked ({{ $snapshot->items->count() }} method selections)</span>
        @else
            <span class="badge badge-neutral">Waiting for 09:30 Final Snapshot</span>
        @endif
    </div>
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr>
                    <th>Scheduled Slot (IST)</th>
                    <th>Scan Reference</th>
                    <th>Status</th>
                    <th>Market Direction</th>
                    <th>Actual Start / Completed (IST)</th>
                </tr>
            </thead>
            <tbody>
                @foreach(['09:20', '09:25', '09:30'] as $slot)
                @php
                    $slotScan = $scheduledScans->get($slot);
                @endphp
                <tr>
                    <td><strong>{{ $slot }} AM</strong> {{ $slot === '09:30' ? '(Final Snapshot)' : '' }}</td>
                    <td>
                        @if($slotScan)
                            <a href="{{ route('scan.show', $slotScan->id) }}" style="color:#0284c7; font-weight:600; text-decoration:none;">{{ $slotScan->scan_reference }}</a>
                        @else
                            <span style="color:var(--text-muted);">Pending / Not executed</span>
                        @endif
                    </td>
                    <td>
                        <span class="badge {{ $statusBadge($slotScan?->scan_status ? strtoupper($slotScan->scan_status) : 'WAITING') }}">
                            {{ $slotScan ? ucfirst($slotScan->scan_status) : 'Waiting' }}
                        </span>
                    </td>
                    <td>{{ $slotScan?->market_direction ?: '-' }}</td>
                    <td style="font-size:12px;">
                        @if($slotScan && $slotScan->started_at)
                            {{ $slotScan->started_at->timezone('Asia/Kolkata')->format('h:i:s A') }}
                            &rarr;
                            {{ $slotScan->completed_at ? $slotScan->completed_at->timezone('Asia/Kolkata')->format('h:i:s A') : 'Running' }}
                        @else
                            -
                        @endif
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>

<!-- Filters Bar -->
<div class="card" style="padding:14px 18px; margin-bottom:20px;">
    <form action="{{ route('intraday.index') }}" method="GET" id="intraday-filter-form" style="display:flex; flex-wrap:wrap; gap:12px; align-items:flex-end;">
        <div style="flex:1; min-width:130px;">
            <label class="form-label" style="font-size:12px;" for="filter-date">Trading Date</label>
            <input type="date" name="date" id="filter-date" class="form-control" value="{{ $filters['date'] ?? '' }}">
        </div>

        <div style="flex:1; min-width:160px;">
            <label class="form-label" style="font-size:12px;" for="filter-strategy">Intraday Strategy</label>
            <select name="strategy" id="filter-strategy" class="form-control">
                <option value="">All Strategies</option>
                <option value="STRATEGY_1" {{ ($filters['strategy'] ?? '') === 'STRATEGY_1' ? 'selected' : '' }}>Strategy 1 (First-Candle Breakout)</option>
                <option value="STRATEGY_2" {{ ($filters['strategy'] ?? '') === 'STRATEGY_2' ? 'selected' : '' }}>Strategy 2 (Inside-Candle)</option>
                <option value="STRATEGY_3" {{ ($filters['strategy'] ?? '') === 'STRATEGY_3' ? 'selected' : '' }}>Strategy 3 (Volume Reversal)</option>
            </select>
        </div>

        <div style="flex:1; min-width:130px;">
            <label class="form-label" style="font-size:12px;" for="filter-direction">Market Direction</label>
            <select name="direction" id="filter-direction" class="form-control">
                <option value="">All Directions</option>
                <option value="BULLISH" {{ ($filters['direction'] ?? '') === 'BULLISH' ? 'selected' : '' }}>BULLISH</option>
                <option value="BEARISH" {{ ($filters['direction'] ?? '') === 'BEARISH' ? 'selected' : '' }}>BEARISH</option>
            </select>
        </div>

        <div style="flex:1; min-width:130px;">
            <label class="form-label" style="font-size:12px;" for="filter-time">Confirmation Time</label>
            <select name="confirmation_time" id="filter-time" class="form-control">
                <option value="">All Times</option>
                @foreach($confirmationTimes as $ct)
                    <option value="{{ $ct }}" {{ ($filters['confirmation_time'] ?? '') === $ct ? 'selected' : '' }}>{{ $ct }} IST</option>
                @endforeach
            </select>
        </div>

        <div style="flex:1; min-width:160px;">
            <label class="form-label" style="font-size:12px;" for="filter-method">Matching Existing Method</label>
            <select name="method" id="filter-method" class="form-control">
                <option value="">All Methods</option>
                <option value="1" {{ ($filters['method'] ?? '') == '1' ? 'selected' : '' }}>Method 1: OI Spurts</option>
                <option value="2" {{ ($filters['method'] ?? '') == '2' ? 'selected' : '' }}>Method 2: F&amp;O Gainers/Losers</option>
                <option value="3" {{ ($filters['method'] ?? '') == '3' ? 'selected' : '' }}>Method 3: Sector Heatmap</option>
            </select>
        </div>

        <div>
            <button type="submit" class="btn btn-primary" style="height:35px;">Apply Filters</button>
            <a href="{{ route('intraday.index') }}" class="btn btn-secondary" style="height:35px;">Reset</a>
        </div>
    </form>
</div>

<!-- SECTION A: MATCHED STOCKS (Priority First) -->
<div class="card" style="margin-bottom:20px; border-left:4px solid #10b981;">
    <div class="card-header">
        <div>
            <span class="card-title">A. Matched Stocks (Intraday Strategy + 09:30 Stock-Selection Methods)</span>
            <div style="font-size:12px; color:var(--text-muted); margin-top:2px;">
                Qualifying intraday stocks matching one or more methods from the immutable 09:30 AM snapshot.
            </div>
        </div>
        <span class="badge badge-bullish">{{ $matchedSignals->count() }} Matched Signal(s)</span>
    </div>

    @if($matchedSignals->isEmpty())
        <p style="color:var(--text-muted); padding:14px 16px;">No intraday signals matched the 09:30 AM stock-selection snapshot for the selected filters.</p>
    @else
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Symbol</th>
                        <th>Stock Name</th>
                        <th>Applied Intraday Strategy</th>
                        <th>All Matching Existing Methods</th>
                        <th>Direction</th>
                        <th>Confirmation Candle (IST)</th>
                        <th class="text-right">Conf. High</th>
                        <th class="text-right">Conf. Low</th>
                        <th class="text-right">Volume</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($matchedSignals as $sig)
                    <tr>
                        <td><strong>{{ $sig->symbol }}</strong></td>
                        <td>{{ $sig->stock_name }}</td>
                        <td>{{ $strategyLabel($sig->strategy_code) }}</td>
                        <td>
                            @foreach($sig->matches->sortBy('method_number') as $m)
                                <span class="badge badge-bullish" style="margin-right:4px; margin-bottom:2px;">{{ $methodLabel($m->method_number) }}</span>
                            @endforeach
                        </td>
                        <td><span class="badge badge-{{ strtolower($sig->market_direction) }}">{{ $sig->market_direction }}</span></td>
                        <td>
                            {{ $sig->confirmation_candle_start_at->copy()->timezone('Asia/Kolkata')->format('H:i') }}
                            -
                            {{ $sig->confirmation_candle_end_at->copy()->timezone('Asia/Kolkata')->format('H:i') }}
                        </td>
                        <td class="text-right">{{ number_format($sig->confirmation_high, 2) }}</td>
                        <td class="text-right">{{ number_format($sig->confirmation_low, 2) }}</td>
                        <td class="text-right">{{ $sig->confirmation_volume !== null ? number_format($sig->confirmation_volume) : '-' }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

<!-- SECTION B: OTHER QUALIFYING STOCKS -->
<div class="card" style="margin-bottom:20px;">
    <div class="card-header">
        <div>
            <span class="card-title">B. Other Qualifying Stocks (Strategy Signals Not in 09:30 Snapshot)</span>
            <div style="font-size:12px; color:var(--text-muted); margin-top:2px;">
                Qualifying intraday stocks that did not appear in Methods 1, 2, or 3 at 09:30 AM.
            </div>
        </div>
        <span class="badge badge-outline">{{ $otherSignals->count() }} Other Signal(s)</span>
    </div>

    @if($otherSignals->isEmpty())
        <p style="color:var(--text-muted); padding:14px 16px;">No additional qualifying intraday signals found for the selected filters.</p>
    @else
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Symbol</th>
                        <th>Stock Name</th>
                        <th>Applied Intraday Strategy</th>
                        <th>Matching Methods</th>
                        <th>Direction</th>
                        <th>Confirmation Candle (IST)</th>
                        <th class="text-right">Conf. High</th>
                        <th class="text-right">Conf. Low</th>
                        <th class="text-right">Volume</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($otherSignals as $sig)
                    <tr>
                        <td><strong>{{ $sig->symbol }}</strong></td>
                        <td>{{ $sig->stock_name }}</td>
                        <td>{{ $strategyLabel($sig->strategy_code) }}</td>
                        <td><span style="color:var(--text-muted); font-size:12px;">None</span></td>
                        <td><span class="badge badge-{{ strtolower($sig->market_direction) }}">{{ $sig->market_direction }}</span></td>
                        <td>
                            {{ $sig->confirmation_candle_start_at->copy()->timezone('Asia/Kolkata')->format('H:i') }}
                            -
                            {{ $sig->confirmation_candle_end_at->copy()->timezone('Asia/Kolkata')->format('H:i') }}
                        </td>
                        <td class="text-right">{{ number_format($sig->confirmation_high, 2) }}</td>
                        <td class="text-right">{{ number_format($sig->confirmation_low, 2) }}</td>
                        <td class="text-right">{{ $sig->confirmation_volume !== null ? number_format($sig->confirmation_volume) : '-' }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

<!-- Automation Execution Monitoring -->
<div class="card">
    <div class="card-header">
        <span class="card-title">Automation Execution Monitor ({{ $tradingDate }})</span>
        <span style="font-size:12px; color:var(--text-muted);">Latest 25 queue/scheduler runs</span>
    </div>
    @if($automationLogs->isEmpty())
        <p style="color:var(--text-muted); padding:14px 16px;">No automated intraday job executions recorded for {{ $tradingDate }} yet.</p>
    @else
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Job Type</th>
                        <th>Slot</th>
                        <th>Scheduled Time</th>
                        <th>Actual Start</th>
                        <th>Completed</th>
                        <th>Status</th>
                        <th>Retries</th>
                        <th>Notes / Error</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($automationLogs as $alog)
                    <tr>
                        <td><code>{{ $alog->job_type }}</code></td>
                        <td>{{ $alog->scheduled_slot ?: '-' }}</td>
                        <td>{{ $alog->scheduled_time ? $alog->scheduled_time->timezone('Asia/Kolkata')->format('H:i:s') : '-' }}</td>
                        <td>{{ $alog->actual_start_at ? $alog->actual_start_at->timezone('Asia/Kolkata')->format('H:i:s') : '-' }}</td>
                        <td>{{ $alog->completed_at ? $alog->completed_at->timezone('Asia/Kolkata')->format('H:i:s') : '-' }}</td>
                        <td><span class="badge {{ $statusBadge($alog->status) }}">{{ $formatStatusLabel($alog->status) }}</span></td>
                        <td>{{ $alog->retry_count }}</td>
                        <td style="font-size:12px; color:#991b1b;">{{ $alog->error_message ?: '-' }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection

@section('scripts')
<script>
(function () {
    var sessionStatusEl = document.getElementById('intraday-session-status');
    if (!sessionStatusEl) return;

    function pollIntradayStatus() {
        var params = new URLSearchParams(window.location.search);
        fetch('/intraday/status?' + params.toString(), {
            headers: { 'Accept': 'application/json' }
        })
        .then(function (res) { return res.json(); })
        .then(function (data) {
            if (!data || !data.success) return;
            var monEl = document.getElementById('intraday-monitoring-time');
            if (monEl && data.monitoring_time_ist) {
                monEl.textContent = data.monitoring_time_ist;
            }
            if (data.counts) {
                var qEl = document.getElementById('intraday-qualifying-count');
                var mEl = document.getElementById('intraday-matched-count');
                if (qEl) qEl.textContent = data.counts.qualifying_stocks;
                if (mEl) mEl.textContent = data.counts.matched_stocks;
            }
        })
        .catch(function () {});
    }

    setInterval(pollIntradayStatus, 15000);
})();
</script>
@endsection
