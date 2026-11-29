/* ============================================================
   HMS / Clood-X — Mitarbeiter Module (v2)
   Provides:
     - Stats Bento (5 KPIs)
     - Warning banner (expired/expiring docs alert)
     - Toolbar (search + filter pills + Beschäftigung/Bereich filter + App-Link + CSV)
     - Cards grid with mini-badges (compliance hints)
     - Profile view (sidebar + 5 tabs incl. Compliance)
     - Modal Create/Edit with 5 tabs
     - Show generated initial password ONCE on create
     - CSV export
   Backend: GET  /api/workers (filterable)
            GET  /api/workers/stats
            GET  /api/workers/expiring-docs
            GET  /api/workers/{id}
            GET  /api/workers/{id}/checklist
            GET  /api/workers/export
            POST /api/workers (returns initial_password)
            PUT  /api/workers/{id}
            POST /api/workers/reset-password
            POST /api/workers/upload-photo
   ============================================================ */

const WK_API_BASE = (typeof API_BASE !== 'undefined') ? API_BASE : (window.location.origin + '/api');
const WK_API = {
    list:          WK_API_BASE + '/workers',
    stats:         WK_API_BASE + '/workers/stats',
    expiringDocs:  WK_API_BASE + '/workers/expiring-docs',
    export:        WK_API_BASE + '/workers/export',
    show:          (id) => WK_API_BASE + '/workers?id=' + encodeURIComponent(id),
    checklist:     (id) => WK_API_BASE + '/workers/' + encodeURIComponent(id) + '/checklist',
    activity:      (id) => WK_API_BASE + '/workers/' + encodeURIComponent(id) + '/activity',
    create:        WK_API_BASE + '/workers',
    update:        (id) => WK_API_BASE + '/workers/' + encodeURIComponent(id),
    delete:        (id) => WK_API_BASE + '/workers/' + encodeURIComponent(id),
    resetPassword: WK_API_BASE + '/workers/reset-password',
    uploadPhoto:   WK_API_BASE + '/workers/upload-photo',
    docs:          WK_API_BASE + '/worker-documents',
    absences:      WK_API_BASE + '/worker-absences',
    renewals:      WK_API_BASE + '/worker-doc-renewals',
    renewalsResend: (id) => WK_API_BASE + '/worker-doc-renewals/' + encodeURIComponent(id) + '/resend',
    renewalsLog:   (id) => WK_API_BASE + '/worker-doc-renewals/' + encodeURIComponent(id) + '/log',
};

// ---------- MD3 helpers (official <md-dialog> + Material Symbols) ----------
// The workers module no longer uses the legacy openModal() shell.
// Confirms come from mdConfirm() (users.js) — global at runtime.
function wkIcon(name, style = '') {
    return `<span class="material-symbols-outlined"${style ? ` style="${style}"` : ''}>${name}</span>`;
}
function openWorkersDialog(title, bodyHtml, footerHtml = '', wide = false) {
    document.getElementById('workersMdDialog')?.remove();
    const dlg = document.createElement('md-dialog');
    dlg.id = 'workersMdDialog';
    dlg.classList.add('wk-context');
    if (wide) dlg.classList.add('workers-dialog-xl');
    dlg.innerHTML = `
        <div slot="headline">${title}</div>
        <div slot="content" class="workers-dialog-content" id="workersDialogBody">${bodyHtml}</div>
        ${footerHtml ? `<div slot="actions">${footerHtml}</div>` : ''}`;
    document.body.appendChild(dlg);
    dlg.addEventListener('closed', () => {
        document.documentElement.classList.remove('modal-open');
        dlg.remove();
    });
    document.documentElement.classList.add('modal-open');
    dlg.show();
    return dlg;
}
function closeWorkersDialog() { document.getElementById('workersMdDialog')?.close(); }
const wkSpinner = (size = 32) => `<md-circular-progress indeterminate style="--md-circular-progress-size:${size}px"></md-circular-progress>`;

const AVATAR_COLORS = [
    '#0891b2','#0d9488','#0ea5e9','#6366f1','#8b5cf6',
    '#ec4899','#f59e0b','#10b981','#06b6d4','#3b82f6',
];

const ABSENCE_TYPES = [
    { name: 'Arzt Termin',          bezahlt: 1 },
    { name: 'Berufsschule',         bezahlt: 0 },
    { name: 'Fehlt unentschuldigt', bezahlt: 0 },
    { name: 'Feiertag',             bezahlt: 1 },
    { name: 'Frei aus Überstunden', bezahlt: 1 },
    { name: 'Krank Mit AU',         bezahlt: 1 },
    { name: 'Krank Ohne AU',        bezahlt: 0 },
    { name: 'Kunden Außendienst',   bezahlt: 1 },
    { name: 'Kurierdienst',         bezahlt: 1 },
    { name: 'Unbezahlte Urlaub',    bezahlt: 0 },
    { name: 'Urlaub',               bezahlt: 1 },
    { name: 'Wunschfrei',           bezahlt: 0 },
];

// Single source of truth: WorkerController::ART_DER_BESCHAEFTIGUNG, shipped
// inside every stats() response (which this page always loads before any
// consumer below can render — a failed stats load aborts the whole page).
// `current` is merged in so an edit form can never blank a worker's type
// just because the list failed to arrive or the value is a legacy one-off.
function wkArtList(current) {
    const base = (_wkState.stats && Array.isArray(_wkState.stats.art_der_beschaeftigung))
        ? _wkState.stats.art_der_beschaeftigung.slice() : [];
    if (current && !base.includes(current)) base.push(current);
    return base;
}

const _wkState = {
    workers: [],
    stats: null,
    filterMode: 'aktiv',  // 'aktiv' | 'inaktiv' | 'alle'
    search: '',
    bereich: '',
    beschaeftigung: '',
};

// ============================================================
// Helpers
// ============================================================
function wkAvatarColor(seed) {
    if (!seed) return AVATAR_COLORS[0];
    let hash = 0;
    for (let i = 0; i < seed.length; i++) hash = seed.charCodeAt(i) + ((hash << 5) - hash);
    return AVATAR_COLORS[Math.abs(hash) % AVATAR_COLORS.length];
}

function wkInitials(vorname, name) {
    return ((vorname || '')[0] || '').toUpperCase() + ((name || '')[0] || '').toUpperCase();
}

function wkDocExpiryStatus(ablaufdatum) {
    if (!ablaufdatum) return null;
    const today = new Date(); today.setHours(0,0,0,0);
    const exp = new Date(ablaufdatum); exp.setHours(0,0,0,0);
    const diff = Math.ceil((exp - today) / (1000*60*60*24));
    if (diff < 0)  return { status: 'expired',       label: 'Abgelaufen',                  icon: 'error',         days: diff };
    if (diff <= 60) return { status: 'expiring-soon', label: `Läuft in ${diff} Tagen ab`,   icon: 'schedule',      days: diff };
    return { status: 'valid', label: `Gültig bis ${formatDate(ablaufdatum)}`, icon: 'check_circle', days: diff };
}

function wkBirthdayThisMonth(geburtstag) {
    if (!geburtstag) return false;
    const d = new Date(geburtstag);
    const now = new Date();
    return d.getMonth() === now.getMonth();
}

/**
 * Profile completeness — checks the HR-critical fields that we want every
 * active Mitarbeiter to have filled in. Returns:
 *   { pct: 0-100, missing: [{ key, label }], severity: 'critical'|'warn'|null }
 *
 * "critical" means at least one of the absolutely-required fields
 * (email for app login, stundenlohn for Controlling, steuer_id, sv_nummer,
 * krankenkasse, bank_verbindung) is missing — the card gets a red badge.
 * "warn" means the profile is < 80% complete but the critical fields are
 * present — amber badge.
 *
 * Inactive workers (austritt set / aktiv = 0) are skipped: nothing to fix.
 */
/**
 * "Vorschlag" button next to the Barcode input in the worker edit modal.
 *
 * Calls GET /workers/barcode/suggest, which returns a unique 7-character
 * code (uppercase letters + digits, ambiguous chars stripped). The value
 * is dropped into the #f_w_barcode input, leaving it editable so the
 * admin can override before saving. The same uniqueness check runs on
 * the backend at save time, so even a manually edited value is verified.
 *
 * The button briefly switches to a spinner while the request is in
 * flight to give visual feedback on slow networks. Errors surface via
 * the standard showToast() helper.
 */
window.wkSuggestBarcode = async function(btn) {
    const input = document.getElementById('f_w_barcode');
    if (!input) return;
    const original = btn ? btn.innerHTML : null;
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<md-circular-progress indeterminate style="--md-circular-progress-size:18px"></md-circular-progress>';
    }
    try {
        const res = await apiGet(WK_API_BASE + '/workers/barcode/suggest');
        if (res && res.barcode) {
            input.value = res.barcode;
            input.focus();
            input.select();
        } else {
            showToast(res?.error || 'Konnte keinen Vorschlag erzeugen', 'warning');
        }
    } catch (err) {
        showToast('Fehler beim Erzeugen: ' + (err?.message || err), 'error');
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = original;
        }
    }
};

const WK_REQUIRED_FIELDS = [
    // HR-critical (red if missing on any active worker)
    { key: 'email',                 label: 'E-Mail',         critical: true  },
    { key: 'stundenlohn',           label: 'Stundenlohn',    critical: true, isMissing: (v) => v === null || v === undefined || Number(v) <= 0 },
    { key: 'steuer_id',             label: 'Steuer-ID',      critical: true  },
    { key: 'sv_nummer',             label: 'SV-Nummer',      critical: true  },
    { key: 'krankenkasse',          label: 'Krankenkasse',   critical: true  },
    { key: 'bank_verbindung',       label: 'IBAN',           critical: true  },
    // Operational (amber)
    { key: 'telefon',               label: 'Telefon'                         },
    { key: 'bereich',               label: 'Bereich'                         },
    { key: 'art_der_beschaeftigung',label: 'Beschäftigung'                   },
    { key: 'eintritt',              label: 'Eintritt'                        },
    { key: 'urlaubstage',           label: 'Urlaubstage', isMissing: (v) => v === null || v === undefined || v === '' || Number(v) <= 0 },
    { key: 'arbeitsstunden',        label: 'Arbeitsstunden', isMissing: (v) => v === null || v === undefined || v === '' || Number(v) <= 0 },
];

function wkProfileCompleteness(w) {
    if (!w || w.aktiv != 1) return { pct: 100, missing: [], severity: null };

    const missing = [];
    const absent = wkAbsentFields(w);
    let critMissing = 0;

    for (const f of WK_REQUIRED_FIELDS) {
        let v = w[f.key];
        // Payroll-critical values are withheld server-side unless the user
        // holds stammdaten.mitarbeiter.sensitive — a boolean has_* presence
        // flag takes their place so completeness can still be computed
        // without ever seeing the data.
        if (v === undefined && typeof w['has_' + f.key] === 'boolean') {
            v = w['has_' + f.key] ? '\u2022\u2022\u2022' : '';
        }
        const empty = f.isMissing
            ? f.isMissing(v)
            : (v === null || v === undefined || String(v).trim() === '');
        if (empty && !absent.has(f.key)) {
            missing.push({ key: f.key, label: f.label, critical: !!f.critical });
            if (f.critical) critMissing++;
        }
    }

    const filled = WK_REQUIRED_FIELDS.length - missing.length;
    const pct = Math.round((filled / WK_REQUIRED_FIELDS.length) * 100);

    let severity = null;
    if (critMissing > 0)      severity = 'critical';
    else if (pct < 80)        severity = 'warn';

    return { pct, missing, severity };
}

// ============================================================
// MAIN RENDER
// ============================================================
async function renderWorkers() {
    const content = document.getElementById('content');
    // List already on screen (after a save / delete): no spinner, patch in place.
    const soft = !!document.getElementById('wkGrid') && typeof hmsMorph === 'function';
    if (!soft) content.innerHTML = `<div class="ph-loading" style="padding:40px;text-align:center;color:var(--wk-text-muted)">${wkSpinner()} Lade Mitarbeiter...</div>`;

    try {
        const [workersRaw, stats, pendingResp] = await Promise.all([
            apiGet(WK_API.list),
            apiGet(WK_API.stats),
            // Map of { dienst_nr -> pending count } so each card can render
            // its own "X offene Anträge" red badge.
            apiGet(window.location.origin + '/api/worker-absences/pending-counts'),
        ]);
        _wkState.workers = Array.isArray(workersRaw) ? workersRaw : [];
        _wkState.stats = stats || null;
        _wkState.pendingByWorker = (pendingResp && pendingResp.pending) || {};
    } catch (e) {
        content.innerHTML = `<div class="wk-empty">${wkIcon('warning')}<p>Fehler beim Laden</p></div>`;
        return;
    }

    const html = `
        ${wkBentoHtml(_wkState.stats)}
        ${wkWarningBannerHtml(_wkState.stats)}
        ${wkAppLinkBarHtml()}
        ${wkToolbarHtml()}
        <div class="wk-grid" id="wkGrid"></div>
        <div id="wkPager" class="be-pager"></div>
    `;
    if (soft && document.getElementById('wkGrid')) {
        // Toolbar keeps its listeners + typed search; the link bar its open state.
        hmsMorph(content, html, { keep: el => el.id === 'wkGrid' || el.id === 'workerPortalLinkBar' || el.classList.contains('wk-toolbar') });
    } else {
        content.innerHTML = html;
        wkBindToolbar();
    }
    wkApplyFilters();

    // Deep-link from a notification: open the worker's profile, optionally on
    // a specific tab — e.g. '#workers?dienst_nr=MA019&tab=abwesenheiten'.
    try {
        const fq = sessionStorage.getItem('hms_focus_workers');
        if (fq) {
            sessionStorage.removeItem('hms_focus_workers');
            const p = new URLSearchParams(fq);
            const nr = p.get('dienst_nr');
            const tab = p.get('tab');
            if (nr) {
                wkOpenProfile(nr);
                if (tab) setTimeout(() => {
                    const t = document.querySelector('.wk-tab[data-tab="' + tab + '"]');
                    if (t) wkSwitchTab(t);
                }, 250);
            }
        }
    } catch (e) { /* sessionStorage unavailable — ignore */ }
}

function wkBentoHtml(s) {
    if (!s) {
        return `<div class="wk-stats-bento">${[1,2,3,4,5].map(()=>`<div class="wk-kpi"></div>`).join('')}</div>`;
    }

    const totalDocs = (s.docs_expired || 0) + (s.docs_expiring || 0);
    const docsClass = (s.docs_expired || 0) > 0 ? 'wk-kpi-danger' : (totalDocs > 0 ? 'wk-kpi-warn' : 'wk-kpi-ok');
    const docsIcon = (s.docs_expired || 0) > 0 ? 'warning' : 'shield';

    // Beschäftigung distribution as compact list
    const beschTop = (s.beschaeftigung || []).slice(0, 3).map(b => `${b.anzahl} ${b.typ || '–'}`).join(' · ');

    return `
        <div class="wk-stats-bento">
            <div class="wk-kpi" data-clickable="1" onclick="wkOpenTotalDetail()" title="Details zu allen Mitarbeitern">
                <div class="wk-kpi-head">
                    <div class="wk-kpi-icon">${wkIcon('group')}</div>
                    <span class="wk-kpi-label">Total</span>
                </div>
                <div class="wk-kpi-value">${s.total ?? 0}<small>/ ${s.aktiv ?? 0} aktiv</small></div>
                <div class="wk-kpi-sub">${s.inaktiv ?? 0} inaktiv${s.new_hires_30d ? ` · <strong>${s.new_hires_30d}</strong> neu (30 T.)` : ''}</div>
            </div>

            <div class="wk-kpi wk-kpi-teal" data-clickable="1" onclick="wkOpenBeschaeftigungDetail()" title="Verteilung anzeigen — Klick filtert die Liste">
                <div class="wk-kpi-head">
                    <div class="wk-kpi-icon">${wkIcon('work')}</div>
                    <span class="wk-kpi-label">Beschäftigung</span>
                </div>
                <div class="wk-kpi-value" style="font-size:1rem;font-weight:700;line-height:1.3">${beschTop || '–'}</div>
                <div class="wk-kpi-sub">aktive Verteilung</div>
            </div>

            <div class="wk-kpi ${(s.birthdays_this_month || 0) > 0 ? '' : ''}" data-clickable="1" onclick="wkOpenBirthdays()" title="Geburtstage diesen Monat anzeigen" style="${(s.birthdays_this_month || 0) > 0 ? 'background:linear-gradient(135deg,#fdf2f8 0%,#fce7f3 100%);border-color:#fbcfe8' : ''}">
                <div class="wk-kpi-head">
                    <div class="wk-kpi-icon" style="background: var(--md-sys-color-error-container);color: var(--md-sys-color-error)">${wkIcon('cake')}</div>
                    <span class="wk-kpi-label">Geburtstage</span>
                </div>
                <div class="wk-kpi-value" style="${(s.birthdays_this_month || 0) > 0 ? 'color:#be185d' : ''}">${s.birthdays_this_month ?? 0}</div>
                <div class="wk-kpi-sub">diesen Monat</div>
            </div>

            <div class="wk-kpi ${docsClass}" data-clickable="1" onclick="wkOpenExpiringDocs()" title="Ablaufende Dokumente anzeigen">
                <div class="wk-kpi-head">
                    <div class="wk-kpi-icon">${wkIcon(docsIcon)}</div>
                    <span class="wk-kpi-label">Dokumente</span>
                </div>
                <div class="wk-kpi-value">${totalDocs}</div>
                <div class="wk-kpi-sub">${(s.docs_expired || 0) ? `<strong>${s.docs_expired}</strong> abgelaufen · ` : ''}${(s.docs_expiring || 0)} laufen ab</div>
            </div>

            <div class="wk-kpi" data-clickable="1" onclick="wkOpenUrlaubDetail()" title="Urlaubs-Auslastung pro Mitarbeiter anzeigen">
                <div class="wk-kpi-head">
                    <div class="wk-kpi-icon">${wkIcon('beach_access')}</div>
                    <span class="wk-kpi-label">Ø Urlaub</span>
                </div>
                <div class="wk-kpi-value">${s.avg_urlaub_usage_pct !== null && s.avg_urlaub_usage_pct !== undefined ? Math.round(s.avg_urlaub_usage_pct) + ' %' : '–'}</div>
                <div class="wk-kpi-sub">Auslastung dieses Jahr</div>
            </div>
        </div>
    `;
}

function wkWarningBannerHtml(s) {
    if (!s) return '';
    const expired = s.docs_expired || 0;
    const expiring = s.docs_expiring || 0;
    if (expired === 0 && expiring === 0) return '';

    const cls = expired > 0 ? 'danger' : '';
    const icon = expired > 0 ? 'warning' : 'hourglass_top';
    const text = expired > 0
        ? `<strong>${expired}</strong> Dokument${expired === 1 ? '' : 'e'} abgelaufen${expiring ? ` · <strong>${expiring}</strong> laufen demnächst ab` : ''}`
        : `<strong>${expiring}</strong> Dokument${expiring === 1 ? '' : 'e'} laufen in den nächsten 60 Tagen ab`;

    return `
        <div class="wk-warn-banner ${cls}" onclick="wkOpenExpiringDocs()">
            ${wkIcon(icon)}
            <div class="wk-warn-banner-text">${text}</div>
            <md-text-button class="wk-warn-banner-action">Ansehen ${wkIcon('arrow_forward', 'font-size:14px')}</md-text-button>
        </div>
    `;
}

function wkAppLinkBarHtml() {
    return `
        <div id="workerPortalLinkBar" style="display:none">
            <div class="wk-app-link-bar">
                <div class="wk-app-link-info">
                    ${wkIcon('smartphone', 'color:var(--wk-accent);font-size:1.15rem;flex-shrink:0')}
                    <div style="min-width:0">
                        <div class="wk-app-link-label">Mitarbeiter-App Link</div>
                        <div id="workerPortalLinkUrl" class="wk-app-link-url"></div>
                    </div>
                </div>
                <md-filled-tonal-button onclick="copyPortalLink('worker')"><md-icon slot="icon">content_copy</md-icon>Kopieren</md-filled-tonal-button>
            </div>
        </div>
    `;
}

function wkToolbarHtml() {
    const f = _wkState;
    const bereiche = [...new Set(_wkState.workers.flatMap(w =>
        (typeof bereichTagsOf === 'function') ? bereichTagsOf(w) : [w.bereich]
    ).filter(Boolean))].sort();
    // Layout (search | filters | actions) is a grid driven by the toolbar's
    // own width (container queries in workers.css) — see "Toolbar layout".
    // Fields carry no floating label so every control shares one height;
    // the leading icon + "Alle …" option name the filter instead.
    return `
        <div class="wk-toolbar">
            <div class="wk-tb">
                <md-outlined-text-field class="wk-search wk-tb-search" id="wkSearch" aria-label="Mitarbeiter suchen" placeholder="Mitarbeiter suchen…" value="${escapeHtml(f.search)}">
                    <md-icon slot="leading-icon">search</md-icon>
                </md-outlined-text-field>
                <div class="wk-tb-filters">
                    <md-chip-set id="wkFilterPills" class="wk-tb-status" aria-label="Status">
                        <md-filter-chip label="Aktiv" data-mode="aktiv" ${f.filterMode === 'aktiv' ? 'selected' : ''} onclick="wkSetFilter('aktiv')"></md-filter-chip>
                        <md-filter-chip label="Inaktiv" data-mode="inaktiv" ${f.filterMode === 'inaktiv' ? 'selected' : ''} onclick="wkSetFilter('inaktiv')"></md-filter-chip>
                        <md-filter-chip label="Alle" data-mode="alle" ${f.filterMode === 'alle' ? 'selected' : ''} onclick="wkSetFilter('alle')"></md-filter-chip>
                    </md-chip-set>
                    <div class="wk-tb-selects">
                        <md-outlined-select class="wk-extra-filter" id="wkFilterBeschaeftigung" aria-label="Beschäftigung" title="Beschäftigung">
                            <md-icon slot="leading-icon">work</md-icon>
                            <md-select-option value="" ${!f.beschaeftigung ? 'selected' : ''}><div slot="headline">Alle Beschäftigungen</div></md-select-option>
                            ${wkArtList(f.beschaeftigung).map(a => `<md-select-option value="${escapeHtml(a)}" ${f.beschaeftigung === a ? 'selected' : ''}><div slot="headline">${escapeHtml(a)}</div></md-select-option>`).join('')}
                            <md-select-option value="Ohne Angabe" ${f.beschaeftigung === 'Ohne Angabe' ? 'selected' : ''}><div slot="headline">Ohne Angabe</div></md-select-option>
                        </md-outlined-select>
                        <md-outlined-select class="wk-extra-filter" id="wkFilterBereich" aria-label="Bereich" title="Bereich">
                            <md-icon slot="leading-icon">domain</md-icon>
                            <md-select-option value="" ${!f.bereich ? 'selected' : ''}><div slot="headline">Alle Bereiche</div></md-select-option>
                            ${bereiche.map(b => `<md-select-option value="${escapeHtml(b)}" ${f.bereich === b ? 'selected' : ''}><div slot="headline">${escapeHtml(b)}</div></md-select-option>`).join('')}
                        </md-outlined-select>
                    </div>
                </div>
                <div class="wk-tb-actions">
                    <md-outlined-button class="wk-tb-btn" onclick="togglePortalLink('worker')" title="Mitarbeiter-App Link"><md-icon slot="icon">smartphone</md-icon>App-Link</md-outlined-button>
                    ${(typeof hasPermission !== 'function' || hasPermission('stammdaten.mitarbeiter.sensitive')) ? `<md-outlined-button class="wk-tb-btn" onclick="wkExportCsv()" title="CSV exportieren"><md-icon slot="icon">download</md-icon>CSV</md-outlined-button>` : ''}
                    <md-filled-button class="wk-tb-btn wk-tb-primary" onclick="openWorkerModal()" style="--md-filled-button-container-color:var(--wk-accent)"><md-icon slot="icon">add</md-icon>Mitarbeiter anlegen</md-filled-button>
                </div>
            </div>
        </div>
    `;
}

function wkBindToolbar() {
    document.getElementById('wkSearch')?.addEventListener('input', (e) => {
        _wkState.search = e.target.value || '';
        wkApplyFilters();
    });
    document.getElementById('wkFilterBeschaeftigung')?.addEventListener('change', (e) => {
        _wkState.beschaeftigung = e.target.value || '';
        wkApplyFilters();
    });
    document.getElementById('wkFilterBereich')?.addEventListener('change', (e) => {
        _wkState.bereich = e.target.value || '';
        wkApplyFilters();
    });
}

function wkSetFilter(mode) {
    _wkState.filterMode = mode;
    document.querySelectorAll('#wkFilterPills md-filter-chip').forEach(c => { c.selected = c.dataset.mode === mode; });
    wkApplyFilters();
}

function wkApplyFilters() {
    const grid = document.getElementById('wkGrid');
    if (!grid) return;
    const q = (_wkState.search || '').toLowerCase().trim();
    const filtered = _wkState.workers.filter(w => {
        if (_wkState.filterMode === 'aktiv'   && w.aktiv != 1) return false;
        if (_wkState.filterMode === 'inaktiv' && w.aktiv == 1) return false;
        if (_wkState.beschaeftigung) {
            // Normalized exactly like the stats() backend grouping: NULL/''
            // collapse into the "Ohne Angabe" bucket, otherwise the KPI
            // drilldown for that bucket would match nothing at all.
            const wt = (w.art_der_beschaeftigung || '').trim() || 'Ohne Angabe';
            if (wt !== _wkState.beschaeftigung && !wt.startsWith(_wkState.beschaeftigung)) return false;
        }
        if (_wkState.bereich) {
            const tags = (typeof bereichTagsOf === 'function') ? bereichTagsOf(w) : [w.bereich].filter(Boolean);
            if (!tags.some(t => t.toLowerCase() === _wkState.bereich.toLowerCase())) return false;
        }
        if (q) {
            const hay = [w.vorname, w.name, w.dienst_nr, w.email, w.telefon, w.bereich].filter(Boolean).join(' ').toLowerCase();
            if (!hay.includes(q)) return false;
        }
        return true;
    });

    if (filtered.length === 0) {
        hmsPagerClear('wkPager');
        grid.innerHTML = `<div class="wk-empty" style="grid-column:1/-1">${wkIcon('badge')}<p>${_wkState.workers.length === 0 ? 'Noch keine Mitarbeiter vorhanden' : 'Keine Treffer mit diesen Filtern'}</p></div>`;
        return;
    }
    const _p = hmsPagerDef('wkPager', 'Mitarbeiter', () => wkApplyFilters());
    const pg = hmsPage(filtered, _p.st);
    hmsPagerFill('wkPager', pg);
    const cards = pg.rows.map(w => wkCardHtml(w)).join('');
    if (typeof hmsMorph === 'function') hmsMorph(grid, cards); else grid.innerHTML = cards;
}

// ============================================================
// CARD
// ============================================================
function wkCardHtml(w) {
    const color = wkAvatarColor(w.vorname + w.name);
    const initials = wkInitials(w.vorname, w.name);
    const beschaeftigung = w.art_der_beschaeftigung || 'Mitarbeiter';
    const bereichTags = (typeof bereichTagsOf === 'function') ? bereichTagsOf(w)
        : (w.bereich ? w.bereich.split(',').map(b => b.trim()).filter(Boolean) : []);
    const isActive = w.aktiv == 1;

    // Mini badges
    const badges = [];
    if (wkBirthdayThisMonth(w.geburtstag)) {
        badges.push(`<span class="wk-card-badge birthday">${wkIcon('cake')} Geburtstag</span>`);
    }
    // (DFB-Schulung badge removed 2026-05-19 — column retained in DB
    // for historical data, but the field is no longer surfaced in the UI.)
    if (w.app_zugang == 1) {
        // Green only once the worker has actually logged in to the app;
        // red = access enabled but never used (Stammdaten check hint).
        if (w.app_last_login) {
            const last = formatDate(String(w.app_last_login).substring(0, 10));
            badges.push(`<span class="wk-card-badge ok" title="Zuletzt in der App angemeldet: ${escapeHtml(last)}">${wkIcon('smartphone')} App</span>`);
        } else {
            badges.push(`<span class="wk-card-badge danger" title="App-Zugang aktiv, aber noch kein App-Login">${wkIcon('phonelink_erase')} Noch kein App-Login</span>`);
        }
    }
    if (w.stadion_gesperrt == 1) {
        badges.unshift(`<span class="wk-card-badge danger" title="Für Stadion-/DFB-Einsätze gesperrt">${wkIcon('block')} Gesperrt</span>`);
    }
    if (w.eintritt) {
        const days = Math.floor((Date.now() - new Date(w.eintritt).getTime()) / (1000*60*60*24));
        if (days >= 0 && days <= 30) {
            badges.push(`<span class="wk-card-badge ok">${wkIcon('star')} Neu (${days} T.)</span>`);
        }
    }

    // Profile completeness — flag active workers whose HR-critical fields
    // (email, stundenlohn, steuer_id, sv_nummer, krankenkasse, IBAN) or
    // operational fields (bereich, beschaeftigung, eintritt, urlaubstage,
    // arbeitsstunden, telefon) are still empty. Tooltip lists the gaps so
    // the manager can click → Bearbeiten and fill them in.
    const cmpl = wkProfileCompleteness(w);
    if (cmpl.severity) {
        const labelList = cmpl.missing.map(m => (m.critical ? '★ ' : '') + m.label).join(' · ');
        const tooltip = `Profil zu ${cmpl.pct}% vollständig — fehlt: ${labelList}`;
        const cls = cmpl.severity === 'critical' ? 'danger' : 'warn';
        const text = cmpl.severity === 'critical'
            ? `Profil unvollständig (${cmpl.missing.length})`
            : `Profil ${cmpl.pct}%`;
        badges.push(`<span class="wk-card-badge ${cls}" title="${escapeHtml(tooltip)}">${wkIcon('error')} ${text}</span>`);
    }

    // Pending Wunschfrei requests for this worker → small pulsing red
    // pill on the card so the manager spots which workers need attention
    // without opening every profile.
    const pendingCount = (_wkState.pendingByWorker || {})[w.dienst_nr] || 0;
    const pendingBadgeHtml = pendingCount > 0
        ? `<span class="wk-card-pending-badge" title="${pendingCount} offene${pendingCount === 1 ? 'r' : ''} Antrag${pendingCount === 1 ? '' : 'e'}">${wkIcon('hourglass_top')} ${pendingCount}</span>`
        : '';

    return `
        <div data-mk="${escapeHtml(w.dienst_nr)}" class="wk-card ${isActive ? '' : 'inactive'}" onclick="wkOpenProfile(${hmsJsStr(w.dienst_nr)})">
            ${pendingBadgeHtml}
            <md-icon-button class="wk-card-menu" onclick="event.stopPropagation();wkToggleDropdown(this)" title="Menü"><md-icon>more_horiz</md-icon></md-icon-button>
            <div class="wk-card-dropdown">
                <md-text-button onclick="event.stopPropagation();openWorkerModal(${hmsJsStr(w.dienst_nr)})"><md-icon slot="icon">edit</md-icon>Bearbeiten</md-text-button>
                <md-text-button onclick="event.stopPropagation();openWorkerDocs(${hmsJsStr(w.dienst_nr)})"><md-icon slot="icon">folder_open</md-icon>Dokumente</md-text-button>
                <md-text-button onclick="event.stopPropagation();openWorkerAbsences(${hmsJsStr(w.dienst_nr)})"><md-icon slot="icon">event_busy</md-icon>Abwesenheiten</md-text-button>
                <md-text-button onclick="event.stopPropagation();wkResetPasswordModal(${hmsJsStr(w.dienst_nr)})"><md-icon slot="icon">key</md-icon>Passwort ändern</md-text-button>
                ${isActive
                    ? `<md-text-button class="md-btn-danger text-danger" onclick="event.stopPropagation();deactivateWorker(${hmsJsStr(w.dienst_nr)})"><md-icon slot="icon">block</md-icon>Deaktivieren</md-text-button>`
                    : `<md-text-button onclick="event.stopPropagation();reactivateWorker(${hmsJsStr(w.dienst_nr)})"><md-icon slot="icon">undo</md-icon>Reaktivieren</md-text-button>`}
                <md-text-button class="md-btn-danger text-danger" onclick="event.stopPropagation();deleteWorker(${hmsJsStr(w.dienst_nr)})" style="border-top: 1px solid var(--md-sys-color-error-container)"><md-icon slot="icon">delete</md-icon>Endgültig löschen</md-text-button>
            </div>
            <div class="wk-avatar" style="background:${color}">
                ${w.foto ? `<img src="${escapeHtml(w.foto)}" alt="">` : escapeHtml(initials)}
                <span class="wk-avatar-status ${isActive ? 'active' : 'inactive'}"></span>
            </div>
            <div class="wk-card-name">${escapeHtml(w.vorname)} ${escapeHtml(w.name)}</div>
            <div class="wk-card-role">${escapeHtml(beschaeftigung)}</div>
            <div class="wk-card-tags">
                ${bereichTags.map(t => `<span class="wk-tag bc-chip" style="${bereichColorVars(t)}">${escapeHtml(t)}</span>`).join('')}
            </div>
            ${w.email ? `<a class="wk-card-email" href="mailto:${escapeHtml(w.email)}" onclick="event.stopPropagation()">${escapeHtml(w.email)}</a>` : ''}
            ${w.telefon ? `<div class="wk-card-phone">${wkIcon('call', 'font-size:12px')}${escapeHtml(w.telefon)}</div>` : ''}
            ${badges.length ? `<div class="wk-card-badges">${badges.join('')}</div>` : ''}
        </div>
    `;
}

function wkToggleDropdown(btn) {
    const dd = btn.nextElementSibling;
    document.querySelectorAll('.wk-card-dropdown.open').forEach(d => { if (d !== dd) d.classList.remove('open'); });
    dd.classList.toggle('open');
}
document.addEventListener('click', () => {
    document.querySelectorAll('.wk-card-dropdown.open').forEach(d => d.classList.remove('open'));
});

// ============================================================
// EXPIRING DOCS LIST (modal)
// ============================================================
async function wkOpenExpiringDocs() {
    openWorkersDialog('Ablaufende Dokumente',
        `<div class="ph-loading" style="padding:30px;text-align:center;color:var(--wk-text-muted)">${wkSpinner()} Laden...</div>`,
        '<md-text-button onclick="closeWorkersDialog()">Schließen</md-text-button>', true);

    let rows = [], renewals = [];
    try {
        [rows, renewals] = await Promise.all([
            apiGet(WK_API.expiringDocs + '?within_days=60'),
            apiGet(WK_API.renewals + '?status=angefordert,hochgeladen,abgelehnt').catch(() => []),
        ]);
        rows = rows || []; renewals = renewals || [];
    } catch (e) {
        document.getElementById('workersDialogBody').innerHTML = `<div class="wk-empty">${wkIcon('warning')}<p>Fehler beim Laden</p></div>`;
        return;
    }

    if (!rows.length && !renewals.length) {
        document.getElementById('workersDialogBody').innerHTML = `<div class="wk-empty">${wkIcon('shield')}<p>Keine ablaufenden Dokumente</p></div>`;
        return;
    }

    // Map open renewal requests by document id / dienst_nr+titel so each
    // expiring row can show its request state instead of the button.
    const renewalByDoc = {};
    renewals.forEach(a => {
        if (a.dokument_id) renewalByDoc['d' + a.dokument_id] = a;
        renewalByDoc['t' + a.dienst_nr + '|' + a.titel] = a;
    });

    const statusChip = (a, withResend = false) => {
        const requestedAt = a.created_at ? 'Angefordert am ' + formatDateTimeLocal(a.created_at) : 'Angefordert';
        const anfrageVon  = a.angefordert_von ? 'Anforderung von: ' + escapeHtml(a.angefordert_von) : '';
        const resendCount = parseInt(a.resend_count || 0);
        const resendInfo  = resendCount > 0
            ? `\nErneut gesendet: ${resendCount}x` +
              (a.last_resend_at ? ` (zuletzt ${formatDateTimeLocal(a.last_resend_at)}` + (a.last_resend_von ? ` von ${escapeHtml(a.last_resend_von)}` : '') + ')' : '')
            : '';
        const logTitle = 'Verlauf der Anfrage ansehen';
        const history = `<md-icon-button onclick="event.stopPropagation();wkOpenRenewalLog(${a.id})" title="${logTitle}"><md-icon>history</md-icon></md-icon-button>`;
        if (a.status === 'hochgeladen') return `
            <span style="background: var(--md-sys-color-primary-container);color: var(--md-sys-color-primary);border-radius:8px;padding:2px 8px;font-size:0.72rem;font-weight:600;white-space:nowrap">${wkIcon('upload_file', 'font-size:13px;vertical-align:-2px')} Zur Prüfung</span>
            <md-filled-tonal-button onclick="event.stopPropagation();wkApproveDocRenewal(${a.id},${hmsJsStr(a.ablaufdatum_neu || '')},'${hmsFileArg(a.dienst_nr)}',${a.dokument_id || 'null'})">Prüfen</md-filled-tonal-button>${history}`;
        if (a.status === 'abgelehnt') return `<span style="background: var(--md-sys-color-error-container);color: var(--md-sys-color-error);border-radius:8px;padding:2px 8px;font-size:0.72rem;font-weight:600;white-space:nowrap" title="Mitarbeiter muss erneut hochladen">${wkIcon('replay', 'font-size:13px;vertical-align:-2px')} Abgelehnt</span>${history}`;
        return `
            <span style="display:inline-flex;align-items:center;gap:4px;background: var(--md-ext-color-warning-container);color: var(--md-ext-color-warning);border-radius:8px;padding:2px 8px;font-size:0.72rem;font-weight:600;white-space:nowrap" title="Mitarbeiter wurde per E-Mail, App-Push und In-App-Benachrichtigung informiert\n${anfrageVon}\n${requestedAt}${resendInfo}">${wkIcon('send', 'font-size:13px;vertical-align:-2px')} Angefordert${resendCount > 0 ? ' · ' + resendCount + 'x erneut' : ''}</span>
            ${withResend ? `<md-icon-button style="--md-icon-button-icon-size:18px;--md-icon-button-icon-color:#b45309" onclick="event.stopPropagation();wkResendDocRenewal(${a.id})" title="Erinnerung erneut senden"><md-icon style="font-size:18px">send</md-icon></md-icon-button>` : ''}
            ${history}`;
    };

    const reviewSection = renewals.filter(a => a.status === 'hochgeladen').map(a => `
        <div class="wk-cl-item" style="border-left: 3px solid var(--md-sys-color-primary)">
            ${wkIcon('picture_as_pdf', 'color:#3b82f6')}
            <div class="wk-cl-body">
                <div class="wk-cl-title">${escapeHtml(a.titel)} — ${escapeHtml(a.vorname || '')} ${escapeHtml(a.name || '')}</div>
                <div class="wk-cl-meta">
                    <span>${wkIcon('tag', 'font-size:12px;vertical-align:-2px')} ${escapeHtml(a.dienst_nr)}</span> ·
                    <span>Hochgeladen: ${formatDateTimeLocal(a.hochgeladen_am)}</span>
                    ${a.ablaufdatum_neu ? ` · <span>Neues Ablaufdatum: ${formatDate(a.ablaufdatum_neu)}</span>` : ''}
                </div>
            </div>
            <div class="wk-cl-actions" style="display:flex;gap:6px">
                <md-icon-button onclick="wkOpenRenewalFile(${a.id})" title="Neues PDF ansehen"><md-icon>visibility</md-icon></md-icon-button>
                <md-filled-tonal-button onclick="wkApproveDocRenewal(${a.id},${hmsJsStr(a.ablaufdatum_neu || '')},'${hmsFileArg(a.dienst_nr)}',${a.dokument_id || 'null'})">Prüfen</md-filled-tonal-button>
                <md-icon-button style="--md-icon-button-icon-color:#dc2626" onclick="wkRejectDocRenewal(${a.id},'${hmsFileArg(a.dienst_nr)}')" title="Ablehnen"><md-icon>close</md-icon></md-icon-button>
            </div>
        </div>
    `).join('');

    const html = `
        ${reviewSection ? `
            <div style="font-weight:700;font-size:0.85rem;color:var(--wk-accent);margin-bottom:8px">${wkIcon('fact_check', 'font-size:16px;vertical-align:-3px')} Zur Prüfung eingereicht</div>
            <div class="wk-cl-list" style="margin-bottom:18px">${reviewSection}</div>
            ${rows.length ? `<div style="font-weight:700;font-size:0.85rem;color:var(--wk-warn);margin-bottom:8px">${wkIcon('hourglass_top', 'font-size:16px;vertical-align:-3px')} Ablaufend / Abgelaufen</div>` : ''}
        ` : ''}
        <div class="wk-cl-list">
            ${rows.map(r => {
                const cls = r.status === 'expired' ? 'expired' : (r.status === 'expiring-30d' ? 'expiring' : 'expiring');
                const statusLbl = r.status === 'expired' ? 'Abgelaufen' : (r.days_remaining <= 30 ? `Läuft in ${r.days_remaining} T.` : `Läuft in ${r.days_remaining} T.`);
                const icon = r.status === 'expired' ? 'error' : 'hourglass_top';
                const req = renewalByDoc['d' + r.id] || renewalByDoc['t' + r.dienst_nr + '|' + r.titel];
                return `
                    <div class="wk-cl-item ${cls}" style="cursor:pointer" onclick="wkOpenProfile(${hmsJsStr(r.dienst_nr)});closeWorkersDialog();">
                        ${wkIcon(icon, r.status === 'expired' ? 'color:var(--wk-danger)' : 'color:var(--wk-warn)')}
                        <div class="wk-cl-body">
                            <div class="wk-cl-title">${escapeHtml(r.titel)} — ${escapeHtml(r.vorname || '')} ${escapeHtml(r.name || '')}</div>
                            <div class="wk-cl-meta">
                                <span>${wkIcon('tag', 'font-size:12px;vertical-align:-2px')} ${escapeHtml(r.dienst_nr)}</span> ·
                                <span>Ablauf: ${formatDate(r.ablaufdatum)}</span> ·
                                <span>${statusLbl}</span>
                            </div>
                        </div>
                        <div class="wk-cl-actions" style="display:flex;gap:6px;align-items:center">
                            ${req ? statusChip(req, req.status === 'angefordert') : `<md-outlined-button onclick="event.stopPropagation();wkRequestDocRenewal(${hmsJsStr(r.dienst_nr)},${r.id},${hmsJsStr(r.titel)})" title="Mitarbeiter per E-Mail + App + Push auffordern, das Dokument zu erneuern"><md-icon slot="icon">send</md-icon>Erneuerung anfordern</md-outlined-button>`}
                            <md-icon-button onclick="event.stopPropagation();hmsOpenFile('${hmsFileArg(r.dateipfad)}')" title="PDF ansehen"><md-icon>visibility</md-icon></md-icon-button>
                        </div>
                    </div>
                `;
            }).join('')}
        </div>
    `;
    document.getElementById('workersDialogBody').innerHTML = html;
}

// ============================================================
// Birthdays dialog — opened from the „Geburtstage“ KPI card.
// Lists all active workers whose birthday falls in the current
// month, sorted by day, in the same wk-cl-list design as the
// expiring-documents dialog.
// ============================================================
function wkOpenBirthdays() {
    const now = new Date();
    const today = now.getDate();
    const monthName = now.toLocaleDateString('de-DE', { month: 'long' });

    const rows = (_wkState.workers || [])
        .filter(w => w.aktiv == 1 && wkBirthdayThisMonth(w.geburtstag))
        .map(w => {
            const d = new Date(w.geburtstag);
            const age = now.getFullYear() - d.getFullYear();
            return { ...w, _day: d.getDate(), _age: age };
        })
        .sort((a, b) => a._day - b._day);

    if (!rows.length) {
        openWorkersDialog('Geburtstage — ' + monthName,
            `<div class="wk-empty">${wkIcon('cake')}<p>Keine Geburtstage in diesem Monat</p></div>`,
            '<md-text-button onclick="closeWorkersDialog()">Schließen</md-text-button>', true);
        return;
    }

    const chip = (r) => {
        if (r._day === today) {
            return `<span style="background: var(--md-sys-color-error-container);color: var(--md-sys-color-error);border-radius:8px;padding:2px 8px;font-size:0.72rem;font-weight:700;white-space:nowrap">${wkIcon('celebration', 'font-size:13px;vertical-align:-2px')} Heute!</span>`;
        }
        if (r._day > today) {
            const diff = r._day - today;
            return `<span style="background: var(--md-sys-color-error-container);color: var(--md-sys-color-error);border-radius:8px;padding:2px 8px;font-size:0.72rem;font-weight:600;white-space:nowrap">${wkIcon('schedule', 'font-size:13px;vertical-align:-2px')} in ${diff} ${diff === 1 ? 'Tag' : 'Tagen'}</span>`;
        }
        return `<span style="background:var(--wk-bg-soft);color:var(--wk-text-muted);border-radius:8px;padding:2px 8px;font-size:0.72rem;font-weight:600;white-space:nowrap">${wkIcon('check', 'font-size:13px;vertical-align:-2px')} war am ${r._day}.</span>`;
    };

    const html = `
        <div class="wk-cl-list">
            ${rows.map(r => `
                <div class="wk-cl-item" style="cursor:pointer;border-left: 3px solid var(--md-sys-color-error-container)" onclick="wkOpenProfile(${hmsJsStr(r.dienst_nr)});closeWorkersDialog();">
                    <div style="width:36px;height:36px;border-radius:50%;flex:0 0 36px;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:0.8rem;color:white;background:${wkAvatarColor(r.dienst_nr)};overflow:hidden">
                        ${r.foto ? `<img src="${escapeHtml(r.foto)}" alt="" style="width:100%;height:100%;object-fit:cover">` : wkInitials(r.vorname, r.name)}
                    </div>
                    <div class="wk-cl-body">
                        <div class="wk-cl-title">${escapeHtml(r.vorname || '')} ${escapeHtml(r.name || '')}</div>
                        <div class="wk-cl-meta">
                            <span>${wkIcon('tag', 'font-size:12px;vertical-align:-2px')} ${escapeHtml(r.dienst_nr)}</span> ·
                            <span>${wkIcon('cake', 'font-size:12px;vertical-align:-2px')} ${formatDate(r.geburtstag)}</span> ·
                            <span>wird <strong>${r._age}</strong></span>
                            ${r.bereich ? ` · <span>${escapeHtml(r.bereich)}</span>` : ''}
                        </div>
                    </div>
                    <div class="wk-cl-actions" style="display:flex;align-items:center">${chip(r)}</div>
                </div>
            `).join('')}
        </div>
    `;
    openWorkersDialog(`Geburtstage — ${monthName} (${rows.length})`, html,
        '<md-text-button onclick="closeWorkersDialog()">Schließen</md-text-button>', true);
}

// ============================================================
// KPI DRILL-DOWNS — Total / Beschäftigung / Ø Urlaub details.
// Same wk-cl-list design as birthdays / expiring docs.
// ============================================================
function wkPersonRow(w, metaHtml, accent) {
    return `
        <div class="wk-cl-item" style="cursor:pointer;border-left:3px solid ${accent}" onclick="wkOpenProfile(${hmsJsStr(w.dienst_nr)});closeWorkersDialog();">
            <div style="width:36px;height:36px;border-radius:50%;flex:0 0 36px;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:0.8rem;color:white;background:${wkAvatarColor(w.dienst_nr)};overflow:hidden">
                ${w.foto ? `<img src="${escapeHtml(w.foto)}" alt="" style="width:100%;height:100%;object-fit:cover">` : wkInitials(w.vorname, w.name)}
            </div>
            <div class="wk-cl-body">
                <div class="wk-cl-title">${escapeHtml(w.vorname || '')} ${escapeHtml(w.name || '')}</div>
                <div class="wk-cl-meta">${metaHtml}</div>
            </div>
        </div>`;
}

function wkSectionHead(icon, text) {
    return `<div style="display:flex;align-items:center;gap:8px;margin:14px 0 6px;font-weight:600;color:var(--wk-text-muted);font-size:0.8rem;text-transform:uppercase;letter-spacing:.4px">${wkIcon(icon, 'font-size:16px')} ${escapeHtml(text)}</div>`;
}

// ---- Total → breakdown: aktiv/inaktiv/neu + Bereich + clickable lists ----
function wkOpenTotalDetail() {
    const ws = _wkState.workers || [];
    const s = _wkState.stats || {};
    const cutoff = Date.now() - 30 * 86400000;
    const aktiv   = ws.filter(w => w.aktiv == 1);
    const inaktiv = ws.filter(w => w.aktiv != 1);
    const neu     = ws.filter(w => w.eintritt && new Date(w.eintritt).getTime() >= cutoff)
                      .sort((a, b) => new Date(b.eintritt) - new Date(a.eintritt));

    const byBereich = {};
    aktiv.forEach(w => {
        const tags = (typeof bereichTagsOf === 'function') ? bereichTagsOf(w) : [w.bereich].filter(Boolean);
        if (!tags.length) tags.push('Ohne Bereich');
        tags.forEach(t => { byBereich[t] = (byBereich[t] || 0) + 1; });
    });
    const bereichChips = Object.entries(byBereich).sort((a, b) => b[1] - a[1])
        .map(([b, n]) => b === 'Ohne Bereich'
            ? `<span style="background:var(--wk-bg-soft);border: 1px solid var(--wk-border,var(--md-sys-color-primary-container));border-radius:12px;padding:3px 10px;font-size:0.78rem;font-weight:600;color:var(--wk-text-muted)">${escapeHtml(b)} <strong style="color:var(--wk-text)">${n}</strong></span>`
            : `<span class="bc-chip bc-pill" style="${bereichColorVars(b)}">${escapeHtml(b)} <strong>${n}</strong></span>`).join(' ');

    const html = `
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:4px">
            <span style="background: var(--md-ext-color-success-container);color: var(--md-ext-color-on-success-container);border-radius:12px;padding:4px 12px;font-size:0.8rem;font-weight:700">${aktiv.length} aktiv</span>
            <span style="background: var(--md-sys-color-error-container);color: var(--md-sys-color-error);border-radius:12px;padding:4px 12px;font-size:0.8rem;font-weight:700">${inaktiv.length} inaktiv</span>
            <span style="background: var(--md-sys-color-primary-container);color: var(--md-sys-color-primary);border-radius:12px;padding:4px 12px;font-size:0.8rem;font-weight:700">${neu.length} neu (30 T.)</span>
        </div>
        ${bereichChips ? `${wkSectionHead('domain', 'Aktiv nach Bereich')}<div style="display:flex;gap:6px;flex-wrap:wrap">${bereichChips}</div>` : ''}
        ${wkSectionHead('person_add', 'Neu eingetreten — letzte 30 Tage')}
        ${neu.length ? `<div class="wk-cl-list">${neu.map(w => wkPersonRow(w,
            `<span>${wkIcon('tag', 'font-size:12px;vertical-align:-2px')} ${escapeHtml(w.dienst_nr)}</span> ·
             <span>${wkIcon('event', 'font-size:12px;vertical-align:-2px')} Eintritt ${formatDate(w.eintritt)}</span>
             ${w.bereich ? ` · <span>${escapeHtml(w.bereich)}</span>` : ''}`,
            '#3b82f6')).join('')}</div>` : `<div class="wk-empty" style="padding:12px">${wkIcon('person_add')}<p>Keine Neueintritte in den letzten 30 Tagen</p></div>`}
        ${wkSectionHead('person_off', 'Inaktiv')}
        ${inaktiv.length ? `<div class="wk-cl-list">${inaktiv.map(w => wkPersonRow(w,
            `<span>${wkIcon('tag', 'font-size:12px;vertical-align:-2px')} ${escapeHtml(w.dienst_nr)}</span>
             ${w.austritt ? ` · <span>${wkIcon('event_busy', 'font-size:12px;vertical-align:-2px')} Austritt ${formatDate(w.austritt)}</span>` : ''}
             ${w.bereich ? ` · <span>${escapeHtml(w.bereich)}</span>` : ''}`,
            '#ef4444')).join('')}</div>` : `<div class="wk-empty" style="padding:12px">${wkIcon('check_circle')}<p>Alle Mitarbeiter sind aktiv</p></div>`}
    `;
    openWorkersDialog(`Mitarbeiter — Gesamt ${ws.length}`, html,
        '<md-text-button onclick="closeWorkersDialog()">Schließen</md-text-button>', true);
}

// ---- Beschäftigung → full distribution; click a type to filter the grid ----
function wkOpenBeschaeftigungDetail() {
    const s = _wkState.stats || {};
    const dist = s.beschaeftigung || [];
    const total = dist.reduce((a, d) => a + (d.anzahl || 0), 0) || 1;

    if (!dist.length) {
        openWorkersDialog('Beschäftigung — Verteilung',
            `<div class="wk-empty">${wkIcon('work')}<p>Keine Daten</p></div>`,
            '<md-text-button onclick="closeWorkersDialog()">Schließen</md-text-button>', true);
        return;
    }

    const rows = dist.map(d => {
        const typ = d.typ || 'Ohne Angabe';
        const pct = Math.round((d.anzahl || 0) / total * 100);
        return `
            <div class="wk-cl-item" style="cursor:pointer" onclick="wkFilterByBeschaeftigung(${hmsJsStr(String(typ))})">
                <div class="wk-cl-body" style="flex:1">
                    <div class="wk-cl-title" style="display:flex;justify-content:space-between;align-items:center">
                        <span>${escapeHtml(typ)}</span>
                        <span style="font-weight:700;color: var(--wk-accent,var(--md-ext-color-on-info-container))">${d.anzahl}</span>
                    </div>
                    <div style="height:6px;background:var(--wk-bg-soft);border-radius:3px;margin-top:6px;overflow:hidden">
                        <div style="height:100%;width:${pct}%;background: var(--wk-accent,var(--md-ext-color-info));border-radius:3px"></div>
                    </div>
                    <div class="wk-cl-meta" style="margin-top:4px">${pct} % der aktiven Mitarbeiter</div>
                </div>
                <div class="wk-cl-actions">${wkIcon('filter_alt', 'color:var(--wk-text-muted)')}</div>
            </div>`;
    }).join('');

    openWorkersDialog(`Beschäftigung — ${total} aktiv`, `<div class="wk-cl-list">${rows}</div>
        <div style="margin-top:8px;font-size:0.75rem;color:var(--wk-text-muted)">${wkIcon('info', 'font-size:14px;vertical-align:-2px')} Klick auf einen Typ filtert die Mitarbeiterliste.</div>`,
        '<md-text-button onclick="closeWorkersDialog()">Schließen</md-text-button>', true);
}

function wkFilterByBeschaeftigung(typ) {
    closeWorkersDialog();
    _wkState.beschaeftigung = typ;
    const sel = document.getElementById('wkFilterBeschaeftigung');
    if (sel) sel.value = _wkState.beschaeftigung;
    wkApplyFilters();
}

// ---- Ø Urlaub → per-worker usage for the current year ----
async function wkOpenUrlaubDetail() {
    const year = new Date().getFullYear();
    openWorkersDialog(`Urlaubs-Auslastung ${year}`,
        `<div class="ph-loading" style="padding:30px;text-align:center;color:var(--wk-text-muted)">${wkSpinner()} Laden...</div>`,
        '<md-text-button onclick="closeWorkersDialog()">Schließen</md-text-button>', true);

    const data = await apiGet(window.location.origin + `/api/worker-absences/calendar?von=${year}-01-01&bis=${year}-12-31`).catch(() => null);
    const eintraege = (data && data.eintraege) || [];

    // Sum Urlaub days per worker — same rule as the KPI (pending counts too,
    // only 'abgelehnt' rows are already excluded by the calendar endpoint).
    const usedBy = {};
    eintraege.forEach(e => {
        if (e.typ === 'Urlaub') usedBy[e.dienst_nr] = (usedBy[e.dienst_nr] || 0) + (parseFloat(e.tage) || 0);
    });

    const rows = (_wkState.workers || [])
        .filter(w => w.aktiv == 1)
        .map(w => {
            const used = usedBy[w.dienst_nr] || 0;
            const ent  = parseFloat(w.urlaubstage) || 0;
            const pct  = ent > 0 ? Math.round(used / ent * 100) : null;
            return { w, used, ent, pct };
        })
        .sort((a, b) => (b.pct ?? -1) - (a.pct ?? -1));

    const withEnt = rows.filter(r => r.ent > 0);
    const avg = withEnt.length ? Math.round(withEnt.reduce((a, r) => a + r.pct, 0) / withEnt.length) : null;

    const bar = (pct) => {
        const col = pct === null ? '#9ca3af' : pct > 100 ? '#dc2626' : pct > 80 ? '#f59e0b' : '#10b981';
        const w = pct === null ? 0 : Math.min(pct, 100);
        return `<div style="height:6px;background:var(--wk-bg-soft);border-radius:3px;margin-top:6px;overflow:hidden">
            <div style="height:100%;width:${w}%;background:${col};border-radius:3px"></div></div>`;
    };

    const html = `
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:4px">
            <span style="background: var(--md-sys-color-primary-container);color: var(--md-sys-color-primary);border-radius:12px;padding:4px 12px;font-size:0.8rem;font-weight:700">Ø ${avg !== null ? avg + ' %' : '–'} Auslastung</span>
            <span style="background:var(--wk-bg-soft);color:var(--wk-text-muted);border-radius:12px;padding:4px 12px;font-size:0.8rem;font-weight:600">${withEnt.length} mit Urlaubsanspruch</span>
        </div>
        ${rows.length ? `<div class="wk-cl-list">${rows.map(r => `
            <div class="wk-cl-item" style="cursor:pointer" onclick="wkOpenProfile(${hmsJsStr(r.w.dienst_nr)});closeWorkersDialog();">
                <div class="wk-cl-body" style="flex:1">
                    <div class="wk-cl-title" style="display:flex;justify-content:space-between;align-items:center">
                        <span>${escapeHtml(r.w.vorname || '')} ${escapeHtml(r.w.name || '')}</span>
                        <span style="font-weight:700;color:${r.pct !== null && r.pct > 100 ? '#dc2626' : 'var(--wk-text)'}">${r.used} / ${r.ent} T.</span>
                    </div>
                    ${bar(r.pct)}
                    <div class="wk-cl-meta" style="margin-top:4px">
                        <span>${wkIcon('tag', 'font-size:12px;vertical-align:-2px')} ${escapeHtml(r.w.dienst_nr)}</span>
                        ${r.pct !== null ? ` · <span><strong>${r.pct} %</strong> genutzt</span>` : ' · <span>kein Urlaubsanspruch</span>'}
                        ${r.w.bereich ? ` · <span>${escapeHtml(r.w.bereich)}</span>` : ''}
                    </div>
                </div>
            </div>`).join('')}</div>` : `<div class="wk-empty">${wkIcon('beach_access')}<p>Keine Mitarbeiter</p></div>`}
    `;
    document.getElementById('workersDialogBody').innerHTML = html;
}

// ============================================================
// DOC RENEWALS — request / approve / reject
// ============================================================
async function wkRequestDocRenewal(dienstNr, docId, titel, fromProfile = false) {
    const result = await apiPost(WK_API.renewals + '/request', {
        dienst_nr: dienstNr,
        dokument_id: docId,
        titel: titel,
    });
    if (result && result.success) {
        showToast('Erneuerung angefordert — Mitarbeiter wurde benachrichtigt');
        if (fromProfile) wkLoadDocs(dienstNr);
        else wkOpenExpiringDocs();
    } else {
        showToast((result && result.error) || 'Fehler beim Anfordern', 'error');
    }
}

async function wkResendDocRenewal(id) {
    const result = await apiPost(WK_API.renewalsResend(id));
    if (result && result.success) {
        showToast('Erinnerung erneut gesendet — E-Mail + App + Push');
        wkOpenExpiringDocs();
    } else {
        showToast((result && result.error) || 'Fehler beim Erneuten Senden', 'error');
    }
}

async function wkOpenRenewalLog(id) {
    openWorkersDialog('Benachrichtigungs-Protokoll',
        `<div class="ph-loading" style="padding:30px;text-align:center;color:var(--wk-text-muted)">${wkSpinner()} Laden...</div>`,
        '<md-text-button onclick="closeWorkersDialog()">Schließen</md-text-button>', true);

    const data = await apiGet(WK_API.renewalsLog(id)).catch(() => null);
    const rows = (data && data.log) || [];

    if (!rows.length) {
        document.getElementById('workersDialogBody').innerHTML = `<div class="wk-empty">${wkIcon('history')}<p>Kein Protokoll vorhanden</p></div>`;
        return;
    }

    const html = `
        <div style="font-weight:600;margin-bottom:10px;color:var(--wk-text-muted);font-size:0.85rem">${escapeHtml(data.titel)} · ${escapeHtml(data.dienst_nr)}</div>
        <div class="wk-cl-list">
            ${rows.map(l => {
                const labels = { requested: 'Erstmalig angefordert', resend: 'Erinnerung gesendet',
                    uploaded: 'Dokument hochgeladen', approved: 'Dokument genehmigt', rejected: 'Dokument abgelehnt' };
                const label = labels[l.aktion] || l.aktion;
                const color = l.aktion === 'rejected' ? '#dc2626' : (l.aktion === 'approved' ? '#16a34a' : '#3b82f6');
                return `
                    <div class="wk-cl-item" style="border-left:3px solid ${color};cursor:default">
                        ${wkIcon('history', 'color:' + color)}
                        <div class="wk-cl-body">
                            <div class="wk-cl-title">${escapeHtml(label)}</div>
                            <div class="wk-cl-meta">
                                <span>${wkIcon('person', 'font-size:12px;vertical-align:-2px')} ${escapeHtml(l.sender || '—')}</span> ·
                                <span>${wkIcon('schedule', 'font-size:12px;vertical-align:-2px')} ${new Date(l.created_at).toLocaleString('de-DE')}</span>
                            </div>
                        </div>
                    </div>`;
            }).join('')}
        </div>
    `;
    document.getElementById('workersDialogBody').innerHTML = html;
}

async function wkApproveDocRenewal(id, ablaufNeu, dienstNr, dokumentId) {
    dienstNr = decodeURIComponent(dienstNr || '');
    const w = dienstNr && dokumentId ? await apiGet(WK_API.show(dienstNr)).catch(() => null) : null;
    const old = (w?.dokumente || []).find(d => d.id == dokumentId);
    const requiresExpiry = !!old?.ablaufdatum;
    const body = `
        <div style="padding:4px 2px">
            <p style="margin:0 0 12px">${old
                ? 'Bitte das neue PDF prüfen. Das alte Dokument bleibt bis zur Genehmigung gültig und wird danach privat archiviert.'
                : 'Bitte das neue PDF prüfen. Es wird erst nach der Genehmigung als offizielles Dokument übernommen.'}</p>
            <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px">
                ${old ? `<md-outlined-button id="wkRenewalOldFile">Bisheriges PDF ansehen</md-outlined-button>` : ''}
                <md-outlined-button onclick="wkOpenRenewalFile(${id})">Neues PDF ansehen</md-outlined-button>
            </div>
            <md-outlined-text-field type="date" id="wkRenewalAblauf" label="Neues Ablaufdatum${requiresExpiry ? ' *' : ''}" value="${ablaufNeu || ''}" style="width:100%"></md-outlined-text-field>
            <div style="font-size:0.75rem;color:var(--wk-text-muted);margin-top:4px">${requiresExpiry ? 'Für eine ablaufende Datei ist ein zukünftiges Ablaufdatum erforderlich.' : 'Leer lassen, wenn das Dokument kein Ablaufdatum hat.'}</div>
        </div>`;
    const footer = `
        <md-text-button onclick="closeWorkersDialog()">Abbrechen</md-text-button>
        <md-filled-button id="wkRenewalApproveBtn" style="--md-filled-button-container-color:#16a34a"><md-icon slot="icon">check</md-icon>Genehmigen</md-filled-button>`;
    openWorkersDialog('Dokument genehmigen', body, footer);
    if (old) document.getElementById('wkRenewalOldFile').onclick = () => hmsOpenFile(hmsFileArg(old.dateipfad));
    document.getElementById('wkRenewalApproveBtn').onclick = async () => {
        const ablaufdatum = document.getElementById('wkRenewalAblauf').value || null;
        const today = new Date().toLocaleDateString('sv-SE');
        if (requiresExpiry && (!ablaufdatum || ablaufdatum <= today)) {
            showToast('Bitte ein zukünftiges Ablaufdatum eingeben', 'error'); return;
        }
        const r = await apiPost(WK_API.renewals + '/' + id + '/approve', { ablaufdatum });
        if (r && r.success) {
            closeWorkersDialog();
            showToast('Dokument genehmigt und übernommen');
            if (document.querySelector('.wk-profile') && dienstNr) { wkLoadDocs(dienstNr); wkLoadChecklist(dienstNr); }
            else wkOpenExpiringDocs();
        } else {
            showToast((r && r.error) || 'Fehler bei der Genehmigung', 'error');
        }
    };
}

function wkRejectDocRenewal(id, dienstNr) {
    dienstNr = decodeURIComponent(dienstNr || '');
    const body = `
        <div style="padding:4px 2px">
            <md-outlined-text-field type="textarea" rows="3" id="wkRenewalGrund" label="Grund der Ablehnung *" style="width:100%" placeholder="z. B. Dokument unleserlich, falsches Dokument …"></md-outlined-text-field>
            <div style="font-size:0.75rem;color:var(--wk-text-muted);margin-top:4px">Der Mitarbeiter wird benachrichtigt und kann erneut hochladen.</div>
        </div>`;
    const footer = `
        <md-text-button onclick="closeWorkersDialog()">Abbrechen</md-text-button>
        <md-filled-button id="wkRenewalRejectBtn" style="--md-filled-button-container-color:#dc2626"><md-icon slot="icon">close</md-icon>Ablehnen</md-filled-button>`;
    openWorkersDialog('Dokument ablehnen', body, footer);
    document.getElementById('wkRenewalRejectBtn').onclick = async () => {
        const grund = document.getElementById('wkRenewalGrund').value.trim();
        if (!grund) { showToast('Grund erforderlich', 'error'); return; }
        closeWorkersDialog();
        const r = await apiPost(WK_API.renewals + '/' + id + '/reject', { grund });
        if (r && r.success) {
            showToast('Dokument abgelehnt — Mitarbeiter wurde benachrichtigt');
            if (document.querySelector('.wk-profile') && dienstNr) wkLoadDocs(dienstNr);
            else wkOpenExpiringDocs();
        } else {
            showToast((r && r.error) || 'Fehler beim Ablehnen', 'error');
        }
    };
}

// ============================================================