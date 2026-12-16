@extends('layouts.app')

@section('title', 'Application Settings')
@section('page_title', 'Stock Scanner Settings')

@section('content')
<!-- SYSTEM DIAGNOSTICS & RUNTIME HEALTH -->
<div class="card" style="margin-bottom:20px; background: #f8fafc; border: 1px solid var(--border-color);">
    <div class="card-header" style="background: transparent; border-bottom: 1px solid var(--border-color);">
        <div>
            <span class="card-title" style="display:flex; align-items:center; gap:8px;">
                <svg width="18" height="18" fill="none" stroke="#0284c7" stroke-width="2" viewBox="0 0 24 24"><path d="M22 12h-4l-3 9L9 3l-3 9H2"></path></svg>
                System Diagnostics &amp; Runtime Health
            </span>
            <div style="font-size:12px; color:var(--text-muted);">Real-time runtime limits, database records, and distributed lock status</div>
        </div>
        <div style="display:flex; align-items:center; gap:8px;">
            <span class="badge" style="background: {{ $diagnostics['lock_status'] === 'UNLOCKED' ? 'rgba(16,185,129,0.15)' : 'rgba(239,68,68,0.15)' }}; color: {{ $diagnostics['lock_status'] === 'UNLOCKED' ? '#10b981' : '#ef4444' }}; font-weight:700;">
                Lock: {{ $diagnostics['lock_status'] }}
            </span>
            <span class="badge" style="background: rgba(14,165,233,0.15); color: #0284c7; font-weight:600;">
                PHP {{ $diagnostics['php_version'] }}
            </span>
        </div>
    </div>
    <div class="card-body" style="padding:16px 20px;">
        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap:14px; font-size:12px;">
            <div>
                <span style="color:var(--text-muted); display:block; font-size:11px;">MAX EXECUTION TIME</span>
                <strong style="font-size:13px; color:var(--text-primary);">{{ $diagnostics['max_execution_time'] }}</strong>
                <div style="color:#10b981; font-size:10.5px;">State machine bounded &le;15s</div>
            </div>
            <div>
                <span style="color:var(--text-muted); display:block; font-size:11px;">MEMORY LIMIT</span>
                <strong style="font-size:13px; color:var(--text-primary);">{{ $diagnostics['memory_limit'] }}</strong>
            </div>
            <div>
                <span style="color:var(--text-muted); display:block; font-size:11px;">CURL &amp; OPENSSL</span>
                <strong style="font-size:13px; color:var(--text-primary);">v{{ $diagnostics['curl_version'] }}</strong>
            </div>
            <div>
                <span style="color:var(--text-muted); display:block; font-size:11px;">CURRENT IST TIME</span>
                <strong style="font-size:13px; color:var(--text-primary);">{{ $diagnostics['ist_time'] }}</strong>
            </div>
            <div>
                <span style="color:var(--text-muted); display:block; font-size:11px;">INSTRUMENT MASTER</span>
                <strong style="font-size:13px; color:var(--text-primary);">{{ number_format($diagnostics['instruments_count']) }} items</strong>
                <div style="color:var(--text-muted); font-size:10.5px;">Last: {{ $diagnostics['last_sync'] }}</div>
            </div>
            <div>
                <span style="color:var(--text-muted); display:block; font-size:11px;">CLI COMMANDS</span>
                <span style="font-family:monospace; font-size:11px; background:rgba(0,0,0,0.05); padding:2px 4px; border-radius:3px;">artisan scanner:diagnose</span>
            </div>
        </div>
    </div>
</div>

<form action="{{ route('settings.update') }}" method="POST">
    @csrf

    <!-- SECTION G: Market Data & Groww Integration -->
    <div class="card">
        <div class="card-header">
            <div>
                <span class="card-title">G. Market Data &amp; Groww API Integration</span>
                <div style="font-size:12px; color:var(--text-muted);">Configure official Groww Trading API credentials and rate limiting</div>
            </div>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                <button type="submit" formaction="{{ route('settings.groww_credentials') }}" class="btn btn-primary btn-sm">Save Groww API Only</button>
                <button type="button" id="btn-generate-groww-token" class="btn btn-secondary btn-sm" title="Generate today's Bearer token from saved API Key and Secret">⚡ Auto-Generate Token</button>
                <button type="button" id="btn-test-groww" class="btn btn-secondary btn-sm">Test API Health</button>
                <button type="button" id="btn-sync-instruments" class="btn btn-secondary btn-sm">Sync Instruments</button>
            </div>
        </div>

        <div id="test-groww-result"></div>
        <div id="sync-instruments-result"></div>

        <div class="grid-2" style="margin-top:12px;">
            <div class="form-group">
                <label class="form-label" for="groww_api_key">Groww API Key</label>
                <input type="text" name="groww_api_key" id="groww_api_key" class="form-control"
                       placeholder="{{ $hasKey ? '•••••••• (API Key configured - enter new to change)' : 'Enter Groww API Key' }}" autocomplete="off">
                <span class="form-hint">Used to automatically generate and refresh your Bearer token daily.</span>
            </div>

            <div class="form-group">
                <label class="form-label" for="groww_api_secret">Groww API Secret / Secret Token</label>
                <input type="password" name="groww_api_secret" id="groww_api_secret" class="form-control"
                       placeholder="{{ $hasSecret ? '•••••••• (Secret Token configured - enter new to change)' : 'Enter Secret Token' }}" autocomplete="off">
                <span class="form-hint">Encrypted using AES-256 (Laravel Crypt). Never logged or displayed.</span>
            </div>
        </div>

        <div class="grid-2">
            <div class="form-group">
                <label class="form-label" for="groww_access_token">Groww Bearer Access Token (Auto-Generated or Direct)</label>
                <input type="password" name="groww_access_token" id="groww_access_token" class="form-control"
                       placeholder="{{ $hasToken ? '•••••••• (Active Bearer token configured - enter new token to override)' : 'Auto-generated from Key & Secret, or paste Bearer token' }}" autocomplete="off">
                <span class="form-hint">Tokens expire daily at 06:00 AM IST. Automatically refreshed if Key &amp; Secret are configured.</span>
            </div>

            <div class="form-group">
                <label class="form-label">Provider Connection Status</label>
                <div style="padding:8px 0;">
                    <span class="status-indicator">
                        <span class="status-dot {{ $tokenStatus['valid'] ? 'online' : 'offline' }}"></span>
                        <strong>{{ $tokenStatus['status'] }}</strong> &bull; {{ $tokenStatus['message'] }}
                    </span>
                    <div style="font-size:11.5px; color:var(--text-muted); margin-top:4px;">
                        Last Successful Call: {{ \App\Models\ScanSetting::get('groww_last_successful_connection') ?: 'None' }}
                    </div>
                </div>
            </div>
        </div>

        <div class="grid-2">
            <div class="form-group">
                <label class="form-label" for="groww_api_rate_limit_per_sec">Rate Limit: Max Requests / Second</label>
                <input type="number" name="groww_api_rate_limit_per_sec" id="groww_api_rate_limit_per_sec" class="form-control"
                       value="{{ $settings['groww_api_rate_limit_per_sec']->value ?? 10 }}" min="1" max="20" required>
                <span class="form-hint">Official Groww live data limit: 10 req/sec</span>
            </div>

            <div class="form-group">
                <label class="form-label" for="groww_api_rate_limit_per_min">Rate Limit: Max Requests / Minute</label>
                <input type="number" name="groww_api_rate_limit_per_min" id="groww_api_rate_limit_per_min" class="form-control"
                       value="{{ $settings['groww_api_rate_limit_per_min']->value ?? 300 }}" min="10" max="600" required>
                <span class="form-hint">Official Groww live data limit: 300 req/min</span>
            </div>
        </div>
    </div>

    <!-- SECTION A: Market Direction Gate -->
    <div class="card">
        <div class="card-header">
            <span class="card-title">A. Market Direction Gate (60:40 Threshold)</span>
            <span class="badge badge-outline">Global Gate</span>
        </div>

        <div class="grid-3">
            <div class="form-group">
                <label class="form-label" for="advance_threshold_percentage">Advance Threshold (%)</label>
                <input type="number" step="0.1" name="advance_threshold_percentage" id="advance_threshold_percentage" class="form-control"
                       value="{{ $settings['advance_threshold_percentage']->value ?? 60.0 }}" required>
                <span class="form-hint">Default: 60% for Bullish</span>
            </div>

            <div class="form-group">
                <label class="form-label" for="decline_threshold_percentage">Decline Threshold (%)</label>
                <input type="number" step="0.1" name="decline_threshold_percentage" id="decline_threshold_percentage" class="form-control"
                       value="{{ $settings['decline_threshold_percentage']->value ?? 60.0 }}" required>
                <span class="form-hint">Default: 60% for Bearish</span>
            </div>

            <div class="form-group">
                <label class="form-label" for="unchanged_tolerance_percentage">Unchanged Tolerance (%)</label>
                <input type="number" step="0.01" name="unchanged_tolerance_percentage" id="unchanged_tolerance_percentage" class="form-control"
                       value="{{ $settings['unchanged_tolerance_percentage']->value ?? 0.0 }}" required>
                <span class="form-hint">Default: 0.00%</span>
            </div>
        </div>

        <div class="grid-3">
            <div class="form-group">
                <label class="form-label" for="min_data_coverage_percentage">Minimum Data Coverage (%)</label>
                <input type="number" step="0.1" name="min_data_coverage_percentage" id="min_data_coverage_percentage" class="form-control"
                       value="{{ $settings['min_data_coverage_percentage']->value ?? 100.0 }}" required>
                <span class="form-hint">Default: 100% required</span>
            </div>

            <div class="form-group">
                <label class="form-label" for="max_data_age_minutes">Max Data Age (Minutes)</label>
                <input type="number" name="max_data_age_minutes" id="max_data_age_minutes" class="form-control"
                       value="{{ $settings['max_data_age_minutes']->value ?? 15 }}" required>
                <span class="form-hint">Maximum age of market quotes</span>
            </div>

            <div class="form-group">
                <label class="form-label" for="api_retry_count">API Request Retries</label>
                <input type="number" name="api_retry_count" id="api_retry_count" class="form-control"
                       value="{{ $settings['api_retry_count']->value ?? 2 }}" min="0" max="5" required>
                <span class="form-hint">Max retries on 429/5xx (Never endless)</span>
            </div>
        </div>

        <div class="grid-2">
            <div class="form-group">
                <label class="form-checkbox">
                    <input type="checkbox" name="exclude_unchanged" value="1" {{ ($settings['exclude_unchanged']->value ?? '1') === '1' ? 'checked' : '' }}>
                    <span><strong>Exclude unchanged stocks from ratio denominator</strong> (Strict Part 8 rule)</span>
                </label>
            </div>
            <div class="form-group">
                <label class="form-checkbox">
                    <input type="checkbox" name="both_universes_must_agree" value="1" {{ ($settings['both_universes_must_agree']->value ?? '1') === '1' ? 'checked' : '' }}>
                    <span><strong>Both Nifty 50 and F&amp;O must agree</strong> to open stock selection</span>
                </label>
            </div>
        </div>
    </div>

    <!-- SECTION B & C: Method 1 and Method 2 -->
    <div class="grid-2">
        <!-- Method 1: OI Spurts -->
        <div class="card">
            <div class="card-header">
                <span class="card-title">B. Method 1: OI Spurts</span>
                <label class="form-checkbox" style="margin:0;">
                    <input type="checkbox" name="method_1_enabled" value="1" {{ ($settings['method_1_enabled']->value ?? '1') === '1' ? 'checked' : '' }}>
                    <span>Enabled</span>
                </label>
            </div>

            <div class="form-group">
                <label class="form-label" for="method_1_initial_candidates">Initial Top Candidates to Examine</label>
                <input type="number" name="method_1_initial_candidates" id="method_1_initial_candidates" class="form-control"
                       value="{{ $settings['method_1_initial_candidates']->value ?? 5 }}" min="1" max="20" required>
                <span class="form-hint">Default: 5 (Top 5 before filters)</span>
            </div>

            <div class="form-group">
                <label class="form-label" for="method_1_final_selected">Maximum Final Selected Stocks</label>
                <input type="number" name="method_1_final_selected" id="method_1_final_selected" class="form-control"
                       value="{{ $settings['method_1_final_selected']->value ?? 5 }}" min="1" max="10" required>
                <span class="form-hint">Default: 5 (All eligible in-direction stocks from Top 5)</span>
            </div>

            <div class="form-group">
                <label class="form-label" for="method_1_max_price_movement">Maximum Absolute Price Movement (%)</label>
                <input type="number" step="0.1" name="method_1_max_price_movement" id="method_1_max_price_movement" class="form-control"
                       value="{{ $settings['method_1_max_price_movement']->value ?? 5.0 }}" required>
                <span class="form-hint">Default: 5% (Reject if &gt; 5%)</span>
            </div>

            <div class="form-group">
                <label class="form-checkbox">
                    <input type="checkbox" name="method_1_replace_rejected" value="1" {{ ($settings['method_1_replace_rejected']->value ?? '0') === '1' ? 'checked' : '' }}>
                    <span>Replace rejected top candidates with rank 6+ (Default: No)</span>
                </label>
            </div>
        </div>

        <!-- Method 2: F&O Gainers and Losers -->
        <div class="card">
            <div class="card-header">
                <span class="card-title">C. Method 2: F&amp;O Momentum</span>
                <label class="form-checkbox" style="margin:0;">
                    <input type="checkbox" name="method_2_enabled" value="1" {{ ($settings['method_2_enabled']->value ?? '1') === '1' ? 'checked' : '' }}>
                    <span>Enabled</span>
                </label>
            </div>

            <div class="form-group">
                <label class="form-label" for="method_2_final_selected">Final Selected Stocks</label>
                <input type="number" name="method_2_final_selected" id="method_2_final_selected" class="form-control"
                       value="{{ $settings['method_2_final_selected']->value ?? 5 }}" min="1" max="20" required>
                <span class="form-hint">Default: 5 stocks</span>
            </div>

            <div class="form-group">
                <label class="form-label" for="method_2_max_price_movement">Maximum Price Movement (%)</label>
                <input type="number" step="0.1" name="method_2_max_price_movement" id="method_2_max_price_movement" class="form-control"
                       value="{{ $settings['method_2_max_price_movement']->value ?? 5.0 }}" required>
                <span class="form-hint">Default: &le; 5%</span>
            </div>
        </div>
    </div>

    <!-- SECTION D: Method 3 — Sector Heatmap & Index Mappings -->
    <div class="card">
        <div class="card-header" style="flex-wrap:wrap; gap:10px;">
            <div>
                <span class="card-title">D. Method 3: Predefined 13 Sector Groups &amp; Verified Index Mappings</span>
                <div style="font-size:12px; color:var(--text-muted); margin-top:2px;">
                    Configure sector parameters, official Groww trading symbols, and verify live index quotes.
                </div>
            </div>
            <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                <button type="button" class="btn btn-secondary btn-sm" id="btn-discover-indices" style="font-weight:600;">
                    ⚡ Auto-Discover Mappings
                </button>
                <button type="button" class="btn btn-primary btn-sm" id="btn-verify-all-indices" style="font-weight:600;">
                    ✓ Verify All Quotes
                </button>
                <label class="form-checkbox" style="margin:0; margin-left:8px;">
                    <input type="checkbox" name="method_3_enabled" value="1" {{ ($settings['method_3_enabled']->value ?? '1') === '1' ? 'checked' : '' }}>
                    <span>Enabled</span>
                </label>
            </div>
        </div>

        <div id="sector-verification-feedback" style="padding:0 16px;"></div>

        <div class="grid-3" style="margin-bottom:16px;">
            <div class="form-group">
                <label class="form-label" for="method_3_sectors_to_select">Sectors to Select</label>
                <input type="number" name="method_3_sectors_to_select" id="method_3_sectors_to_select" class="form-control"
                       value="{{ $settings['method_3_sectors_to_select']->value ?? 2 }}" min="1" max="10" required>
                <span class="form-hint">Default: 2 top sectors</span>
            </div>

            <div class="form-group">
                <label class="form-label" for="method_3_stocks_per_sector">Stocks per Sector</label>
                <input type="number" name="method_3_stocks_per_sector" id="method_3_stocks_per_sector" class="form-control"
                       value="{{ $settings['method_3_stocks_per_sector']->value ?? 5 }}" min="1" max="10" required>
                <span class="form-hint">Default: 5 stocks (max total 10)</span>
            </div>

            <div class="form-group">
                <label class="form-label" for="method_3_max_price_movement">Maximum Price Movement (%)</label>
                <input type="number" step="0.1" name="method_3_max_price_movement" id="method_3_max_price_movement" class="form-control"
                       value="{{ $settings['method_3_max_price_movement']->value ?? 5.0 }}" required>
                <span class="form-hint">Default: &le; 5%</span>
            </div>
        </div>

        <!-- 13 Sectors Table -->
        <div class="table-responsive">
            <table class="table" id="sectors-mapping-table">
                <thead>
                    <tr>
                        <th style="width:50px;">Enable</th>
                        <th>Sector Code</th>
                        <th>Official Index Name</th>
                        <th style="min-width:140px;">Provider Symbol</th>
                        <th>Exchange / Seg</th>
                        <th>Exchange Token</th>
                        <th>Mapping Status</th>
                        <th class="text-right">Latest Quote</th>
                        <th>Last Verified</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($sectors as $sec)
                    @php
                        $st = $sec->mapping_status ?: 'PENDING';
                        $badgeClass = match($st) {
                            'VERIFIED' => 'badge-bullish',
                            'NOT_FOUND' => 'badge-bearish',
                            'QUOTE_FAILED', 'INVALID_RESPONSE' => 'badge-invalid',
                            default => 'badge-neutral',
                        };
                    @endphp
                    <tr id="sector-row-{{ $sec->id }}" data-sector-id="{{ $sec->id }}">
                        <td class="text-center">
                            <input type="checkbox" name="sectors[{{ $sec->id }}][is_enabled]" value="1" {{ $sec->is_enabled ? 'checked' : '' }}>
                        </td>
                        <td>
                            <code>{{ $sec->code }}</code>
                            <div style="font-size:11px; color:var(--text-muted);">{{ $sec->name }}</div>
                        </td>
                        <td>
                            <strong>{{ $sec->index_symbol }}</strong>
                            <div style="font-size:11px; color:var(--text-muted);">{{ $sec->stocks()->count() }} stocks configured</div>
                        </td>
                        <td>
                            <input type="text" name="sectors[{{ $sec->id }}][provider_index_symbol]" 
                                   id="input-provider-sym-{{ $sec->id }}"
                                   class="form-control provider-symbol-input" 
                                   style="font-size:12px; padding:4px 8px; font-family:monospace; font-weight:600;"
                                   value="{{ $sec->provider_index_symbol }}" 
                                   placeholder="e.g. NIFTYREALTY">
                            <input type="hidden" name="sectors[{{ $sec->id }}][provider_exchange]" value="{{ $sec->provider_exchange ?: 'NSE' }}">
                            <input type="hidden" name="sectors[{{ $sec->id }}][provider_segment]" value="{{ $sec->provider_segment ?: 'CASH' }}">
                        </td>
                        <td>
                            <span class="badge badge-outline" style="font-size:10.5px;">{{ $sec->provider_exchange ?: 'NSE' }}:{{ $sec->provider_segment ?: 'CASH' }}</span>
                        </td>
                        <td>
                            <code class="sector-token-cell" style="font-size:11px;">{{ $sec->provider_exchange_token ?: '-' }}</code>
                        </td>
                        <td>
                            <span class="badge {{ $badgeClass }} sector-status-badge" id="sector-badge-{{ $sec->id }}">
                                {{ $st }}
                            </span>
                            @if($sec->last_error)
                                <div class="sector-error-msg" style="font-size:11px; color:#b91c1c; margin-top:3px; max-width:180px; word-break:break-word;">
                                    {{ Str::limit($sec->last_error, 50) }}
                                </div>
                            @endif
                        </td>
                        <td class="text-right sector-quote-cell">
                            @if($sec->last_quote_price !== null)
                                <strong style="font-size:12.5px;">{{ number_format((float) $sec->last_quote_price, 2) }}</strong>
                                <div class="{{ (float) $sec->last_quote_change_perc >= 0 ? 'val-green' : 'val-red' }}" style="font-size:11px; font-weight:600;">
                                    {{ (float) $sec->last_quote_change_perc >= 0 ? '+' : '' }}{{ number_format((float) $sec->last_quote_change_perc, 2) }}%
                                </div>
                            @else
                                <span style="color:var(--text-muted); font-size:11.5px;">--</span>
                            @endif
                        </td>
                        <td style="font-size:11.5px; color:var(--text-secondary);" class="sector-time-cell">
                            @if($sec->last_verification_at)
                                <span>{{ $sec->last_verification_at->timezone('Asia/Kolkata')->format('d M, h:i A') }}</span>
                            @else
                                <span style="color:var(--text-muted);">Never</span>
                            @endif
                        </td>
                        <td>
                            <button type="button" class="btn btn-secondary btn-sm btn-verify-sector" 
                                    data-sector-id="{{ $sec->id }}"
                                    style="padding:3px 9px; font-size:11.5px; font-weight:600;">
                                Verify
                            </button>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <!-- SECTION E & F: Common Stocks & Schedule -->
    <div class="grid-2">
        <!-- Common Stocks -->
        <div class="card">
            <div class="card-header">
                <span class="card-title">E. Common Stocks Configuration</span>
            </div>
            <div class="form-group">
                <label class="form-label" for="common_stocks_min_overlap">Minimum Method Overlap</label>
                <input type="number" name="common_stocks_min_overlap" id="common_stocks_min_overlap" class="form-control"
                       value="{{ $settings['common_stocks_min_overlap']->value ?? 2 }}" min="2" max="3" required>
                <span class="form-hint">Default: 2 (Any 2 methods)</span>
            </div>

            <div class="form-group">
                <label class="form-label" for="common_stocks_all_overlap">All Method Overlap</label>
                <input type="number" name="common_stocks_all_overlap" id="common_stocks_all_overlap" class="form-control"
                       value="{{ $settings['common_stocks_all_overlap']->value ?? 3 }}" min="2" max="3" required>
                <span class="form-hint">Default: 3 (All 3 methods)</span>
            </div>

            <div class="form-group">
                <label class="form-checkbox">
                    <input type="checkbox" name="common_stocks_deduplicate" value="1" {{ ($settings['common_stocks_deduplicate']->value ?? '1') === '1' ? 'checked' : '' }}>
                    <span><strong>Symbol deduplication across multi-sector hits</strong> (Strict Part 14 rule)</span>
                </label>
            </div>
        </div>

        <!-- Schedule -->
        <div class="card">
            <div class="card-header">
                <span class="card-title">F. Automated Schedule &amp; Execution</span>
                <label class="form-checkbox" style="margin:0;">
                    <input type="checkbox" name="schedule_auto_scan_enabled" value="1" {{ ($settings['schedule_auto_scan_enabled']->value ?? '1') === '1' ? 'checked' : '' }}>
                    <span>Auto Scan Enabled</span>
                </label>
            </div>

            <div class="form-group">
                <label class="form-label" for="schedule_time">Execution Time (IST)</label>
                <input type="text" name="schedule_time" id="schedule_time" class="form-control"
                       value="{{ $settings['schedule_time']->value ?? '09:30' }}" required>
                <span class="form-hint">Default: 09:30 AM</span>
            </div>

            <div class="form-group">
                <label class="form-label" for="schedule_timezone">Timezone</label>
                <input type="text" name="schedule_timezone" id="schedule_timezone" class="form-control"
                       value="{{ $settings['schedule_timezone']->value ?? 'Asia/Kolkata' }}" required>
            </div>

            <div class="form-group">
                <label class="form-checkbox">
                    <input type="checkbox" name="manual_scan_enabled" value="1" {{ ($settings['manual_scan_enabled']->value ?? '1') === '1' ? 'checked' : '' }}>
                    <span>Allow manual on-demand scans by administrators</span>
                </label>
            </div>
        </div>
    </div>

    <!-- SECTION H: Intraday Signal Strategies Configuration -->
    <div class="card" style="margin-bottom:20px;">
        <div class="card-header">
            <span class="card-title">H. Intraday Signal Strategies (09:15 - 11:00 IST)</span>
        </div>
        <div class="grid-2">
            <div class="form-group">
                <label class="form-label" for="intraday_strategy1_combined_formula">Strategy 1 Combined 2.5% Movement Formula</label>
                <select name="intraday_strategy1_combined_formula" id="intraday_strategy1_combined_formula" class="form-control">
                    @php $s1Formula = $settings['intraday_strategy1_combined_formula']->value ?? 'PENDING_CONFIRMATION'; @endphp
                    <option value="PENDING_CONFIRMATION" {{ $s1Formula === 'PENDING_CONFIRMATION' ? 'selected' : '' }}>Pending Client Confirmation (Strategy 1 Blocked)</option>
                    <option value="NET_C1_OPEN_TO_C2_CLOSE" {{ $s1Formula === 'NET_C1_OPEN_TO_C2_CLOSE' ? 'selected' : '' }}>Net Move: |C2 Close - C1 Open| / C1 Open &le; 2.5%</option>
                    <option value="SUM_OF_CANDLE_MOVES" {{ $s1Formula === 'SUM_OF_CANDLE_MOVES' ? 'selected' : '' }}>Sum of Individual Moves: |C1 Move%| + |C2 Move%| &le; 2.5%</option>
                </select>
                <span class="form-hint">Must be confirmed by client before Strategy 1 emits live signals.</span>
            </div>

            <div class="form-group">
                <label class="form-label" for="intraday_market_direction_mode">Intraday Market Direction Mode</label>
                <select name="intraday_market_direction_mode" id="intraday_market_direction_mode" class="form-control">
                    @php $dirMode = $settings['intraday_market_direction_mode']->value ?? 'SYNC_SCHEDULED_SCANS_LOCK_0930'; @endphp
                    <option value="SYNC_SCHEDULED_SCANS_LOCK_0930" {{ $dirMode === 'SYNC_SCHEDULED_SCANS_LOCK_0930' ? 'selected' : '' }}>Sync with Scheduled Scans (09:20, 09:25, Lock at 09:30)</option>
                    <option value="FIXED_FIRST_SCAN_0920" {{ $dirMode === 'FIXED_FIRST_SCAN_0920' ? 'selected' : '' }}>Fixed at First Scan (09:20 AM)</option>
                    <option value="REFRESH_EVERY_5_MIN" {{ $dirMode === 'REFRESH_EVERY_5_MIN' ? 'selected' : '' }}>Refresh During Session</option>
                </select>
                <span class="form-hint">Reuses MarketDirectionResolver (60:40 gate). No conflicting calculation.</span>
            </div>
        </div>
    </div>

    <div style="margin-bottom:32px;">
        <button type="submit" class="btn btn-primary" style="padding:10px 24px; font-size:14px;">Save All Settings</button>
    </div>
</form>

<!-- Auxiliary Management: NIFTY 50 CSV Import & Market Holidays -->
<div class="grid-2">
    <!-- Nifty 50 CSV Import -->
    <div class="card">
        <div class="card-header">
            <span class="card-title">Nifty 50 Constituent CSV Import</span>
            <span class="badge badge-outline">{{ $nifty50Count }} Constituents Loaded</span>
        </div>
        <p style="color:var(--text-secondary); font-size:13px; margin-bottom:12px;">
            Upload official Nifty Indices CSV file to update active constituents.
        </p>
        <form action="{{ route('settings.upload_nifty50') }}" method="POST" enctype="multipart/form-data">
            @csrf
            <div class="form-group">
                <input type="file" name="nifty50_csv" class="form-control" accept=".csv,.txt" required>
            </div>
            <button type="submit" class="btn btn-secondary btn-sm">Import Constituents CSV</button>
        </form>
    </div>

    <!-- NSE Market Holidays Management -->
    <div class="card">
        <div class="card-header">
            <span class="card-title">NSE Market Holidays ({{ $holidays->count() }})</span>
        </div>
        <form action="{{ route('settings.holidays.add') }}" method="POST" style="display:flex; gap:8px; margin-bottom:14px;">
            @csrf
            <input type="date" name="holiday_date" class="form-control" style="font-size:12px; width:130px;" required>
            <input type="text" name="description" class="form-control" placeholder="Holiday description" style="font-size:12px;" required>
            <button type="submit" class="btn btn-secondary btn-sm">Add</button>
        </form>

        <div class="table-responsive" style="max-height:220px; overflow-y:auto;">
            <table class="table" style="font-size:12px;">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Description</th>
                        <th class="text-right">Action</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($holidays as $h)
                    <tr>
                        <td>{{ $h->holiday_date->format('d M Y') }}</td>
                        <td>{{ $h->description }}</td>
                        <td class="text-right">
                            <form action="{{ route('settings.holidays.delete', $h->id) }}" method="POST" style="display:inline;">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-danger btn-sm" style="padding:2px 6px;" onclick="return confirm('Remove holiday?')">&times;</button>
                            </form>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
