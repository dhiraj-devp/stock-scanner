<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Dashboard') — Professional Indian Stock Scanner</title>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
</head>
<body>
    <div class="app-container">
        <!-- Sidebar Navigation -->
        <aside class="sidebar">
            <div class="sidebar-header">
                <a href="{{ route('dashboard') }}" class="sidebar-brand">
                    <span>Stock Scanner</span>
                    <span class="brand-pill">NSE</span>
                </a>
            </div>

            <ul class="sidebar-nav">
                <li>
                    <a href="{{ route('dashboard') }}" class="{{ request()->routeIs('dashboard') ? 'active' : '' }}">
                        <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" style="margin-right:8px;"><rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="14" y="14" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect></svg>
                        Dashboard
                    </a>
                </li>
                <li>
                    <a href="{{ route('intraday.index') }}" class="{{ request()->routeIs('intraday.*') ? 'active' : '' }}">
                        <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" style="margin-right:8px;"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline></svg>
                        Intraday Signals
                    </a>
                </li>
                <li>
                    <a href="{{ route('history') }}" class="{{ request()->routeIs('history') ? 'active' : '' }}">
                        <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" style="margin-right:8px;"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
                        Scan History
                    </a>
                </li>
                <li>
                    <a href="{{ route('logs.index') }}" class="{{ request()->routeIs('logs.*') ? 'active' : '' }}">
                        <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" style="margin-right:8px;"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><polyline points="10 9 9 9 8 9"></polyline></svg>
                        Scanner Logs
                    </a>
                </li>
                <li>
                    <a href="{{ route('settings') }}" class="{{ request()->routeIs('settings') ? 'active' : '' }}">
                        <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" style="margin-right:8px;"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
                        Settings
                    </a>
                </li>
            </ul>

            <div class="sidebar-footer">
                <div style="margin-bottom:8px;">Signed in as <strong>{{ auth()->user()->name ?? 'Admin' }}</strong></div>
                <form action="{{ route('logout') }}" method="POST">
                    @csrf
                    <button type="submit" class="btn btn-secondary btn-sm" style="width:100%;">Logout</button>
                </form>
            </div>
        </aside>

        <!-- Main Wrapper -->
        <div class="main-wrapper">
            <!-- Topbar -->
            <header class="topbar">
                <div class="topbar-left">
                    <h1 class="page-title">@yield('page_title', 'Stock Scanner')</h1>
                    <div class="topbar-meta">
                        <div class="topbar-meta-item">
                            <span id="ist-clock" style="font-weight:600; color:var(--text-primary);">--:--:-- IST</span>
                        </div>
                        <div class="topbar-meta-item">
                            @php
                                $connStatus = \App\Models\ScanSetting::get('groww_last_connection_status', 'DISCONNECTED');
                            @endphp
                            <span class="status-indicator">
                                <span class="status-dot {{ $connStatus === 'CONNECTED' ? 'online' : ($connStatus === 'AUTH_REQUIRED' ? 'warning' : 'offline') }}" id="topbar-status-dot"></span>
                                Groww: <strong id="topbar-status-text">{{ $connStatus }}</strong>
                            </span>
                            <button type="button" class="btn btn-secondary btn-sm" id="btn-open-groww-modal" style="padding:3px 8px; font-size:11.5px; font-weight:600; margin-left:4px;">
                                <span style="color:#0284c7;">⚡</span> Set API Token
                            </button>
                        </div>
                        @if(isset($scan) && $scan && $scan->started_at)
                        <div class="topbar-meta-item">
                            Last Scan: <strong>{{ $scan->started_at->timezone('Asia/Kolkata')->format('d M Y, h:i A') }}</strong>
                        </div>
                        @endif
                    </div>
                </div>

                <div class="topbar-right">
                    <button type="button" class="btn btn-primary" id="btn-trigger-scan">
                        <svg width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><polygon points="5 3 19 12 5 21 5 3"></polygon></svg>
                        SCAN MARKET NOW
                    </button>
                </div>
            </header>

            <!-- Body -->
            <main class="content-body">
                @if(session('success'))
                    <div class="alert alert-success">{{ session('success') }}</div>
                @endif
                @if(session('warning'))
                    <div class="alert alert-warning">{{ session('warning') }}</div>
                @endif
                @if(session('error'))
                    <div class="alert alert-error">{{ session('error') }}</div>
                @endif
                @if(session('info'))
                    <div class="alert alert-info">{{ session('info') }}</div>
                @endif

                @yield('content')
            </main>

            <!-- Modal: Set Groww API Credentials -->
            <div id="groww-modal" class="modal-backdrop" style="display:none;">
                <div class="modal-box" style="max-width:540px;">
                    <div class="modal-header">
                        <h3 class="modal-title">⚡ Configure Groww Trading API Credentials</h3>
                        <button type="button" class="modal-close" id="btn-close-groww-modal">&times;</button>
                    </div>
                    <div class="modal-body">
                        <div id="modal-groww-feedback"></div>

                        <div class="tabs-container" style="margin-bottom:16px;">
                            <div class="tabs-nav" style="border-bottom:1px solid var(--border-color); display:flex; gap:6px; margin-bottom:16px;">
                                <button type="button" class="tab-btn active" data-tab="tab-modal-keys" id="btn-tab-keys">
                                    ⚡ API Key &amp; Secret (Recommended)
                                </button>
                                <button type="button" class="tab-btn" data-tab="tab-modal-token" id="btn-tab-token">
                                    Bearer Access Token
                                </button>
                            </div>

                            <form id="form-modal-groww" action="{{ route('settings.groww_credentials') }}" method="POST">
                                @csrf
                                <input type="hidden" name="auth_mode" id="modal_auth_mode" value="keys">

                                <!-- Tab 1: Key & Secret (Primary / Default) -->
                                <div class="tab-content active" id="tab-modal-keys">
                                    <p style="color:var(--text-secondary); font-size:12px; margin-bottom:14px; line-height:1.45;">
                                        Enter your <strong>Groww API Key</strong> and <strong>Secret Token</strong>. The scanner will automatically generate and refresh your Bearer token daily at 06:00 AM IST.
                                    </p>
                                    <div class="form-group">
                                        <label class="form-label" for="modal_groww_api_key">Groww API Key *</label>
                                        <input type="text" name="groww_api_key" id="modal_groww_api_key" class="form-control"
                                               placeholder="Enter your Groww Trading API Key" autocomplete="off">
                                    </div>
                                    <div class="form-group">
                                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:4px;">
                                            <label class="form-label" style="margin-bottom:0;" for="modal_groww_api_secret">Groww Secret Token / Key *</label>
                                            <button type="button" class="btn-link" onclick="togglePasswordVisibility('modal_groww_api_secret', this)" style="font-size:11px; background:none; border:none; color:#0284c7; cursor:pointer;">Show</button>
                                        </div>
                                        <input type="password" name="groww_api_secret" id="modal_groww_api_secret" class="form-control"
                                               placeholder="Enter your Secret Token" autocomplete="off">
                                        <span class="form-hint">Encrypted using AES-256 (Laravel Crypt). Never logged or exposed.</span>
                                    </div>
                                </div>

                                <!-- Tab 2: Direct Bearer Token -->
                                <div class="tab-content" id="tab-modal-token">
                                    <p style="color:var(--text-secondary); font-size:12px; margin-bottom:14px; line-height:1.45;">
                                        If you already generated a daily Bearer Access Token from the Groww developer dashboard, paste it here.
                                    </p>
                                    <div class="form-group">
                                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:4px;">
                                            <label class="form-label" style="margin-bottom:0;" for="modal_groww_access_token">Bearer Access Token</label>
                                            <button type="button" class="btn-link" onclick="togglePasswordVisibility('modal_groww_access_token', this)" style="font-size:11px; background:none; border:none; color:#0284c7; cursor:pointer;">Show</button>
                                        </div>
                                        <input type="password" name="groww_access_token" id="modal_groww_access_token" class="form-control"
                                               placeholder="eyJhbGciOi..." autocomplete="off">
                                        <span class="form-hint">Note: Tokens expire daily at 06:00 AM IST.</span>
                                    </div>
                                </div>

                                <div class="form-group" style="margin-bottom:16px;">
                                    <label class="form-checkbox">
                                        <input type="checkbox" name="test_now" value="1" checked id="modal_groww_test_now">
                                        <span>Test connection immediately with Groww live quote probe</span>
                                    </label>
                                </div>

                                <div style="display:flex; justify-content:flex-end; gap:8px;">
                                    <button type="button" class="btn btn-secondary" id="btn-cancel-groww-modal">Cancel</button>
                                    <button type="submit" class="btn btn-primary" id="btn-save-groww-modal">Save &amp; Connect</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Modal: Resumable Chunked Scan Progress -->
            <div id="scan-progress-modal" class="modal-backdrop" style="display:none;">
                <div class="modal-box" style="max-width: 600px;">
                    <div class="modal-header">
                        <div>
                            <h3 class="modal-title" id="scan-modal-title">⚡ Indian Market Scan in Progress</h3>
                            <div style="font-size: 11.5px; color: var(--text-secondary); margin-top: 2px;" id="scan-modal-reference">Preparing state machine...</div>
                        </div>
                        <button type="button" class="modal-close" id="btn-close-scan-modal" style="display:none;">&times;</button>
                    </div>
                    <div class="modal-body">
                        <!-- Progress Bar & Timer -->
                        <div style="display: flex; justify-content: space-between; align-items: center; font-size: 12.5px; font-weight: 600;">
                            <span id="scan-progress-stage-label" style="color: #0284c7;">1. Initializing State Machine</span>
                            <div style="display: flex; gap: 12px; align-items: center;">
                                <span id="scan-elapsed-timer" style="color: var(--text-secondary); font-family: monospace;">00:00</span>
                                <span id="scan-progress-pct" style="color: #0f172a; font-weight: 700;">0%</span>
                            </div>
                        </div>

                        <div class="progress-bar-container">
                            <div class="progress-bar-fill" id="scan-progress-bar-fill"></div>
                        </div>

                        <!-- Live Stats Banner -->
                        <div style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; margin-bottom: 14px; text-align: center; background: var(--bg-hover); padding: 8px; border-radius: 6px; font-size: 11.5px;">
                            <div>
                                <span style="color: var(--text-secondary); display: block; font-size: 10.5px;">BATCHES</span>
                                <strong id="scan-stat-batches">0 / 0</strong>
                            </div>
                            <div>
                                <span style="color: var(--text-secondary); display: block; font-size: 10.5px;">QUOTES FETCHED</span>
                                <strong id="scan-stat-symbols">0 / 0</strong>
                            </div>
                            <div>
                                <span style="color: var(--text-secondary); display: block; font-size: 10.5px;">GATE STATUS</span>
                                <strong id="scan-stat-gate">EVALUATING</strong>
                            </div>
                        </div>

                        <!-- 13 Stages Live Checklist -->
                        <ul class="stage-checklist" id="scan-stage-checklist">
                            <!-- Populated dynamically via JS -->
                        </ul>

                        <!-- Alerts / Error Container -->
                        <div id="scan-error-alert" style="display: none; margin-top: 12px;" class="alert alert-error"></div>
                        <div id="scan-success-alert" style="display: none; margin-top: 12px;" class="alert alert-success"></div>

                        <!-- Modal Actions -->
                        <div style="display: flex; justify-content: flex-end; gap: 8px; margin-top: 16px;">
                            <button type="button" class="btn btn-secondary btn-sm" id="btn-cancel-scan" style="display: none;">Close</button>
                            <button type="button" class="btn btn-secondary btn-sm" id="btn-retry-scan" style="display: none; color: #ef4444; border-color: rgba(239, 68, 68, 0.3);">
                                ⚡ Retry Failed Stage
                            </button>
                            <a href="{{ route('dashboard') }}" class="btn btn-primary btn-sm" id="btn-view-results" style="display: none; text-decoration: none;">
                                View Scan Results &rarr;
                            </a>
                        </div>
                    </div>
                </div>
            </div>

        </div>
    </div>

    <script src="{{ asset('js/app.js') }}"></script>
    @yield('scripts')
</body>
</html>
