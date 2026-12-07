@extends('layouts.app')

@section('title', 'Scan History')
@section('page_title', 'Historical Market Scans')

@section('content')
<!-- Filter Bar -->
<div class="card" style="padding:14px 18px; margin-bottom:20px;">
    <form action="{{ route('history') }}" method="GET" style="display:flex; flex-wrap:wrap; gap:12px; align-items:flex-end;">
        <div style="flex:1; min-width:140px;">
            <label class="form-label" style="font-size:12px;" for="date">Scan Date</label>
            <input type="date" name="date" id="date" class="form-control" value="{{ $filters['date'] ?? '' }}">
        </div>

        <div style="flex:1; min-width:140px;">
            <label class="form-label" style="font-size:12px;" for="direction">Market Direction</label>
            <select name="direction" id="direction" class="form-control">
                <option value="">All Directions</option>
                <option value="BULLISH" {{ ($filters['direction'] ?? '') === 'BULLISH' ? 'selected' : '' }}>BULLISH</option>
                <option value="BEARISH" {{ ($filters['direction'] ?? '') === 'BEARISH' ? 'selected' : '' }}>BEARISH</option>
                <option value="NEUTRAL" {{ ($filters['direction'] ?? '') === 'NEUTRAL' ? 'selected' : '' }}>NEUTRAL</option>
                <option value="INVALID" {{ ($filters['direction'] ?? '') === 'INVALID' ? 'selected' : '' }}>INVALID</option>
            </select>
        </div>

        <div style="flex:1; min-width:140px;">
            <label class="form-label" style="font-size:12px;" for="type">Trigger Type</label>
            <select name="type" id="type" class="form-control">
                <option value="">All Types</option>
                <option value="manual" {{ ($filters['type'] ?? '') === 'manual' ? 'selected' : '' }}>Manual</option>
                <option value="cron" {{ ($filters['type'] ?? '') === 'cron' ? 'selected' : '' }}>Cron Scheduled</option>
            </select>
        </div>

        <div style="flex:1; min-width:140px;">
            <label class="form-label" style="font-size:12px;" for="status">Scan Status</label>
            <select name="status" id="status" class="form-control">
                <option value="">All Statuses</option>
                <option value="completed" {{ ($filters['status'] ?? '') === 'completed' ? 'selected' : '' }}>Completed</option>
                <option value="blocked" {{ ($filters['status'] ?? '') === 'blocked' ? 'selected' : '' }}>Blocked</option>
                <option value="failed" {{ ($filters['status'] ?? '') === 'failed' ? 'selected' : '' }}>Failed</option>
            </select>
        </div>

        <div>
            <button type="submit" class="btn btn-secondary" style="height:35px;">Filter Scans</button>
            <a href="{{ route('history') }}" class="btn btn-secondary" style="height:35px;">Reset</a>
        </div>
    </form>
</div>

<!-- History Table -->
<div class="card">
    <div class="card-header">
        <span class="card-title">Immutable Scan Log</span>
        <span style="font-size:12px; color:var(--text-muted);">Total: {{ $scans->total() }} records</span>
    </div>

    @if($scans->isEmpty())
        <p style="color:var(--text-muted); padding:16px 0;">No historical scans matching the selected criteria.</p>
    @else
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Scan Reference</th>
                        <th>Date &amp; Time (IST)</th>
                        <th>Type</th>
                        <th>Direction</th>
                        <th>Nifty 50 Breadth</th>
                        <th>F&amp;O Breadth</th>
                        <th>Coverage</th>
                        <th>Status</th>
                        <th class="text-right">Action</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($scans as $item)
                    @php
                        $dir = $item->market_direction ?: 'INVALID';
                    @endphp
                    <tr>
                        <td>
                            <a href="{{ route('scan.show', $item->id) }}" style="font-weight:600; color:#0284c7; text-decoration:none;">
                                {{ $item->scan_reference }}
                            </a>
                        </td>
                        <td>
                            <div>{{ $item->scan_date->format('d M Y') }}</div>
                            <div style="font-size:11.5px; color:var(--text-muted);">
                                {{ $item->started_at ? $item->started_at->timezone('Asia/Kolkata')->format('h:i:s A') : '-' }}
                            </div>
                        </td>
                        <td><span class="badge badge-outline" style="text-transform:uppercase;">{{ $item->scan_type }}</span></td>
                        <td><span class="badge badge-{{ strtolower($dir) }}">{{ $dir }}</span></td>
                        <td>
                            <span class="val-green">{{ number_format($item->nifty_advance_percentage, 1) }}% Adv</span> /
                            <span class="val-red">{{ number_format($item->nifty_decline_percentage, 1) }}% Dec</span>
                        </td>
                        <td>
                            <span class="val-green">{{ number_format($item->fno_advance_percentage, 1) }}% Adv</span> /
                            <span class="val-red">{{ number_format($item->fno_decline_percentage, 1) }}% Dec</span>
                        </td>
                        <td>{{ number_format($item->data_coverage_percentage, 1) }}%</td>
                        <td>
                            @if($item->scan_status === 'completed')
                                <span class="badge badge-bullish">COMPLETED</span>
                            @elseif($item->scan_status === 'blocked')
                                <span class="badge badge-invalid">BLOCKED</span>
                            @else
                                <span class="badge badge-bearish">{{ strtoupper($item->scan_status) }}</span>
                            @endif
                        </td>
                        <td class="text-right">
                            <a href="{{ route('scan.show', $item->id) }}" class="btn btn-secondary btn-sm">
                                View Snapshot
                            </a>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <div style="margin-top:16px;">
            {{ $scans->links() }}
        </div>
    @endif
</div>
@endsection
