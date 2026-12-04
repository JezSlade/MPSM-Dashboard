/**
 * Toner Alerts page logic.
 * Lets the user pick a dealership + customer and lists their toner alerts,
 * using the shared dealer/customer preference so the choice carries over
 * to the rest of the dashboard.
 */
(function () {
    const body = document.body;
    const state = {
        dealerCode: body.dataset.dealerCode || '',
        dealerId: '',
        customerCode: body.dataset.customerCode || '',
        page: 1,
        pageRows: 100,
        sortBy: 'daysOpen',
        sortDirection: 'desc',
        total: 0,
        currentAlerts: [],
        alertRequest: 0,
        sessionExpired: false,
    };

    const dealerSelect = document.getElementById('ta-dealer');
    const customerSelect = document.getElementById('ta-customer');
    const sortSelect = document.getElementById('ta-sort');
    const rowsEl = document.getElementById('ta-rows');
    const summaryEl = document.getElementById('ta-summary');
    const pageLabelEl = document.getElementById('ta-page-label');
    const prevBtn = document.getElementById('ta-prev');
    const nextBtn = document.getElementById('ta-next');
    const signInNotice = document.getElementById('ta-sign-in');
    const refreshBtn = document.getElementById('ta-refresh');
    const searchBtn = document.getElementById('ta-search');
    const ageQueue = new Map();
    const ageCache = new Map();
    let ageObserver;
    let ageRequests = 0;
    let detailRow;

    function clearResults() {
        ageObserver?.disconnect();
        ageQueue.clear();
        state.currentAlerts = [];
        state.total = 0;
        summaryEl.textContent = '';
        pageLabelEl.textContent = '';
        prevBtn.disabled = true;
        nextBtn.disabled = true;
    }

    async function fetchTonerJson(url, options) {
        try {
            return await fetchJson(url, options);
        } catch (error) {
            if (error.status === 401 && !state.sessionExpired) {
                state.sessionExpired = true;
                state.alertRequest++;
                clearResults();
                rowsEl.textContent = '';
                dealerSelect.disabled = true;
                customerSelect.disabled = true;
                sortSelect.disabled = true;
                refreshBtn.disabled = true;
                searchBtn.disabled = true;
                rowsEl.closest('.ta-table-wrap').hidden = true;
                pageLabelEl.closest('.ta-pagination').hidden = true;
                if (deviceDialog.open) deviceDialog.close();
                signInNotice.hidden = false;
                signInNotice.querySelector('a').focus();
            }
            throw error;
        }
    }

    function levelClass(pct) {
        if (pct === null || pct === undefined) return '';
        if (pct <= 10) return 'critical';
        if (pct <= 25) return 'low';
        return '';
    }

    async function loadDealers() {
        try {
            const data = await fetchTonerJson('api/get-dealers.php');
            const dealers = data.dealers || [];
            dealerSelect.innerHTML = '';
            dealers.forEach(d => {
                const opt = document.createElement('option');
                opt.value = d.Code;
                opt.dataset.dealerId = d.Id || '';
                opt.textContent = d.Description || d.Code;
                if (d.Code === state.dealerCode) opt.selected = true;
                dealerSelect.appendChild(opt);
            });
            if (!dealers.some(d => d.Code === state.dealerCode) && dealers.length) {
                state.dealerCode = dealers[0].Code;
            }
            state.dealerId = dealerSelect.selectedOptions[0]?.dataset.dealerId || '';
        } catch (error) {
            if (state.sessionExpired) return;
            dealerSelect.innerHTML = '<option value="">Failed to load dealers</option>';
            showToast('Failed to load dealers: ' + error.message, 'error');
        }
    }

    async function loadCustomers() {
        customerSelect.innerHTML = '<option value="">All Customers</option>';
        if (!state.dealerCode) return;
        try {
            const data = await fetchTonerJson('api/get-customers.php?dealerCode=' + encodeURIComponent(state.dealerCode));
            (data.customers || []).forEach(c => {
                const opt = document.createElement('option');
                opt.value = c.Code;
                opt.textContent = c.Description ? `${c.Description} (${c.Code})` : c.Code;
                if (c.Code === state.customerCode) opt.selected = true;
                customerSelect.appendChild(opt);
            });
        } catch (error) {
            if (state.sessionExpired) return;
            showToast('Failed to load customers: ' + error.message, 'error');
        }
    }

    function severityFor(pct) {
        const cls = levelClass(pct);
        if (cls === 'critical') return { cls, label: 'Critical' };
        if (cls === 'low') return { cls, label: 'Low' };
        return { cls: 'ok', label: 'OK' };
    }

    const dayInMilliseconds = 24 * 60 * 60 * 1000;
    const readingFormat = new Intl.DateTimeFormat(undefined, {
        month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit',
        timeZoneName: 'short',
    });

    function dateTimestamp(value) {
        if (typeof value !== 'string' || value.startsWith('0001-01-01')) return NaN;
        // MySQL panel history uses a space between date and time.
        return Date.parse(value.replace(' ', 'T'));
    }

    function readingStatus(value) {
        const timestamp = dateTimestamp(value);
        if (!Number.isFinite(timestamp)) return 'Reading time unavailable';
        const date = readingFormat.format(timestamp);
        return Date.now() - timestamp >= dayInMilliseconds ? `Stale · ${date}` : date;
    }

    function renderReadingFreshness(value) {
        const timestamp = dateTimestamp(value);
        if (!Number.isFinite(timestamp)) {
            return '<span class="ta-reading-freshness">Reading time unavailable</span>';
        }

        const elapsed = Math.max(0, Date.now() - timestamp);
        const minutes = Math.floor(elapsed / 60000);
        const hours = Math.floor(elapsed / 3600000);
        const days = Math.floor(elapsed / dayInMilliseconds);
        const label = minutes < 1 ? 'Updated just now'
            : hours < 1 ? `Updated ${minutes}m ago`
                : days < 1 ? `Updated ${hours}h ago`
                    : `Updated ${days}d ago`;
        const staleClass = elapsed >= dayInMilliseconds ? ' stale' : '';
        const exact = readingFormat.format(timestamp);
        return `<time class="ta-reading-freshness${staleClass}"
                      datetime="${new Date(timestamp).toISOString()}"
                      title="${escapeHtml(exact)}"
                      data-exact="${escapeHtml(exact)}"
                      tabindex="0"
                      aria-label="${escapeHtml(`${label}; ${exact}`)}">${escapeHtml(label)}</time>`;
    }

    function renderAge(dates = [], source = 'verified') {
        const now = Date.now();
        const timestamps = dates.map(dateTimestamp).filter(value => Number.isFinite(value) && value <= now);
        if (!timestamps.length) return '<span class="ta-toner-part-meta">Unknown</span>';
        const timestamp = Math.min(...timestamps);
        const days = Math.floor((now - timestamp) / dayInMilliseconds);
        const labels = source === 'supply'
            ? ['Supply alert opening', 'Oldest supply alert opening']
            : ['Verified opening', 'Oldest verified opening'];
        const label = timestamps.length > 1 ? labels[1] : labels[0];
        return `<time datetime="${new Date(timestamp).toISOString()}">${days} d</time>
                <div class="ta-toner-part-meta">${label}</div>`;
    }

    function supplyOpeningDates(alert) {
        return (alert.TonerAlerts ?? [alert]).map(cartridge => cartridge.SupplyRecordOpenedDate);
    }

    async function loadAlertAge(row, alert, dealerCode) {
        const ageCell = row.querySelector('.ta-alert-age');
        if (ageCell.dataset.verified) return;
        const params = new URLSearchParams({ deviceId: alert.DeviceId, dealerCode, ageOnly: '1' });
        const key = params.toString();
        ageCell.textContent = 'Checking active alerts…';
        const fallbackDates = supplyOpeningDates(alert);
        let markup = renderAge(fallbackDates, 'supply');
        let verified = false;
        try {
            let cached = ageCache.get(key);
            if (!cached || cached.expires <= Date.now()) {
                const data = await fetchTonerJson('api/get-device-detail.php?' + key, { timeoutMs: 22000 });
                cached = {
                    dates: Object.values(data.tonerAlertOpenedDates ?? {}),
                    expires: Date.now() + 5 * 60 * 1000,
                };
                if (ageCache.size >= 200) ageCache.delete(ageCache.keys().next().value);
                ageCache.set(key, cached);
            }
            verified = cached.dates.some(date => Number.isFinite(dateTimestamp(date)));
            if (verified) markup = renderAge(cached.dates);
        } catch {
            if (!fallbackDates.some(date => Number.isFinite(dateTimestamp(date)))) {
                markup = '<span class="ta-toner-part-meta">Opening unavailable</span>';
            }
        }
        if (!row.isConnected || ageCell.dataset.verified) return;
        ageCell.innerHTML = markup;
        if (verified) ageCell.dataset.verified = '1';
        if (detailRow === row && deviceDialog.open) {
            const detailAge = modalBody.querySelector('.ta-modal-age');
            if (detailAge) detailAge.innerHTML = markup;
        }
    }

    function drainAgeQueue() {
        while (ageRequests < 2 && ageQueue.size) {
            const [row, { alert, dealerCode }] = ageQueue.entries().next().value;
            ageQueue.delete(row);
            if (!row.isConnected || state.sessionExpired) continue;
            ageObserver?.unobserve(row);
            ageRequests++;
            loadAlertAge(row, alert, dealerCode).finally(() => {
                ageRequests--;
                drainAgeQueue();
            });
        }
    }

    function observeAlertAges(alerts) {
        if (typeof IntersectionObserver !== 'function') return;
        const dealerCode = state.dealerCode;
        ageObserver = new IntersectionObserver(entries => {
            for (const entry of entries) {
                const row = entry.target;
                if (entry.isIntersecting && row.isConnected) {
                    const alert = alerts[Number(row.dataset.rowIndex)];
                    ageQueue.set(row, { alert, dealerCode });
                } else {
                    ageQueue.delete(row);
                }
            }
            drainAgeQueue();
        });
        rowsEl.querySelectorAll('tr[data-row-index]').forEach((row, index) => {
            const alert = alerts[index];
            if (alert.DeviceId && !row.querySelector('.ta-alert-age').dataset.verified) ageObserver.observe(row);
        });
    }

    function deviceLabel(brand, model, fallback = '-') {
        const product = (model || '').trim();
        const make = (brand || '').trim();
        if (make && product.toLowerCase().startsWith(make.toLowerCase() + ' ')) return product;
        return [make, product].filter(Boolean).join(' ') || fallback;
    }

    function renderCartridge(alert) {
        const level = alert.Percentage;
        const pct = level == null || level === '' ? NaN : Number(level);
        const validLevel = Number.isFinite(pct) && pct >= 0 && pct <= 100;
        const sev = validLevel ? severityFor(pct) : { cls: 'ok', label: 'Unknown' };
        const color = alert.TonerColor
            ? alert.TonerColor.charAt(0).toUpperCase() + alert.TonerColor.slice(1)
            : 'Unknown color';
        const meterColor = ['black', 'cyan', 'magenta', 'yellow'].find(candidate =>
            String(alert.TonerColor || '').toLowerCase().startsWith(candidate)) || 'other';
        const meter = validLevel ? `
            <div class="ta-cartridge-meter ${meterColor}" role="meter"
                 aria-label="${escapeHtml(`${color} toner ${pct}%`)}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${pct}">
                <span style="width:${pct}%"></span>
            </div>` : '';
        return `
            <div class="ta-cartridge">
                <div class="ta-severity">
                    <span class="ta-badge ${sev.cls}">${sev.label}</span>
                    <span>${escapeHtml(color)} ${validLevel ? `${pct}%` : '· level unavailable'}</span>
                </div>
                ${meter}
                <div class="ta-toner-part-meta">${renderReadingFreshness(alert.TonerReadingDate)}</div>
            </div>
        `;
    }

    function renderRows(alerts) {
        state.currentAlerts = alerts;

        if (!alerts.length) {
            rowsEl.innerHTML = '<tr><td colspan="6" class="ta-empty">No toner alerts found.</td></tr>';
            return;
        }

        rowsEl.innerHTML = alerts.map((a, i) => {
            const device = deviceLabel(a.ProductBrand, a.ProductModel);
            const idSource = a.TonerEquipmentIdFromDepartment ? ' title="From device department"' : '';
            const cartridges = a.TonerAlerts ?? [{
                TonerColor: a.TonerColor,
                Percentage: a.ActualResidualPercentage ?? a.InitialResidualPercentage,
                TonerReadingDate: a.TonerReadingDate,
                AlertOpenedDate: a.AlertOpenedDate,
                SupplyRecordOpenedDate: a.SupplyRecordOpenedDate,
            }];
            const openingDates = cartridges.map(cartridge => cartridge.AlertOpenedDate);
            const fallbackDates = cartridges.map(cartridge => cartridge.SupplyRecordOpenedDate);
            const hasVerifiedOpening = openingDates.some(date => {
                const timestamp = dateTimestamp(date);
                return Number.isFinite(timestamp) && timestamp <= Date.now();
            });
            const displayedDates = hasVerifiedOpening ? openingDates : fallbackDates;
            const displayedSource = hasVerifiedOpening ? 'verified' : 'supply';

            return `
                <tr role="row" data-row-index="${i}">
                    <td role="cell" class="ta-device-alerts">${cartridges.map(renderCartridge).join('')}</td>
                    <td role="cell" class="ta-device-model">
                        <button type="button" class="ta-device-cell" aria-describedby="ta-device-serial-${i}">
                            <i class="fas fa-print" aria-hidden="true"></i><span>${escapeHtml(device)}</span>
                        </button>
                    </td>
                    <td role="cell" class="ta-device-id"${idSource}>
                        <span class="ta-mobile-label" aria-hidden="true">Systel Equip ID</span>${escapeHtml(a.TonerEquipmentId || '-')}
                    </td>
                    <td role="cell" id="ta-device-serial-${i}">
                        <span class="ta-mobile-label" aria-hidden="true">Serial Number</span>${escapeHtml(a.SerialNumber || '-')}
                    </td>
                    <td role="cell">
                        <span class="ta-mobile-label" aria-hidden="true">Location</span>${escapeHtml(a.TonerLocation || 'Location unavailable')}
                    </td>
                    <td role="cell">
                        <span class="ta-mobile-label" aria-hidden="true">Days Open</span><div class="ta-alert-age"${hasVerifiedOpening ? ' data-verified="1"' : ''}>${renderAge(displayedDates, displayedSource)}</div>
                    </td>
                </tr>
            `;
        }).join('');
        observeAlertAges(alerts);
    }

    // --- Device drill-down modal ---
    const deviceDialog = document.getElementById('ta-device-dialog');
    const modalBody = document.getElementById('ta-modal-body');
    let disposeHistory;

    function connectTonerHistory(section, deviceParams) {
        const content = section.querySelector('.ta-history-body');
        let connecting = false;
        async function openHistory() {
            if (!section.open || connecting) return;
            connecting = true;
            content.textContent = 'Loading toner history…';
            try {
                const moduleUrl = new URL(body.dataset.tonerHistoryUrl, document.baseURI);
                const { mountTonerHistory } = await import(moduleUrl.href);
                if (!section.isConnected || !deviceDialog.open || !section.open) return;
                disposeHistory = mountTonerHistory(section, deviceParams, fetchTonerJson);
                section.removeEventListener('toggle', openHistory);
            } catch {
                content.textContent = 'Toner history is temporarily unavailable.';
            } finally {
                connecting = false;
            }
        }
        section.addEventListener('toggle', openHistory);
    }

    function tonerPartsFor(partsByColor, color) {
        if (!partsByColor || typeof partsByColor !== 'object') return [];

        const colorKey = color.toLowerCase();
        const options = partsByColor[colorKey]
            ?? partsByColor[color]
            ?? partsByColor[color.toUpperCase()]
            ?? [];

        return Array.isArray(options) ? options : [];
    }

    function renderTonerParts(options) {
        const validOptions = options.filter(option => option && option.partNumber);
        if (!validOptions.length) {
            return '<div class="ta-toner-parts ta-toner-parts--empty">Part number not found</div>';
        }

        return `
            <div class="ta-toner-parts" aria-label="Compatible OEM toner part numbers">
                ${validOptions.map(option => {
                    const details = [option.yield, option.region].filter(Boolean).join(' / ');
                    return `
                        <div class="ta-toner-part">
                            <div class="ta-toner-part-number">${escapeHtml(option.partNumber)}</div>
                            ${details ? `<div class="ta-toner-part-meta">${escapeHtml(details)}</div>` : ''}
                        </div>
                    `;
                }).join('')}
            </div>
        `;
    }

    function toneBar(label, pct, tonerColor, partOptions = []) {
        if (pct === null || pct === undefined) return '';
        const level = Number(pct);
        if (!Number.isFinite(level)) return '';
        const displayLevel = Math.max(0, Math.min(100, level));
        const severityClass = levelClass(displayLevel);
        const colorClass = ['black', 'cyan', 'magenta', 'yellow', 'white'].includes(tonerColor)
            ? `toner-${tonerColor}` : 'toner-other';
        return `
            <div class="ta-toner-item">
                <div class="ta-toner-label">${escapeHtml(label)}</div>
                <div class="ta-level">
                    <div class="ta-level-bar" role="meter" aria-label="${escapeHtml(`${label} ${displayLevel}%`)}"
                         aria-valuemin="0" aria-valuemax="100" aria-valuenow="${displayLevel}">
                        <div class="ta-level-fill ${colorClass}" style="width:${displayLevel}%"></div>
                    </div>
                    <span class="ta-level-pct ${severityClass}">${displayLevel}%</span>
                </div>
                ${renderTonerParts(partOptions)}
            </div>
        `;
    }

    function renderMaintenanceAlerts(alerts) {
        const open = (alerts || []).filter(m => !m.Closed);
        if (!open.length) return '';
        return `
            <div class="ta-maint-section">
                <div class="ta-detail-label" style="margin-bottom:0.5rem;">Active Maintenance Alerts</div>
                ${open.map(m => `
                    <div class="ta-maint-row">
                        <span class="ta-badge critical">${escapeHtml(m.Code || '-')}</span>
                        <span>${escapeHtml(m.Description || '')}</span>
                        <span class="ta-maint-date">${escapeHtml((m.Opened || '').replace('T', ' ').slice(0, 16))}</span>
                    </div>
                `).join('')}
            </div>
        `;
    }

    function formatAlertHistoryDate(value) {
        const timestamp = dateTimestamp(value);
        return Number.isFinite(timestamp) ? readingFormat.format(timestamp) : 'Date unavailable';
    }

    function renderAlertHistory(alerts) {
        if (!alerts.length) return '<div class="ta-empty">No closed non-toner alerts found.</div>';
        return alerts.map(alert => {
            const opened = dateTimestamp(alert.Opened);
            const closed = dateTimestamp(alert.Closed);
            const days = Number.isFinite(opened) && Number.isFinite(closed)
                ? Math.max(0, Math.floor((closed - opened) / dayInMilliseconds))
                : null;
            return `<div class="ta-alert-history-row">
                <div><span class="ta-badge ok">${escapeHtml(alert.Code || '-')}</span> ${escapeHtml(alert.Description || 'Device alert')}</div>
                <div class="ta-toner-part-meta">${escapeHtml(formatAlertHistoryDate(alert.Opened))} → ${escapeHtml(formatAlertHistoryDate(alert.Closed))}${days === null ? '' : ` · ${days} d`}</div>
            </div>`;
        }).join('');
    }

    function connectAlertHistory(section, deviceParams) {
        let loading = false;
        let loaded = false;
        section.addEventListener('toggle', async () => {
            if (!section.open || loading || loaded) return;
            loading = true;
            const body = section.querySelector('.ta-history-body');
            body.innerHTML = '<div class="ta-loading">Loading alert history...</div>';
            try {
                const params = new URLSearchParams({ ...deviceParams, historyOnly: '1' });
                const data = await fetchTonerJson('api/get-device-detail.php?' + params.toString(), { timeoutMs: 22000 });
                body.innerHTML = renderAlertHistory(data.alerts || []);
                section.querySelector('summary').textContent = `Alert History (${data.total || 0})`;
                loaded = true;
            } catch (error) {
                if (!state.sessionExpired) body.innerHTML = `<div class="ta-empty">Alert history could not load: ${escapeHtml(error.message)}</div>`;
            } finally {
                loading = false;
            }
        });
    }

    async function openDeviceDrilldown(alert, row = null) {
        detailRow = row || undefined;
        const device = deviceLabel(alert.ProductBrand, alert.ProductModel, 'Device');
        modalBody.innerHTML = `
            <h2 id="ta-modal-title"><i class="fas fa-print" aria-hidden="true"></i> ${escapeHtml(device)}</h2>
            <div class="ta-modal-sub">${escapeHtml(alert.SerialNumber || '')} &middot; ${escapeHtml(alert.CustomerDescription || alert.CustomerCode || '')}</div>
            <div id="ta-modal-detail"><div class="ta-loading">Loading live device data...</div></div>
        `;
        if (!deviceDialog.open) deviceDialog.showModal();
        const detail = document.getElementById('ta-modal-detail');

        if (!alert.DeviceId) {
            detail.innerHTML = '<div class="ta-empty">No device ID on this alert to drill into.</div>';
            return;
        }

        try {
            const params = new URLSearchParams({ deviceId: alert.DeviceId, dealerCode: state.dealerCode });
            if (alert.ProductBrand) params.set('brand', alert.ProductBrand);
            if (alert.ProductModel) params.set('model', alert.ProductModel);
            const data = await fetchTonerJson('api/get-device-detail.php?' + params.toString());
            const d = data.device;
            if (!d) {
                throw new Error('Device not found');
            }

            const online = !!d.IsOnline;
            const partsByColor = data.tonerPartNumbers?.colors || data.tonerPartNumbers || {};
            const openedByColor = data.tonerAlertOpenedDates || {};
            const openingDates = Object.values(openedByColor);
            const ageCell = row?.querySelector('.ta-alert-age');
            let ageMarkup = ageCell?.innerHTML || renderAge([]);
            if (openingDates.some(date => {
                const time = dateTimestamp(date);
                return Number.isFinite(time) && time <= Date.now();
            })) {
                ageMarkup = renderAge(openingDates);
                if (ageCell) {
                    ageCell.dataset.verified = '1';
                    ageCell.innerHTML = ageMarkup;
                }
            }
            detail.innerHTML = `
                <div class="ta-detail-grid">
                    <div class="ta-detail-item">
                        <div class="ta-detail-label">Status</div>
                        <div class="ta-detail-value"><span class="ta-online-dot ${online ? 'online' : 'offline'}"></span>${online ? 'Online' : 'Offline'}</div>
                    </div>
                    <div class="ta-detail-item"><div class="ta-detail-label">Office</div><div class="ta-detail-value">${escapeHtml(d.OfficeDescription || '-')}</div></div>
                    <div class="ta-detail-item"><div class="ta-detail-label">Department</div><div class="ta-detail-value">${escapeHtml(d.Department || '-')}</div></div>
                    <div class="ta-detail-item"><div class="ta-detail-label">Contact</div><div class="ta-detail-value">${escapeHtml(d.Contact || '-')}</div></div>
                    <div class="ta-detail-item"><div class="ta-detail-label">Firmware</div><div class="ta-detail-value">${escapeHtml(d.Firmware || '-')}</div></div>
                    <div class="ta-detail-item"><div class="ta-detail-label">Last Update</div><div class="ta-detail-value">${escapeHtml(readingStatus(d.LastUpdate))}</div></div>
                    <div class="ta-detail-item"><div class="ta-detail-label">Days Open</div><div class="ta-detail-value ta-modal-age">${ageMarkup}</div></div>
                    <div class="ta-detail-item"><div class="ta-detail-label">Installed</div><div class="ta-detail-value">${escapeHtml((d.Install || '').slice(0, 10) || '-')}</div></div>
                    <div class="ta-detail-item"><div class="ta-detail-label">Note</div><div class="ta-detail-value">${escapeHtml(d.Note || '-')}</div></div>
                </div>
                <div class="ta-toner-grid">
                    ${toneBar('Black Toner', d.BlackToner, 'black', tonerPartsFor(partsByColor, 'Black'))}
                    ${toneBar('Cyan Toner', d.CyanToner, 'cyan', tonerPartsFor(partsByColor, 'Cyan'))}
                    ${toneBar('Magenta Toner', d.MagentaToner, 'magenta', tonerPartsFor(partsByColor, 'Magenta'))}
                    ${toneBar('Yellow Toner', d.YellowToner, 'yellow', tonerPartsFor(partsByColor, 'Yellow'))}
                    ${toneBar('White Toner', d.WhiteToner, 'white', tonerPartsFor(partsByColor, 'White'))}
                </div>
                <details class="ta-history ta-toner-history">
                    <summary>Toner History</summary>
                    <div class="ta-history-body"></div>
                </details>
                ${renderMaintenanceAlerts(d.MaintenanceAlerts)}
                <details class="ta-history ta-alert-history">
                    <summary>Alert History</summary>
                    <div class="ta-history-body"><div class="ta-history-status">Open to load closed non-toner alerts.</div></div>
                </details>
            `;
            const historyParams = {
                deviceId: params.get('deviceId'),
                dealerCode: params.get('dealerCode'),
            };
            connectTonerHistory(detail.querySelector('.ta-toner-history'), historyParams);
            connectAlertHistory(detail.querySelector('.ta-alert-history'), historyParams);
        } catch (error) {
            if (state.sessionExpired) return;
            detail.innerHTML = `<div class="ta-empty">Failed to load device: ${escapeHtml(error.message)}</div>`;
        }
    }

    function searchDeviceAlert(device) {
        const product = device.Product || {};
        return {
            DeviceId: device.Id || device.IdInstalledProduct || device.DeviceId || '',
            SerialNumber: device.SerialNumber || device.DeviceSerialNumber || '',
            ProductBrand: device.ProductBrand || device.Brand || product.Brand || '',
            ProductModel: device.ProductModel || device.Model || product.Model || '',
            CustomerCode: device.CustomerCode || '',
            CustomerDescription: device.CustomerDescription || '',
        };
    }

    function openDeviceSearch() {
        let matches = [];
        let request = 0;
        modalBody.innerHTML = `
            <h2 id="ta-modal-title"><i class="fas fa-search" aria-hidden="true"></i> Find a device</h2>
            <div class="ta-modal-sub">Search the selected dealership by serial number.</div>
            <form class="ta-search-form">
                <input type="search" minlength="2" maxlength="150" placeholder="Serial number" aria-label="Device serial number" required>
                <button type="submit">Search</button>
            </form>
            <div class="ta-search-results" aria-live="polite">Enter at least two characters.</div>`;
        if (!deviceDialog.open) deviceDialog.showModal();
        const form = modalBody.querySelector('.ta-search-form');
        const input = form.querySelector('input');
        const results = modalBody.querySelector('.ta-search-results');
        let timer;

        async function search() {
            const query = input.value.trim();
            if (query.length < 2) {
                results.textContent = 'Enter at least two characters.';
                return;
            }
            const current = ++request;
            results.innerHTML = '<div class="ta-loading">Searching devices...</div>';
            const params = new URLSearchParams({ query, dealerCode: state.dealerCode });
            if (state.dealerId) params.set('dealerId', state.dealerId);
            try {
                const data = await fetchTonerJson('api/search-devices.php?' + params.toString());
                if (current !== request || !deviceDialog.open) return;
                matches = data.devices || [];
                results.innerHTML = matches.length ? matches.map((device, index) => {
                    const alert = searchDeviceAlert(device);
                    const model = deviceLabel(alert.ProductBrand, alert.ProductModel, 'Unknown model');
                    const equipment = device.AssetNumber || device.EquipmentId || device.ExternalIdentifier || 'No equipment ID';
                    const customer = alert.CustomerDescription || alert.CustomerCode || 'Unknown customer';
                    const location = device.Department || device.OfficeDescription || device.Note || '';
                    return `<button type="button" class="ta-search-result" data-index="${index}">
                        <strong>${escapeHtml(alert.SerialNumber || 'Serial unavailable')}</strong>
                        <span>${escapeHtml(`${equipment} · ${model}`)}</span>
                        <span>${escapeHtml(customer + (location ? ` · ${location}` : ''))}</span>
                    </button>`;
                }).join('') : '<div class="ta-empty">No matching devices found.</div>';
            } catch (error) {
                if (current === request && !state.sessionExpired) {
                    results.innerHTML = `<div class="ta-empty">Search failed: ${escapeHtml(error.message)}</div>`;
                }
            }
        }

        form.addEventListener('submit', event => { event.preventDefault(); clearTimeout(timer); search(); });
        input.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(search, 300); });
        results.addEventListener('click', event => {
            const result = event.target.closest('[data-index]');
            if (result) openDeviceDrilldown(searchDeviceAlert(matches[Number(result.dataset.index)]));
        });
        input.focus();
    }

    document.getElementById('ta-modal-close').addEventListener('click', () => deviceDialog.close());
    deviceDialog.addEventListener('close', () => {
        detailRow = undefined;
        disposeHistory?.();
        disposeHistory = undefined;
    });
    deviceDialog.addEventListener('click', (event) => {
        if (event.target !== deviceDialog) return;
        const bounds = deviceDialog.getBoundingClientRect();
        if (event.clientX < bounds.left || event.clientX > bounds.right
            || event.clientY < bounds.top || event.clientY > bounds.bottom) {
            deviceDialog.close();
        }
    });

    rowsEl.addEventListener('click', (e) => {
        const freshness = e.target.closest('.ta-reading-freshness');
        if (freshness) {
            e.stopPropagation();
            freshness.focus();
            return;
        }
        const tr = e.target.closest('tr[data-row-index]');
        if (!tr) return;
        const alert = state.currentAlerts[Number(tr.dataset.rowIndex)];
        if (alert) openDeviceDrilldown(alert, tr);
    });

    async function loadAlerts() {
        if (state.sessionExpired) return;
        const request = ++state.alertRequest;
        clearResults();
        if (!state.dealerCode) {
            renderRows([]);
            return;
        }
        rowsEl.innerHTML = '<tr><td colspan="6" class="ta-loading">Loading toner alerts...</td></tr>';

        const params = new URLSearchParams({
            dealerCode: state.dealerCode,
            supplyType: 'Toner',
            currentOnly: '1',
            groupByDevice: '1',
            sortColumn: 'InitialDate',
            sortOrder: 'Asc',
            deviceSort: state.sortBy,
            deviceSortOrder: state.sortDirection,
            pageNumber: state.page,
            pageRows: state.pageRows,
        });
        if (state.customerCode) params.set('customerCode', state.customerCode);

        try {
            const data = await fetchTonerJson('api/get-supply-alerts.php?' + params.toString());
            if (request !== state.alertRequest) return;
            const alerts = data.alerts || [];
            state.total = data.total ?? alerts.length;
            const pages = Math.max(1, Math.ceil(state.total / state.pageRows));
            if (state.page > pages) {
                state.page = pages;
                return loadAlerts();
            }
            renderRows(alerts);

            const alertCount = data.alertTotal ?? state.total;
            summaryEl.textContent = `${state.total} device${state.total === 1 ? '' : 's'} · `
                + `${alertCount} toner alert${alertCount === 1 ? '' : 's'}`;
            pageLabelEl.textContent = `Page ${state.page} of ${pages}`;
            prevBtn.disabled = state.page <= 1;
            nextBtn.disabled = state.page >= pages;
        } catch (error) {
            if (request !== state.alertRequest) return;
            rowsEl.innerHTML = `<tr><td colspan="6" class="ta-empty">Failed to load toner alerts: ${escapeHtml(error.message)}</td></tr>`;
        }
    }

    function saveTonerPreference(preferences) {
        return fetchTonerJson('api/save-preferences.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(preferences),
        });
    }

    dealerSelect.addEventListener('change', async () => {
        dealerSelect.disabled = true;
        try {
            await saveTonerPreference({ dealerCode: dealerSelect.value });
            window.refreshDealerPages?.();
            window.location.reload();
        } catch (error) {
            dealerSelect.value = state.dealerCode;
            dealerSelect.disabled = false;
            if (!state.sessionExpired) showToast(error.message, 'error');
        }
    });

    customerSelect.addEventListener('change', async () => {
        state.customerCode = customerSelect.value;
        state.page = 1;
        await saveTonerPreference({
            customerCode: state.customerCode,
            customerName: state.customerCode ? customerSelect.selectedOptions[0]?.textContent || '' : '',
        }).catch(error => showToast(error.message, 'error'));
        await loadAlerts();
    });

    refreshBtn.addEventListener('click', loadAlerts);
    searchBtn.addEventListener('click', openDeviceSearch);
    sortSelect.addEventListener('change', () => {
        [state.sortBy, state.sortDirection] = sortSelect.value.split(':');
        state.page = 1;
        loadAlerts();
    });
    prevBtn.addEventListener('click', () => { if (state.page > 1) { state.page--; loadAlerts(); } });
    nextBtn.addEventListener('click', () => { state.page++; loadAlerts(); });

    (async function init() {
        await loadDealers();
        if (state.sessionExpired) return;
        await loadCustomers();
        await loadAlerts();
    })();
})();

/*
CHANGELOG
2026-11-25 Codex
- Displayed all compatible OEM toner part numbers with yield and region in the device drill-down.
- Sent alert brand and model to the device-detail endpoint for exact catalog matching.
- Limited the list to current toner alerts so completed lifecycle records no longer inflate pagination.
- Sorted current toner alerts oldest-first to align with the Days Open column.
- Calculated Days Open from the latest matching low/empty panel-history event instead of the supply lifecycle InitialDate.
2026-11-27 Codex
- Show toner color, percentage, and timestamp on each row and flag stale readings.
- Show location and equipment ID from the available data and label the source of alert age.
- Render one row per device with all affected cartridges and separate device and alert counts.
- Add labels for the mobile device cards and support keyboard and touch access to device details.
2026-11-28 Codex
- Clear stale results and show a sign-in action when the session ends.
- Show full elapsed days only after a matching active opening date is verified in the device details.
- Load the toner history chart when its drill-down section is expanded.
- Remember the Toner Alerts theme across visits and mobile or desktop layout changes.
- Estimate Days Open for visible rows from observed toner history and retain verified openings when available.
2026-11-29 Codex
- Replace 90-day toner-level age estimates with live active-maintenance opening dates.
- Display the oldest verified opening when a device has multiple active toner alerts.
- Fall back to the oldest current supply record opening when maintenance events omit a usable date.
2026-11-30 Codex
- Add toner-colored cartridge level bars and concise relative reading freshness labels.
- Keep drilldown bars tied to toner color while using percentage text for severity.
- Add whole-result sort selection and dealer-scoped serial search using the existing device dialog.
- Allow live device drilldown without an originating toner-alert card.
- Send the selected dealer ID required for device searches under saved dealer profiles.
- Search the whole selected dealership by the API's dedicated serial-number filter.
- Add an on-demand closed alert history beneath current alerts without duplicating toner-level events.
- Refresh the asset version after the live static files were synchronized.
2026-12-02 Codex
- Removed the Toner-only localStorage theme controller in favor of the shared account-backed page shell.
- Reloaded the selected dealer and its customer list after a successful dealer switch.
*/
