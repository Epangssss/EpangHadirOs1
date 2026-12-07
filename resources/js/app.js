(() => {
    const dataScript = document.getElementById('initial-attendance-payload');
    if (!dataScript) {
        return;
    }

    let state = JSON.parse(dataScript.textContent || '{}');
    let selectedSiteFilter = 'all';
    let isSubmitting = false;

    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const checkInUrl = document.getElementById('attendance-form')?.dataset.checkinUrl || '/attendance/check-in';
    const checkOutUrl = document.getElementById('attendance-form')?.dataset.checkoutUrl || '/attendance/check-out';
    const stateUrl = document.getElementById('history-filter-form')?.dataset.stateUrl || '/api/attendance-state';

    // DOM Elements
    const siteHeaderEl = document.getElementById('site-header');
    const mobileNavToggleEl = document.getElementById('mobile-nav-toggle');
    const primaryNavEl = document.getElementById('primary-navigation');
    const liveClockEl = document.getElementById('live-clock-wib');
    const sitePills = document.querySelectorAll('.js-site-pill');
    const employeeSelect = document.getElementById('employee_id');
    const btnCheckIn = document.getElementById('btn-check-in');
    const btnCheckOut = document.getElementById('btn-check-out');
    const feedbackEl = document.getElementById('attendance-feedback');
    const feedbackTextEl = document.getElementById('attendance-feedback-text');
    const feedbackIconEl = document.getElementById('attendance-feedback-icon');

    const previewNameEl = document.getElementById('preview-name');
    const previewMetaEl = document.getElementById('preview-meta');
    const previewBadgeEl = document.getElementById('preview-status-badge');
    const previewInEl = document.getElementById('preview-check-in');
    const previewOutEl = document.getElementById('preview-check-out');
    const previewInNoteEl = document.getElementById('preview-check-in-note');
    const previewOutNoteEl = document.getElementById('preview-check-out-note');

    const statTotalEl = document.getElementById('stat-total-employees');
    const statInEl = document.getElementById('stat-checked-in');
    const statOutEl = document.getElementById('stat-checked-out');
    const statPendingEl = document.getElementById('stat-not-checked-in');
    const siteListEl = document.getElementById('site-breakdown-list');

    const filterForm = document.getElementById('history-filter-form');
    const filterDateInput = document.getElementById('filter-date');
    const filterSiteSelect = document.getElementById('filter-site');
    const btnFilterToday = document.getElementById('btn-filter-today');
    const btnFilterReset = document.getElementById('btn-filter-reset');
    const btnEmptyReset = document.getElementById('btn-empty-reset');
    const btnRetryHistory = document.getElementById('btn-retry-history');

    const historyLoadingEl = document.getElementById('history-loading');
    const historyErrorEl = document.getElementById('history-error');
    const historyErrorMsgEl = document.getElementById('history-error-message');
    const historyEmptyEl = document.getElementById('history-empty');
    const historyEmptyDescEl = document.getElementById('history-empty-desc');
    const historyTableWrapEl = document.getElementById('history-table-wrap');
    const historyTableBodyEl = document.getElementById('history-table-body');
    const historyCardsEl = document.getElementById('history-cards');
    const historyCountNoteEl = document.getElementById('history-count-note');
    const employeeGridEl = document.getElementById('employee-directory-grid');
    const engineStatusNoteEl = document.getElementById('engine-status-note');

    function escapeHtml(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function updateClock() {
        if (!liveClockEl) return;
        const now = new Date();
        const formatted = new Intl.DateTimeFormat('id-ID', {
            timeZone: 'Asia/Jakarta',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hour12: false,
        }).format(now).replace(/\./g, ':');
        liveClockEl.textContent = `${formatted} WIB`;
    }

    function showFeedback(type, message) {
        if (!feedbackEl || !feedbackTextEl || !feedbackIconEl) return;
        feedbackEl.classList.remove('is-success', 'is-error');
        feedbackEl.classList.add(type === 'success' ? 'is-success' : 'is-error');
        feedbackTextEl.textContent = message;

        if (type === 'success') {
            feedbackIconEl.innerHTML = '<svg width="20" height="20" viewBox="0 0 20 20" fill="none" aria-hidden="true"><circle cx="10" cy="10" r="8.5" stroke="currentColor" stroke-width="1.75"/><path d="M6.5 10.2L8.9 12.6L13.7 7.6" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/></svg>';
        } else {
            feedbackIconEl.innerHTML = '<svg width="20" height="20" viewBox="0 0 20 20" fill="none" aria-hidden="true"><circle cx="10" cy="10" r="8.5" stroke="currentColor" stroke-width="1.75"/><path d="M10 6.2V10.6" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/><circle cx="10" cy="13.5" r="1" fill="currentColor"/></svg>';
        }

        feedbackEl.hidden = false;
    }

    function populateEmployeeSelect(preferredEmployeeId = null) {
        if (!employeeSelect) return;

        const currentSelection = preferredEmployeeId !== null
            ? String(preferredEmployeeId)
            : String(employeeSelect.value || '');

        const filteredEmployees = (state.employees || []).filter((emp) => {
            if (selectedSiteFilter === 'all') return true;
            return String(emp.site_id) === String(selectedSiteFilter);
        });

        employeeSelect.innerHTML = '';

        const placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = filteredEmployees.length > 0
            ? `-- Pilih karyawan (${filteredEmployees.length} tersedia) --`
            : '-- Tidak ada karyawan di site ini --';
        employeeSelect.appendChild(placeholder);

        let selectionStillExists = false;
        filteredEmployees.forEach((emp) => {
            const option = document.createElement('option');
            option.value = String(emp.id);
            option.textContent = `${emp.employee_code} - ${emp.full_name} (${emp.site_name})`;
            if (String(emp.id) === currentSelection) {
                option.selected = true;
                selectionStillExists = true;
            }
            employeeSelect.appendChild(option);
        });

        if (!selectionStillExists) {
            employeeSelect.value = '';
        }

        renderSelectedEmployeePreview();
        updateActionButtons();
    }

    function renderSelectedEmployeePreview() {
        if (!employeeSelect || !previewNameEl || !previewMetaEl || !previewBadgeEl || !previewInEl || !previewOutEl) {
            return;
        }

        const empId = employeeSelect.value;
        const emp = (state.employees || []).find((item) => String(item.id) === String(empId));

        if (!emp) {
            previewNameEl.textContent = 'Belum ada karyawan dipilih';
            previewMetaEl.textContent = 'Pilih nama karyawan dari form di sebelah kiri.';
            previewBadgeEl.className = 'status-badge status-belum_absen';
            previewBadgeEl.textContent = 'Menunggu Pilihan';
            previewInEl.textContent = '-';
            previewOutEl.textContent = '-';
            if (previewInNoteEl) previewInNoteEl.innerHTML = '';
            if (previewOutNoteEl) previewOutNoteEl.innerHTML = '';
            return;
        }

        previewNameEl.textContent = `${emp.full_name} (${emp.employee_code})`;
        previewMetaEl.textContent = `${emp.site_name} | Shift ${emp.shift_label || '08:00 - 17:00 WIB'}`;
        previewBadgeEl.className = `status-badge status-${emp.today_status}`;
        previewBadgeEl.textContent = emp.today_status_label;
        previewInEl.textContent = emp.check_in_time ? `${emp.check_in_time} WIB` : 'Belum tercatat';
        previewOutEl.textContent = emp.check_out_time ? `${emp.check_out_time} WIB` : 'Belum tercatat';

        if (previewInNoteEl) {
            previewInNoteEl.innerHTML = emp.check_in_time
                ? `<span class="schedule-tag schedule-${escapeHtml(emp.check_in_status_key)}">${escapeHtml(emp.check_in_status_label)}</span>`
                : '';
        }
        if (previewOutNoteEl) {
            previewOutNoteEl.innerHTML = emp.check_out_time
                ? `<span class="schedule-tag schedule-${escapeHtml(emp.check_out_status_key)}">${escapeHtml(emp.check_out_status_label)}</span>`
                : '';
        }
    }

    function updateActionButtons() {
        const hasEmployee = Boolean(employeeSelect && employeeSelect.value);
        const disableActions = !hasEmployee || isSubmitting;

        if (btnCheckIn) btnCheckIn.disabled = disableActions;
        if (btnCheckOut) btnCheckOut.disabled = disableActions;
    }

    function renderSummary() {
        const summary = state.summary || {};
        if (statTotalEl) statTotalEl.textContent = String(summary.total_employees ?? 0);
        if (statInEl) statInEl.textContent = String(summary.checked_in_today ?? 0);
        if (statOutEl) statOutEl.textContent = String(summary.checked_out_today ?? 0);
        if (statPendingEl) statPendingEl.textContent = String(summary.not_checked_in_today ?? 0);

        if (siteListEl) {
            siteListEl.innerHTML = (state.sites || []).map((site) => `
                <li class="site-item">
                    <div>
                        <p class="site-item-name">${escapeHtml(site.name)}</p>
                        <p class="site-item-address">${escapeHtml(site.address)}</p>
                        <p class="site-item-shift mono-num">Shift: ${escapeHtml(site.shift_label || '08:00 - 17:00 WIB')}</p>
                    </div>
                    <span class="site-item-count mono-num">${site.checked_in_today}/${site.employees_count} Hadir</span>
                </li>
            `).join('');
        }
    }

    function renderEmployeeDirectory() {
        if (!employeeGridEl) return;

        employeeGridEl.innerHTML = (state.employees || []).map((emp) => `
            <article class="employee-card">
                <div>
                    <div class="employee-card-head">
                        <span class="employee-code mono-num">${escapeHtml(emp.employee_code)}</span>
                        <span class="status-badge status-${escapeHtml(emp.today_status)}">${escapeHtml(emp.today_status_label)}</span>
                    </div>
                    <h3 class="employee-name">${escapeHtml(emp.full_name)}</h3>
                    <p class="employee-site">${escapeHtml(emp.site_name)}</p>
                    <p class="employee-site mono-num" style="font-size: 0.8rem;">Shift: ${escapeHtml(emp.shift_label || '08:00 - 17:00 WIB')}</p>
                </div>
                <div class="employee-card-foot">
                    <span class="employee-time-note mono-num">
                        Masuk: ${emp.check_in_time ? `${escapeHtml(emp.check_in_time)} WIB (${escapeHtml(emp.check_in_status_label)})` : '-'}
                    </span>
                    <button
                        type="button"
                        class="btn btn-soft-indigo js-select-employee"
                        data-employee-id="${escapeHtml(emp.id)}"
                        data-site-id="${escapeHtml(emp.site_id)}"
                    >
                        Pilih untuk Absen
                    </button>
                </div>
            </article>
        `).join('');
    }

    function setHistoryViewState(mode, errorMessage = '') {
        if (historyLoadingEl) historyLoadingEl.hidden = mode !== 'loading';
        if (historyErrorEl) historyErrorEl.hidden = mode !== 'error';
        if (historyEmptyEl) historyEmptyEl.hidden = mode !== 'empty';

        if (mode === 'error' && historyErrorMsgEl) {
            historyErrorMsgEl.textContent = errorMessage || 'Gagal memuat riwayat absensi dari server.';
        }

        const showData = mode === 'data';
        if (historyTableWrapEl) {
            historyTableWrapEl.style.display = showData ? '' : 'none';
        }
        if (historyCardsEl) {
            historyCardsEl.hidden = !showData;
        }
    }

    function renderHistory() {
        const records = state.attendances || [];

        if (historyCountNoteEl) {
            historyCountNoteEl.textContent = `Menampilkan ${records.length} catatan absensi.`;
        }

        if (records.length === 0) {
            const activeDate = filterDateInput?.value || '';
            const activeSite = filterSiteSelect?.value || '';
            if (historyEmptyDescEl) {
                if (activeDate || activeSite) {
                    historyEmptyDescEl.textContent = 'Tidak ada catatan absensi yang cocok dengan kombinasi filter tanggal dan site saat ini.';
                } else {
                    historyEmptyDescEl.textContent = 'Belum ada catatan absensi yang tersimpan di sistem.';
                }
            }
            setHistoryViewState('empty');
            return;
        }

        if (historyTableBodyEl) {
            historyTableBodyEl.innerHTML = records.map((row) => `
                <tr>
                    <td>
                        <div style="font-weight: 700; color: var(--color-navy);">${escapeHtml(row.employee_name)}</div>
                        <div class="mono-num" style="font-size: 0.8rem; color: var(--color-text-secondary);">${escapeHtml(row.employee_code)}</div>
                    </td>
                    <td>
                        <div>${escapeHtml(row.site_name)}</div>
                        <div class="mono-num" style="font-size: 0.78rem; color: var(--color-text-secondary);">Shift ${escapeHtml(row.shift_label || '08:00 - 17:00 WIB')}</div>
                    </td>
                    <td class="mono-num">${escapeHtml(row.attendance_date_formatted)}</td>
                    <td>
                        <div class="mono-num">${row.check_in_time ? `${escapeHtml(row.check_in_time)} WIB` : '-'}</div>
                        <span class="schedule-tag schedule-${escapeHtml(row.check_in_status_key)}">${escapeHtml(row.check_in_status_label)}</span>
                    </td>
                    <td>
                        <div class="mono-num">${row.check_out_time ? `${escapeHtml(row.check_out_time)} WIB` : 'Belum tercatat'}</div>
                        <span class="schedule-tag schedule-${escapeHtml(row.check_out_status_key)}">${escapeHtml(row.check_out_status_label)}</span>
                    </td>
                    <td>
                        <span class="status-badge status-${escapeHtml(row.status_key)}">${escapeHtml(row.status_label)}</span>
                    </td>
                </tr>
            `).join('');
        }

        if (historyCardsEl) {
            historyCardsEl.innerHTML = records.map((row) => `
                <article class="history-card">
                    <div class="history-card-top">
                        <div class="history-card-person">
                            <div class="history-card-title-row">
                                <span class="history-card-code mono-num">${escapeHtml(row.employee_code)}</span>
                                <h3 class="history-card-name">${escapeHtml(row.employee_name)}</h3>
                            </div>
                            <p class="history-card-sub">${escapeHtml(row.site_name)}</p>
                        </div>
                        <span class="status-badge status-${escapeHtml(row.status_key)}">${escapeHtml(row.status_label)}</span>
                    </div>

                    <div class="history-card-datebar">
                        <span class="history-date-main mono-num">${escapeHtml(row.attendance_date_formatted)}</span>
                        <span class="history-date-shift mono-num">Shift ${escapeHtml(row.shift_label || '08:00 - 17:00 WIB')}</span>
                    </div>

                    <div class="history-card-times">
                        <div class="history-time-box">
                            <span class="time-label">Jam Masuk</span>
                            <span class="time-value mono-num">${row.check_in_time ? `${escapeHtml(row.check_in_time)} WIB` : '-'}</span>
                            <span class="schedule-tag schedule-${escapeHtml(row.check_in_status_key)}">${escapeHtml(row.check_in_status_label)}</span>
                        </div>
                        <div class="history-time-box">
                            <span class="time-label">Jam Pulang</span>
                            <span class="time-value mono-num">${row.check_out_time ? `${escapeHtml(row.check_out_time)} WIB` : 'Belum tercatat'}</span>
                            <span class="schedule-tag schedule-${escapeHtml(row.check_out_status_key)}">${escapeHtml(row.check_out_status_label)}</span>
                        </div>
                    </div>
                </article>
            `).join('');
        }

        setHistoryViewState('data');
    }

    function applyState(newPayload, preferredEmployeeId = null) {
        state = newPayload;
        if (engineStatusNoteEl) {
            const label = state.engine === 'go' ? 'Laravel + Go REST API' : 'Laravel Standalone';
            engineStatusNoteEl.textContent = `Engine aktif: ${label}`;
        }
        populateEmployeeSelect(preferredEmployeeId);
        renderSummary();
        renderHistory();
        renderEmployeeDirectory();
    }

    async function submitAttendance(endpoint, buttonEl, activeLabel, idleLabel) {
        if (!employeeSelect || !employeeSelect.value || isSubmitting) return;

        isSubmitting = true;
        updateActionButtons();
        if (buttonEl) buttonEl.textContent = activeLabel;

        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify({
                    employee_id: Number(employeeSelect.value),
                    filter_date: filterDateInput?.value || null,
                    filter_site_id: filterSiteSelect?.value ? Number(filterSiteSelect.value) : null,
                }),
            });

            const data = await response.json();

            if (!response.ok) {
                const validationMsg = data?.errors?.employee_id?.[0] || data?.message || 'Permintaan absensi gagal diproses.';
                showFeedback('error', validationMsg);
                return;
            }

            if (data.payload) {
                applyState(data.payload, employeeSelect.value);
            }
            showFeedback('success', data.message);
        } catch (error) {
            showFeedback('error', 'Terjadi gangguan jaringan saat mengirim data absensi. Silakan coba lagi.');
        } finally {
            isSubmitting = false;
            if (buttonEl) buttonEl.textContent = idleLabel;
            updateActionButtons();
        }
    }

    async function fetchHistoryState() {
        const params = new URLSearchParams();
        if (filterDateInput?.value) params.set('date', filterDateInput.value);
        if (filterSiteSelect?.value) params.set('site_id', filterSiteSelect.value);

        setHistoryViewState('loading');

        try {
            const url = params.toString() ? `${stateUrl}?${params.toString()}` : stateUrl;
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
            });

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            const payload = await response.json();
            applyState(payload, employeeSelect?.value || null);
        } catch (error) {
            setHistoryViewState('error', 'Gagal memuat riwayat absensi dari server. Periksa koneksi lalu klik Muat Ulang Data.');
        }
    }

    // Event bindings
    sitePills.forEach((pill) => {
        pill.addEventListener('click', () => {
            selectedSiteFilter = pill.dataset.site || 'all';
            sitePills.forEach((item) => {
                const active = item === pill;
                item.classList.toggle('is-active', active);
                item.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
            populateEmployeeSelect();
        });
    });

    if (employeeSelect) {
        employeeSelect.addEventListener('change', () => {
            renderSelectedEmployeePreview();
            updateActionButtons();
        });
    }

    if (btnCheckIn) {
        btnCheckIn.addEventListener('click', (event) => {
            event.preventDefault();
            submitAttendance(checkInUrl, btnCheckIn, 'Menyimpan...', 'Absen Masuk');
        });
    }

    if (btnCheckOut) {
        btnCheckOut.addEventListener('click', (event) => {
            event.preventDefault();
            submitAttendance(checkOutUrl, btnCheckOut, 'Menyimpan...', 'Absen Pulang');
        });
    }

    if (filterForm) {
        filterForm.addEventListener('submit', (event) => {
            event.preventDefault();
            fetchHistoryState();
        });
    }

    if (btnFilterToday) {
        btnFilterToday.addEventListener('click', () => {
            if (filterDateInput && state.today) {
                filterDateInput.value = state.today;
            }
            fetchHistoryState();
        });
    }

    function resetHistoryFilters() {
        if (filterDateInput) filterDateInput.value = '';
        if (filterSiteSelect) filterSiteSelect.value = '';
        fetchHistoryState();
    }

    if (btnFilterReset) btnFilterReset.addEventListener('click', resetHistoryFilters);
    if (btnEmptyReset) btnEmptyReset.addEventListener('click', resetHistoryFilters);
    if (btnRetryHistory) btnRetryHistory.addEventListener('click', fetchHistoryState);

    if (employeeGridEl) {
        employeeGridEl.addEventListener('click', (event) => {
            const target = event.target.closest('.js-select-employee');
            if (!target) return;

            const empId = target.dataset.employeeId;
            selectedSiteFilter = 'all';
            sitePills.forEach((pill) => {
                const isAll = (pill.dataset.site || 'all') === 'all';
                pill.classList.toggle('is-active', isAll);
                pill.setAttribute('aria-pressed', isAll ? 'true' : 'false');
            });

            populateEmployeeSelect(empId);
            document.getElementById('panel-absensi')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
            employeeSelect?.focus({ preventScroll: true });
        });
    }

    // Mobile Burger Navigation (Accessible toggle, Escape close, outside click, resize sync)
    function setMobileNavOpen(isOpen, { restoreFocus = false } = {}) {
        if (!siteHeaderEl || !mobileNavToggleEl) return;
        siteHeaderEl.classList.toggle('is-nav-open', isOpen);
        mobileNavToggleEl.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        mobileNavToggleEl.setAttribute('aria-label', isOpen ? 'Tutup menu navigasi' : 'Buka menu navigasi');

        if (!isOpen && restoreFocus) {
            mobileNavToggleEl.focus();
        }
    }

    if (siteHeaderEl && mobileNavToggleEl && primaryNavEl) {
        siteHeaderEl.classList.add('js-nav-ready');

        mobileNavToggleEl.addEventListener('click', () => {
            const currentlyOpen = siteHeaderEl.classList.contains('is-nav-open');
            setMobileNavOpen(!currentlyOpen);
        });

        primaryNavEl.addEventListener('click', (event) => {
            if (event.target.closest('.nav-link')) {
                setMobileNavOpen(false);
            }
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && siteHeaderEl.classList.contains('is-nav-open')) {
                setMobileNavOpen(false, { restoreFocus: true });
            }
        });

        document.addEventListener('click', (event) => {
            if (siteHeaderEl.classList.contains('is-nav-open') && !siteHeaderEl.contains(event.target)) {
                setMobileNavOpen(false);
            }
        });

        const desktopMedia = window.matchMedia('(min-width: 768px)');
        desktopMedia.addEventListener('change', (event) => {
            if (event.matches) {
                setMobileNavOpen(false);
            }
        });
    }

    // Initialize live clock & initial render
    updateClock();
    setInterval(updateClock, 1000);
    renderSelectedEmployeePreview();
    updateActionButtons();
})();
