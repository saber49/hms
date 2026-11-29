// Absences Tab
// ============================================================
async function wkLoadAbsences(dienstNr, year) {
    const container = document.getElementById('tab-abwesenheiten');
    if (!container) return;

    const currentYear = new Date().getFullYear();
    const selectedYear = year || currentYear;

    const res = await apiGet(WK_API.absences + '?dienst_nr=' + dienstNr + '&jahr=' + selectedYear);
    const absences = res.abwesenheiten || [];
    // Same response feeds the Urlaub tab (current year) — one request, and
    // approvals / edits refresh both tabs.
    if (selectedYear == currentYear) wkLoadUrlaub(dienstNr, res);

    // Update the pending-count badge on the Abwesenheiten tab button.
    // Decisions are still required, regardless of year, so we also probe a
    // wider window via the API once if the year filter hid pending rows.
    wkUpdateAbsenceTabBadge(absences);

    // Single source of truth — the backend Urlaubskonto (same numbers the
    // worker sees in the app). No client-side re-computation.
    const konto = res.urlaubskonto || { anspruch: 0, genommen: 0, beantragt: 0, rest: 0 };
    const historical = Number(selectedYear) !== currentYear;

    container.innerHTML = `
        <div class="wk-absence-stats">
            <div class="wk-absence-stat">
                <div class="wk-absence-stat-value">${res.total_tage || 0}</div>
                <div class="wk-absence-stat-label">Tage gesamt</div>
            </div>
            <div class="wk-absence-stat paid">
                <div class="wk-absence-stat-value">${res.total_bezahlt || 0}</div>
                <div class="wk-absence-stat-label">Bezahlt</div>
            </div>
            <div class="wk-absence-stat unpaid">
                <div class="wk-absence-stat-value">${res.total_unbezahlt || 0}</div>
                <div class="wk-absence-stat-label">Unbezahlt</div>
            </div>
            <div class="wk-absence-stat vacation">
                <div class="wk-absence-stat-value">${historical ? '–' : konto.anspruch}</div>
                <div class="wk-absence-stat-label">Urlaubsanspruch</div>
            </div>
            <div class="wk-absence-stat">
                <div class="wk-absence-stat-value" style="color:var(--wk-warn)">${konto.beantragt}</div>
                <div class="wk-absence-stat-label">Beantragt</div>
            </div>
            <div class="wk-absence-stat remaining">
                <div class="wk-absence-stat-value" style="${!historical && konto.rest <= 0 ? 'color:var(--wk-danger)' : ''}">${historical ? '–' : konto.rest}</div>
                <div class="wk-absence-stat-label">Resturlaub</div>
            </div>
        </div>
        <div class="wk-absence-toolbar">
            <md-outlined-select id="wkAbsYear" label="Jahr" onchange="wkLoadAbsences('${dienstNr}', this.value)">
                ${[currentYear - 1, currentYear, currentYear + 1].map(y => `<md-select-option value="${y}" ${y == selectedYear ? 'selected' : ''}><div slot="headline">${y}</div></md-select-option>`).join('')}
            </md-outlined-select>
            <md-filled-button onclick="wkShowAbsenceForm(${hmsJsStr(dienstNr)})" style="--md-filled-button-container-color:var(--wk-accent)"><md-icon slot="icon">add</md-icon>Abwesenheit hinzufügen</md-filled-button>
        </div>
        <div id="wkAbsFormContainer"></div>
        <div id="wkAbsList">
            ${absences.length > 0 ? absences.map(a => wkAbsenceRowHtml(a, dienstNr)).join('') : `<div class="wk-empty" style="padding:40px">${wkIcon('event_available')}<p>Keine Abwesenheiten im Jahr ${selectedYear}</p></div>`}
        </div>
    `;
}

function wkAbsenceTypeBadge(typ, bezahlt) {
    const colors = {
        'Arzt Termin': '#6366f1', 'Berufsschule': '#8b5cf6', 'Fehlt unentschuldigt': '#ef4444',
        'Feiertag': '#f59e0b', 'Frei aus Überstunden': '#10b981', 'Krank Mit AU': '#f97316',
        'Krank Ohne AU': '#dc2626', 'Kunden Außendienst': '#3b82f6', 'Kurierdienst': '#06b6d4',
        'Unbezahlte Urlaub': '#a855f7', 'Urlaub': '#22c55e', 'Wunschfrei': '#ec4899'
    };
    const color = colors[typ] || '#64748b';
    return `<span class="absence-type-badge" style="--badge-color:${color}">${escapeHtml(typ)}</span>`;
}

/**
 * Inject (or remove) a small red counter on the Abwesenheiten tab button
 * inside the open worker profile. The counter reflects how many of the
 * currently-loaded absences are still in `pending` state — i.e. how many
 * the manager still needs to genehmigen/ablehnen.
 */
function wkUpdateAbsenceTabBadge(absences) {
    const tab = document.querySelector('.wk-tab[data-tab="abwesenheiten"]');
    if (!tab) return;
    const pending = (absences || []).filter(a => (a.status || 'genehmigt') === 'pending').length;
    let badge = tab.querySelector('.wk-tab-pending-badge');
    if (pending > 0) {
        if (!badge) {
            badge = document.createElement('span');
            badge.className = 'wk-tab-pending-badge';
            tab.appendChild(badge);
        }
        badge.textContent = pending > 9 ? '9+' : pending;
        badge.style.display = '';
    } else if (badge) {
        badge.style.display = 'none';
    }
}

function wkAbsenceStatusBadge(a) {
    // Default to 'genehmigt' for legacy rows that pre-date the workflow column.
    const s = (a.status || 'genehmigt');
    const map = {
        pending:    { label: 'Wartet auf Entscheidung', cls: 'absence-status-pending',    icon: 'hourglass_top' },
        genehmigt:  { label: 'Genehmigt',                cls: 'absence-status-genehmigt',  icon: 'check_circle'  },
        abgelehnt:  { label: 'Abgelehnt',                cls: 'absence-status-abgelehnt',  icon: 'cancel'        },
    };
    const m = map[s] || map.genehmigt;
    return `<span class="absence-status-badge ${m.cls}">${wkIcon(m.icon, 'font-size:12px')} ${m.label}</span>`;
}

function wkAbsenceRowHtml(a, dienstNr) {
    const start = formatDate(a.startdatum);
    const end = a.enddatum && a.enddatum !== a.startdatum ? ' – ' + formatDate(a.enddatum) : '';
    const zeit = !a.ganzer_tag && a.startzeit ? ` (${a.startzeit.substring(0,5)} – ${a.endzeit ? a.endzeit.substring(0,5) : '?'})` : '';
    const status = (a.status || 'genehmigt');
    const pending = status === 'pending';
    const rejected = status === 'abgelehnt';
    return `
        <div class="absence-card ${pending ? 'absence-card-pending' : ''} ${rejected ? 'absence-card-rejected' : ''}">
            <div class="absence-card-left">
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                    ${wkAbsenceTypeBadge(a.typ, a.bezahlt)}
                    ${wkAbsenceStatusBadge(a)}
                </div>
                <div class="absence-card-details">
                    <span class="absence-date">${wkIcon('calendar_today', 'font-size:12px')} ${start}${end}${zeit}</span>
                    <span class="absence-days">${a.tage} ${a.tage == 1 ? 'Tag' : 'Tage'} · ${a.bezahlt == 1 ? '<span style="color:var(--wk-ok)">Bezahlt</span>' : '<span style="color:var(--wk-danger)">Unbezahlt</span>'}</span>
                    ${a.beschreibung ? `<span class="absence-note">${escapeHtml(a.beschreibung)}</span>` : ''}
                    ${rejected && a.ablehnungsgrund ? `<span class="absence-note" style="color:var(--wk-danger)">${wkIcon('comment', 'font-size:12px')} ${escapeHtml(a.ablehnungsgrund)}</span>` : ''}
                </div>
            </div>
            <div class="btn-group">
                ${pending ? `
                    <md-filled-button style="--md-filled-button-container-color:#10b981" onclick="wkApproveAbsence(${a.id},${hmsJsStr(dienstNr)})" title="Genehmigen"><md-icon slot="icon">check</md-icon>Genehmigen</md-filled-button>
                    <md-filled-button style="--md-filled-button-container-color:#ef4444" onclick="wkRejectAbsence(${a.id},${hmsJsStr(dienstNr)})" title="Ablehnen"><md-icon slot="icon">close</md-icon>Ablehnen</md-filled-button>
                ` : ''}
                <md-icon-button onclick="wkEditAbsence(${hmsJsVal(a)},${hmsJsStr(dienstNr)})" title="Bearbeiten"><md-icon>edit</md-icon></md-icon-button>
                <md-icon-button style="--md-icon-button-icon-color:var(--wk-danger)" onclick="wkDeleteAbsence(${a.id},${hmsJsStr(dienstNr)})" title="Löschen"><md-icon>delete</md-icon></md-icon-button>
            </div>
        </div>
    `;
}

function wkApproveAbsence(id, dienstNr) {
    const body = `
        <div style="padding:8px 4px 12px;font-size:0.95rem;color: var(--wk-text,var(--md-sys-color-on-primary-container));line-height:1.5">
            <div style="display:flex;align-items:flex-start;gap:12px">
                <div style="width:44px;height:44px;border-radius:50%;background: var(--md-ext-color-success-container);color: var(--md-ext-color-on-success-container);display:flex;align-items:center;justify-content:center;flex-shrink:0">
                    ${wkIcon('check_circle')}
                </div>
                <div>
                    <div style="font-weight:600;margin-bottom:4px">Antrag genehmigen?</div>
                    <div style="color: var(--wk-text-muted,var(--md-sys-color-on-surface-variant));font-size:0.85rem">
                        Der Mitarbeiter erhält eine Benachrichtigung in der App und per E-Mail.
                    </div>
                </div>
            </div>
        </div>
    `;
    const footer = `
        <md-text-button onclick="closeWorkersDialog()">Abbrechen</md-text-button>
        <md-filled-button style="--md-filled-button-container-color:#10b981" id="wkApproveConfirmBtn">
            <md-icon slot="icon">check</md-icon>Genehmigen
        </md-filled-button>
    `;
    openWorkersDialog('Antrag genehmigen', body, footer);
    document.getElementById('wkApproveConfirmBtn').onclick = async () => {
        closeWorkersDialog();
        const r = await apiPost(WK_API.absences + '/' + id + '/approve', {});
        if (r && r.success) {
            showToast('Antrag genehmigt');
            wkLoadAbsences(dienstNr);
            if (window.HMSNotifications) window.HMSNotifications.refresh();
        } else {
            showToast((r && r.error) || 'Fehler', 'error');
        }
    };
}

function wkRejectAbsence(id, dienstNr) {
    const body = `
        <div style="padding:4px 4px 12px;font-size:0.95rem;color: var(--wk-text,var(--md-sys-color-on-primary-container));line-height:1.5">
            <div style="display:flex;align-items:flex-start;gap:12px;margin-bottom:14px">
                <div style="width:44px;height:44px;border-radius:50%;background: var(--md-sys-color-error-container);color: var(--md-sys-color-error);display:flex;align-items:center;justify-content:center;flex-shrink:0">
                    ${wkIcon('cancel')}
                </div>
                <div>
                    <div style="font-weight:600;margin-bottom:4px">Antrag ablehnen?</div>
                    <div style="color: var(--wk-text-muted,var(--md-sys-color-on-surface-variant));font-size:0.85rem">
                        Der Mitarbeiter erhält Ihre Begründung in der App und per E-Mail.
                    </div>
                </div>
            </div>
            <md-outlined-text-field type="textarea" rows="4" maxlength="500" id="wkRejectGrund"
                label="Begründung (optional)" supporting-text="max. 500 Zeichen"
                placeholder="z. B. Personalengpass an diesem Tag, bitte einen Ersatztermin vorschlagen."
                style="width:100%"></md-outlined-text-field>
        </div>
    `;
    const footer = `
        <md-text-button onclick="closeWorkersDialog()">Abbrechen</md-text-button>
        <md-filled-button style="--md-filled-button-container-color:#ef4444" id="wkRejectConfirmBtn">
            <md-icon slot="icon">close</md-icon>Ablehnen
        </md-filled-button>
    `;
    openWorkersDialog('Antrag ablehnen', body, footer);
    const ta = document.getElementById('wkRejectGrund');
    setTimeout(() => ta.focus(), 60);
    document.getElementById('wkRejectConfirmBtn').onclick = async () => {
        const grund = ta.value.trim();
        closeWorkersDialog();
        const r = await apiPost(WK_API.absences + '/' + id + '/reject', { grund });
        if (r && r.success) {
            showToast('Antrag abgelehnt');
            wkLoadAbsences(dienstNr);
            if (window.HMSNotifications) window.HMSNotifications.refresh();
        } else {
            showToast((r && r.error) || 'Fehler', 'error');
        }
    };
}

function wkShowAbsenceForm(dienstNr, a) {
    const isEdit = !!a;
    const ganzerTag = a ? a.ganzer_tag == 1 : true;
    const container = document.getElementById('wkAbsFormContainer');
    container.innerHTML = `
        <div class="wk-absence-form ${isEdit ? 'editing' : ''}">
            ${isEdit ? `<div style="font-weight:700;margin-bottom:10px;color:var(--wk-warn)">${wkIcon('edit', 'font-size:14px')} Abwesenheit bearbeiten (ID: ${a.id})</div>` : ''}
            <div class="form-grid" style="grid-template-columns:1fr 1fr;gap:14px;margin-bottom:14px">
                <div class="form-group">
                    <md-outlined-select id="wkAbsTyp" label="Typ *" onchange="wkOnAbsTypeChange()" style="width:100%">
                        ${isEdit ? '' : '<md-select-option value="" selected><div slot="headline">– Bitte wählen –</div></md-select-option>'}
                        ${ABSENCE_TYPES.map(t => `<md-select-option value="${t.name}" data-bezahlt="${t.bezahlt}" ${a && t.name === a.typ ? 'selected' : ''}><div slot="headline">${t.name}</div></md-select-option>`).join('')}
                    </md-outlined-select>
                </div>
                <div class="form-group">
                    <md-outlined-select id="wkAbsBezahlt" label="Bezahlt" style="width:100%">
                        <md-select-option value="1" ${!a || a.bezahlt == 1 ? 'selected' : ''}><div slot="headline">Ja</div></md-select-option>
                        <md-select-option value="0" ${a && a.bezahlt == 0 ? 'selected' : ''}><div slot="headline">Nein</div></md-select-option>
                    </md-outlined-select>
                </div>
            </div>
            <div class="form-grid" style="grid-template-columns:auto 1fr 1fr;gap:14px;align-items:center;margin-bottom:14px">
                <div class="form-group">
                    <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400">
                        <md-checkbox id="wkAbsGanzerTag" ${ganzerTag ? 'checked' : ''} onchange="document.getElementById('wkAbsTimeRow').style.display=this.checked?'none':'grid'"></md-checkbox> Ganzer Tag
                    </label>
                </div>
                <div class="form-group">
                    <md-outlined-text-field type="date" id="wkAbsStart" label="Startdatum *" value="${a?.startdatum || ''}" onchange="wkCalcDays()" style="width:100%"></md-outlined-text-field>
                </div>
                <div class="form-group">
                    <md-outlined-text-field type="date" id="wkAbsEnd" label="Enddatum" value="${a?.enddatum || ''}" onchange="wkCalcDays()" style="width:100%"></md-outlined-text-field>
                </div>
            </div>
            <div class="form-grid" id="wkAbsTimeRow" style="grid-template-columns:1fr 1fr;gap:14px;display:${ganzerTag ? 'none' : 'grid'};margin-bottom:14px">
                <div class="form-group">
                    <md-outlined-text-field type="text" inputmode="numeric" maxlength="5" placeholder="HH:MM" class="t24" id="wkAbsStartzeit" label="Von" value="${a?.startzeit ? a.startzeit.substring(0,5) : '08:00'}" style="width:100%"></md-outlined-text-field>
                </div>
                <div class="form-group">
                    <md-outlined-text-field type="text" inputmode="numeric" maxlength="5" placeholder="HH:MM" class="t24" id="wkAbsEndzeit" label="Bis" value="${a?.endzeit ? a.endzeit.substring(0,5) : '17:00'}" style="width:100%"></md-outlined-text-field>
                </div>
            </div>
            <div class="form-grid" style="grid-template-columns:140px 1fr;gap:14px;margin-bottom:14px">
                <div class="form-group">
                    <md-outlined-text-field type="number" id="wkAbsTage" label="Tage" value="${a?.tage || 1}" min="0.5" step="0.5" style="width:100%"></md-outlined-text-field>
                </div>
                <div class="form-group">
                    <md-outlined-text-field id="wkAbsBeschreibung" label="Beschreibung" value="${escapeHtml(a?.beschreibung || '')}" placeholder="Optional..." style="width:100%"></md-outlined-text-field>
                </div>
            </div>
            <div style="display:flex;gap:8px;justify-content:flex-end">
                <md-text-button onclick="document.getElementById('wkAbsFormContainer').innerHTML=''">Abbrechen</md-text-button>
                <md-filled-button onclick="${isEdit ? `wkUpdateAbsence(${a.id},${hmsJsStr(dienstNr)})` : `wkSaveAbsence(${hmsJsStr(dienstNr)})`}" style="--md-filled-button-container-color:var(--wk-accent)"><md-icon slot="icon">${isEdit ? 'save' : 'add'}</md-icon>${isEdit ? 'Speichern' : 'Hinzufügen'}</md-filled-button>
            </div>
        </div>
    `;
    container.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

function wkOnAbsTypeChange() {
    // md-outlined-select: read data-bezahlt off the selected md-select-option.
    const sel = document.getElementById('wkAbsTyp');
    const opt = sel?.selectedOptions?.[0];
    const bezahlt = opt ? opt.getAttribute('data-bezahlt') : null;
    if (bezahlt !== null && bezahlt !== undefined) {
        const bz = document.getElementById('wkAbsBezahlt');
        if (bz) bz.value = bezahlt;
    }
}

function wkCalcDays() {
    const start = document.getElementById('wkAbsStart').value;
    const end = document.getElementById('wkAbsEnd').value;
    if (start) {
        const s = new Date(start);
        const e = end ? new Date(end) : s;
        const diff = Math.round((e - s) / (1000 * 60 * 60 * 24)) + 1;
        if (diff > 0) document.getElementById('wkAbsTage').value = diff;
    }
}

function wkGetAbsData(dienstNr) {
    const typ = document.getElementById('wkAbsTyp').value;
    const startdatum = document.getElementById('wkAbsStart').value;
    if (!typ) { showToast('Typ wählen', 'error'); return null; }
    if (!startdatum) { showToast('Startdatum eingeben', 'error'); return null; }
    const ganzerTag = document.getElementById('wkAbsGanzerTag').checked;
    return {
        dienst_nr: dienstNr,
        typ, bezahlt: parseInt(document.getElementById('wkAbsBezahlt').value),
        ganzer_tag: ganzerTag ? 1 : 0,
        startdatum,
        enddatum: document.getElementById('wkAbsEnd').value || startdatum,
        startzeit: ganzerTag ? null : document.getElementById('wkAbsStartzeit').value,
        endzeit: ganzerTag ? null : document.getElementById('wkAbsEndzeit').value,
        tage: parseFloat(document.getElementById('wkAbsTage').value) || 1,
        beschreibung: document.getElementById('wkAbsBeschreibung').value || null,
    };
}

async function wkSaveAbsence(dienstNr) {
    const data = wkGetAbsData(dienstNr);
    if (!data) return;
    const result = await apiPost(WK_API.absences, data);
    if (result.success) { showToast('Gespeichert'); wkLoadAbsences(dienstNr); }
    else showToast(result.error || 'Fehler', 'error');
}

async function wkUpdateAbsence(id, dienstNr) {
    const data = wkGetAbsData(dienstNr);
    if (!data) return;
    data.id = id;
    const result = await apiPut(WK_API.absences + '/' + id, data);
    if (result.success) { showToast('Aktualisiert'); wkLoadAbsences(dienstNr); }
    else showToast(result.error || 'Fehler', 'error');
}

function wkEditAbsence(a, dienstNr) {
    wkShowAbsenceForm(dienstNr, a);
}

function wkDeleteAbsence(id, dienstNr) {
    // Use the system modal instead of confirm() and send DELETE to the
    // correct RESTful URL (/worker-absences/{id} — the legacy body-only
    // call was hitting a 405 because no route matches DELETE /worker-absences).
    const body = `
        <div style="padding:8px 4px 12px;font-size:0.95rem;color: var(--wk-text,var(--md-sys-color-on-primary-container));line-height:1.5">
            <div style="display:flex;align-items:flex-start;gap:12px">
                <div style="width:44px;height:44px;border-radius:50%;background: var(--md-sys-color-error-container);color: var(--md-sys-color-error);display:flex;align-items:center;justify-content:center;flex-shrink:0">
                    ${wkIcon('delete')}
                </div>
                <div>
                    <div style="font-weight:600;margin-bottom:4px">Diese Abwesenheit löschen?</div>
                    <div style="color: var(--wk-text-muted,var(--md-sys-color-on-surface-variant));font-size:0.85rem">
                        Der Eintrag wird unwiderruflich entfernt. Bereits versendete Benachrichtigungen bleiben in der App des Mitarbeiters sichtbar.
                    </div>
                </div>
            </div>
        </div>
    `;
    const footer = `
        <md-text-button onclick="closeWorkersDialog()">Abbrechen</md-text-button>
        <md-filled-button style="--md-filled-button-container-color:#ef4444" id="wkDeleteConfirmBtn">
            <md-icon slot="icon">delete</md-icon>Löschen
        </md-filled-button>
    `;
    openWorkersDialog('Abwesenheit löschen', body, footer);
    document.getElementById('wkDeleteConfirmBtn').onclick = async () => {
        closeWorkersDialog();
        const result = await apiDelete(WK_API.absences + '/' + id);
        if (result && result.success) {
            showToast('Gelöscht');
            wkLoadAbsences(dienstNr);
        } else {
            showToast((result && result.error) || 'Fehler', 'error');
        }
    };
}

// ============================================================
// Urlaub Tab
// ============================================================
async function wkLoadUrlaub(dienstNr, loaded, year) {
    dienstNr = decodeURIComponent(dienstNr || '');
    const container = document.getElementById('tab-urlaub');
    if (!container) return;
    const currentYear = new Date().getFullYear();
    const selectedYear = Number(year) || currentYear;
    const res = loaded && selectedYear === currentYear ? loaded
        : await apiGet(WK_API.absences + '?dienst_nr=' + encodeURIComponent(dienstNr) + '&jahr=' + selectedYear);
    if (!res || res.error) {
        container.innerHTML = `<div class="wk-empty">Urlaubsdaten konnten nicht geladen werden</div>`; return;
    }

    // Single source of truth — backend Urlaubskonto.
    const konto = res.urlaubskonto || { anspruch: 0, genommen: 0, beantragt: 0, rest: 0 };
    const isCurrent = selectedYear === currentYear;
    const pct = isCurrent && konto.anspruch > 0
        ? Math.min(100, Math.round(((konto.genommen + konto.beantragt) / konto.anspruch) * 100)) : 0;
    const barColor = pct > 90 ? 'var(--wk-danger)' : pct > 70 ? 'var(--wk-warn)' : 'var(--wk-ok)';
    const bookings = (res.abwesenheiten || []).filter(a => a.kategorie === 'urlaub' || a.typ === 'Urlaub');

    container.innerHTML = `
        <div class="wk-data-card" style="padding:20px">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:18px">
                <strong>Urlaubskonto ${selectedYear}</strong>
                <md-outlined-select label="Jahr" value="${selectedYear}" onchange="wkLoadUrlaub('${hmsFileArg(dienstNr)}',null,this.value)" style="min-width:120px">
                    ${Array.from({ length: 6 }, (_, i) => currentYear - i).map(y =>
                        `<md-select-option value="${y}" ${y === selectedYear ? 'selected' : ''}><div slot="headline">${y}</div></md-select-option>`).join('')}
                </md-outlined-select>
            </div>
            ${!isCurrent ? `<p style="font-size:0.85rem;color:var(--wk-text-muted)">Für ${selectedYear} ist kein historischer Urlaubsanspruch gespeichert. Die Buchungen unten sind echt; ein früherer Resturlaub kann daraus nicht zuverlässig berechnet werden.</p>` : ''}
            <div style="display:flex;gap:32px;flex-wrap:wrap;margin-bottom:24px">
                <div style="flex:1;min-width:200px">
                    <div style="display:flex;gap:24px;flex-wrap:wrap">
                        <div>
                            <div style="font-size:2.2rem;font-weight:800;color:var(--wk-text);line-height:1">${isCurrent ? konto.anspruch : '–'}</div>
                            <div style="font-size:0.72rem;color:var(--wk-text-muted);text-transform:uppercase;font-weight:700;letter-spacing:0.4px;margin-top:4px">Anspruch</div>
                        </div>
                        <div>
                            <div style="font-size:2.2rem;font-weight:800;color:var(--wk-ok);line-height:1">${konto.genommen}</div>
                            <div style="font-size:0.72rem;color:var(--wk-text-muted);text-transform:uppercase;font-weight:700;letter-spacing:0.4px;margin-top:4px">Genommen</div>
                        </div>
                        <div>
                            <div style="font-size:2.2rem;font-weight:800;color:var(--wk-warn);line-height:1">${konto.beantragt}</div>
                            <div style="font-size:0.72rem;color:var(--wk-text-muted);text-transform:uppercase;font-weight:700;letter-spacing:0.4px;margin-top:4px">Beantragt</div>
                        </div>
                        <div>
                            <div style="font-size:2.2rem;font-weight:800;color:${isCurrent && konto.rest > 0 ? 'var(--wk-accent)' : 'var(--wk-danger)'};line-height:1">${isCurrent ? konto.rest : '–'}</div>
                            <div style="font-size:0.72rem;color:var(--wk-text-muted);text-transform:uppercase;font-weight:700;letter-spacing:0.4px;margin-top:4px">Verbleibend</div>
                        </div>
                    </div>
                </div>
            </div>
            ${isCurrent ? `<div style="background:var(--wk-bg-strip);border-radius:8px;height:14px;overflow:hidden;margin-bottom:6px">
                <div style="height:100%;width:${pct}%;background:${barColor};border-radius:8px;transition:width .5s ease"></div>
            </div>
            <div style="font-size:0.74rem;color:var(--wk-text-muted);text-align:right;font-weight:700">${pct}% genutzt</div>
            ${Number(konto.anspruch) === 0 ? '<p style="color:var(--wk-warn);font-size:0.85rem">Kein jährlicher Anspruch in den Stammdaten hinterlegt.</p>' : ''}
            <div class="wk-data-actions">
                <md-filled-button onclick="openWorkerModal(${hmsJsStr(dienstNr)})" style="--md-filled-button-container-color:var(--wk-accent)"><md-icon slot="icon">edit</md-icon>Urlaubstage bearbeiten</md-filled-button>
            </div>` : ''}
            <div style="margin-top:24px;border-top:1px solid var(--wk-border);padding-top:16px">
                <strong>Urlaubsbuchungen ${selectedYear}</strong>
                ${bookings.length ? `<div class="wk-cl-list" style="margin-top:12px">${bookings.map(a => `
                    <div class="wk-cl-item">
                        ${wkIcon('event_available')}
                        <div class="wk-cl-body">
                            <div class="wk-cl-title">${formatDate(a.startdatum)}${a.enddatum && a.enddatum !== a.startdatum ? ' – ' + formatDate(a.enddatum) : ''}</div>
                            <div class="wk-cl-meta">${Number(a.tage) || 0} Tage · ${a.status === 'pending' ? 'Beantragt' : a.status === 'abgelehnt' ? 'Abgelehnt' : 'Genehmigt'}</div>
                        </div>
                    </div>`).join('')}</div>` : `<div class="wk-empty" style="padding:24px">${wkIcon('event_busy')}<p>Keine Urlaubsbuchungen für ${selectedYear} vorhanden</p></div>`}
            </div>
        </div>
    `;
}

// ============================================================
// Analyse / Activity Tab — per-worker shift & hours analytics
// ============================================================
async function wkLoadActivity(dienstNr) {
    const container = document.getElementById('tab-analyse');
    if (!container) return;

    let data;
    try {
        data = await apiGet(WK_API.activity(dienstNr));
    } catch (e) {
        container.innerHTML = `<div class="wk-empty">${wkIcon('warning')}<p>Fehler beim Laden der Analyse</p></div>`;
        return;
    }
    if (!data || data.available === false || !data.kpis) {
        container.innerHTML = `<div class="wk-empty" style="padding:50px">${wkIcon('monitoring')}<p>Noch keine Einsatzdaten für diesen Mitarbeiter</p></div>`;
        return;
    }

    const k        = data.kpis || {};
    const monthly  = data.monthly || [];
    const recent   = data.recent || [];
    const upcoming = data.upcoming_list || [];
    const topK     = data.top_kunden || [];

    const num = (n) => (Number(n) || 0).toLocaleString('de-DE');
    const maxHours = Math.max(1, ...monthly.map(m => m.hours || 0));
    const monthLabel = (ym) => { const [y, m] = String(ym).split('-'); return new Date(y, m - 1, 1).toLocaleDateString('de-DE', { month: 'short' }); };
    const fmtD = (d) => d ? new Date(d).toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' }) : '–';
    const statusPill = (s) => {
        const map = { 'bestätigt': ['var(--wk-ok)', 'rgba(16,185,129,.12)'], 'geplant': ['var(--wk-accent)', 'rgba(59,130,246,.12)'] };
        const [c, bg] = map[s] || ['var(--wk-text-muted)', 'var(--wk-bg-strip)'];
        return `<span style="font-size:.66rem;font-weight:700;padding:2px 8px;border-radius:20px;color:${c};background:${bg};white-space:nowrap">${escapeHtml(s || '–')}</span>`;
    };
    const shiftRow = (r, accentDate) => `
        <div style="display:flex;align-items:center;gap:12px;padding:10px 0;border-bottom: 1px solid var(--wk-border,var(--md-sys-color-primary-container))">
            <div style="width:42px;text-align:center;flex-shrink:0">
                <div style="font-size:1.1rem;font-weight:800;color:${accentDate ? 'var(--wk-accent)' : 'var(--wk-text)'};line-height:1">${new Date(r.datum).getDate()}</div>
                <div style="font-size:.6rem;color:var(--wk-text-muted);text-transform:uppercase;font-weight:700">${new Date(r.datum).toLocaleDateString('de-DE', { month: 'short' })}</div>
            </div>
            <div style="flex:1;min-width:0">
                <div style="font-size:.85rem;font-weight:600;color:var(--wk-text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis">${escapeHtml(r.kunde || r.objekt || 'Einsatz')}</div>
                <div style="font-size:.72rem;color:var(--wk-text-muted)">${r.objekt && r.kunde ? escapeHtml(r.objekt) + ' · ' : ''}${r.start ? r.start + (r.ende ? '–' + r.ende : '') + ' Uhr' : ''}</div>
            </div>
            <div style="text-align:right;flex-shrink:0;display:flex;flex-direction:column;align-items:flex-end;gap:3px">
                ${r.stunden != null ? `<div style="font-size:.82rem;font-weight:700;color:var(--wk-text)">${num(r.stunden)} Std.</div>` : ''}
                ${r.status ? statusPill(r.status) : ''}
            </div>
        </div>`;

    const kpiHtml = `
        <div class="wk-absence-stats">
            <div class="wk-absence-stat"><div class="wk-absence-stat-value">${num(k.shifts_total)}</div><div class="wk-absence-stat-label">Einsätze gesamt</div></div>
            <div class="wk-absence-stat paid"><div class="wk-absence-stat-value">${num(k.hours_total)}</div><div class="wk-absence-stat-label">Stunden geleistet</div></div>
            <div class="wk-absence-stat vacation"><div class="wk-absence-stat-value">${num(k.month_shifts)}</div><div class="wk-absence-stat-label">Einsätze diesen Monat</div></div>
            <div class="wk-absence-stat remaining"><div class="wk-absence-stat-value">${num(k.month_hours)}</div><div class="wk-absence-stat-label">Std. diesen Monat</div></div>
            <div class="wk-absence-stat"><div class="wk-absence-stat-value" style="color:var(--wk-accent)">${num(k.upcoming)}</div><div class="wk-absence-stat-label">Kommende Einsätze</div></div>
        </div>`;

    const tenureHtml = k.first_datum
        ? `<div style="font-size:.74rem;color:var(--wk-text-muted);margin:4px 2px 16px">${wkIcon('info', 'color:var(--wk-accent);font-size:14px;vertical-align:-2px')} Erster Einsatz am <strong>${fmtD(k.first_datum)}</strong>${k.last_datum ? ` · zuletzt im Einsatz am <strong>${fmtD(k.last_datum)}</strong>` : ''} · <strong>${num(k.confirmed)}</strong> bestätigte Einsätze</div>`
        : '';

    const barsHtml = monthly.map(m => {
        const h = Math.round(((m.hours || 0) / maxHours) * 100);
        return `
            <div style="flex:1;display:flex;flex-direction:column;align-items:center;gap:6px;min-width:0">
                <div style="font-size:.68rem;font-weight:700;color:var(--wk-text)">${m.hours ? num(m.hours) : ''}</div>
                <div style="width:100%;max-width:44px;height:120px;display:flex;align-items:flex-end">
                    <div title="${m.shifts} Einsätze · ${num(m.hours)} Std." style="width:100%;height:${Math.max(2, h)}%;background: linear-gradient(180deg,var(--wk-accent),color-mix(in srgb, var(--md-sys-color-primary) 50%, transparent));border-radius:6px 6px 0 0;transition:height .5s ease"></div>
                </div>
                <div style="font-size:.66rem;color:var(--wk-text-muted);font-weight:600;text-transform:capitalize">${monthLabel(m.ym)}</div>
            </div>`;
    }).join('');
    const chartCard = `
        <div class="wk-data-card" style="padding:20px;margin-bottom:16px">
            <div style="font-size:.72rem;font-weight:700;color:var(--wk-text-muted);text-transform:uppercase;letter-spacing:.5px;margin-bottom:18px">${wkIcon('bar_chart', 'color:var(--wk-accent);font-size:15px;vertical-align:-3px')} Geleistete Stunden – letzte ${monthly.length} Monate</div>
            <div style="display:flex;gap:8px;align-items:flex-end">${barsHtml || '<div style="color:var(--wk-text-muted);font-size:.8rem">Keine Daten</div>'}</div>
        </div>`;

    const topCard = topK.length ? `
        <div class="wk-data-card" style="padding:20px;margin-bottom:16px">
            <div style="font-size:.72rem;font-weight:700;color:var(--wk-text-muted);text-transform:uppercase;letter-spacing:.5px;margin-bottom:14px">${wkIcon('domain', 'color:var(--wk-accent);font-size:15px;vertical-align:-3px')} Häufigste Einsatzorte</div>
            ${topK.map(t => {
                const pct = Math.round((t.shifts / topK[0].shifts) * 100);
                return `
                <div style="margin-bottom:12px">
                    <div style="display:flex;justify-content:space-between;font-size:.82rem;margin-bottom:4px;gap:10px">
                        <span style="font-weight:600;color:var(--wk-text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis">${escapeHtml(t.name)}</span>
                        <span style="color:var(--wk-text-muted);font-weight:600;white-space:nowrap">${t.shifts} Einsätze · ${num(t.hours)} Std.</span>
                    </div>
                    <div style="background:var(--wk-bg-strip);border-radius:6px;height:8px;overflow:hidden"><div style="height:100%;width:${pct}%;background:var(--wk-accent);border-radius:6px"></div></div>
                </div>`;
            }).join('')}
        </div>` : '';

    const recentRows = recent.length ? recent.map(r => shiftRow(r, false)).join('')
        : `<div class="wk-empty" style="padding:30px">${wkIcon('history')}<p>Keine vergangenen Einsätze</p></div>`;
    const upcomingRows = upcoming.length ? upcoming.map(r => shiftRow(r, true)).join('')
        : `<div class="wk-empty" style="padding:30px">${wkIcon('calendar_today')}<p>Keine kommenden Einsätze</p></div>`;

    const listsHtml = `
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:16px">
            <div class="wk-data-card" style="padding:20px">
                <div style="font-size:.72rem;font-weight:700;color:var(--wk-text-muted);text-transform:uppercase;letter-spacing:.5px;margin-bottom:6px">${wkIcon('history', 'color:var(--wk-accent);font-size:15px;vertical-align:-3px')} Letzte Aktivität</div>
                ${recentRows}
            </div>
            <div class="wk-data-card" style="padding:20px">
                <div style="font-size:.72rem;font-weight:700;color:var(--wk-text-muted);text-transform:uppercase;letter-spacing:.5px;margin-bottom:6px">${wkIcon('calendar_today', 'color:var(--wk-accent);font-size:15px;vertical-align:-3px')} Kommende Einsätze</div>
                ${upcomingRows}
            </div>
        </div>`;

    container.innerHTML = kpiHtml + tenureHtml + chartCard + topCard + listsHtml;
}

// ============================================================
// PHOTO UPLOAD
// ============================================================
async function wkUploadPhoto(dienstNr) {
    const fileInput = document.getElementById('wkPhotoInput');
    const file = fileInput.files[0];
    if (!file) return;

    const allowed = ['image/jpeg', 'image/png', 'image/webp'];
    if (!allowed.includes(file.type)) { showToast('Nur JPG, PNG oder WebP erlaubt', 'error'); fileInput.value = ''; return; }
    if (file.size > 5 * 1024 * 1024) { showToast('Max 5 MB', 'error'); fileInput.value = ''; return; }

    const formData = new FormData();
    formData.append('dienst_nr', dienstNr);
    formData.append('foto', file);

    try {
        const result = await apiUpload(WK_API.uploadPhoto, formData);
        if (result.success) {
            showToast('Foto hochgeladen');
            wkOpenProfile(dienstNr);
        } else {
            showToast(result.error || 'Upload fehlgeschlagen', 'error');
        }
    } catch (e) {
        showToast('Upload fehlgeschlagen', 'error');
    }
    fileInput.value = '';
}

// ============================================================