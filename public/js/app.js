// Native JavaScript for Indian Stock Scanner - No Node / npm dependencies

// Global helper for toggling password field visibility
window.togglePasswordVisibility = function (fieldId, btn) {
    var field = document.getElementById(fieldId);
    if (!field) return;
    if (field.type === 'password') {
        field.type = 'text';
        btn.textContent = 'Hide';
    } else {
        field.type = 'password';
        btn.textContent = 'Show';
    }
};

document.addEventListener('DOMContentLoaded', function () {
    // 1. Live IST Clock
    function updateIstClock() {
        var clockEl = document.getElementById('ist-clock');
        if (!clockEl) return;

        var now = new Date();
        var options = {
            timeZone: 'Asia/Kolkata',
            year: 'numeric',
            month: 'short',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hour12: true
        };
        try {
            var istString = new Intl.DateTimeFormat('en-IN', options).format(now);
            clockEl.textContent = istString + ' IST';
        } catch (e) {
            clockEl.textContent = now.toUTCString();
        }
    }

    updateIstClock();
    setInterval(updateIstClock, 1000);

    // 2. Tab Navigation
    function initTabs() {
        var tabBtns = document.querySelectorAll('.tab-btn');
        tabBtns.forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                e.preventDefault();
                var targetTab = this.getAttribute('data-tab');
                if (!targetTab) return;

                var container = this.closest('.tabs-container') || this.closest('.modal-box') || this.closest('.card') || document;

                var nav = this.closest('.tabs-nav') || this.parentElement;
                var siblingBtns = nav ? nav.querySelectorAll('.tab-btn') : [];
                siblingBtns.forEach(function (b) { b.classList.remove('active'); });
                this.classList.add('active');

                var panes = container.querySelectorAll('.tab-content');
                panes.forEach(function (pane) { pane.classList.remove('active'); });

                var activePane = container.querySelector('#' + targetTab) || document.getElementById(targetTab);
                if (activePane) {
                    activePane.classList.add('active');
                }
            });
        });
    }
    initTabs();

    // 3. Groww API Modal Dialog Open/Close
    var modalBackdrop = document.getElementById('groww-modal');
    var btnOpenModal = document.getElementById('btn-open-groww-modal');
    var btnCloseModal = document.getElementById('btn-close-groww-modal');
    var btnCancelModal = document.getElementById('btn-cancel-groww-modal');
    var btnTabKeys = document.getElementById('btn-tab-keys');
    var btnTabToken = document.getElementById('btn-tab-token');
    var modalAuthMode = document.getElementById('modal_auth_mode');

    function openGrowwModal() {
        if (modalBackdrop) modalBackdrop.style.display = 'flex';
        var mode = modalAuthMode ? modalAuthMode.value : 'keys';
        var focusInput = mode === 'keys'
            ? document.getElementById('modal_groww_api_key')
            : document.getElementById('modal_groww_access_token');
        if (focusInput) setTimeout(function () { focusInput.focus(); }, 50);
    }

    function closeGrowwModal() {
        if (modalBackdrop) modalBackdrop.style.display = 'none';
        var feedback = document.getElementById('modal-groww-feedback');
        if (feedback) feedback.innerHTML = '';
    }

    if (btnOpenModal) btnOpenModal.addEventListener('click', openGrowwModal);
    if (btnCloseModal) btnCloseModal.addEventListener('click', closeGrowwModal);
    if (btnCancelModal) btnCancelModal.addEventListener('click', closeGrowwModal);

    if (btnTabKeys) {
        btnTabKeys.addEventListener('click', function () {
            if (modalAuthMode) modalAuthMode.value = 'keys';
            var keyInput = document.getElementById('modal_groww_api_key');
            if (keyInput) setTimeout(function () { keyInput.focus(); }, 50);
        });
    }

    if (btnTabToken) {
        btnTabToken.addEventListener('click', function () {
            if (modalAuthMode) modalAuthMode.value = 'token';
            var tokenInput = document.getElementById('modal_groww_access_token');
            if (tokenInput) setTimeout(function () { tokenInput.focus(); }, 50);
        });
    }

    if (modalBackdrop) {
        modalBackdrop.addEventListener('click', function (e) {
            if (e.target === modalBackdrop) {
                closeGrowwModal();
            }
        });
    }

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && modalBackdrop && modalBackdrop.style.display === 'flex') {
            closeGrowwModal();
        }
    });

    // Function to update Topbar Groww indicator
    function updateTopbarGrowwStatus(status) {
        var dot = document.getElementById('topbar-status-dot');
        var text = document.getElementById('topbar-status-text');
        if (!dot || !text) return;

        text.textContent = status;
        dot.className = 'status-dot';
        if (status === 'CONNECTED') {
            dot.classList.add('online');
        } else if (status === 'AUTH_REQUIRED' || status === 'TOKEN_UPDATED') {
            dot.classList.add('warning');
        } else {
            dot.classList.add('offline');
        }
    }

    // 4. AJAX Save Credentials in Modal
    var formModalGroww = document.getElementById('form-modal-groww');
    if (formModalGroww) {
        formModalGroww.addEventListener('submit', function (e) {
            e.preventDefault();
            var submitBtn = document.getElementById('btn-save-groww-modal');
            var feedback = document.getElementById('modal-groww-feedback');
            var originalText = submitBtn.textContent;

            var formData = new FormData(formModalGroww);
            var mode = modalAuthMode ? modalAuthMode.value : 'keys';

            if (mode === 'keys') {
                var keyVal = (formData.get('groww_api_key') || '').toString().trim();
                var secretVal = (formData.get('groww_api_secret') || '').toString().trim();
                var keyInput = document.getElementById('modal_groww_api_key');
                var secretInput = document.getElementById('modal_groww_api_secret');
                var hasKeyPlaceholder = keyInput && keyInput.placeholder.indexOf('configured') !== -1;
                var hasSecretPlaceholder = secretInput && secretInput.placeholder.indexOf('configured') !== -1;

                if (!keyVal && !hasKeyPlaceholder && !secretVal && !hasSecretPlaceholder) {
                    feedback.innerHTML = '<div class="alert alert-error" style="margin-bottom:14px;">Please enter your Groww API Key and Secret Token.</div>';
                    return;
                }
            } else if (mode === 'token') {
                var tokenVal = (formData.get('groww_access_token') || '').toString().trim();
                if (!tokenVal) {
                    feedback.innerHTML = '<div class="alert alert-error" style="margin-bottom:14px;">Please enter your Bearer Access Token.</div>';
                    return;
                }
            }

            submitBtn.textContent = 'Saving & Verifying...';
            submitBtn.disabled = true;

            var csrfToken = document.querySelector('meta[name="csrf-token"]')
                ? document.querySelector('meta[name="csrf-token"]').getAttribute('content')
                : '';

            var payload = {
                groww_access_token: formData.get('groww_access_token'),
                groww_api_key: formData.get('groww_api_key'),
                groww_api_secret: formData.get('groww_api_secret'),
                test_now: formData.get('test_now') ? 1 : 0
            };

            fetch('/settings/groww/credentials', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify(payload)
            })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                submitBtn.textContent = originalText;
                submitBtn.disabled = false;

                if (data.success) {
                    var isConn = (data.test_result && data.test_result.success) || (data.status === 'CONNECTED');
                    var alertClass = isConn ? 'alert-success' : 'alert-warning';
                    feedback.innerHTML = '<div class="alert ' + alertClass + '" style="margin-bottom:14px;"><strong>Saved:</strong> ' + data.message + '</div>';

                    updateTopbarGrowwStatus(isConn ? 'CONNECTED' : data.status);

                    // If connected, close modal after 1.2s and refresh
                    if (isConn) {
                        setTimeout(function () {
                            closeGrowwModal();
                            window.location.reload();
                        }, 1200);
                    }
                } else {
                    feedback.innerHTML = '<div class="alert alert-error" style="margin-bottom:14px;">' + (data.message || 'Validation error') + '</div>';
                }
            })
            .catch(function (err) {
                submitBtn.textContent = originalText;
                submitBtn.disabled = false;
                feedback.innerHTML = '<div class="alert alert-error" style="margin-bottom:14px;">Error: ' + err.message + '</div>';
            });
        });
    }

    // 4b. AJAX Save Credentials on Dashboard Banner
    var formDashGroww = document.getElementById('dashboard-groww-quick-form');
    if (formDashGroww) {
        formDashGroww.addEventListener('submit', function (e) {
            e.preventDefault();
            var submitBtn = document.getElementById('btn-dash-save-groww');
            var feedback = document.getElementById('dashboard-groww-feedback');
            var originalText = submitBtn ? submitBtn.textContent : 'Save & Connect Groww API';
            if (submitBtn) {
                submitBtn.textContent = 'Saving & Verifying...';
                submitBtn.disabled = true;
            }

            var csrfToken = document.querySelector('meta[name="csrf-token"]')
                ? document.querySelector('meta[name="csrf-token"]').getAttribute('content')
                : '';

            var formData = new FormData(formDashGroww);
            var payload = {
                groww_access_token: formData.get('groww_access_token'),
                groww_api_key: formData.get('groww_api_key'),
                groww_api_secret: formData.get('groww_api_secret'),
                test_now: 1
            };

            fetch('/settings/groww/credentials', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify(payload)
            })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (submitBtn) {
                    submitBtn.textContent = originalText;
                    submitBtn.disabled = false;
                }

                if (data.success) {
                    var isConn = (data.test_result && data.test_result.success) || (data.status === 'CONNECTED');
                    var alertClass = isConn ? 'alert-success' : 'alert-warning';
                    if (feedback) {
                        feedback.innerHTML = '<div class="alert ' + alertClass + '" style="margin: 10px 0;"><strong>Saved:</strong> ' + data.message + '</div>';
                    }
                    updateTopbarGrowwStatus(isConn ? 'CONNECTED' : data.status);

                    if (isConn) {
                        setTimeout(function () { window.location.reload(); }, 1200);
                    }
                } else {
                    if (feedback) {
                        feedback.innerHTML = '<div class="alert alert-error" style="margin: 10px 0;">' + (data.message || 'Error saving credentials') + '</div>';
                    }
                }
            })
            .catch(function (err) {
                if (submitBtn) {
                    submitBtn.textContent = originalText;
                    submitBtn.disabled = false;
                }
                if (feedback) {
                    feedback.innerHTML = '<div class="alert alert-error" style="margin: 10px 0;">Error: ' + err.message + '</div>';
                }
            });
        });
    }

    // 4c. Dashboard Auto-Generate Token Button
    var btnDashGen = document.getElementById('btn-dash-generate-token');
    if (btnDashGen) {
        btnDashGen.addEventListener('click', function () {
            var feedback = document.getElementById('dashboard-groww-feedback');
            var originalText = btnDashGen.textContent;
            btnDashGen.textContent = 'Generating...';
            btnDashGen.disabled = true;

            var csrfToken = document.querySelector('meta[name="csrf-token"]')
                ? document.querySelector('meta[name="csrf-token"]').getAttribute('content')
                : '';

            var keyInput = document.getElementById('dash_groww_key');
            var secretInput = document.getElementById('dash_groww_secret');
            var payload = {};
            if (keyInput && keyInput.value && keyInput.value.trim() !== '') {
                payload.groww_api_key = keyInput.value.trim();
            }
            if (secretInput && secretInput.value && secretInput.value.trim() !== '') {
                payload.groww_api_secret = secretInput.value.trim();
            }

            fetch('/settings/groww/generate-token', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify(payload)
            })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                btnDashGen.textContent = originalText;
                btnDashGen.disabled = false;

                if (data.success) {
                    if (feedback) {
                        feedback.innerHTML = '<div class="alert alert-success" style="margin: 10px 0;"><strong>Success:</strong> ' + data.message + '</div>';
                    }
                    updateTopbarGrowwStatus('CONNECTED');
                    setTimeout(function () { window.location.reload(); }, 1200);
                } else {
                    if (feedback) {
                        feedback.innerHTML = '<div class="alert alert-warning" style="margin: 10px 0;"><strong>Notice:</strong> ' + (data.message || 'Action required') + '</div>';
                    }
                    updateTopbarGrowwStatus(data.status || 'AUTH_REQUIRED');
                }
            })
            .catch(function (err) {
                btnDashGen.textContent = originalText;
                btnDashGen.disabled = false;
                if (feedback) {
                    feedback.innerHTML = '<div class="alert alert-error" style="margin: 10px 0;">Error: ' + err.message + '</div>';
                }
            });
        });
    }

    // 5. Test Groww Connection AJAX on Settings page
    var btnTestGroww = document.getElementById('btn-test-groww');
    if (btnTestGroww) {
        btnTestGroww.addEventListener('click', function () {
            var resultEl = document.getElementById('test-groww-result');
            var originalText = btnTestGroww.textContent;
            btnTestGroww.textContent = 'Testing connection...';
            btnTestGroww.disabled = true;

            if (resultEl) {
                resultEl.innerHTML = '<span class="status-indicator"><span class="status-dot warning"></span> Sending health-check probe...</span>';
            }

            var csrfToken = document.querySelector('meta[name="csrf-token"]')
                ? document.querySelector('meta[name="csrf-token"]').getAttribute('content')
                : '';

            fetch('/settings/test-groww', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                }
            })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                btnTestGroww.textContent = originalText;
                btnTestGroww.disabled = false;
                if (!resultEl) return;

                if (data.success) {
                    resultEl.innerHTML = '<div class="alert alert-success" style="margin-top:10px;"><strong>' + data.status + ':</strong> ' + data.message + '</div>';
                    updateTopbarGrowwStatus('CONNECTED');
                } else {
                    resultEl.innerHTML = '<div class="alert alert-error" style="margin-top:10px;"><strong>' + data.status + ':</strong> ' + data.message + '</div>';
                    updateTopbarGrowwStatus(data.status);
                }
            })
            .catch(function (err) {
                btnTestGroww.textContent = originalText;
                btnTestGroww.disabled = false;
                if (resultEl) {
                    resultEl.innerHTML = '<div class="alert alert-error" style="margin-top:10px;">Error executing probe: ' + err.message + '</div>';
                }
            });
        });
    }

    // 5b. Generate Token from API Key & Secret on Settings page
    var btnGenerateToken = document.getElementById('btn-generate-groww-token');
    if (btnGenerateToken) {
        btnGenerateToken.addEventListener('click', function () {
            var resultEl = document.getElementById('test-groww-result');
            var originalText = btnGenerateToken.textContent;
            btnGenerateToken.textContent = 'Generating Token...';
            btnGenerateToken.disabled = true;

            if (resultEl) {
                resultEl.innerHTML = '<span class="status-indicator"><span class="status-dot warning"></span> Exchanging API Key &amp; Secret with Groww...</span>';
            }

            var csrfToken = document.querySelector('meta[name="csrf-token"]')
                ? document.querySelector('meta[name="csrf-token"]').getAttribute('content')
                : '';

            var keyInput = document.getElementById('groww_api_key');
            var secretInput = document.getElementById('groww_api_secret');
            var payload = {};
            if (keyInput && keyInput.value && keyInput.value.trim() !== '') {
                payload.groww_api_key = keyInput.value.trim();
            }
            if (secretInput && secretInput.value && secretInput.value.trim() !== '') {
                payload.groww_api_secret = secretInput.value.trim();
            }

            fetch('/settings/groww/generate-token', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify(payload)
            })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                btnGenerateToken.textContent = originalText;
                btnGenerateToken.disabled = false;
                if (!resultEl) return;

                if (data.success) {
                    resultEl.innerHTML = '<div class="alert alert-success" style="margin-top:10px;"><strong>' + data.status + ':</strong> ' + data.message + '</div>';
                    updateTopbarGrowwStatus('CONNECTED');
                    setTimeout(function () { window.location.reload(); }, 1200);
                } else {
                    resultEl.innerHTML = '<div class="alert alert-error" style="margin-top:10px;"><strong>' + data.status + ':</strong> ' + data.message + '</div>';
                    updateTopbarGrowwStatus(data.status);
                }
            })
            .catch(function (err) {
                btnGenerateToken.textContent = originalText;
                btnGenerateToken.disabled = false;
                if (resultEl) {
                    resultEl.innerHTML = '<div class="alert alert-error" style="margin-top:10px;">Error generating token: ' + err.message + '</div>';
                }
            });
        });
    }

    // 6. Sync Instrument Master AJAX
    var btnSyncInstruments = document.getElementById('btn-sync-instruments');
    if (btnSyncInstruments) {
        btnSyncInstruments.addEventListener('click', function () {
            var resultEl = document.getElementById('sync-instruments-result');
            var originalText = btnSyncInstruments.textContent;
            btnSyncInstruments.textContent = 'Downloading & parsing instrument master...';
            btnSyncInstruments.disabled = true;

            if (resultEl) {
                resultEl.innerHTML = '<span class="status-indicator"><span class="status-dot warning"></span> Sync in progress. This may take 15-30 seconds...</span>';
            }

            var csrfToken = document.querySelector('meta[name="csrf-token"]')
                ? document.querySelector('meta[name="csrf-token"]').getAttribute('content')
                : '';

            fetch('/settings/sync-instruments', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                }
            })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                btnSyncInstruments.textContent = originalText;
                btnSyncInstruments.disabled = false;
                if (!resultEl) return;

                if (data.success) {
                    resultEl.innerHTML = '<div class="alert alert-success" style="margin-top:10px;">' + data.message + ' (F&O Universe: ' + (data.fno_universe_synced || 0) + ' underlyings synced)</div>';
                } else {
                    resultEl.innerHTML = '<div class="alert alert-error" style="margin-top:10px;">' + data.message + '</div>';
                }
            })
            .catch(function (err) {
                btnSyncInstruments.textContent = originalText;
                btnSyncInstruments.disabled = false;
                if (resultEl) {
                    resultEl.innerHTML = '<div class="alert alert-error" style="margin-top:10px;">Sync failed: ' + err.message + '</div>';
                }
            });
        });
    }

    // 6b. Sector Index Verification & Auto-Discovery Handlers
    function updateSectorRow(sectorId, data) {
        var row = document.getElementById('sector-row-' + sectorId);
        if (!row) return;

        var badge = row.querySelector('.sector-status-badge');
        var tokenCell = row.querySelector('.sector-token-cell');
        var quoteCell = row.querySelector('.sector-quote-cell');
        var timeCell = row.querySelector('.sector-time-cell');
        var errorMsg = row.querySelector('.sector-error-msg');

        var st = data.status || 'PENDING';
        if (badge) {
            badge.textContent = st;
            badge.className = 'badge sector-status-badge ';
            if (st === 'VERIFIED') badge.classList.add('badge-bullish');
            else if (st === 'NOT_FOUND') badge.classList.add('badge-bearish');
            else if (st === 'QUOTE_FAILED' || st === 'INVALID_RESPONSE') badge.classList.add('badge-invalid');
            else badge.classList.add('badge-neutral');
        }

        if (tokenCell && data.exchange_token) {
            tokenCell.textContent = data.exchange_token;
        }

        if (quoteCell) {
            if (data.last_price !== undefined && data.last_price !== null) {
                var changeClass = (data.day_change_perc >= 0) ? 'val-green' : 'val-red';
                var changeSign = (data.day_change_perc >= 0) ? '+' : '';
                quoteCell.innerHTML = '<strong style="font-size:12.5px;">' + Number(data.last_price).toFixed(2) + '</strong>' +
                    '<div class="' + changeClass + '" style="font-size:11px; font-weight:600;">' +
                    changeSign + Number(data.day_change_perc).toFixed(2) + '%</div>';
            } else {
                quoteCell.innerHTML = '<span style="color:var(--text-muted); font-size:11.5px;">--</span>';
            }
        }

        if (timeCell) {
            var nowStr = new Date().toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit', hour12: true });
            timeCell.innerHTML = '<span>Just now (' + nowStr + ')</span>';
        }

        if (!data.success && data.message) {
            if (!errorMsg) {
                var badgeParent = badge ? badge.parentElement : null;
                if (badgeParent) {
                    var newErr = document.createElement('div');
                    newErr.className = 'sector-error-msg';
                    newErr.style.cssText = 'font-size:11px; color:#b91c1c; margin-top:3px; max-width:180px; word-break:break-word;';
                    newErr.textContent = data.message.length > 50 ? data.message.substring(0, 50) + '...' : data.message;
                    badgeParent.appendChild(newErr);
                }
            } else {
                errorMsg.textContent = data.message.length > 50 ? data.message.substring(0, 50) + '...' : data.message;
                errorMsg.style.display = 'block';
            }
        } else if (errorMsg) {
            errorMsg.style.display = 'none';
        }
    }

    // Single Sector Verify button click
    var verifySectorBtns = document.querySelectorAll('.btn-verify-sector');
    verifySectorBtns.forEach(function (btn) {
        btn.addEventListener('click', function () {
            var secId = this.getAttribute('data-sector-id');
            var row = document.getElementById('sector-row-' + secId);
            var symInput = document.getElementById('input-provider-sym-' + secId) || (row ? row.querySelector('.provider-symbol-input') : null);
            var symVal = symInput ? symInput.value.trim() : '';

            var originalText = this.textContent;
            this.textContent = 'Verifying...';
            this.disabled = true;

            var csrfToken = document.querySelector('meta[name="csrf-token"]')
                ? document.querySelector('meta[name="csrf-token"]').getAttribute('content')
                : '';

            var self = this;
            fetch('/settings/sectors/' + secId + '/verify', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify({ provider_index_symbol: symVal })
            })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                self.textContent = originalText;
                self.disabled = false;
                updateSectorRow(secId, data);
            })
            .catch(function (err) {
                self.textContent = originalText;
                self.disabled = false;
                updateSectorRow(secId, { success: false, status: 'QUOTE_FAILED', message: err.message });
            });
        });
    });

    // Verify All Quotes button click
    var btnVerifyAllIndices = document.getElementById('btn-verify-all-indices');
    if (btnVerifyAllIndices) {
        btnVerifyAllIndices.addEventListener('click', function () {
            var feedback = document.getElementById('sector-verification-feedback');
            var originalText = btnVerifyAllIndices.textContent;
            btnVerifyAllIndices.textContent = 'Verifying All 13...';
            btnVerifyAllIndices.disabled = true;

            if (feedback) {
                feedback.innerHTML = '<div class="alert alert-info" style="margin:10px 0;">Sending verification quote requests for all 13 sector indices. Please wait...</div>';
            }

            var csrfToken = document.querySelector('meta[name="csrf-token"]')
                ? document.querySelector('meta[name="csrf-token"]').getAttribute('content')
                : '';

            fetch('/settings/sectors/verify-all', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                }
            })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                btnVerifyAllIndices.textContent = originalText;
                btnVerifyAllIndices.disabled = false;

                if (data.sectors) {
                    for (var code in data.sectors) {
                        var secData = data.sectors[code];
                        if (secData && secData.sector_id) {
                            updateSectorRow(secData.sector_id, secData);
                        }
                    }
                }

                if (feedback) {
                    var alertClass = data.verified_count > 0 ? 'alert-success' : 'alert-warning';
                    feedback.innerHTML = '<div class="alert ' + alertClass + '" style="margin:10px 0;"><strong>' + data.message + '</strong></div>';
                }
            })
            .catch(function (err) {
                btnVerifyAllIndices.textContent = originalText;
                btnVerifyAllIndices.disabled = false;
                if (feedback) {
                    feedback.innerHTML = '<div class="alert alert-error" style="margin:10px 0;">Verification failed: ' + err.message + '</div>';
                }
            });
        });
    }

    // Auto-Discover button click
    var btnDiscoverIndices = document.getElementById('btn-discover-indices');
    if (btnDiscoverIndices) {
        btnDiscoverIndices.addEventListener('click', function () {
            var feedback = document.getElementById('sector-verification-feedback');
            var originalText = btnDiscoverIndices.textContent;
            btnDiscoverIndices.textContent = 'Discovering...';
            btnDiscoverIndices.disabled = true;

            var csrfToken = document.querySelector('meta[name="csrf-token"]')
                ? document.querySelector('meta[name="csrf-token"]').getAttribute('content')
                : '';

            fetch('/settings/sectors/auto-discover', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                }
            })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                btnDiscoverIndices.textContent = originalText;
                btnDiscoverIndices.disabled = false;

                if (data.results) {
                    for (var code in data.results) {
                        var r = data.results[code];
                        if (r && r.sector_id) {
                            var input = document.getElementById('input-provider-sym-' + r.sector_id);
                            if (input && r.provider_symbol) {
                                input.value = r.provider_symbol;
                            }
                            updateSectorRow(r.sector_id, r);
                        }
                    }
                }

                if (feedback) {
                    feedback.innerHTML = '<div class="alert alert-success" style="margin:10px 0;"><strong>' + data.message + '</strong> Click "Verify All Quotes" to test live market data.</div>';
                }
            })
            .catch(function (err) {
                btnDiscoverIndices.textContent = originalText;
                btnDiscoverIndices.disabled = false;
                if (feedback) {
                    feedback.innerHTML = '<div class="alert alert-error" style="margin:10px 0;">Discovery failed: ' + err.message + '</div>';
                }
            });
        });
    }

    // 7. Chunked Scan State Machine Modal & Runner
    var btnTriggerScan = document.getElementById('btn-trigger-scan');
    var scanModal = document.getElementById('scan-progress-modal');
    var scanModalRef = document.getElementById('scan-modal-reference');
    var scanProgressLabel = document.getElementById('scan-progress-stage-label');
    var scanProgressTimer = document.getElementById('scan-elapsed-timer');
    var scanProgressPct = document.getElementById('scan-progress-pct');
    var scanProgressBar = document.getElementById('scan-progress-bar-fill');
    var scanStatBatches = document.getElementById('scan-stat-batches');
    var scanStatSymbols = document.getElementById('scan-stat-symbols');
    var scanStatGate = document.getElementById('scan-stat-gate');
    var scanStageChecklist = document.getElementById('scan-stage-checklist');
    var scanErrorAlert = document.getElementById('scan-error-alert');
    var scanSuccessAlert = document.getElementById('scan-success-alert');
    var btnCancelScan = document.getElementById('btn-cancel-scan');
    var btnCloseScanModal = document.getElementById('btn-close-scan-modal');
    var btnRetryScan = document.getElementById('btn-retry-scan');
    var btnViewResults = document.getElementById('btn-view-results');

    var currentScanId = null;
    var scanTimerInterval = null;
    var scanStartTime = null;

    function formatTime(seconds) {
        var mins = Math.floor(seconds / 60);
        var secs = seconds % 60;
        return (mins < 10 ? '0' : '') + mins + ':' + (secs < 10 ? '0' : '') + secs;
    }

    function startScanTimer() {
        if (scanTimerInterval) clearInterval(scanTimerInterval);
        scanStartTime = Date.now();
        scanProgressTimer.textContent = '00:00';
        scanTimerInterval = setInterval(function () {
            var elapsedSecs = Math.floor((Date.now() - scanStartTime) / 1000);
            scanProgressTimer.textContent = formatTime(elapsedSecs);
        }, 1000);
    }

    function stopScanTimer() {
        if (scanTimerInterval) clearInterval(scanTimerInterval);
    }

    function renderChecklist(stages) {
        if (!stages || !stages.length) return;
        var html = '';
        stages.forEach(function (st) {
            var statusIcon = '';
            var statusClass = 'stage-' + st.status;

            if (st.status === 'done') {
                statusIcon = '<span style="color:#16a34a; font-weight:700;">✓ Done</span>';
            } else if (st.status === 'in_progress') {
                statusIcon = '<span style="display:flex; align-items:center; gap:6px; color:#0284c7;"><span class="pulse-indicator"></span> Running</span>';
            } else if (st.status === 'failed') {
                statusIcon = '<span style="color:#dc2626; font-weight:700;">✕ Failed</span>';
            } else if (st.status === 'blocked') {
                statusIcon = '<span style="color:#d97706; font-weight:700;">⊘ Blocked</span>';
            } else {
                statusIcon = '<span style="color:#94a3b8;">Pending</span>';
            }

            html += '<li class="stage-item ' + statusClass + '">' +
                '<span>' + st.title + '</span>' +
                '<span>' + statusIcon + '</span>' +
            '</li>';
        });
        scanStageChecklist.innerHTML = html;
    }

    function updateScanUI(data) {
        if (data.scan_reference) {
            scanModalRef.textContent = 'Scan Reference: ' + data.scan_reference;
        }
        if (data.stage_label) {
            scanProgressLabel.textContent = data.stage_label;
        }

        var pct = data.progress_percentage || 0;
        scanProgressPct.textContent = pct + '%';
        scanProgressBar.style.width = pct + '%';

        scanStatBatches.textContent = (data.current_batch || 0) + ' / ' + (data.total_batches || 0);
        scanStatSymbols.textContent = (data.processed_symbols || 0) + ' / ' + (data.total_symbols || 0);
        scanStatGate.textContent = data.market_direction || 'EVALUATING';

        if (data.stages) {
            renderChecklist(data.stages);
        }
    }

    function processNextChunk(scanId) {
        var csrfToken = document.querySelector('meta[name="csrf-token"]')
            ? document.querySelector('meta[name="csrf-token"]').getAttribute('content')
            : '';

        fetch('/scan/' + scanId + '/process-next', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrfToken
            }
        })
        .then(function (res) { return res.json(); })
        .then(function (data) {
            updateScanUI(data);

            if (!data.success && data.scan_status === 'failed') {
                stopScanTimer();
                scanErrorAlert.textContent = data.error_message || data.message || 'Stage processing failed.';
                scanErrorAlert.style.display = 'block';
                btnRetryScan.style.display = 'inline-block';
                btnCancelScan.style.display = 'inline-block';
                btnCloseScanModal.style.display = 'block';
                return;
            }

            if (data.is_completed) {
                stopScanTimer();
                btnCancelScan.style.display = 'inline-block';
                btnCloseScanModal.style.display = 'block';
                btnViewResults.style.display = 'inline-block';
                btnViewResults.href = '/dashboard?scan_id=' + scanId;

                if (data.scan_status === 'completed') {
                    scanSuccessAlert.innerHTML = '<strong>Scan Completed Successfully!</strong> Market Direction: <strong>' + (data.market_direction || 'N/A') + '</strong>.';
                    scanSuccessAlert.style.display = 'block';
                } else if (data.scan_status === 'blocked') {
                    scanErrorAlert.className = 'alert alert-warning';
                    scanErrorAlert.innerHTML = '<strong>Scan Blocked:</strong> ' + (data.error_message || data.message);
                    scanErrorAlert.style.display = 'block';
                }
                return;
            }

            // Immediately invoke next chunk
            processNextChunk(scanId);
        })
        .catch(function (err) {
            stopScanTimer();
            scanErrorAlert.textContent = 'Network or server error during execution turn: ' + err.message;
            scanErrorAlert.style.display = 'block';
            btnRetryScan.style.display = 'inline-block';
            btnCancelScan.style.display = 'inline-block';
            btnCloseScanModal.style.display = 'block';
        });
    }

    function openAndStartScan(e) {
        if (e && e.preventDefault) e.preventDefault();
        if (!scanModal) return;

        // Reset modal state
        scanModal.style.display = 'flex';
        scanErrorAlert.style.display = 'none';
        scanSuccessAlert.style.display = 'none';
        btnRetryScan.style.display = 'none';
        btnViewResults.style.display = 'none';
        btnCancelScan.style.display = 'none';
        btnCloseScanModal.style.display = 'none';
        scanProgressBar.style.width = '0%';
        scanProgressPct.textContent = '0%';
        scanProgressLabel.textContent = '1. Initializing State Machine...';
        scanStatBatches.textContent = '0 / 0';
        scanStatSymbols.textContent = '0 / 0';
        scanStatGate.textContent = 'PENDING';
        scanStageChecklist.innerHTML = '<li class="stage-item stage-in_progress"><span>Initializing scan state machine...</span><span class="pulse-indicator"></span></li>';

        startScanTimer();

        var csrfToken = document.querySelector('meta[name="csrf-token"]')
            ? document.querySelector('meta[name="csrf-token"]').getAttribute('content')
            : '';

        fetch('/scan/start', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrfToken
            }
        })
        .then(function (res) { return res.json(); })
        .then(function (data) {
            if (data.scan_status === 'blocked') {
                stopScanTimer();
                scanErrorAlert.className = 'alert alert-warning';
                scanErrorAlert.textContent = data.message || 'Scan blocked by lock or conditions.';
                scanErrorAlert.style.display = 'block';
                btnCancelScan.style.display = 'inline-block';
                btnCloseScanModal.style.display = 'block';
                return;
            }

            currentScanId = data.scan_id;
            updateScanUI(data);

            // Start chunked progression loop
            processNextChunk(currentScanId);
        })
        .catch(function (err) {
            stopScanTimer();
            scanErrorAlert.textContent = 'Failed to initiate scan: ' + err.message;
            scanErrorAlert.style.display = 'block';
            btnCancelScan.style.display = 'inline-block';
            btnCloseScanModal.style.display = 'block';
        });
    }

    var scanButtons = document.querySelectorAll('#btn-trigger-scan, .btn-trigger-scan, #btn-dash-scan');
    scanButtons.forEach(function (btn) {
        btn.addEventListener('click', openAndStartScan);
    });

    if (btnRetryScan) {
        btnRetryScan.addEventListener('click', function () {
            if (!currentScanId) return;
            scanErrorAlert.style.display = 'none';
            btnRetryScan.style.display = 'none';
            startScanTimer();

            var csrfToken = document.querySelector('meta[name="csrf-token"]')
                ? document.querySelector('meta[name="csrf-token"]').getAttribute('content')
                : '';

            fetch('/scan/' + currentScanId + '/retry', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                }
            })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                updateScanUI(data);
                processNextChunk(currentScanId);
            })
            .catch(function (err) {
                stopScanTimer();
                scanErrorAlert.textContent = 'Retry failed: ' + err.message;
                scanErrorAlert.style.display = 'block';
                btnRetryScan.style.display = 'inline-block';
            });
        });
    }

    if (btnCancelScan) {
        btnCancelScan.addEventListener('click', function () {
            stopScanTimer();
            scanModal.style.display = 'none';
        });
    }

    if (btnCloseScanModal) {
        btnCloseScanModal.addEventListener('click', function () {
            stopScanTimer();
            scanModal.style.display = 'none';
        });
    }
});
