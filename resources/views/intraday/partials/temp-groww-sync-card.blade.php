@php
    $tempSyncPayload = ['active_run_exists' => false, 'table_count' => 0, 'run' => null];
    try {
        if (\Illuminate\Support\Facades\Schema::hasTable('temp_groww_prev_day_sync_runs')) {
            $tempSyncPayload = app(\App\Services\Intraday\TempGrowwPreviousDaySyncService::class)->getLatestStatusPayload();
        }
    } catch (\Throwable) {
        // Keep safe empty state if temporary tables are not yet migrated
    }
    $tempRun = $tempSyncPayload['run'];
    $tempIsActive = !empty($tempSyncPayload['active_run_exists']);
    $tempPct = (int) ($tempRun['progress_percent'] ?? 0);
@endphp

<div class="card" id="temp-groww-sync-card" style="margin-bottom:20px; border:1px dashed #0284c7; background:#f8fafc;">
    <div class="card-header" style="background:transparent;">
        <div>
            <span class="card-title">Temporary Testing Utility: Full Groww Previous-Day Data Sync</span>
            <div style="font-size:12px; color:var(--text-muted); margin-top:2px;">
                Fetches fresh 1-day historical OHLC from Groww into staging, validates the full active F&amp;O universe, then atomically replaces <code>intraday_previous_day_levels</code> (current rows: <strong id="temp-sync-table-count">{{ $tempSyncPayload['table_count'] }}</strong>).
            </div>
        </div>
        <div style="display:flex; gap:8px; align-items:center;">
            <span class="badge {{ $tempRun ? ($tempRun['status'] === 'COMPLETED' ? 'badge-bullish' : ($tempRun['status'] === 'FAILED' ? 'badge-bearish' : 'badge-outline')) : 'badge-neutral' }}" id="temp-sync-status-badge">
                {{ $tempRun['status'] ?? 'IDLE' }}
            </span>
            <button type="button"
                    id="btn-temp-groww-prev-day-sync"
                    class="btn btn-primary btn-sm"
                    {{ $tempIsActive ? 'disabled' : '' }}>
                {{ $tempIsActive ? 'Synchronization Running...' : 'Fetch & Replace Previous-Day Data' }}
            </button>
        </div>
    </div>

    <div class="card-body" style="padding:14px 20px;">
        <div id="temp-sync-message" style="font-size:12.5px; margin-bottom:10px; color:var(--text-secondary);">
            @if($tempRun)
                @if($tempRun['status'] === 'COMPLETED')
                    Completed run <code>{{ $tempRun['run_uuid'] }}</code> ({{ $tempRun['committed_count'] }} records committed for {{ $tempRun['previous_trading_date'] }} &rarr; {{ $tempRun['trading_date'] }}).
                @elseif($tempRun['status'] === 'FAILED')
                    <span style="color:#991b1b;">Run <code>{{ $tempRun['run_uuid'] }}</code> failed: {{ $tempRun['error_message'] }}</span>
                @else
                    Run <code>{{ $tempRun['run_uuid'] }}</code> is {{ strtolower($tempRun['status']) }}...
                @endif
            @else
                No temporary synchronization run has been executed yet.
            @endif
        </div>

        <div style="background:#e2e8f0; border-radius:6px; height:8px; overflow:hidden; margin-bottom:12px;">
            <div id="temp-sync-progress-bar" style="height:100%; width:{{ $tempPct }}%; background:#0284c7; transition:width 0.3s ease;"></div>
        </div>

        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(135px, 1fr)); gap:10px; font-size:12px;">
            <div>
                <span style="color:var(--text-muted); display:block; font-size:11px;">RUN ID</span>
                <code id="temp-sync-run-uuid">{{ $tempRun['run_uuid'] ?? '-' }}</code>
            </div>
            <div>
                <span style="color:var(--text-muted); display:block; font-size:11px;">TOTAL SYMBOLS</span>
                <strong id="temp-sync-total">{{ $tempRun['total_symbols'] ?? 0 }}</strong>
            </div>
            <div>
                <span style="color:var(--text-muted); display:block; font-size:11px;">SUCCESSFUL</span>
                <strong style="color:#059669;" id="temp-sync-success">{{ $tempRun['success_count'] ?? 0 }}</strong>
            </div>
            <div>
                <span style="color:var(--text-muted); display:block; font-size:11px;">FAILED</span>
                <strong style="color:#dc2626;" id="temp-sync-failed">{{ $tempRun['failed_count'] ?? 0 }}</strong>
            </div>
            <div>
                <span style="color:var(--text-muted); display:block; font-size:11px;">PENDING</span>
                <strong id="temp-sync-pending">{{ $tempRun['pending_count'] ?? 0 }}</strong>
            </div>
            <div>
                <span style="color:var(--text-muted); display:block; font-size:11px;">PROGRESS</span>
                <strong id="temp-sync-progress-text">{{ $tempPct }}%</strong>
            </div>
            <div>
                <span style="color:var(--text-muted); display:block; font-size:11px;">TIMESTAMP (IST)</span>
                <span id="temp-sync-timestamp">{{ $tempRun['completed_at'] ?? ($tempRun['started_at'] ?? '-') }}</span>
            </div>
        </div>

        <div id="temp-sync-failures-wrapper" style="margin-top:12px; {{ empty($tempRun['failed_items']) ? 'display:none;' : '' }}">
            <div style="font-size:12px; font-weight:600; color:#991b1b; margin-bottom:6px;">Failed Symbols &amp; Error Reasons</div>
            <div class="table-responsive" style="max-height:180px; overflow-y:auto;">
                <table class="table" style="font-size:12px;">
                    <thead>
                        <tr>
                            <th>Symbol</th>
                            <th>Attempts</th>
                            <th>Error Reason</th>
                        </tr>
                    </thead>
                    <tbody id="temp-sync-failures-body">
                        @foreach(($tempRun['failed_items'] ?? []) as $fi)
                        <tr>
                            <td><strong>{{ $fi['symbol'] }}</strong></td>
                            <td>{{ $fi['attempts'] }}</td>
                            <td style="color:#991b1b;">{{ $fi['error_reason'] }}</td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    var btn = document.getElementById('btn-temp-groww-prev-day-sync');
    if (!btn) return;

    var startUrl = @json(route('intraday.temp_groww_sync.start'));
    var statusUrl = @json(route('intraday.temp_groww_sync.status'));
    var csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    var pollTimer = null;

    function badgeClassFor(status) {
        if (status === 'COMPLETED') return 'badge badge-bullish';
        if (status === 'FAILED') return 'badge badge-bearish';
        if (status === 'QUEUED' || status === 'RUNNING') return 'badge badge-outline';
        return 'badge badge-neutral';
    }

    function escapeHtml(text) {
        var div = document.createElement('div');
        div.textContent = text == null ? '' : String(text);
        return div.innerHTML;
    }

    function renderPayload(data) {
        var tableEl = document.getElementById('temp-sync-table-count');
        if (tableEl && typeof data.table_count !== 'undefined') {
            tableEl.textContent = data.table_count;
        }

        var run = data.run;
        var badge = document.getElementById('temp-sync-status-badge');
        var msgEl = document.getElementById('temp-sync-message');

        if (!run) {
            if (badge) {
                badge.className = 'badge badge-neutral';
                badge.textContent = 'IDLE';
            }
            btn.disabled = false;
            btn.textContent = 'Fetch & Replace Previous-Day Data';
            return;
        }

        var isActive = run.status === 'QUEUED' || run.status === 'RUNNING';
        btn.disabled = isActive;
        btn.textContent = isActive ? 'Synchronization Running...' : 'Fetch & Replace Previous-Day Data';

        if (badge) {
            badge.className = badgeClassFor(run.status);
            badge.textContent = run.status;
        }

        document.getElementById('temp-sync-run-uuid').textContent = run.run_uuid || '-';
        document.getElementById('temp-sync-total').textContent = run.total_symbols ?? 0;
        document.getElementById('temp-sync-success').textContent = run.success_count ?? 0;
        document.getElementById('temp-sync-failed').textContent = run.failed_count ?? 0;
        document.getElementById('temp-sync-pending').textContent = run.pending_count ?? 0;

        var pct = run.progress_percent ?? 0;
        document.getElementById('temp-sync-progress-text').textContent = pct + '%';
        document.getElementById('temp-sync-progress-bar').style.width = pct + '%';
        document.getElementById('temp-sync-timestamp').textContent = run.completed_at || run.started_at || '-';

        if (msgEl) {
            if (run.status === 'COMPLETED') {
                msgEl.innerHTML = 'Completed run <code>' + escapeHtml(run.run_uuid) + '</code> (' + escapeHtml(run.committed_count) + ' records committed for ' + escapeHtml(run.previous_trading_date) + ' &rarr; ' + escapeHtml(run.trading_date) + ').';
            } else if (run.status === 'FAILED') {
                msgEl.innerHTML = '<span style="color:#991b1b;">Run <code>' + escapeHtml(run.run_uuid) + '</code> failed: ' + escapeHtml(run.error_message || 'Validation failed') + '</span>';
            } else {
                msgEl.innerHTML = 'Run <code>' + escapeHtml(run.run_uuid) + '</code> is ' + escapeHtml(String(run.status).toLowerCase()) + '...';
            }
        }

        var wrap = document.getElementById('temp-sync-failures-wrapper');
        var tbody = document.getElementById('temp-sync-failures-body');
        var failedItems = Array.isArray(run.failed_items) ? run.failed_items : [];
        if (wrap && tbody) {
            if (failedItems.length === 0) {
                wrap.style.display = 'none';
                tbody.innerHTML = '';
            } else {
                wrap.style.display = '';
                tbody.innerHTML = failedItems.map(function (item) {
                    return '<tr><td><strong>' + escapeHtml(item.symbol) + '</strong></td><td>' + escapeHtml(item.attempts) + '</td><td style="color:#991b1b;">' + escapeHtml(item.error_reason) + '</td></tr>';
                }).join('');
            }
        }

        if (isActive) {
            startPolling();
        } else {
            stopPolling();
        }
    }

    function pollStatus() {
        fetch(statusUrl, { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data && data.success) {
                    renderPayload(data);
                }
            })
            .catch(function () {});
    }

    function startPolling() {
        if (pollTimer) return;
        pollTimer = setInterval(pollStatus, 3000);
    }

    function stopPolling() {
        if (!pollTimer) return;
        clearInterval(pollTimer);
        pollTimer = null;
    }

    btn.addEventListener('click', function () {
        if (btn.disabled) return;
        btn.disabled = true;
        btn.textContent = 'Starting Synchronization...';

        fetch(startUrl, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrf
            },
            body: '{}'
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (data && data.run) {
                renderPayload(data);
            } else {
                var msgEl = document.getElementById('temp-sync-message');
                if (msgEl) msgEl.textContent = (data && data.message) ? data.message : 'Unable to start synchronization.';
                btn.disabled = false;
                btn.textContent = 'Fetch & Replace Previous-Day Data';
            }
        })
        .catch(function () {
            btn.disabled = false;
            btn.textContent = 'Fetch & Replace Previous-Day Data';
        });
    });

    @if($tempIsActive)
        startPolling();
    @endif
})();
</script>
