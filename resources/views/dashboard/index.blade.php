@extends('layouts.app')

@section('title', 'Market Scan Dashboard')
@section('page_title', isset($isHistorical) && $isHistorical ? 'Historical Scan: ' . $scan->scan_reference : 'Live Market Scanner Dashboard')

@section('content')

@if($growwStatus !== 'CONNECTED')
<div class="card" style="border-left: 5px solid #0284c7; background: #f0f9ff; margin-bottom: 24px;">
    <div class="card-header" style="border-bottom: 1px solid #bae6fd;">
        <div>
            <span class="card-title" style="color: #0369a1;">⚡ Quick Setup: Connect Groww Trading API</span>
            <div style="font-size:12px; color:#0284c7; margin-top:2px;">
                Enter your official Groww API Key and Secret Token below to automatically connect and authenticate.
            </div>
        </div>
        <span class="badge {{ $growwStatus === 'AUTH_REQUIRED' ? 'badge-invalid' : 'badge-neutral' }}">Groww: {{ $growwStatus }}</span>
    </div>

    <div id="dashboard-groww-feedback" style="padding: 0 16px;"></div>

    <form action="{{ route('settings.groww_credentials') }}" method="POST" id="dashboard-groww-quick-form" style="margin-top:12px;">
        @csrf
        <div class="grid-2" style="margin-bottom:12px;">
            <div class="form-group" style="margin-bottom:0;">
                <label class="form-label" style="font-size:12px; font-weight:600;" for="dash_groww_key">Groww API Key</label>
                <input type="text" name="groww_api_key" id="dash_groww_key" class="form-control" 
                       placeholder="{{ $hasKey ? '•••••••• (API Key configured - enter new to change)' : 'Enter your Groww Trading API Key' }}" autocomplete="off">
            </div>
            <div class="form-group" style="margin-bottom:0;">
                <label class="form-label" style="font-size:12px; font-weight:600;" for="dash_groww_secret">Groww Secret Token / Key</label>
                <input type="password" name="groww_api_secret" id="dash_groww_secret" class="form-control" 
                       placeholder="{{ $hasSecret ? '•••••••• (Secret Token configured - enter new to change)' : 'Enter your Groww Secret Token' }}" autocomplete="off">
            </div>
        </div>

        <details style="margin-bottom:12px;">
            <summary style="font-size:11.5px; color:#0284c7; cursor:pointer; font-weight:600;">
                &plus; Or enter a Bearer Access Token directly (optional)
            </summary>
            <div class="form-group" style="margin-top:8px; margin-bottom:0;">
                <input type="password" name="groww_access_token" id="dash_groww_token" class="form-control" 
                       placeholder="Paste pre-generated Groww Bearer token..." autocomplete="off">
            </div>
        </details>

        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
            <span style="font-size:11.5px; color:var(--text-muted);">
                Encrypted using AES-256 (Laravel Crypt). Daily token is auto-refreshed at 06:00 AM IST.
            </span>
            <div style="display:flex; gap:8px;">
                @if($hasKey && $hasSecret)
                <button type="button" id="btn-dash-generate-token" class="btn btn-secondary btn-sm" style="padding:7px 14px; font-weight:600;">
                    ⚡ Auto-Generate Token
                </button>
                @endif
                <button type="submit" id="btn-dash-save-groww" class="btn btn-primary" style="padding:8px 20px; font-weight:600;">
                    Save &amp; Connect Groww API
                </button>
            </div>
        </div>
    </form>
</div>
@endif

@if(!$scan)
    <div class="card" style="text-align:center; padding:48px 20px;">
        <h3 style="font-size:18px; margin-bottom:8px;">No Market Scan Available</h3>
        <p style="color:var(--text-secondary); margin-bottom:20px;">Click the button below to initiate the daily Indian stock market breadth and selection scan.</p>
        <button type="button" class="btn btn-primary btn-trigger-scan" id="btn-dash-scan" style="padding:10px 24px; font-weight:600;">
            <svg width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24" style="margin-right:6px;"><polygon points="5 3 19 12 5 21 5 3"></polygon></svg>
            Execute Scan Now
        </button>
    </div>
@else
    @php
        $dir = $scan->market_direction ?? 'INVALID';
        $dirClass = strtolower($dir);
        $niftyAdvPerc = number_format($scan->nifty_advance_percentage, 2);
        $niftyDecPerc = number_format($scan->nifty_decline_percentage, 2);
        $fnoAdvPerc = number_format($scan->fno_advance_percentage, 2);
        $fnoDecPerc = number_format($scan->fno_decline_percentage, 2);
        $niftyDirectionalTotal = $scan->nifty_advances + $scan->nifty_declines;
        $fnoDirectionalTotal = $scan->fno_advances + $scan->fno_declines;
        $gatePassed = in_array($dir, ['BULLISH', 'BEARISH']);
    @endphp

    <!-- 1. Market Direction Banner -->
    <div class="market-banner is-{{ $dirClass }}">
        <div class="direction-header">
            <div>
                <span style="font-size:12px; font-weight:700; text-transform:uppercase; color:var(--text-muted); letter-spacing:0.5px;">Market Direction Gate</span>
                <div style="margin-top:4px;">
                    <span class="direction-pill-large badge-{{ $dirClass }}">{{ $dir }}</span>
                    @if(isset($isHistorical) && $isHistorical)
                        <span class="badge badge-outline" style="margin-left:8px;">Historical Snapshot ({{ $scan->scan_date->format('d M Y') }})</span>
                    @endif
                </div>
            </div>
            <div style="text-align:right;">
                <div style="font-size:12px; color:var(--text-muted);">Reference: <strong>{{ $scan->scan_reference }}</strong></div>
                <div style="font-size:12px; color:var(--text-muted);">Type: <strong style="text-transform:uppercase;">{{ $scan->scan_type }}</strong> &bull; Status: <strong style="text-transform:uppercase;">{{ $scan->scan_status }}</strong></div>
            </div>
        </div>

        <div class="direction-reason">
            <strong>Market Gate Decision:</strong> {{ $scan->final_market_reason }}
        </div>
    </div>

    <!-- 2. Dual Breadth Cards: NIFTY 50 and F&O Side by Side -->
    <div class="grid-2">
        <!-- NIFTY 50 Card -->
        <div class="card">
            <div class="card-header">
                <span class="card-title">Nifty 50 Universe Breadth</span>
                <span class="badge badge-{{ strtolower($scan->nifty_direction ?: 'neutral') }}">
                    {{ $scan->nifty_direction ?: 'NEUTRAL' }}
                </span>
            </div>
            <table class="metrics-table">
                <tbody>
                    <tr>
                        <td>Total Active Constituents</td>
                        <td>{{ $scan->nifty_advances + $scan->nifty_declines + $scan->nifty_unchanged }}</td>
                    </tr>
                    <tr>
                        <td>Advances (Price Change &gt; 0)</td>
                        <td class="val-green">{{ $scan->nifty_advances }}</td>
                    </tr>
                    <tr>
                        <td>Declines (Price Change &lt; 0)</td>
                        <td class="val-red">{{ $scan->nifty_declines }}</td>
                    </tr>
                    <tr>
                        <td>Unchanged (Excluded from Denominator)</td>
                        <td>{{ $scan->nifty_unchanged }}</td>
                    </tr>
                    <tr>
                        <td>Directional Denominator (Adv + Dec)</td>
                        <td>{{ $niftyDirectionalTotal }}</td>
                    </tr>
                    <tr>
                        <td>Advance Percentage</td>
                        <td class="val-green">{{ $niftyAdvPerc }}%</td>
                    </tr>
                    <tr>
                        <td>Decline Percentage</td>
                        <td class="val-red">{{ $niftyDecPerc }}%</td>
                    </tr>
                    <tr>
                        <td>Data Coverage</td>
                        <td>{{ number_format($scan->data_coverage_percentage, 2) }}%</td>
                    </tr>
                    <tr>
                        <td>60:40 Condition Status</td>
                        <td>
                            <span class="badge {{ $scan->nifty_condition_status === 'PASS' ? 'badge-bullish' : 'badge-neutral' }}">
                                {{ $scan->nifty_condition_status ?: 'N/A' }}
                            </span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- F&O Equity Card -->
        <div class="card">
            <div class="card-header">
                <span class="card-title">F&O Equity Universe Breadth</span>
                <span class="badge badge-{{ strtolower($scan->fno_direction ?: 'neutral') }}">
                    {{ $scan->fno_direction ?: 'NEUTRAL' }}
                </span>
            </div>
            <table class="metrics-table">
                <tbody>
                    <tr>
                        <td>Total Active Underlyings</td>
                        <td>{{ $scan->fno_advances + $scan->fno_declines + $scan->fno_unchanged }}</td>
                    </tr>
                    <tr>
                        <td>Advances (Price Change &gt; 0)</td>
                        <td class="val-green">{{ $scan->fno_advances }}</td>
                    </tr>
                    <tr>
                        <td>Declines (Price Change &lt; 0)</td>
                        <td class="val-red">{{ $scan->fno_declines }}</td>
                    </tr>
                    <tr>
                        <td>Unchanged (Excluded from Denominator)</td>
                        <td>{{ $scan->fno_unchanged }}</td>
                    </tr>
                    <tr>
                        <td>Directional Denominator (Adv + Dec)</td>
                        <td>{{ $fnoDirectionalTotal }}</td>
                    </tr>
                    <tr>
                        <td>Advance Percentage</td>
                        <td class="val-green">{{ $fnoAdvPerc }}%</td>
                    </tr>
                    <tr>
                        <td>Decline Percentage</td>
                        <td class="val-red">{{ $fnoDecPerc }}%</td>
                    </tr>
                    <tr>
                        <td>Data Coverage</td>
                        <td>{{ number_format($scan->data_coverage_percentage, 2) }}%</td>
                    </tr>
                    <tr>
                        <td>60:40 Condition Status</td>
                        <td>
                            <span class="badge {{ $scan->fno_condition_status === 'PASS' ? 'badge-bullish' : 'badge-neutral' }}">
                                {{ $scan->fno_condition_status ?: 'N/A' }}
                            </span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <!-- 3. Selection Results or Blocked Gate Explanation -->
    @if(!$gatePassed)
        <div class="card" style="border-left: 4px solid #f97316;">
            <div class="card-header">
                <span class="card-title" style="color:#c2410c;">Stock Selection Methods Blocked</span>
                <span class="badge badge-invalid">Global Gate Enforced</span>
            </div>
            <p style="color:var(--text-secondary); line-height:1.6; margin-bottom:12px;">
                The market-direction gate requires <strong>both Nifty 50 and F&O universes</strong> to independently satisfy the 60:40 threshold and agree in direction (BULLISH or BEARISH).
            </p>
            <div class="alert alert-warning" style="margin-bottom:0;">
                <strong>Gate Result:</strong> {{ $scan->final_market_reason }}
                <br>
                <em>As mandated by financial strategy rules, Method 1 (OI Spurts), Method 2 (F&O Gainers/Losers), and Method 3 (Sector Heatmap) were NOT executed for this scan.</em>
            </div>
        </div>
    @else
        <!-- Selection Results Tabs -->
        <div class="tabs-container">
            <div class="tabs-nav">
                <button type="button" class="tab-btn active" data-tab="tab-common">Common Stocks (Overlap)</button>
                <button type="button" class="tab-btn" data-tab="tab-m1">Method 1: OI Spurts</button>
                <button type="button" class="tab-btn" data-tab="tab-m2">Method 2: F&O Momentum</button>
                <button type="button" class="tab-btn" data-tab="tab-m3">Method 3: Sector Heatmap</button>
                <button type="button" class="tab-btn" data-tab="tab-rejected">Rejected Candidates</button>
            </div>

            <!-- Tab: Common Stocks -->
            <div id="tab-common" class="tab-content active">
                <div class="card">
                    <div class="card-header">
                        <span class="card-title">Common Stocks — All Three Methods (High Conviction)</span>
                        <span class="badge badge-bullish">{{ count($commonStocks['all_three_methods']) }} Stock(s)</span>
                    </div>
                    @if(empty($commonStocks['all_three_methods']))
                        <p style="color:var(--text-muted); padding:10px 0;">No stocks appeared simultaneously in all 3 selection methods for this scan.</p>
                    @else
                        <div class="table-responsive">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th>Symbol</th>
                                        <th>Company Name</th>
                                        <th>Sectors</th>
                                        <th class="text-center">Method 1 (OI)</th>
                                        <th class="text-center">Method 2 (F&amp;O)</th>
                                        <th class="text-center">Method 3 (Heatmap)</th>
                                        <th class="text-center">Support Count</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($commonStocks['all_three_methods'] as $c)
                                    <tr>
                                        <td><strong>{{ $c['symbol'] }}</strong></td>
                                        <td>{{ $c['company_name'] }}</td>
                                        <td>{{ $c['sector_membership'] }}</td>
                                        <td class="text-center"><span class="badge badge-bullish">YES</span></td>
                                        <td class="text-center"><span class="badge badge-bullish">YES</span></td>
                                        <td class="text-center"><span class="badge badge-bullish">YES</span></td>
                                        <td class="text-center"><strong>3 / 3</strong></td>
                                    </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>

                <div class="card">
                    <div class="card-header">
                        <span class="card-title">Common Stocks — Any Two Methods</span>
                        <span class="badge badge-outline">{{ count($commonStocks['any_two_methods']) }} Stock(s)</span>
                    </div>
                    @if(empty($commonStocks['any_two_methods']))
                        <p style="color:var(--text-muted); padding:10px 0;">No stocks qualified across at least 2 methods for this scan.</p>
                    @else
                        <div class="table-responsive">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th>Symbol</th>
                                        <th>Company Name</th>
                                        <th>Sectors</th>
                                        <th class="text-center">Method 1</th>
                                        <th class="text-center">Method 2</th>
                                        <th class="text-center">Method 3</th>
                                        <th class="text-center">Supporting Methods</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($commonStocks['any_two_methods'] as $c)
                                    <tr>
                                        <td><strong>{{ $c['symbol'] }}</strong></td>
                                        <td>{{ $c['company_name'] }}</td>
                                        <td>{{ $c['sector_membership'] }}</td>
                                        <td class="text-center">{!! $c['method_1_selected'] ? '<span class="badge badge-bullish">YES</span>' : '<span style="color:var(--text-muted);">-</span>' !!}</td>
                                        <td class="text-center">{!! $c['method_2_selected'] ? '<span class="badge badge-bullish">YES</span>' : '<span style="color:var(--text-muted);">-</span>' !!}</td>
                                        <td class="text-center">{!! $c['method_3_selected'] ? '<span class="badge badge-bullish">YES</span>' : '<span style="color:var(--text-muted);">-</span>' !!}</td>
                                        <td class="text-center"><strong>{{ $c['supporting_methods_count'] }}</strong></td>
                                    </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>

            <!-- Tab: Method 1 (OI Spurts) -->
            <div id="tab-m1" class="tab-content">
                @php
                    $m1Res = $scan->methodResults->firstWhere('method_number', 1);
                    $m1TopLimit = max(1, (int) \App\Models\ScanSetting::get('method_1_initial_candidates', 5));
                    $m1InitialTop = $method1Candidates->sortBy('ranking')->take($m1TopLimit)->values();
                    $m1Selected = $m1InitialTop->where('selected', true)->values();
                @endphp
                <div class="card">
                    <div class="card-header">
                        <div>
                            <span class="card-title">Method 1: Open Interest (OI) Spurts</span>
                            <div style="font-size:12px; color:var(--text-secondary); margin-top:2px;">
                                Universe: 13 Sector Groups &bull; Source: Active Stock Futures (OI Change %) &bull; Initial Top {{ $m1TopLimit }} &rarr; All In-Direction Eligible
                            </div>
                        </div>
                        <span class="badge badge-bullish">{{ $m1Selected->count() }} Selected</span>
                    </div>

                    @if($m1Res && $m1Res->explanation)
                        <div class="alert alert-info" style="margin-bottom:16px;">
                            {{ $m1Res->explanation }}
                        </div>
                    @endif

                    <h4 style="font-size:14px; font-weight:600; margin-bottom:12px;">Final Selected Stocks (In Market Direction)</h4>
                    @if($m1Selected->isEmpty())
                        <p style="color:var(--text-muted); padding:10px 0;">No stocks satisfied the Method 1 selection criteria for this scan.</p>
                    @else
                        <div class="table-responsive" style="margin-bottom:20px;">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th>OI Rank</th>
                                        <th>Symbol</th>
                                        <th>Company Name</th>
                                        <th>Sector</th>
                                        <th class="text-right">OI Change % (F&amp;O)</th>
                                        <th class="text-right">Price Change % (Cash)</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($m1Selected as $cand)
                                    <tr>
                                        <td><strong>#{{ $cand->ranking }}</strong></td>
                                        <td><strong>{{ $cand->stock ? $cand->stock->symbol : '-' }}</strong></td>
                                        <td>{{ $cand->stock ? $cand->stock->company_name : '-' }}</td>
                                        <td>{{ $cand->sector ? $cand->sector->name : '-' }}</td>
                                        <td class="text-right {{ ($cand->oi_change_percentage ?? 0) >= 0 ? 'val-green' : 'val-red' }}">
                                            <strong>{{ $cand->oi_change_percentage !== null ? (($cand->oi_change_percentage >= 0 ? '+' : '') . number_format($cand->oi_change_percentage, 2) . '%') : '-' }}</strong>
                                        </td>
                                        <td class="text-right {{ ($cand->price_change_percentage ?? 0) >= 0 ? 'val-green' : 'val-red' }}">
                                            {{ $cand->price_change_percentage !== null ? (($cand->price_change_percentage >= 0 ? '+' : '') . number_format($cand->price_change_percentage, 2) . '%') : '-' }}
                                        </td>
                                        <td><span class="badge badge-bullish">SELECTED</span></td>
                                    </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif

                    <h4 style="font-size:14px; font-weight:600; margin:20px 0 12px 0;">Initially Selected Top 5 Stocks (Ranked by OI Change %)</h4>
                    @if($m1InitialTop->isEmpty())
                        <p style="color:var(--text-muted); padding:10px 0;">No initial OI spurts candidates were recorded for this scan.</p>
                    @else
                        <div class="table-responsive">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th>OI Rank</th>
                                        <th>Symbol</th>
                                        <th>Company Name</th>
                                        <th>Sector</th>
                                        <th class="text-right">OI Change % (F&amp;O)</th>
                                        <th class="text-right">Price Change % (Cash)</th>
                                        <th>Filter Outcome</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($m1InitialTop as $cand)
                                    <tr style="{{ $cand->selected ? 'background:#f0fdf4;' : '' }}">
                                        <td><strong>#{{ $cand->ranking }}</strong></td>
                                        <td><strong>{{ $cand->stock ? $cand->stock->symbol : '-' }}</strong></td>
                                        <td>{{ $cand->stock ? $cand->stock->company_name : '-' }}</td>
                                        <td>{{ $cand->sector ? $cand->sector->name : '-' }}</td>
                                        <td class="text-right {{ ($cand->oi_change_percentage ?? 0) >= 0 ? 'val-green' : 'val-red' }}">
                                            <strong>{{ $cand->oi_change_percentage !== null ? (($cand->oi_change_percentage >= 0 ? '+' : '') . number_format($cand->oi_change_percentage, 2) . '%') : '-' }}</strong>
                                        </td>
                                        <td class="text-right {{ ($cand->price_change_percentage ?? 0) >= 0 ? 'val-green' : 'val-red' }}">
                                            {{ $cand->price_change_percentage !== null ? (($cand->price_change_percentage >= 0 ? '+' : '') . number_format($cand->price_change_percentage, 2) . '%') : '-' }}
                                        </td>
                                        <td>
                                            @if($cand->selected)
                                                <span class="badge badge-bullish">SELECTED</span>
                                            @else
                                                <span class="badge badge-bearish">REJECTED</span>
                                                @if($cand->rejection_reason)
                                                    <div style="color:#991b1b; font-size:12px; margin-top:4px;">{{ $cand->rejection_reason }}</div>
                                                @endif
                                            @endif
                                        </td>
                                    </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>

            <!-- Tab: Method 2 (F&O Gainers/Losers) -->
            <div id="tab-m2" class="tab-content">
                @php
                    $m2Res = $scan->methodResults->firstWhere('method_number', 2);
                    $m2Selected = $method2Candidates->where('selected', true);
                @endphp
                <div class="card">
                    <div class="card-header">
                        <div>
                            <span class="card-title">Method 2: F&amp;O Top Gainers &amp; Losers</span>
                            <div style="font-size:12px; color:var(--text-secondary); margin-top:2px;">
                                Universe: All Eligible F&amp;O Equity Underlyings &bull; Max Price Move: &le; 5.0% &bull; Max Selections: 5
                            </div>
                        </div>
                        <span class="badge badge-bullish">{{ $m2Selected->count() }} Selected</span>
                    </div>

                    @if($m2Res && $m2Res->explanation)
                        <div class="alert alert-info" style="margin-bottom:16px;">
                            {{ $m2Res->explanation }}
                        </div>
                    @endif

                    @if($m2Selected->isEmpty())
                        <p style="color:var(--text-muted); padding:10px 0;">No stocks selected under Method 2.</p>
                    @else
                        <div class="table-responsive">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th>Rank</th>
                                        <th>Symbol</th>
                                        <th>Company Name</th>
                                        <th>Sector</th>
                                        <th class="text-right">Price Change %</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($m2Selected as $cand)
                                    <tr>
                                        <td><strong>#{{ $cand->ranking }}</strong></td>
                                        <td><strong>{{ $cand->stock ? $cand->stock->symbol : '-' }}</strong></td>
                                        <td>{{ $cand->stock ? $cand->stock->company_name : '-' }}</td>
                                        <td>{{ $cand->sector ? $cand->sector->name : '-' }}</td>
                                        <td class="text-right {{ $cand->price_change_percentage >= 0 ? 'val-green' : 'val-red' }}">
                                            <strong>{{ number_format($cand->price_change_percentage, 2) }}%</strong>
                                        </td>
                                        <td><span class="badge badge-bullish">SELECTED</span></td>
                                    </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>

            <!-- Tab: Method 3 (Sector Heatmap) -->
            <div id="tab-m3" class="tab-content">
                @php
                    $m3Res = $scan->methodResults->firstWhere('method_number', 3);
                    $m3Selected = $method3Candidates->where('selected', true);
                    $sectorSnaps = $scan->sectorSnapshots->sortBy('ranking');
                @endphp
                <div class="card">
                    <div class="card-header">
                        <div>
                            <span class="card-title">Method 3: Sector Index Rankings</span>
                            <div style="font-size:12px; color:var(--text-secondary); margin-top:2px;">
                                Top 2 Sectors Selected &bull; Max 5 Stocks per Chosen Sector
                            </div>
                        </div>
                        <span class="badge badge-outline">{{ $sectorSnaps->where('is_selected', true)->count() }} Top Sectors</span>
                    </div>

                    @if($m3Res && $m3Res->explanation)
                        <div class="alert alert-info" style="margin-bottom:16px;">
                            {{ $m3Res->explanation }}
                        </div>
                    @endif

                    <div class="table-responsive" style="margin-bottom:20px;">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Rank</th>
                                    <th>Sector Name</th>
                                    <th>Index Symbol</th>
                                    <th class="text-right">Day Change %</th>
                                    <th>Heatmap Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($sectorSnaps as $snap)
                                <tr style="{{ $snap->is_selected ? 'background:#f0fdf4;' : '' }}">
                                    <td><strong>#{{ $snap->ranking ?? '-' }}</strong></td>
                                    <td><strong>{{ $snap->sector ? $snap->sector->name : '-' }}</strong></td>
                                    <td>{{ $snap->index_symbol }}</td>
                                    <td class="text-right {{ ($snap->change_percentage ?? 0) >= 0 ? 'val-green' : 'val-red' }}">
                                        <strong>{{ $snap->change_percentage !== null ? number_format($snap->change_percentage, 2) . '%' : 'N/A' }}</strong>
                                    </td>
                                    <td>
                                        @if($snap->is_selected)
                                            <span class="badge badge-bullish">TOP 2 SELECTED</span>
                                        @else
                                            <span style="color:var(--text-muted); font-size:12px;">Rank #{{ $snap->ranking }}</span>
                                        @endif
                                    </td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <h4 style="font-size:14px; font-weight:600; margin-bottom:12px;">Stocks Selected from Top Performing Sectors (Max 5/Sector)</h4>
                    @if($m3Selected->isEmpty())
                        <p style="color:var(--text-muted); padding:10px 0;">No stocks selected under Method 3.</p>
                    @else
                        <div class="table-responsive">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th>Sector</th>
                                        <th>Sector Rank</th>
                                        <th>Symbol</th>
                                        <th>Company Name</th>
                                        <th class="text-right">Price Change %</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($m3Selected as $cand)
                                    <tr>
                                        <td><strong>{{ $cand->sector ? $cand->sector->name : '-' }}</strong></td>
                                        <td>#{{ $cand->ranking }}</td>
                                        <td><strong>{{ $cand->stock ? $cand->stock->symbol : '-' }}</strong></td>
                                        <td>{{ $cand->stock ? $cand->stock->company_name : '-' }}</td>
                                        <td class="text-right {{ $cand->price_change_percentage >= 0 ? 'val-green' : 'val-red' }}">
                                            <strong>{{ number_format($cand->price_change_percentage, 2) }}%</strong>
                                        </td>
                                        <td><span class="badge badge-bullish">SELECTED</span></td>
                                    </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>

            <!-- Tab: Rejected Candidates -->
            <div id="tab-rejected" class="tab-content">
                @php
                    $allRejected = $scan->candidates->where('selected', false);
                @endphp
                <div class="card">
                    <div class="card-header">
                        <span class="card-title">Rejected Candidates &amp; Audit Reasons</span>
                        <span class="badge badge-outline">{{ $allRejected->count() }} Rejected</span>
                    </div>

                    @if($allRejected->isEmpty())
                        <p style="color:var(--text-muted); padding:10px 0;">No candidates were rejected for this scan.</p>
                    @else
                        <div class="table-responsive">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th>Method</th>
                                        <th>Symbol</th>
                                        <th>Company Name</th>
                                        <th class="text-right">Price Change %</th>
                                        <th class="text-right">OI Change %</th>
                                        <th>Rejection Reason</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($allRejected as $cand)
                                    <tr>
                                        <td>Method {{ $cand->method_number }}</td>
                                        <td><strong>{{ $cand->stock ? $cand->stock->symbol : '-' }}</strong></td>
                                        <td>{{ $cand->stock ? $cand->stock->company_name : '-' }}</td>
                                        <td class="text-right">{{ $cand->price_change_percentage !== null ? number_format($cand->price_change_percentage, 2) . '%' : '-' }}</td>
                                        <td class="text-right">{{ $cand->oi_change_percentage !== null ? number_format($cand->oi_change_percentage, 2) . '%' : '-' }}</td>
                                        <td style="color:#991b1b; font-size:12.5px;">{{ $cand->rejection_reason }}</td>
                                    </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    @endif
@endif
@endsection
