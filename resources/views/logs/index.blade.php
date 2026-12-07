@extends('layouts.app')

@section('title', 'Live Scanner Logs')
@section('page_title', 'Live Scanner Logging & Debugging Console')

@section('content')
<div class="logs-console-container">
    <!-- Header Controls & Filters Card -->
    <div class="card" style="margin-bottom: 20px;">
        <div class="card-body" style="padding: 16px 20px;">
            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 16px;">
                <div style="display: flex; align-items: center; gap: 12px;">
                    <h3 style="font-size: 16px; font-weight: 700; color: var(--text-primary); margin: 0; display: flex; align-items: center; gap: 8px;">
                        <span style="display: inline-block; width: 10px; height: 10px; border-radius: 50%; background: #10b981;" id="poll-indicator"></span>
                        Live Execution Logs
                    </h3>
                    <span class="badge" style="background: rgba(14, 165, 233, 0.15); color: #0284c7; font-size: 11px; padding: 3px 8px;" id="total-logs-count">0 logs</span>
                </div>

                <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                    <button type="button" class="btn btn-secondary btn-sm" id="btn-toggle-polling" style="display: flex; align-items: center; gap: 6px;">
                        <span id="poll-btn-icon">⏸</span> <span id="poll-btn-text">Pause Auto-Refresh (2s)</span>
                    </button>

                    <button type="button" class="btn btn-secondary btn-sm" id="btn-refresh-logs" title="Refresh Now">
                        <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><polyline points="23 4 23 10 17 10"></polyline><polyline points="1 20 1 14 7 14"></polyline><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path></svg>
                        Refresh
                    </button>

                    <div class="dropdown-wrapper" style="position: relative; display: inline-block;">
                        <button type="button" class="btn btn-secondary btn-sm" id="btn-download-menu" style="display: flex; align-items: center; gap: 6px;">
                            <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
                            Export
                        </button>
                        <div id="export-dropdown" style="display: none; position: absolute; right: 0; top: 100%; margin-top: 4px; background: var(--bg-card); border: 1px solid var(--border-color); border-radius: 6px; box-shadow: 0 8px 16px rgba(0,0,0,0.15); z-index: 50; min-width: 140px;">
                            <a href="#" id="export-json" style="display: block; padding: 8px 14px; font-size: 12px; color: var(--text-primary); text-decoration: none;">Download as JSON</a>
                            <a href="#" id="export-txt" style="display: block; padding: 8px 14px; font-size: 12px; color: var(--text-primary); text-decoration: none; border-top: 1px solid var(--border-color);">Download as Log TXT</a>
                        </div>
                    </div>

                    <button type="button" class="btn btn-secondary btn-sm" id="btn-clear-logs" style="color: #ef4444; border-color: rgba(239, 68, 68, 0.3);">
                        <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
                        Clear
                    </button>
                </div>
            </div>

            <!-- Filters Bar -->
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 10px; align-items: end;">
                <div>
                    <label class="form-label" style="font-size: 11px; margin-bottom: 3px;" for="filter-level">Log Level</label>
                    <select id="filter-level" class="form-control" style="font-size: 12px; height: 32px; padding: 4px 8px;">
                        <option value="">All Levels</option>
                        @foreach($levels as $lvl)
                            <option value="{{ $lvl }}">{{ $lvl }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label class="form-label" style="font-size: 11px; margin-bottom: 3px;" for="filter-category">Category</label>
                    <select id="filter-category" class="form-control" style="font-size: 12px; height: 32px; padding: 4px 8px;">
                        <option value="">All Categories</option>
                        @foreach($categories as $catKey => $catLabel)
                            <option value="{{ $catKey }}">{{ $catLabel }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label class="form-label" style="font-size: 11px; margin-bottom: 3px;" for="filter-scan">Scan Session</label>
                    <select id="filter-scan" class="form-control" style="font-size: 12px; height: 32px; padding: 4px 8px;">
                        <option value="">All Scans</option>
                        @foreach($recentScans as $s)
                            <option value="{{ $s->id }}">{{ $s->scan_reference }} ({{ $s->scan_status }})</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label class="form-label" style="font-size: 11px; margin-bottom: 3px;" for="filter-symbol">Symbol</label>
                    <input type="text" id="filter-symbol" class="form-control" placeholder="e.g. RELIANCE" style="font-size: 12px; height: 32px; padding: 4px 8px;">
                </div>

                <div style="grid-column: span 2;">
                    <label class="form-label" style="font-size: 11px; margin-bottom: 3px;" for="filter-search">Search Message / URL</label>
                    <input type="text" id="filter-search" class="form-control" placeholder="Search message, endpoint, exception..." style="font-size: 12px; height: 32px; padding: 4px 8px;">
                </div>
            </div>
        </div>
    </div>

    <!-- Logs Table Card -->
    <div class="card">
        <div class="card-body" style="padding: 0;">
            <div class="table-responsive" style="max-height: 650px; overflow-y: auto;">
                <table class="table" style="width: 100%; border-collapse: collapse; font-size: 12px;" id="logs-table">
                    <thead>
                        <tr style="background: var(--bg-hover); position: sticky; top: 0; z-index: 10;">
                            <th style="padding: 10px 14px; width: 140px; text-align: left;">Time (IST)</th>
                            <th style="padding: 10px 10px; width: 85px; text-align: center;">Level</th>
                            <th style="padding: 10px 10px; width: 110px; text-align: center;">Category</th>
                            <th style="padding: 10px 12px; width: 130px; text-align: left;">Scan Ref</th>
                            <th style="padding: 10px 12px; width: 140px; text-align: left;">Stage</th>
                            <th style="padding: 10px 14px; text-align: left;">Message / Endpoint</th>
                            <th style="padding: 10px 10px; width: 90px; text-align: right;">Duration</th>
                            <th style="padding: 10px 12px; width: 75px; text-align: center;">Payload</th>
                        </tr>
                    </thead>
                    <tbody id="logs-tbody">
                        <tr>
                            <td colspan="8" style="text-align: center; padding: 40px; color: var(--text-secondary);">
                                Loading execution logs...
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Pagination Bar -->
            <div style="display: flex; justify-content: space-between; align-items: center; padding: 12px 18px; border-top: 1px solid var(--border-color); font-size: 12px; color: var(--text-secondary);">
                <div id="pagination-info">Showing page 1</div>
                <div style="display: flex; gap: 6px;">
                    <button type="button" class="btn btn-secondary btn-sm" id="btn-prev-page" disabled>Previous</button>
                    <button type="button" class="btn btn-secondary btn-sm" id="btn-next-page" disabled>Next</button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Modal: JSON Payload & Trace Viewer -->
<div id="payload-modal" class="modal-backdrop" style="display: none;">
    <div class="modal-box" style="max-width: 780px; max-height: 85vh; display: flex; flex-direction: column;">
        <div class="modal-header" style="display: flex; justify-content: space-between; align-items: center; padding: 14px 20px; border-bottom: 1px solid var(--border-color);">
            <h3 class="modal-title" id="payload-modal-title" style="margin: 0; font-size: 15px; font-weight: 700;">
                Log Entry Details
            </h3>
            <button type="button" class="modal-close" id="btn-close-payload-modal" style="background: none; border: none; font-size: 20px; cursor: pointer; color: var(--text-secondary);">&times;</button>
        </div>
        <div class="modal-body" style="padding: 16px 20px; overflow-y: auto; flex: 1;">
            <div id="payload-meta" style="margin-bottom: 14px; padding: 10px 14px; background: var(--bg-hover); border-radius: 6px; font-size: 12px;"></div>

            <div style="margin-bottom: 14px;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                    <strong style="font-size: 12px; color: var(--text-primary);">Response Payload / Data:</strong>
                    <button type="button" class="btn btn-secondary btn-sm" id="btn-copy-payload" style="font-size: 11px; padding: 2px 8px;">Copy</button>
                </div>
                <pre id="payload-content" style="background: #0f172a; color: #38bdf8; padding: 12px; border-radius: 6px; font-size: 12px; max-height: 280px; overflow: auto; white-space: pre-wrap; font-family: monospace; border: 1px solid var(--border-color);"></pre>
            </div>

            <div id="request-details-box" style="margin-bottom: 14px; display: none;">
                <strong style="font-size: 12px; color: var(--text-primary); display: block; margin-bottom: 6px;">Request Parameters:</strong>
                <pre id="request-content" style="background: #0f172a; color: #a5f3fc; padding: 10px; border-radius: 6px; font-size: 11.5px; max-height: 140px; overflow: auto; font-family: monospace;"></pre>
            </div>

            <div id="exception-box" style="display: none;">
                <strong style="font-size: 12px; color: #ef4444; display: block; margin-bottom: 6px;">Exception &amp; Stack Trace:</strong>
                <pre id="exception-content" style="background: #450a0a; color: #fca5a5; padding: 10px; border-radius: 6px; font-size: 11.5px; max-height: 180px; overflow: auto; font-family: monospace;"></pre>
            </div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script>
document.addEventListener('DOMContentLoaded', function() {
    let currentPage = 1;
    let isPolling = true;
    let pollInterval = null;
    let cachedLogs = [];

    const tbody = document.getElementById('logs-tbody');
    const totalCountEl = document.getElementById('total-logs-count');
    const pageInfoEl = document.getElementById('pagination-info');
    const prevBtn = document.getElementById('btn-prev-page');
    const nextBtn = document.getElementById('btn-next-page');
    const pollBtn = document.getElementById('btn-toggle-polling');
    const pollBtnIcon = document.getElementById('poll-btn-icon');
    const pollBtnText = document.getElementById('poll-btn-text');
    const pollIndicator = document.getElementById('poll-indicator');

    const filterLevel = document.getElementById('filter-level');
    const filterCategory = document.getElementById('filter-category');
    const filterScan = document.getElementById('filter-scan');
    const filterSymbol = document.getElementById('filter-symbol');
    const filterSearch = document.getElementById('filter-search');

    const payloadModal = document.getElementById('payload-modal');
    const payloadTitle = document.getElementById('payload-modal-title');
    const payloadMeta = document.getElementById('payload-meta');
    const payloadContent = document.getElementById('payload-content');
    const requestBox = document.getElementById('request-details-box');
    const requestContent = document.getElementById('request-content');
    const exceptionBox = document.getElementById('exception-box');
    const exceptionContent = document.getElementById('exception-content');
    const btnCopy = document.getElementById('btn-copy-payload');
    const btnCloseModal = document.getElementById('btn-close-payload-modal');

    // Export dropdown toggle
    const btnExport = document.getElementById('btn-download-menu');
    const exportDropdown = document.getElementById('export-dropdown');
    btnExport.addEventListener('click', (e) => {
        e.stopPropagation();
        exportDropdown.style.display = exportDropdown.style.display === 'none' ? 'block' : 'none';
    });
    document.addEventListener('click', () => { exportDropdown.style.display = 'none'; });

    // Download handlers
    document.getElementById('export-json').addEventListener('click', (e) => {
        e.preventDefault();
        const params = getFilterParams();
        window.location.href = `/logs/download/json?${params}`;
    });
    document.getElementById('export-txt').addEventListener('click', (e) => {
        e.preventDefault();
        const params = getFilterParams();
        window.location.href = `/logs/download/txt?${params}`;
    });

    // Clear logs
    document.getElementById('btn-clear-logs').addEventListener('click', function() {
        const scanId = filterScan.value;
        const confirmMsg = scanId 
            ? `Clear logs for scan #${scanId}?` 
            : 'Are you sure you want to clear ALL scanner execution logs?';
        
        if (!confirm(confirmMsg)) return;

        fetch('/logs/clear', {
            method: 'DELETE',
            headers: {
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                'Accept': 'application/json',
                'Content-Type': 'application/json'
            },
            body: JSON.stringify({ scan_id: scanId || null })
        })
        .then(res => res.json())
        .then(data => {
            fetchLogs(1);
        });
    });

    function getFilterParams() {
        const p = new URLSearchParams();
        if (filterLevel.value) p.append('log_level', filterLevel.value);
        if (filterCategory.value) p.append('log_category', filterCategory.value);
        if (filterScan.value) p.append('scan_id', filterScan.value);
        if (filterSymbol.value.trim()) p.append('symbol', filterSymbol.value.trim());
        if (filterSearch.value.trim()) p.append('search', filterSearch.value.trim());
        return p.toString();
    }

    function fetchLogs(page = 1) {
        currentPage = page;
        const params = getFilterParams() + `&page=${page}&per_page=50`;

        fetch(`/logs/data?${params}`, {
            headers: { 'Accept': 'application/json' }
        })
        .then(res => res.json())
        .then(json => {
            if (!json.success) return;
            cachedLogs = json.data;
            renderTable(json.data);
            totalCountEl.textContent = `${json.total} logs`;
            pageInfoEl.textContent = `Showing page ${json.current_page} of ${json.last_page || 1} (${json.total} total)`;
            prevBtn.disabled = (json.current_page <= 1);
            nextBtn.disabled = (json.current_page >= json.last_page);
        })
        .catch(err => {
            console.error('Error fetching logs:', err);
        });
    }

    function renderTable(logs) {
        if (!logs || logs.length === 0) {
            tbody.innerHTML = `<tr><td colspan="8" style="text-align: center; padding: 30px; color: var(--text-secondary);">No execution logs found matching criteria.</td></tr>`;
            return;
        }

        let html = '';
        logs.forEach(log => {
            const time = log.created_at ? new Date(log.created_at).toLocaleTimeString('en-IN', { hour12: false }) : '-';
            const date = log.created_at ? new Date(log.created_at).toLocaleDateString('en-IN', { day: '2-digit', month: 'short' }) : '';
            
            // Level badge color
            let levelBadge = '';
            if (log.log_level === 'DEBUG') levelBadge = '<span class="badge" style="background: rgba(148, 163, 184, 0.2); color: #94a3b8;">DEBUG</span>';
            else if (log.log_level === 'INFO') levelBadge = '<span class="badge" style="background: rgba(14, 165, 233, 0.15); color: #0284c7;">INFO</span>';
            else if (log.log_level === 'WARNING') levelBadge = '<span class="badge" style="background: rgba(245, 158, 11, 0.18); color: #d97706;">WARN</span>';
            else if (log.log_level === 'ERROR' || log.log_level === 'CRITICAL') levelBadge = '<span class="badge" style="background: rgba(239, 68, 68, 0.2); color: #dc2626;">ERROR</span>';

            // Category badge
            const catBadge = `<span class="badge" style="background: var(--bg-hover); color: var(--text-secondary); font-size: 10px;">${log.log_category}</span>`;
            const scanRef = log.scan ? `<a href="/scan/${log.scan.id}" style="color:#0284c7; text-decoration:none; font-weight:600;">${log.scan.scan_reference}</a>` : (log.scan_id ? `#${log.scan_id}` : '-');

            let messageDisplay = `<div style="font-weight: 500;">${escapeHtml(log.message)}</div>`;
            if (log.endpoint) {
                const methodBadge = `<span style="font-family: monospace; font-size: 10.5px; font-weight:700; color:#0284c7;">${log.http_method || 'GET'}</span>`;
                const statusBadge = log.response_status ? `<span style="font-size:10.5px; color:${log.response_status >= 200 && log.response_status < 300 ? '#10b981' : '#ef4444'}">${log.response_status}</span>` : '';
                messageDisplay += `<div style="font-size: 11px; color: var(--text-secondary); margin-top: 2px;">${methodBadge} <code>${escapeHtml(log.endpoint)}</code> ${statusBadge}</div>`;
            }

            const duration = log.duration_ms !== null ? `${log.duration_ms}ms` : '-';
            const hasDetails = (log.response_payload || log.request_parameters || log.request_payload || log.exception_message);
            const viewBtn = hasDetails 
                ? `<button type="button" class="btn btn-secondary btn-sm btn-view-payload" data-id="${log.id}" style="padding: 2px 7px; font-size: 11px;">View</button>` 
                : `<span style="color: var(--text-secondary);">-</span>`;

            html += `<tr style="border-bottom: 1px solid var(--border-color);">
                <td style="padding: 9px 14px; white-space: nowrap;"><span style="color:var(--text-primary); font-weight:600;">${time}</span> <span style="color:var(--text-secondary); font-size:10px;">${date}</span></td>
                <td style="padding: 9px 10px; text-align: center;">${levelBadge}</td>
                <td style="padding: 9px 10px; text-align: center;">${catBadge}</td>
                <td style="padding: 9px 12px; white-space: nowrap;">${scanRef}</td>
                <td style="padding: 9px 12px; font-size: 11px; color: var(--text-secondary);">${escapeHtml(log.execution_stage || '-')}</td>
                <td style="padding: 9px 14px;">${messageDisplay}</td>
                <td style="padding: 9px 10px; text-align: right; font-family: monospace; font-size: 11px;">${duration}</td>
                <td style="padding: 9px 12px; text-align: center;">${viewBtn}</td>
            </tr>`;
        });

        tbody.innerHTML = html;

        // Attach modal trigger listeners
        tbody.querySelectorAll('.btn-view-payload').forEach(btn => {
            btn.addEventListener('click', function() {
                const id = parseInt(this.getAttribute('data-id'));
                const log = cachedLogs.find(l => l.id === id);
                if (log) showPayloadModal(log);
            });
        });
    }

    function showPayloadModal(log) {
        payloadTitle.textContent = `${log.log_level} [${log.log_category}] — ${log.execution_stage}`;
        payloadMeta.innerHTML = `<strong>Scan ID:</strong> ${log.scan_id || 'None'} | <strong>Time:</strong> ${new Date(log.created_at).toLocaleString('en-IN')} | <strong>Duration:</strong> ${log.duration_ms || 0}ms<br>
                                 <strong>Message:</strong> ${escapeHtml(log.message)}`;

        payloadContent.textContent = log.response_payload || '(Empty Response Body)';

        if (log.request_parameters || log.request_payload) {
            requestBox.style.display = 'block';
            requestContent.textContent = JSON.stringify(log.request_parameters || log.request_payload, null, 2);
        } else {
            requestBox.style.display = 'none';
        }

        if (log.exception_message || log.stack_trace) {
            exceptionBox.style.display = 'block';
            exceptionContent.textContent = `${log.exception_class || 'Exception'}: ${log.exception_message}\n\nStack Trace:\n${log.stack_trace || '(No stack trace)'}`;
        } else {
            exceptionBox.style.display = 'none';
        }

        payloadModal.style.display = 'flex';
    }

    btnCloseModal.addEventListener('click', () => { payloadModal.style.display = 'none'; });
    payloadModal.addEventListener('click', (e) => { if (e.target === payloadModal) payloadModal.style.display = 'none'; });

    btnCopy.addEventListener('click', () => {
        navigator.clipboard.writeText(payloadContent.textContent).then(() => {
            btnCopy.textContent = 'Copied!';
            setTimeout(() => { btnCopy.textContent = 'Copy'; }, 1500);
        });
    });

    // Pagination
    prevBtn.addEventListener('click', () => { if (currentPage > 1) fetchLogs(currentPage - 1); });
    nextBtn.addEventListener('click', () => { fetchLogs(currentPage + 1); });

    // Filter changes
    [filterLevel, filterCategory, filterScan].forEach(el => {
        el.addEventListener('change', () => fetchLogs(1));
    });
    let searchDebounce = null;
    [filterSymbol, filterSearch].forEach(el => {
        el.addEventListener('input', () => {
            clearTimeout(searchDebounce);
            searchDebounce = setTimeout(() => fetchLogs(1), 350);
        });
    });

    // Refresh now
    document.getElementById('btn-refresh-logs').addEventListener('click', () => fetchLogs(currentPage));

    // Polling toggle
    pollBtn.addEventListener('click', () => {
        isPolling = !isPolling;
        if (isPolling) {
            pollBtnIcon.textContent = '⏸';
            pollBtnText.textContent = 'Pause Auto-Refresh (2s)';
            pollIndicator.style.background = '#10b981';
            startPolling();
        } else {
            pollBtnIcon.textContent = '▶';
            pollBtnText.textContent = 'Resume Auto-Refresh';
            pollIndicator.style.background = '#94a3b8';
            stopPolling();
        }
    });

    function startPolling() {
        stopPolling();
        pollInterval = setInterval(() => {
            if (currentPage === 1) {
                fetchLogs(1);
            }
        }, 2000);
    }

    function stopPolling() {
        if (pollInterval) clearInterval(pollInterval);
    }

    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    // Initial load & start polling
    fetchLogs(1);
    startPolling();
});
</script>
@endsection
