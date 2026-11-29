// Documents Tab
// ============================================================
async function wkLoadDocs(dienstNr, loaded) {
    const container = document.getElementById('tab-dokumente');
    if (!container) return;

    // The profile passes the worker it just fetched; reloads fetch fresh.
    const w = loaded || await apiGet(WK_API.show(dienstNr));
    const docs = w?.dokumente || [];
    const requests = await apiGet(WK_API.renewals);
    const ownRequests = Array.isArray(requests) ? requests.filter(r => r.dienst_nr === dienstNr && r.status !== 'genehmigt') : [];
    const completedRequests = Array.isArray(requests) ? requests.filter(r => r.dienst_nr === dienstNr && r.status === 'genehmigt').slice(0, 5) : [];
    document.getElementById('wkTabCountDocs').textContent = docs.length;

    container.innerHTML = `
        <div class="wk-docs-upload wk-docs-upload--file">
            <div class="wk-docs-upload-heading">
                <span class="wk-docs-upload-icon">${wkIcon('picture_as_pdf')}</span>
                <div><strong>Dokument hochladen</strong><span>PDF-Datei · maximal 10 MB</span></div>
            </div>
            <div class="wk-docs-upload-grid wk-docs-upload-grid--file">
                <div class="form-group">
                    <md-outlined-text-field id="wkDocTitel" label="Titel *" placeholder="z.B. Arbeitsvertrag, ID..." style="width:100%"></md-outlined-text-field>
                </div>
                <div class="form-group">
                    <md-outlined-select id="wkDocTyp" label="Typ" style="width:100%">
                        <md-select-option value="" selected><div slot="headline">— allgemein —</div></md-select-option>
                        ${['Arbeitsvertrag','Personalausweis','Steuer-ID','SV-Nummer','Krankenkassen-Bescheinigung','Bankverbindung','Lohnabrechnung','Sonstiges'].map(t => `<md-select-option value="${t}"><div slot="headline">${t}</div></md-select-option>`).join('')}
                    </md-outlined-select>
                </div>
                <div class="form-group">
                    <md-outlined-text-field type="date" id="wkDocAblauf" label="Ablaufdatum" style="width:100%"></md-outlined-text-field>
                </div>
                <div class="form-group wk-docs-upload-file">
                    ${uiFilePicker({ id: 'wkDocFile', label: 'PDF-Datei *', accept: '.pdf,application/pdf', buttonLabel: 'PDF auswählen', cls: 'wk-doc-file-picker' })}
                </div>
                <div class="wk-docs-upload-submit">
                    <md-filled-button onclick="wkUploadDoc(${hmsJsStr(dienstNr)})"><md-icon slot="icon">cloud_upload</md-icon>Hochladen</md-filled-button>
                </div>
            </div>
        </div>
        <div class="wk-docs-upload" style="margin-top:12px">
            <strong>Dokument beim Mitarbeiter anfordern</strong>
            <div class="wk-docs-upload-grid" style="margin-top:10px">
                <md-outlined-text-field id="wkRequestTitel" label="Dokumenttitel *" placeholder="z. B. Führungszeugnis" style="width:100%"></md-outlined-text-field>
                <md-outlined-text-field id="wkRequestNachricht" label="Nachricht (optional)" style="width:100%"></md-outlined-text-field>
                <md-filled-tonal-button onclick="wkRequestNewDoc(${hmsJsStr(dienstNr)})"><md-icon slot="icon">send</md-icon>Anfordern</md-filled-tonal-button>
            </div>
            ${ownRequests.length ? `<div style="margin-top:12px">${ownRequests.map(r => `
                <div class="wk-cl-item">
                    <div class="wk-cl-body"><strong>${escapeHtml(r.titel)}</strong> · ${escapeHtml(r.status)}${r.nachricht ? `<div class="wk-cl-meta">${escapeHtml(r.nachricht)}</div>` : ''}</div>
                    ${r.status === 'hochgeladen' ? `
                        <md-outlined-button onclick="wkOpenRenewalFile(${r.id})">Ansehen</md-outlined-button>
                        <md-filled-tonal-button onclick="wkApproveDocRenewal(${r.id},${hmsJsStr(r.ablaufdatum_neu || '')},'${hmsFileArg(dienstNr)}',${r.dokument_id || 'null'})">Prüfen</md-filled-tonal-button>
                        <md-outlined-button onclick="wkRejectDocRenewal(${r.id},'${hmsFileArg(dienstNr)}')">Ablehnen</md-outlined-button>` : ''}
                    ${r.status === 'angefordert' || r.status === 'abgelehnt' ? `<md-outlined-button onclick="wkResendDocRenewal(${r.id})">Erinnern</md-outlined-button>` : ''}
                    <md-outlined-button onclick="wkOpenRenewalLog(${r.id})">Verlauf</md-outlined-button>
                </div>`).join('')}</div>` : ''}
        </div>
        ${completedRequests.length ? `<div class="wk-docs-upload" style="margin-top:12px">
            <strong>Erneuerungsverlauf</strong>
            <div style="margin-top:12px">${completedRequests.map(r => `
                <div class="wk-cl-item">
                    <div class="wk-cl-body"><strong>${escapeHtml(r.titel)}</strong> · genehmigt<div class="wk-cl-meta">${r.geprueft_am ? formatDateTimeLocal(r.geprueft_am) : ''}${r.geprueft_von ? ' · ' + escapeHtml(r.geprueft_von) : ''}</div></div>
                    <md-outlined-button onclick="wkOpenRenewalLog(${r.id})">Verlauf</md-outlined-button>
                </div>`).join('')}</div>
        </div>` : ''}
        <div class="wk-docs-grid">
            ${docs.length ? docs.map(d => wkDocCardHtml(d, dienstNr)).join('') : `<div class="wk-empty" style="grid-column:1/-1">${wkIcon('picture_as_pdf')}<p>Noch keine Dokumente</p></div>`}
        </div>
    `;

    // Lazy-load PDF/image thumbnails for the freshly rendered cards.
    if (typeof hydrateSecureThumbs === 'function') hydrateSecureThumbs(container);
}

async function wkRequestNewDoc(dienstNr) {
    const titel = document.getElementById('wkRequestTitel')?.value.trim();
    if (!titel) { showToast('Dokumenttitel eingeben', 'warning'); return; }
    const result = await apiPost(WK_API.renewals + '/request', {
        dienst_nr: dienstNr, titel, nachricht: document.getElementById('wkRequestNachricht')?.value.trim() || null,
    });
    if (result?.success) { showToast('Dokument angefordert'); wkLoadDocs(dienstNr); }
    else showToast(result?.error || 'Anfrage fehlgeschlagen', 'error');
}

async function wkOpenRenewalFile(id) {
    wkOpenProtectedPdf(WK_API.renewals + '/' + id + '/file');
}

async function wkOpenProtectedPdf(url) {
    const tab = window.open('', '_blank');
    try {
        const response = await fetch(url, { headers: getAuthHeaders() });
        if (!response.ok) throw new Error('Dokument konnte nicht geladen werden');
        const url = URL.createObjectURL(await response.blob());
        if (tab) tab.location.href = url;
        else window.open(url, '_blank');
        setTimeout(() => URL.revokeObjectURL(url), 60000);
    } catch (e) {
        tab?.close();
        showToast(e.message, 'error');
    }
}

async function wkOpenDocVersions(id) {
    openWorkersDialog('Frühere Dokumentversionen', `${wkSpinner()} Laden...`,
        '<md-text-button onclick="closeWorkersDialog()">Schließen</md-text-button>', true);
    const versions = await apiGet(WK_API.docs + '/' + id + '/versions').catch(() => null);
    const body = document.getElementById('workersDialogBody');
    if (!body) return;
    if (!Array.isArray(versions)) {
        body.innerHTML = `<div class="wk-empty">Versionen konnten nicht geladen werden</div>`; return;
    }
    body.innerHTML = versions.length ? `
        <p style="color:var(--wk-text-muted);font-size:0.85rem">Frühere PDFs liegen geschützt außerhalb des öffentlichen Upload-Verzeichnisses. Nur berechtigte Personalnutzer können sie öffnen.</p>
        <div class="wk-cl-list">${versions.map(v => `
            <div class="wk-cl-item">
                ${wkIcon('history')}
                <div class="wk-cl-body">
                    <div class="wk-cl-title">${escapeHtml(v.titel)}</div>
                    <div class="wk-cl-meta">Archiviert: ${formatDateTimeLocal(v.archiviert_am)} · Ablauf: ${v.ablaufdatum ? formatDate(v.ablaufdatum) : 'ohne'} · durch ${escapeHtml(v.archiviert_von || '—')}</div>
                </div>
                <md-outlined-button onclick="wkOpenProtectedPdf(WK_API.docs + '/${id}/versions/${v.id}/file')">PDF ansehen</md-outlined-button>
            </div>`).join('')}</div>` : `<div class="wk-empty">${wkIcon('history')}<p>Noch keine früheren Versionen vorhanden</p></div>`;
}

function wkDocCardHtml(doc, dienstNr) {
    const sizeKB = doc.dateigroesse ? (doc.dateigroesse / 1024).toFixed(0) : '?';
    const date = doc.hochgeladen_am ? doc.hochgeladen_am.substring(0, 10) : '';
    const expiry = wkDocExpiryStatus(doc.ablaufdatum);

    let expiryBadge = '', expiryText = '';
    if (expiry) {
        expiryBadge = `<div class="wk-doc-expiry-badge ${expiry.status}" title="${expiry.label}">${wkIcon(expiry.icon, 'font-size:14px')}</div>`;
        expiryText = `<span class="wk-doc-expiry-text ${expiry.status}">${wkIcon(expiry.icon, 'font-size:11px;vertical-align:-2px')} ${expiry.label}</span>`;
    }

    // Thumbnail endpoint is auth-gated, so the card carries
    // data-thumb-url and gets lazy-loaded via hydrateSecureThumbs().
    const thumbUrl = WK_API_BASE + '/worker-documents/' + doc.id + '/thumb';

    return `
        <div class="wk-doc-card">
            <div class="wk-doc-thumb doc-thumb" data-thumb-url="${escapeHtml(thumbUrl)}" onclick="wkOpenDoc(${doc.id})">
                ${wkIcon('picture_as_pdf')}
                <span>PDF</span>
                ${expiryBadge}
            </div>
            <div class="wk-doc-info">
                <div class="wk-doc-title" title="${escapeHtml(doc.titel)}">${escapeHtml(doc.titel)}</div>
                <div class="wk-doc-meta">
                    ${doc.dok_typ ? `<span style="color:var(--wk-accent);font-weight:600">${escapeHtml(doc.dok_typ)}</span>` : ''}
                    <span>${sizeKB} KB · ${formatDate(date)}</span>
                    ${expiryText}
                </div>
            </div>
            <div class="wk-doc-actions">
                <md-icon-button onclick="wkOpenDocVersions(${doc.id})" title="Frühere Versionen (geschützt)"><md-icon>history</md-icon></md-icon-button>
                <md-icon-button onclick="wkRequestDocRenewal(${hmsJsStr(dienstNr)},${doc.id},${hmsJsStr(doc.titel)},true)" title="Erneuerung jetzt anfordern"><md-icon>send</md-icon></md-icon-button>
                <md-icon-button onclick="wkEditDoc(${doc.id},${hmsJsStr(doc.titel)},${hmsJsStr(doc.ablaufdatum || '')},${hmsJsStr(dienstNr)},${hmsJsStr(doc.dok_typ || '')})" title="Bearbeiten"><md-icon>edit</md-icon></md-icon-button>
                <md-icon-button onclick="hmsOpenFile('${hmsFileArg(doc.dateipfad)}')" title="Anzeigen"><md-icon>visibility</md-icon></md-icon-button>
                <md-icon-button onclick="hmsOpenFile('${hmsFileArg(doc.dateipfad)}', true)" title="Herunterladen"><md-icon>download</md-icon></md-icon-button>
                <md-icon-button style="--md-icon-button-icon-color:var(--wk-danger)" onclick="wkDeleteDoc(${doc.id},${hmsJsStr(dienstNr)})" title="Löschen"><md-icon>delete</md-icon></md-icon-button>
            </div>
        </div>
    `;
}

async function wkUploadDoc(dienstNr) {
    const titel = document.getElementById('wkDocTitel').value.trim();
    const dokTyp = document.getElementById('wkDocTyp').value;
    const ablauf = document.getElementById('wkDocAblauf').value;
    const fileInput = document.getElementById('wkDocFile');
    const file = fileInput.files[0];

    if (!titel) return showToast('Bitte Titel eingeben', 'error');
    if (!file) return showToast('Bitte PDF-Datei wählen', 'error');
    if (!file.name.toLowerCase().endsWith('.pdf')) return showToast('Nur PDF erlaubt', 'error');
    if (file.size > 10 * 1024 * 1024) return showToast('Maximal 10 MB', 'error');

    const formData = new FormData();
    formData.append('dienst_nr', dienstNr);
    formData.append('titel', titel);
    formData.append('dokument', file);
    if (dokTyp) formData.append('dok_typ', dokTyp);
    if (ablauf) formData.append('ablaufdatum', ablauf);

    try {
        const result = await apiUpload(WK_API.docs + '/upload', formData);
        if (result.success) {
            showToast('Dokument hochgeladen');
            wkLoadDocs(dienstNr);
            wkLoadChecklist(dienstNr);
        } else {
            showToast(result.error || 'Upload fehlgeschlagen', 'error');
        }
    } catch (e) {
        showToast('Upload fehlgeschlagen', 'error');
    }
}

function wkEditDoc(docId, titel, ablauf, dienstNr, dokTyp) {
    const body = `
        <div class="form-grid" style="grid-template-columns:1fr 1fr;gap:16px">
            <div class="form-group" style="grid-column:1/-1">
                <md-outlined-text-field id="wkEditDocTitel" label="Titel *" value="${escapeHtml(titel)}" style="width:100%"></md-outlined-text-field>
            </div>
            <div class="form-group">
                <md-outlined-select id="wkEditDocTyp" label="Typ" style="width:100%">
                    <md-select-option value="" ${!dokTyp ? 'selected' : ''}><div slot="headline">— allgemein —</div></md-select-option>
                    ${['Arbeitsvertrag','Personalausweis','Steuer-ID','SV-Nummer','Krankenkassen-Bescheinigung','Bankverbindung','Lohnabrechnung','Sonstiges'].map(t => `<md-select-option value="${t}" ${dokTyp === t ? 'selected' : ''}><div slot="headline">${t}</div></md-select-option>`).join('')}
                </md-outlined-select>
            </div>
            <div class="form-group">
                <md-outlined-text-field type="date" id="wkEditDocAblauf" label="Ablaufdatum" value="${ablauf}" style="width:100%"></md-outlined-text-field>
            </div>
        </div>
    `;
    const footer = `<md-text-button onclick="closeWorkersDialog()">Abbrechen</md-text-button><md-filled-button onclick="wkSaveDocEdit(${docId},${hmsJsStr(dienstNr)})" style="--md-filled-button-container-color:var(--wk-accent)">Speichern</md-filled-button>`;
    openWorkersDialog('Dokument bearbeiten', body, footer);
}

async function wkSaveDocEdit(docId, dienstNr) {
    const titel = document.getElementById('wkEditDocTitel').value.trim();
    const dokTyp = document.getElementById('wkEditDocTyp').value;
    const ablauf = document.getElementById('wkEditDocAblauf').value || null;
    if (!titel) return showToast('Titel erforderlich', 'error');
    const result = await apiPost(WK_API.docs + '/update', { id: docId, titel, dok_typ: dokTyp, ablaufdatum: ablauf });
    if (result.success) {
        closeWorkersDialog();
        showToast('Aktualisiert');
        wkLoadDocs(dienstNr);
        wkLoadChecklist(dienstNr);
    } else showToast(result.error || 'Fehler', 'error');
}

// Open the worker doc in a new tab via the legacy /serve endpoint
// (kept for backward compat — the eye/download buttons still use it).
function wkOpenDoc(docId) {
    const card = document.querySelector('.wk-doc-card [data-thumb-url*="/' + docId + '/thumb"]');
    const link = card?.parentElement?.querySelector('.wk-doc-actions md-icon-button[title="Anzeigen"]');
    if (link) link.click();
}
window.wkOpenDoc = wkOpenDoc;

async function wkDeleteDoc(docId, dienstNr) {
    if (!await mdConfirm('Dokument und gespeicherte frühere Versionen wirklich löschen?', { title: 'Dokument löschen', confirmLabel: 'Löschen' })) return;
    const result = await apiPost(WK_API.docs + '/delete', { id: docId });
    if (result.success) {
        showToast('Gelöscht');
        wkLoadDocs(dienstNr);
        wkLoadChecklist(dienstNr);
    } else showToast(result.error || 'Fehler', 'error');
}

// ============================================================
// Compliance Checklist Tab
// ============================================================
async function wkLoadChecklist(dienstNr) {
    const container = document.getElementById('tab-compliance');
    if (!container) return;

    let data;
    try {
        data = await apiGet(WK_API.checklist(dienstNr));
    } catch (e) {
        container.innerHTML = `<div class="wk-empty">${wkIcon('warning')}<p>Fehler beim Laden</p></div>`;
        return;
    }

    if (!data || !data.checklist) {
        container.innerHTML = `<div class="wk-empty">${wkIcon('warning')}<p>Keine Daten</p></div>`;
        return;
    }

    const sm = data.summary;
    const items = data.checklist;

    const summaryHtml = `
        <div class="wk-checklist-summary">
            <span class="wk-cl-pill wk-cl-ok">${wkIcon('check_circle', 'font-size:13px')} ${sm.ok} OK</span>
            ${sm.expiring > 0 ? `<span class="wk-cl-pill wk-cl-expiring">${wkIcon('hourglass_top', 'font-size:13px')} ${sm.expiring} läuft ab</span>` : ''}
            ${sm.expired > 0 ? `<span class="wk-cl-pill wk-cl-expired">${wkIcon('error', 'font-size:13px')} ${sm.expired} abgelaufen</span>` : ''}
            ${sm.missing > 0 ? `<span class="wk-cl-pill wk-cl-missing">${wkIcon('radio_button_unchecked', 'font-size:13px')} ${sm.missing} fehlt</span>` : ''}
            <span class="wk-cl-pill" style="margin-left:auto;background:var(--wk-bg-strip);color:var(--wk-text-muted)">${wkIcon('list', 'font-size:13px')} ${sm.ok} / ${sm.total_required} erfüllt</span>
        </div>
    `;

    const itemsHtml = items.map(item => {
        const stMap = {
            ok:       { icon: 'check_circle', label: 'Gültig' },
            expiring: { icon: 'hourglass_top', label: 'Läuft bald ab' },
            expired:  { icon: 'error', label: 'Abgelaufen' },
            missing:  { icon: 'radio_button_unchecked', label: 'Fehlt' },
        }[item.status] || { icon: 'radio_button_unchecked', label: '–' };

        const validUntil = item.doc?.ablaufdatum ? new Date(item.doc.ablaufdatum).toLocaleDateString('de-DE') : null;

        return `
            <div class="wk-cl-item ${item.status}">
                <span class="material-symbols-outlined wk-cl-icon ${item.status}">${stMap.icon}</span>
                <div class="wk-cl-body">
                    <div class="wk-cl-title">${escapeHtml(item.dok_typ)}</div>
                    <div class="wk-cl-meta">
                        ${stMap.label}${validUntil ? ` · Gültig bis: <strong>${validUntil}</strong>` : ''}
                        ${item.doc ? ` · ${escapeHtml(item.doc.titel)}` : ''}
                    </div>
                </div>
                <div class="wk-cl-actions">
                    ${item.doc
                        ? `<md-icon-button onclick="hmsOpenFile('${hmsFileArg(item.doc.dateipfad)}')"><md-icon>visibility</md-icon></md-icon-button>`
                        : `<md-outlined-button onclick="wkSwitchToDocsAndPrefill(${hmsJsStr(item.dok_typ)})"><md-icon slot="icon">upload</md-icon>Hochladen</md-outlined-button>`}
                </div>
            </div>
        `;
    }).join('');

    container.innerHTML = summaryHtml + '<div class="wk-cl-list">' + itemsHtml + '</div>';
}

function wkSwitchToDocsAndPrefill(dokTyp) {
    const tab = document.querySelector('.wk-tab[data-tab="dokumente"]');
    if (tab) wkSwitchTab(tab);
    setTimeout(() => {
        const sel = document.getElementById('wkDocTyp');
        const titel = document.getElementById('wkDocTitel');
        if (sel) sel.value = dokTyp;
        if (titel && !titel.value) titel.value = dokTyp;
    }, 100);
}

// ============================================================