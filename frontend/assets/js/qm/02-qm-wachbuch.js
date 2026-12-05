/* ============================================
   QM 02 — Wachbuch page (#qm_wachbuch)
   Reiter "Leitstand · alle Objekte" (start) and "Wachbuchblätter · je Objekt"
   (Steckbrief, months → days → complete day log 06:00–06:00).
   ============================================ */

const QM_WB_TABS = [['leitstand', 'monitor_heart', 'Leitstand · alle Objekte'], ['blaetter', 'menu_book', 'Wachbuchblätter · je Objekt']];
let _qmWbTimer = null;

async function renderQmWachbuch() {
    qmTagDialogSchliessen();
    const content = document.getElementById('content');
    try { await qmLoadOpt(true); } catch (e) {
        content.innerHTML = qmEmpty('error', e.message, `<md-filled-button onclick="renderQmWachbuch()">Erneut versuchen</md-filled-button>`);
        return;
    }
    const p = qmParams();
    if (p.get('obj')) { qm.wb.tab = 'blaetter'; qm.wb.obj = p.get('obj'); qm.wb.tag = p.get('datum') || ''; qm.wb.monat = qm.wb.tag.slice(0, 7); }
    else if (p.get('view') === 'leitstand') qm.wb.tab = 'leitstand';
    document.getElementById('pageTitle').textContent = qmLabel();
    content.innerHTML = `
        <div class="crm-page qm-page">
            ${qmTabs('qmWbSetTab', QM_WB_TABS, qm.wb.tab)}
            <div id="qmWbBody"></div>
        </div>`;
    qmWire(content);
    qmWbRender();
    clearInterval(_qmWbTimer);
    _qmWbTimer = setInterval(() => {
        if (currentPage !== 'qm_wachbuch') return clearInterval(_qmWbTimer);
        if (qm.wb.tab === 'leitstand' && !document.getElementById('modalOverlay')?.classList.contains('active')) qmLeitstandLaden();
    }, 60000);
}

function qmWbSetTab(v) {
    qmTagDialogSchliessen();
    qm.wb.tab = v;
    document.querySelectorAll('[data-qm-tabs="qmWbSetTab"] md-primary-tab').forEach(t => { t.active = t.dataset.v === v; });
    qmWbRender();
}
function qmWbRender() { return qm.wb.tab === 'blaetter' ? qmBlaetterRender() : qmLeitstandRender(); }

/** From the Leitstand / a notification straight to one Objekt + day. */
function qmWbOeffne(objId, datum) {
    qmTagDialogSchliessen();
    qm.wb.obj = objId; qm.wb.tag = datum || ''; qm.wb.monat = qm.wb.tag.slice(0, 7);
    if (currentPage !== 'qm_wachbuch') {
        window._pageParams = new URLSearchParams({ obj: objId });
        if (datum) window._pageParams.set('datum', datum);
        return loadPage('qm_wachbuch');
    }
    qmWbSetTab('blaetter');
}

// ============================================
// LEITSTAND
// ============================================
function qmLeitstandRender() {
    const body = document.getElementById('qmWbBody');
    body.innerHTML = `
        <div class="data-bento" id="qmLsBento"></div>
        <div class="data-table-card"><div id="qmLsRows">${qmLoading()}</div></div>
        <div class="crm-card qm-mt"><div class="crm-card-title">${qmIcon('notification_important')} Offene Vorkommnisse &amp; Alarme</div><div id="qmLsVk"></div></div>`;
    qmLeitstandLaden();
}

async function qmLeitstandLaden() {
    const seq = ++qm.seq;
    const r = await qmGet(QM_API + '/wachbuch/leitstand');
    if (seq !== qm.seq || qm.wb.tab !== 'leitstand') return;
    const rows = document.getElementById('qmLsRows');
    if (!rows) return;
    if (!r.ok) { rows.innerHTML = qmFehlerBox(r, 'qmLeitstandLaden()'); return; }
    const o = r.data.objekte || [];
    const sum = k => o.reduce((s, x) => s + (Array.isArray(x[k]) ? x[k].length : (+x[k] || 0)), 0);
    qmPaint(document.getElementById('qmLsBento'), [
        qmTile({ hero: true, cls: 'bento-tile-total', icon: 'shield_person', label: 'Im Dienst', n: sum('im_dienst'), foot: `<span class="bento-foot-pill">${o.length} Objekte mit ${qmE(qmLabel())}</span>` }),
        qmTile({ cls: sum('fehlende_checkins') ? 'bento-tile-warn crm-tile-amber' : '', icon: 'person_off', label: 'Fehlende Check-ins', n: sum('fehlende_checkins') }),
        qmTile({ cls: sum('vorkommnisse_offen') ? 'bento-tile-warn crm-tile-red' : '', icon: 'report', label: 'Offene Vorkommnisse', n: sum('vorkommnisse_offen') }),
        qmTile({ cls: sum('alarm_offen') ? 'bento-tile-warn crm-tile-red' : '', icon: 'e911_emergency', label: 'Offene Alarme', n: sum('alarm_offen') }),
        qmTile({ icon: 'edit_note', label: 'Einträge seit ' + (r.data.tag_beginn || '06:00'), n: sum('eintraege_heute') }),
    ].join('') + (r.data.modul_aktiv === false ? `<div class="crm-banner crm-banner-amber qm-banner-wide">${qmIcon('power_settings_new')} Das ${qmE(qmLabel())} ist für die Firma ausgeschaltet: Es entstehen keine neuen Einträge. Einschalten unter <a href="#" onclick="loadPage('einstellungen?tab=qualitaet');return false">Einstellungen › Qualität</a>.</div>` : ''));

    qmPaint(rows, o.length ? `<div class="table-container"><table class="crm-table qm-table">
        <thead><tr><th>Objekt</th><th>Im Dienst</th><th class="crm-num">Geplant heute</th><th>Fehlende Check-ins</th><th class="crm-num">Vorkommnisse</th><th class="crm-num">Einträge</th><th>Letzter Eintrag</th></tr></thead>
        <tbody>${o.map(x => `<tr class="crm-row" onclick="qmWbOeffne('${qmE(x.obj_id)}')">
            <td><strong>${qmE(x.objektname)}</strong><div class="crm-sub">${qmE(x.kundenname || '')}</div></td>
            <td>${x.im_dienst.length ? x.im_dienst.map(w => `<span class="qm-badge qm-ok">${qmIcon('circle', 'font-size:9px')} ${qmE(w.name)}${w.status === 'pause' ? ' (Pause)' : ''}</span>`).join(' ') : '<span class="crm-muted">niemand</span>'}</td>
            <td class="crm-num">${x.geplant_heute}</td>
            <td>${x.fehlende_checkins.length ? x.fehlende_checkins.map(w => qmBadge(w.name + ' (' + w.plan + ')', 'warn')).join(' ') : '–'}</td>
            <td class="crm-num">${x.alarm_offen ? qmBadge(x.alarm_offen + ' Alarm', 'err') + ' ' : ''}${x.vorkommnisse_offen ? qmBadge(x.vorkommnisse_offen, 'err') : '0'}</td>
            <td class="crm-num">${x.eintraege_heute}</td>
            <td>${x.letzter_eintrag ? qmE(qmTime(x.letzter_eintrag)) : '–'}</td>
        </tr>`).join('')}</tbody></table></div>`
        : qmEmpty('menu_book', `Für kein Objekt ist das ${qmLabel()} aktiv. Aktivieren unter Qualitätsmanagement › Objekte & Dienstanweisungen.`));

    const vk = r.data.vorkommnisse || [];
    qmPaint(document.getElementById('qmLsVk'), vk.length ? vk.map(e => `
        <div class="qm-vk ${e.art === 'alarm' ? 'qm-vk-alarm' : ''}">
            <div class="qm-vk-main" onclick="qmWbOeffne('${qmE(e.obj_id)}','${qmE(e.datum)}')">
                <div><strong>${qmE(e.art_label)}</strong> · ${qmE(e.objektname)} · ${qmE(qmDT(e.zeit))}${e.ort ? ' · ' + qmE(e.ort) : ''}</div>
                <div class="crm-sub">${qmE(e.text || '')}${e.erfasst_von ? ' — ' + qmE(e.erfasst_von) : ''}</div>
            </div>
            <div class="crm-actions">
                ${qmCan('massnahme_bearbeiten') ? `<md-outlined-button onclick="qmMnNeu({quelle_typ:'wachbuch', quelle_id:'${e.id}', obj_id:'${qmE(e.obj_id)}', titel:${qmE(JSON.stringify((e.art_label + ': ' + (e.text || '')).slice(0, 200)))}})"><md-icon slot="icon">add_task</md-icon>Maßnahme anlegen</md-outlined-button>` : ''}
                ${qmCan('wachbuch_eintrag') ? `<md-filled-tonal-button onclick="qmVkErledigt(${e.id})"><md-icon slot="icon">done</md-icon>Erledigt</md-filled-tonal-button>` : ''}
            </div>
        </div>`).join('') : `<div class="crm-muted crm-pad">${qmIcon('check_circle')} Keine offenen Vorkommnisse</div>`);
}

async function qmVkErledigt(id, offen = false) {
    const r = await qmReq('POST', QM_API + '/wachbuch/eintraege/' + id + '/erledigt', { offen });
    if (qmFehler(r)) return;
    showToast(offen ? 'Wieder offen' : 'Als erledigt markiert');
    qm.wb.tab === 'leitstand' ? qmLeitstandLaden() : qmTagLaden(qm.wb.tag, true);
}

// ============================================
// WACHBUCHBLÄTTER
// ============================================
function qmBlaetterRender() {
    const body = document.getElementById('qmWbBody');
    const objekte = qm.opt.objekte || [];
    if (!qm.wb.obj) qm.wb.obj = (objekte.find(o => o.wachbuch_aktiv) || objekte[0] || {}).obj_id || '';
    body.innerHTML = `
        <div class="data-toolbar qm-wb-toolbar">
            <div class="data-toolbar-left">
                <md-outlined-select class="cust-bereich-select qm-obj-select" label="Objekt" id="qmWbObj">
                    ${objekte.map(o => `<md-select-option value="${qmE(o.obj_id)}" ${o.obj_id === qm.wb.obj ? 'selected' : ''}><div slot="headline">${qmE(o.objektname)}${o.wachbuch_aktiv ? '' : ' (inaktiv)'}</div><div slot="supporting-text">${qmE(o.kundenname || '')}</div></md-select-option>`).join('')}
                </md-outlined-select>
            </div>
            <div class="crm-toolbar-actions">
                ${qmCan('wachbuch_eintrag') && qm.wb.obj ? `<md-filled-button onclick="qmEintragDialog()"><md-icon slot="icon">edit_note</md-icon>Eintrag aus dem Büro</md-filled-button>` : ''}
            </div>
        </div>
        <div id="qmWbSteckbrief"></div>
        <div id="qmWbMonate">${qm.wb.obj ? qmLoading() : qmEmpty('domain', 'Keine Objekte im Zugriff.')}</div>`;
    document.getElementById('qmWbObj')?.addEventListener('change', e => {
        qmTagDialogSchliessen();
        qm.wb.obj = e.target.value; qm.wb.tag = ''; qm.wb.monat = '';
        qmBlaetterRender();
    });
    if (qm.wb.obj) qmObjektLaden();
}

async function qmObjektLaden() {
    const obj = qm.wb.obj;
    const box = document.getElementById('qmWbMonate');
    if (!box) return;
    const r = await qmGet(QM_API + '/wachbuch/objekte/' + encodeURIComponent(obj));
    if (obj !== qm.wb.obj || box !== document.getElementById('qmWbMonate')) return;
    if (!r.ok) { box.innerHTML = qmFehlerBox(r, 'qmObjektLaden()'); return; }
    const d = r.data, o = d.objekt || {}, cfg = d.einstellung || {}, da = d.dienstanweisung;
    qm.cache.wbCfg = cfg;
    qm.cache.wbObjName = o.objektname || 'Objekt';
    const adresse = [o.adresse, [o.plz, o.stadt].filter(Boolean).join(' ')].filter(Boolean).join(', ');
    const kontakt = [o.ansprechpartner, o.kontakt_telefon].filter(Boolean).join(' · ');
    document.getElementById('qmWbSteckbrief').innerHTML = `
        <section class="crm-card qm-steckbrief" aria-labelledby="qmWbObjTitel">
            <div class="qm-steckbrief-head">
                <div>
                    <span class="qm-wb-label">Objekt</span>
                    <h2 id="qmWbObjTitel">${qmE(o.objektname || 'Objekt')}</h2>
                    ${adresse ? `<p>${qmE(adresse)}</p>` : ''}
                </div>
                <div class="qm-wb-badges">
                    ${cfg.wachbuch_aktiv ? qmBadge(qmLabel() + ' aktiv', 'ok') : qmBadge(qmLabel() + ' nicht aktiv', 'warn')}
                    ${cfg.fotopflicht ? qmBadge('Fotopflicht') : ''}
                </div>
            </div>
            <dl class="qm-kv-grid">
                <div><dt class="qm-wb-label">Kunde</dt><dd>${qmE(o.kundenname || 'Nicht hinterlegt')}${kontakt ? `<div class="crm-sub">${qmE(kontakt)}</div>` : ''}</dd></div>
                <div><dt class="qm-wb-label">Objektleitung</dt><dd>${qmE(d.objektleiter || 'Nicht zugeordnet')}</dd></div>
                <div><dt class="qm-wb-label">Dienstanweisung</dt><dd>${da ? `<a href="${QM_API}/dienstanweisungen/${+da.id}/pdf" onclick="qmOpenPdf(this.getAttribute('href'));return false">Version ${qmE(da.version)} als PDF</a><div class="crm-sub">Gültig ab ${qmE(qmDate(da.gueltig_ab))}</div>` : 'Keine freigegeben'}</dd></div>
            </dl>
        </section>`;
    const monate = [...(d.monate || [])];
    const zielMonat = qm.wb.tag.slice(0, 7);
    if (zielMonat && !monate.some(m => m.monat === zielMonat)) monate.unshift({ monat: zielMonat, tage: 0, eintraege: 0, vorkommnisse: 0 });
    if (!monate.length) {
        qm.wb.monat = '';
        box.innerHTML = qmEmpty('menu_book', 'Für dieses Objekt sind noch keine Wachbuchblätter vorhanden.');
        return;
    }
    if (!monate.some(m => m.monat === qm.wb.monat)) {
        const letzterMitDaten = monate.find(m => +m.tage > 0 || +m.eintraege > 0);
        const aktuell = monate.find(m => m.monat === qm.opt?.wachbuch_tag?.slice(0, 7));
        qm.wb.monat = zielMonat || aktuell?.monat || letzterMitDaten?.monat || monate[0].monat;
    }
    box.innerHTML = monate.map(m => `
        <details class="crm-card qm-monat" data-monat="${m.monat}" ${m.monat === qm.wb.monat ? 'open' : ''}>
            <summary class="qm-monat-summary">
                <span class="qm-monat-icon" aria-hidden="true">${qmIcon('menu_book')}</span>
                <span class="qm-monat-copy"><strong>${qmE(qmMonatName(m.monat))}</strong>
                    <span class="qm-monat-meta">${m.tage} ${+m.tage === 1 ? 'Tag' : 'Tage'} · ${m.eintraege} ${+m.eintraege === 1 ? 'Eintrag' : 'Einträge'}${+m.vorkommnisse ? ' · ' + m.vorkommnisse + (+m.vorkommnisse === 1 ? ' Vorkommnis' : ' Vorkommnisse') : ''}</span>
                </span>
                <span class="qm-monat-action"><span class="qm-monat-show">Einträge anzeigen</span><span class="qm-monat-hide">Einträge ausblenden</span>
                    <span class="qm-monat-chevron" aria-hidden="true">${qmIcon('expand_more')}</span>
                </span>
            </summary>
            <div class="qm-tage" id="qmTage_${m.monat}"></div>
        </details>`).join('');
    box.querySelectorAll('details.qm-monat').forEach(det => {
        det.addEventListener('toggle', () => { if (det.open) { qm.wb.monat = det.dataset.monat; qmTageLaden(det.dataset.monat); } });
        if (det.open) qmTageLaden(det.dataset.monat);
    });
}

function qmMonatName(ym) {
    const [y, m] = ym.split('-').map(Number);
    return new Date(y, m - 1, 1).toLocaleDateString('de-DE', { month: 'long', year: 'numeric' });
}

const QM_TAG_STATUS = { geplant: ['geplant', 'info'], laeuft: ['läuft', 'ok'], abgeschlossen: ['abgeschlossen', ''], gegengezeichnet: ['gegengezeichnet', 'info'] };

async function qmTageLaden(monat) {
    const obj = qm.wb.obj;
    const box = document.getElementById('qmTage_' + monat);
    if (!box) return;
    if (!box.dataset.loaded) box.innerHTML = qmLoading();
    const r = await qmGet(QM_API + '/wachbuch/objekte/' + encodeURIComponent(obj) + '/tage?monat=' + monat);
    if (obj !== qm.wb.obj || box !== document.getElementById('qmTage_' + monat)) return;
    if (!r.ok) { box.innerHTML = qmFehlerBox(r, `qmTageLaden('${monat}')`); return; }
    const tage = r.data.tage || [];
    box.dataset.loaded = '1';
    box.innerHTML = tage.length ? qmKalenderHtml(monat, tage)
        : `<div class="crm-muted crm-pad">Für ${qmE(qmMonatName(monat))} sind für dieses Objekt keine Wachbuchblätter vorhanden. Andere Monate bleiben davon unberührt.</div>`;
    if (qm.wb.tag.startsWith(monat)) {
        if (qmTagDialog()?.open) qmTagLaden(qm.wb.tag, true);
        else qmTagOeffnen(qm.wb.tag);
    }
}

function qmKalenderHtml(monat, tage) {
    const [jahr, monatNr] = monat.split('-').map(Number);
    const offset = (new Date(jahr, monatNr - 1, 1).getDay() + 6) % 7;
    const byDate = new Map(tage.map(t => [t.datum, t]));
    const cells = Array.from({ length: new Date(jahr, monatNr, 0).getDate() }, (_, i) => {
        const datum = `${monat}-${String(i + 1).padStart(2, '0')}`;
        const t = byDate.get(datum);
        if (!t) return `<span class="qm-kalender-leer" aria-hidden="true">${i + 1}</span>`;
        const [label, tone = 'normal'] = QM_TAG_STATUS[t.status] || [''];
        const counts = `${+t.eintraege || 0} ${+t.eintraege === 1 ? 'Eintrag' : 'Einträge'}`;
        const summary = `${qmTagTitel(datum)}${t.team_geplant ? ' · Team zugewiesen' : ''} · ${counts}${label ? ' · ' + label : ''} · ${+t.fotos || 0} ${+t.fotos === 1 ? 'Foto' : 'Fotos'} · ${+t.vorkommnisse || 0} ${+t.vorkommnisse === 1 ? 'Vorkommnis' : 'Vorkommnisse'}`;
        return `<button type="button" class="qm-kalender-tag${t.team_geplant ? ' qm-kalender-besetzt' : ''}" id="qmKalenderTag_${datum}" aria-haspopup="dialog"
            aria-label="${qmE(summary)}" title="${qmE(summary)}" onclick="qmTagOeffnen('${datum}')">
            <strong>${i + 1}</strong>
            <span class="qm-kalender-status qm-kalender-status-${tone || 'normal'}" aria-hidden="true"></span>
            <small>${counts}</small>
        </button>`;
    });
    return `<div class="qm-kalender" role="group" aria-label="${qmE(qmMonatName(monat))}">
        ${['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'].map(w => `<span class="qm-kalender-wochentag" aria-hidden="true">${w}</span>`).join('')}
        ${'<span aria-hidden="true"></span>'.repeat(offset)}${cells.join('')}
    </div>`;
}

function qmTagTitel(datum) {
    return new Date(datum + 'T12:00:00').toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
}

function qmTagDialog() { return document.getElementById('qmWbTagDialog'); }

function qmTagDialogSchliessen() {
    const dlg = qmTagDialog();
    if (!dlg?.open) return;
    dlg.close();
    qmTagDialogAufraeumen(dlg);
}

function qmTagDialogAufraeumen(dlg) {
    dlg.remove();
    if (qm.wb.obj !== dlg.dataset.obj || qm.wb.tag !== dlg.dataset.tag) return;
    qm.wb.tag = '';
    qm.cache.tag = null;
    document.getElementById('qmKalenderTag_' + dlg.dataset.tag)?.focus({ preventScroll: true });
}

function qmTagOeffnen(datum) {
    qmTagDialogSchliessen();
    const objId = qm.wb.obj;
    qm.wb.tag = datum;
    qm.wb.monat = datum.slice(0, 7);
    const cfg = qm.cache.wbCfg || {};
    const mitBericht = cfg.bericht_pflicht && cfg.bericht_ab && datum >= cfg.bericht_ab.slice(0, 10);
    const dlg = document.createElement('dialog');
    dlg.id = 'qmWbTagDialog';
    dlg.className = 'qm-wb-dialog';
    Object.assign(dlg.dataset, { obj: objId, tag: datum });
    dlg.setAttribute('aria-labelledby', 'qmWbTagTitel');
    const tab = (id, label, icon, aktiv) => `<button type="button" role="tab" id="qmWbTab_${id}" aria-controls="qmWbPane_${id}"
        aria-selected="${aktiv}" tabindex="${aktiv ? 0 : -1}" data-wb-tab="${id}">${qmIcon(icon)} ${label}</button>`;
    const pdfUrl = `${QM_API}/wachbuch/objekte/${encodeURIComponent(objId)}/tag/${datum}/pdf`;
    dlg.innerHTML = `
        <header class="qm-wb-dialog-head">
            <div><span class="qm-wb-label">${qmE(qm.cache.wbObjName || 'Objekt')}</span><h2 id="qmWbTagTitel">${qmE(qmTagTitel(datum))}</h2></div>
            <md-icon-button aria-label="Schließen" autofocus onclick="qmTagDialogSchliessen()"><md-icon>close</md-icon></md-icon-button>
        </header>
        <div class="qm-wb-dialog-tabs" role="tablist" aria-label="Tagesansicht">
            ${tab('team', 'Geplantes Team', 'groups', true)}
            ${tab('log', 'Schichten &amp; Einträge', 'menu_book', false)}
            ${tab('pdf', 'Tagesbericht &amp; PDF', 'picture_as_pdf', false)}
        </div>
        <section class="qm-wb-dialog-pane" id="qmWbPane_team" role="tabpanel" aria-labelledby="qmWbTab_team" tabindex="0">${qmLoading()}</section>
        <section class="qm-wb-dialog-pane" id="qmWbPane_log" role="tabpanel" aria-labelledby="qmWbTab_log" tabindex="0" hidden>${qmLoading()}</section>
        <section class="qm-wb-dialog-pane" id="qmWbPane_pdf" role="tabpanel" aria-labelledby="qmWbTab_pdf" tabindex="0" hidden>
            <div class="qm-wb-pdf-actions"><md-outlined-button data-pdf="${qmE(pdfUrl)}" onclick="qmOpenPdf(this.dataset.pdf)"><md-icon slot="icon">picture_as_pdf</md-icon>PDF herunterladen</md-outlined-button></div>
            ${mitBericht ? `<div id="qmBericht_${datum}" class="qm-bericht" data-obj="${qmE(objId)}">${qmLoading()}</div>`
                : '<p class="crm-muted">Für diesen Tag ist kein Tagesbericht vorgesehen. Das Tages-PDF steht zum Download bereit.</p>'}
        </section>`;
    const tabs = [...dlg.querySelectorAll('[role="tab"]')];
    tabs.forEach((el, i) => {
        el.onclick = () => qmTagTabWaehlen(dlg, el.dataset.wbTab);
        el.onkeydown = event => {
            const next = { ArrowLeft: (i + tabs.length - 1) % tabs.length, ArrowRight: (i + 1) % tabs.length, Home: 0, End: tabs.length - 1 }[event.key];
            if (next == null) return;
            event.preventDefault();
            tabs[next].click();
            tabs[next].focus();
        };
    });
    dlg.addEventListener('close', () => { if (dlg.isConnected) qmTagDialogAufraeumen(dlg); });
    document.getElementById('qmWbBody').appendChild(dlg);
    dlg.showModal();
    return qmTagLaden(datum);
}

function qmTagTabWaehlen(dlg, tab) {
    for (const el of dlg.querySelectorAll('[role="tab"]')) {
        const aktiv = el.dataset.wbTab === tab;
        el.setAttribute('aria-selected', String(aktiv));
        el.tabIndex = aktiv ? 0 : -1;
        dlg.querySelector('#' + el.getAttribute('aria-controls')).hidden = !aktiv;
    }
    const grund = dlg.querySelector('#qmBerichtGrund_' + dlg.dataset.tag);
    if (tab === 'pdf' && !dlg.dataset.reportLoaded && !grund?.value && dlg.querySelector('.qm-bericht')) {
        dlg.dataset.reportLoaded = '1';
        qmBerichtLaden(dlg.dataset.obj, dlg.dataset.tag);
    }
}

async function qmTagLaden(datum, still = false, standardGespeichert = false) {
    const dlg = qmTagDialog();
    const objId = qm.wb.obj;
    if (!dlg?.open || dlg.dataset.tag !== datum || qm.wb.tag !== datum || dlg.dataset.obj !== objId) return;
    const box = dlg.querySelector('#qmWbPane_log');
    const team = dlg.querySelector('#qmWbPane_team');
    const req = dlg._logRequest = {};
    if (!still) box.innerHTML = team.innerHTML = qmLoading();
    const r = await qmGet(QM_API + '/wachbuch/objekte/' + encodeURIComponent(objId) + '/tag/' + datum);
    if (dlg !== qmTagDialog() || !dlg.open || qm.wb.obj !== objId || qm.wb.tag !== datum || dlg._logRequest !== req) return;
    if (!r.ok) { if (!still || !qm.cache.tag) box.innerHTML = team.innerHTML = qmFehlerBox(r, `qmTagLaden('${datum}')`); return; }
    const offen = qm.cache.tag ? new Set([...box.querySelectorAll('details[open][data-wb-panel]')].map(el => el.dataset.wbPanel)) : null;
    qm.cache.tag = r.data;
    if (dlg.querySelector('#qmWbPane_pdf').hidden) delete dlg.dataset.reportLoaded;
    const editor = team.querySelector?.('.qm-wb-standards');
    if (standardGespeichert || !r.data.darf_standard_aendern || !editor
        || (!editor.matches(':focus-within') && !Object.keys(qmWbStandardsAenderungen(editor)).length)) {
        team.innerHTML = qmWbStandardsHtml(r.data.darf_standard_aendern, r.data.schichten)
            + qmWbTeamHtml(r.data.schichten, r.data.darf_schreiber_waehlen);
    }
    box.innerHTML = qmSchichtenHtml(r.data.blaetter, r.data.eintraege, datum, offen, r.data.schichten);
    qmLoadImages(box);
}

function qmSchichtName(von) {
    if (!von) return 'Schicht';
    if (von < '05:00' || von >= '22:00') return 'Nachtschicht';
    if (von < '12:00') return 'Frühschicht';
    if (von < '17:00') return 'Nachmittagsschicht';
    return 'Abendschicht';
}

function qmSchichtenHtml(blaetter, eintraege, datum, offen, plan = []) {
    const schichten = new Map(), sonstige = [], byBlatt = new Map();
    const planProId = new Map(plan.map(s => [s.einsatz_id, s]));
    for (const s of plan) schichten.set(s.einsatz_id, []);
    for (const b of blaetter) {
        if (b.einsatz_id == null) { sonstige.push(b); continue; }
        if (!schichten.has(b.einsatz_id)) schichten.set(b.einsatz_id, []);
        schichten.get(b.einsatz_id).push(b);
    }
    for (const e of eintraege) {
        if (!byBlatt.has(e.blatt_id)) byBlatt.set(e.blatt_id, []);
        byBlatt.get(e.blatt_id).push(e);
    }
    const zeitVon = ([id, team]) => (planProId.get(id) || team[0]).plan_von || '99:99';
    const karten = [...schichten].sort((a, b) => zeitVon(a).localeCompare(zeitVon(b)));
    const refs = new Set(eintraege.map(e => e.ref_id).filter(Boolean));
    const inhalt = team => team.map(b => qmWbPersonHtml(b, datum, byBlatt.get(b.id) || [], refs)).join('');
    return `
        ${karten.length > 1 ? `<h3 class="qm-wb-shift-count">${karten.length} Schichten</h3>` : ''}
        ${karten.length ? karten.map(([id, team], i) => {
            const key = 'shift-' + id;
            const s = planProId.get(id);
            const { plan_von: von, plan_bis: bis } = s || team[0];
            const zeit = [von, bis].filter(Boolean).join(' – ');
            const anzahl = s?.geplantes_team?.length || s?.team?.length || new Set(team.map(b => b.dienst_nr).filter(Boolean)).size;
            return `<details class="qm-wb-panel" data-wb-panel="${qmE(key)}" ${(offen?.has(key) ?? i === 0) ? 'open' : ''}>
                <summary><strong>${karten.length === 1 ? '1 Schicht' : qmSchichtName(von)}</strong>
                    <span class="crm-muted">· ${anzahl} ${anzahl === 1 ? 'Wachperson' : 'Wachpersonen'}${zeit ? ` · ${qmE(zeit)} Uhr` : ''}</span></summary>
                <div class="qm-wb-panel-body">
                    ${s?.team ? `<p><strong>Dokumentiertes Team:</strong> ${s.team.map(qmE).join(' · ')}</p>` : ''}
                    ${team.length ? inhalt(team) : '<p class="crm-muted">Für diese Schicht sind noch keine Wachbuch-Einträge vorhanden.</p>'}
                </div>
            </details>`;
        }).join('') : '<p class="crm-muted">Für diesen Tag sind keine Schichten im Wachbuch erfasst.</p>'}
        ${sonstige.length ? `<details class="qm-wb-panel" data-wb-panel="other" ${(offen?.has('other') ?? !karten.length) ? 'open' : ''}>
            <summary>Einträge ohne Schicht</summary><div class="qm-wb-panel-body">${inhalt(sonstige)}</div>
        </details>` : ''}`;
}

function qmWbAvatar(p, slot = '') {
    const initial = (p.name || '?').trim().charAt(0).toUpperCase();
    return `<span class="planner-worker-avatar"${slot ? ` slot="${slot}"` : ''} aria-hidden="true">${p.foto
        ? `<img src="${qmE(p.foto)}" alt="${qmE(initial)}" loading="lazy" onerror="this.replaceWith(Object.assign(document.createElement('span'),{textContent:this.alt}))">`
        : `<span>${qmE(initial)}</span>`}</span>`;
}

function qmWbStandardsHtml(editable, plan = []) {
    if (!editable) return '';
    const slots = new Map();
    for (const shift of plan) {
        const key = shift.standard_zeitfenster;
        if (!key) continue;
        if (!slots.has(key)) slots.set(key, { current: shift.standard_schreiber, workers: new Map() });
        const { workers } = slots.get(key);
        for (const p of shift.geplantes_team || []) if (p.auswaehlbar) workers.set(p.dienst_nr, p);
    }
    if (!slots.size) return '';
    const fields = [...slots].sort(([a], [b]) => a.localeCompare(b)).map(([key, { current, workers }]) => {
        const [von, bis] = key.split('-');
        const title = `${von} – ${bis}${bis <= von ? ' (+1 Tag)' : ''}`;
        const currentId = current?.dienst_nr || '';
        const nichtImTeam = current && !workers.has(currentId);
        const options = nichtImTeam ? [{ ...current, abwesend: true }, ...workers.values()] : [...workers.values()];
        return `<div class="qm-wb-standard-slot">
            <div class="qm-wb-slot-heading">
                ${qmIcon('schedule')}<strong>${qmE(title)}</strong><span>${qmSchichtName(von)}</span>
            </div>
            <md-outlined-select label="Feste Person" aria-label="${qmE('Feste Person für ' + title)}" clamp-menu-width
                data-slot="${qmE(key)}" data-saved="${qmE(currentId)}" data-f="${qmE('standards.' + key)}"
                onchange="qmWbStandardsGeaendert(this)"${options.length ? '' : ' disabled'}>
                <md-select-option value=""${currentId ? '' : ' selected'}><md-icon slot="start">person_off</md-icon><div slot="headline">Kein Standard</div></md-select-option>
                ${options.map(p => `<md-select-option value="${qmE(p.dienst_nr)}"${p.dienst_nr === currentId ? ' selected' : ''}>${qmWbAvatar(p, 'start')}
                    <div slot="headline">${qmE(p.name)}</div>${p.abwesend ? '<div slot="supporting-text">Nicht im Team dieses Tages</div>' : ''}
                </md-select-option>`).join('')}
            </md-outlined-select>
            ${options.length ? '' : '<small>Keine aktive Person im Team.</small>'}
        </div>`;
    });
    return `<section class="qm-wb-standards" aria-labelledby="qmWbStandardsTitle">
        <header><div class="qm-wb-standard-icon">${qmIcon('event_repeat')}</div><div><h3 id="qmWbStandardsTitle">Standards für dieses Objekt</h3>
            <p>Gilt bei gleicher Start- und Endzeit, wenn die gewählte Person im Team ist. Eine Einzelzuteilung geht vor.</p></div></header>
        <div class="qm-wb-standard-fields">${fields.join('')}</div>
        <div class="qm-wb-standard-actions">
            <md-filled-tonal-button disabled onclick="qmWbStandardsSpeichern(this)"><md-icon slot="icon">save</md-icon>Standards speichern</md-filled-tonal-button>
        </div>
    </section>`;
}

function qmWbStandardsAenderungen(form) {
    return Object.fromEntries([...form.querySelectorAll('md-outlined-select[data-slot]')]
        .filter(el => el.value != null && el.value !== el.dataset.saved)
        .map(el => [el.dataset.slot, el.value || null]));
}

function qmWbStandardsGeaendert(field) {
    const form = field.closest('.qm-wb-standards');
    form.querySelector('md-filled-tonal-button').disabled = !Object.keys(qmWbStandardsAenderungen(form)).length;
}

async function qmWbStandardsSpeichern(btn) {
    const dlg = qmTagDialog();
    const form = btn.closest('.qm-wb-standards');
    if (!dlg || !form || dlg._writerSaving) return;
    const { obj, tag } = dlg.dataset;
    const standards = qmWbStandardsAenderungen(form);
    if (!Object.keys(standards).length) return;
    const fields = [...form.querySelectorAll('md-outlined-select[data-slot]:not([disabled])')];
    dlg._writerSaving = true;
    btn.disabled = true;
    fields.forEach(el => { el.disabled = true; });
    try {
        const r = await qmReq('PUT', `${QM_API}/wachbuch/objekte/${encodeURIComponent(obj)}/tag/${tag}/standard-schreiber`, { standards });
        if (dlg !== qmTagDialog() || qmFehler(r)) return;
        showToast('Standards gespeichert');
        for (const el of fields) if (Object.hasOwn(standards, el.dataset.slot)) el.dataset.saved = standards[el.dataset.slot] || '';
        await qmTagLaden(tag, true, true);
    } finally {
        fields.forEach(el => { el.disabled = false; });
        btn.disabled = !Object.keys(qmWbStandardsAenderungen(form)).length;
        dlg._writerSaving = false;
    }
}

function qmWbTeamHtml(plan = [], darfWaehlen = false) {
    const schichten = plan.filter(s => s.geplantes_team?.length);
    if (!schichten.length) return '<p class="crm-muted">Für diesen Tag ist in der Planung kein Team zugewiesen.</p>';
    return `${darfWaehlen ? '<p class="crm-muted">Pro Schicht kann genau eine Person das Wachbuch in der App führen.</p>' : ''}
        ${schichten.map(s => `<section class="qm-wb-team" data-shift="${qmE(s.einsatz_id)}">
            <h3>${qmSchichtName(s.plan_von)} <span class="crm-muted">${qmE([s.plan_von, s.plan_bis].filter(Boolean).join(' – '))}</span></h3>
            <ul>${s.geplantes_team.map(p => {
                const schreibt = p.auswaehlbar && p.dienst_nr === s.schreiber;
                return `<li>${qmWbAvatar(p)}
                    <strong>${qmE(p.name)}</strong>${p.nachunternehmer ? ' <span class="crm-muted">NU</span>' : ''}
                    ${schreibt ? qmBadge('Führt das Wachbuch', 'ok')
                        : p.auswaehlbar && p.dienst_nr === s.standard_vorgesehen ? qmBadge('Standard beim Check-in', 'info')
                        : darfWaehlen && p.auswaehlbar ? `<md-outlined-button data-worker="${qmE(p.dienst_nr)}" aria-label="${qmE('Wachbuch freigeben für ' + p.name)}" onclick="qmWbSchreiberSpeichern(this)">Wachbuch freigeben</md-outlined-button>` : ''}
                </li>`;
            }).join('')}</ul>
        </section>`).join('')}`;
}

async function qmWbSchreiberSpeichern(btn) {
    const holder = btn.closest('[data-shift]');
    const dienst_nr = btn.dataset.worker;
    if (!holder || !dienst_nr) return;
    const { obj, tag } = qm.wb;
    const dlg = qmTagDialog();
    if (!dlg || dlg._writerSaving) return;
    dlg._writerSaving = true;
    btn.disabled = true;
    const r = await qmReq('PUT', QM_API + '/wachbuch/objekte/' + encodeURIComponent(obj) + '/schichten/'
        + encodeURIComponent(holder.dataset.shift) + '/schreiber', { dienst_nr });
    btn.disabled = false;
    dlg._writerSaving = false;
    if (qmFehler(r)) return;
    showToast('Wachbuch zugeteilt');
    if (qm.wb.obj === obj && qm.wb.tag === tag) qmTagLaden(tag, true);
}

function qmWbPersonHtml(blatt, datum, entries, refs) {
    const { dienstbeginn_am: start, dienstende_am: ende } = blatt;
    const anzeigeDatum = qmDate(datum);
    const zeit = ts => {
        const stamp = qmDT(ts);
        return stamp.startsWith(anzeigeDatum + ' ') ? qmTime(ts) : stamp;
    };
    // Keep original audit entries reachable when they carry evidence or a correction refers to them.
    const sichtbar = entries.filter(e => {
        if (!e.auto || e.berichtigt_durch || refs.has(e.id) || e.fotos?.length) return true;
        if (e.art === 'dienstbeginn') return !start;
        if (e.art === 'dienstende') return !ende;
        return true;
    });
    return `<section class="qm-wb-person">
        <div class="qm-wb-person-kopf">
            <strong>${qmE(blatt.name)}</strong>
            ${start ? `<span>Dienstbeginn <strong>${qmE(zeit(start))}</strong></span>` : ''}
            ${ende ? `<span>Dienstende <strong>${qmE(zeit(ende))}</strong></span>` : ''}
            <time datetime="${datum}">${qmE(anzeigeDatum)}</time>
        </div>
        ${blatt.hinweis_nachfolger ? `<div class="qm-hinweis">Übergabe: ${qmE(blatt.hinweis_nachfolger)}</div>` : ''}
        <div class="qm-eintraege">${sichtbar.length ? sichtbar.map(e => qmEintragHtml(e, blatt.name)).join('')
            : '<p class="crm-muted qm-wb-ohne-eintraege">Keine weiteren Einträge.</p>'}</div>
        <div class="qm-wb-pruefung">
            ${blatt.kette_ok ? qmBadge('Prüfkette ok', 'ok') : qmBadge('Prüfkette verletzt!', 'err')}
            ${blatt.gegenzeichnung_aufgehoben_am ? qmBadge('Gegenzeichnung aufgehoben (neuer Eintrag ' + qmDT(blatt.gegenzeichnung_aufgehoben_am) + ')', 'warn') : ''}
            ${blatt.gegengezeichnet_am ? qmBadge('gegengezeichnet ' + (blatt.gegengezeichnet_von || ''), 'info')
                : (qmCan('wachbuch_gegenzeichnen') && !blatt.laeuft ? `<md-text-button onclick="qmGegenzeichnen(${blatt.id},'${datum}')"><md-icon slot="icon">draw</md-icon>Gegenzeichnen</md-text-button>` : '')}
        </div>
    </section>`;
}

async function qmBerichtLaden(objId, datum) {
    const box = document.getElementById('qmBericht_' + datum);
    if (!box || box.dataset.obj !== objId) return;
    const r = await qmGet(QM_API + '/wachbuch/objekte/' + encodeURIComponent(objId) + '/tag/' + datum + '/bericht');
    if (!box.isConnected || box.dataset.obj !== objId || qm.wb.obj !== objId) return;
    if (!r.ok) { box.innerHTML = qmFehlerBox(r, `qmBerichtLaden('${qmE(objId)}','${datum}')`); return; }
    const { entwurf: d, freigegeben: signed, darf_freigeben: darf } = r.data;
    box.innerHTML = `<div class="qm-bericht-head"><h3>${qmIcon('fact_check')} Tagesbericht</h3>${signed ? qmBadge('freigegeben v' + signed.version, 'ok') : qmBadge('Entwurf', 'warn')}</div>
        <div class="crm-sub">${qmE(qmDT(d.von))} – ${qmE(qmDT(d.bis))}</div>
        <ul class="qm-bericht-zahlen" aria-label="Tagesübersicht"><li>${d.wachpersonen} Wachpersonen</li><li>${d.besucher.length} Besucher</li><li>${d.lieferungen.length} Lieferungen</li><li>${d.vorkommnisse.length} Vorkommnisse</li></ul>
        <div class="crm-sub">${d.durchgehend_bewacht ? (d.deckung.lueckenlos ? qmBadge('Besetzung lückenlos nachgewiesen', 'ok') : qmBadge('Lückenlose Besetzung nicht nachgewiesen', 'err')) : '24-h-Bewachung nicht vereinbart'}</div>
        ${signed ? `<div class="crm-sub">Gespeicherter Stand: ${qmE(qmDT(signed.am))} · Daten-Prüfsumme ${qmE(signed.pruefsumme)}</div>` : ''}
        ${d.pruefung.length ? `<div class="crm-banner crm-banner-amber qm-bericht-pruefung"><strong>${d.pruefung.length === 1 ? 'Ein Punkt' : d.pruefung.length + ' Punkte'} vor Freigabe prüfen</strong>
            <ul>${d.pruefung.map(i => `<li>${qmE(i)}</li>`).join('')}</ul></div>` : `<div class="crm-banner">Keine Abweichungen in den erfassten Daten erkannt. Das ersetzt keine persönliche Prüfung.</div>`}
        ${darf ? `<div class="qm-bericht-actions">
            ${d.pruefung.length ? `<md-outlined-text-field label="Abweichungen begründen (mind. 10 Zeichen)" id="qmBerichtGrund_${datum}" type="textarea" rows="2"></md-outlined-text-field>` : ''}
            <md-filled-tonal-button onclick="qmBerichtFreigeben('${qmE(objId)}','${datum}')"><md-icon slot="icon">verified</md-icon>${signed ? 'Neue Version freigeben' : 'Nach Prüfung freigeben'}</md-filled-tonal-button>
        </div><div class="crm-sub">Erst 12 Stunden nach Tagesende möglich; spätere Änderungen erfordern eine neue Version.</div>` : ''}`;
}

async function qmBerichtFreigeben(objId, datum) {
    const grund = document.getElementById('qmBerichtGrund_' + datum)?.value || '';
    if (!(await mdConfirm('Diesen Tagesbericht nach Prüfung freigeben? Ein gespeicherter Stand und seine Prüfsumme bleiben erhalten.', {
        title: 'Tagesbericht freigeben', confirmLabel: 'Freigeben',
    }))) return;
    const r = await qmReq('POST', QM_API + '/wachbuch/objekte/' + encodeURIComponent(objId) + '/tag/' + datum + '/bericht/freigeben', { ausnahme: grund });
    if (qmFehler(r)) return;
    showToast('Tagesbericht freigegeben · v' + r.data.version);
    qmBerichtLaden(objId, datum);
}

function qmDetailsText(e) {
    const d = e.details || {};
    const ja = v => v === true ? 'ja' : (v === false ? 'nein' : null);
    const parts = {
        besucher: [d.name && 'Name: ' + d.name, d.firma && 'Firma: ' + d.firma, d.ziel && 'Ziel: ' + d.ziel, d.kennzeichen && 'Kennz.: ' + d.kennzeichen,
            ja(d.angemeldet) && 'angemeldet: ' + ja(d.angemeldet), ja(d.ausweis_geprueft) && 'Ausweis geprüft: ' + ja(d.ausweis_geprueft), d.gegangen && 'gegangen ' + d.gegangen],
        lieferung: [d.firma && 'Firma: ' + d.firma, d.person && 'Person: ' + d.person, d.kennzeichen && 'Kennz.: ' + d.kennzeichen, d.zweck && 'Zweck: ' + d.zweck,
            d.freigabe_durch && 'Freigabe: ' + d.freigabe_durch, ja(d.ausweis_geprueft) && 'Ausweis geprüft: ' + ja(d.ausweis_geprueft)],
        vorkommnis: [d.massnahmen && 'Maßnahmen: ' + d.massnahmen, (d.benachrichtigt || []).length && 'Benachrichtigt: ' + d.benachrichtigt.map(b => b.stelle + (b.zeit ? ' ' + b.zeit : '')).join(', ')],
        uebergabe: [d.von && 'von ' + d.von],
    };
    parts.alarm = parts.vorkommnis;
    return (parts[e.art] || []).filter(Boolean).join(' · ');
}

function qmEintragZeigen(id) {
    const target = document.getElementById('qmE_' + id);
    if (!target) return showToast('Der ursprüngliche Eintrag ist in dieser Ansicht nicht verfügbar.', 'error');
    const panel = target.closest('.qm-wb-panel');
    if (panel) panel.open = true;
    target.closest('.qm-eintraege')?.querySelector('.qm-eintrag-ziel')?.classList.remove('qm-eintrag-ziel');
    target.classList.add('qm-eintrag-ziel');
    target.focus({ preventScroll: true });
    target.scrollIntoView({ block: 'center' });
}

function qmEintragHtml(e, blattName = '') {
    const det = qmDetailsText(e);
    const struck = e.berichtigt_durch ? ' qm-berichtigt' : '';
    const blattGesperrt = !!(qm.cache.tag?.blaetter || []).find(b => b.id === e.blatt_id)?.gegengezeichnet_am;
    const original = e.ref_id ? (qm.cache.tag?.eintraege || []).find(x => x.id === e.ref_id) : null;
    return `<div class="qm-eintrag qm-art-${qmE(e.art)}${e.wichtig ? ' qm-wichtig' : ''}${struck}" id="qmE_${e.id}" tabindex="-1">
        <div class="qm-eintrag-body">
            <div class="qm-eintrag-head"><span class="crm-muted">${qmE(qmTime(e.zeit))}</span><strong>${qmE(e.art_label)}</strong>${e.ort ? ' · ' + qmE(e.ort) : ''}
                ${e.erfasst_von && e.erfasst_von !== blattName ? `<span class="crm-sub">${qmE(e.erfasst_von)}</span>` : ''}
                ${e.nachgereicht ? qmBadge('nachgereicht · erfasst ' + qmTime(e.erfasst_am), 'warn') : ''}
                ${qm.cache.tag?.fotopflicht && e.art === 'vorkommnis' && !e.fotos?.length ? qmBadge('Foto fehlt (Fotopflicht)', 'err') : ''}
                ${e.status === 'offen' ? qmBadge('offen', 'err') : ''}${e.status === 'erledigt' && ['vorkommnis', 'alarm'].includes(e.art) ? qmBadge('erledigt', 'ok') : ''}
                ${original ? `<button type="button" class="qm-eintrag-verweis" aria-controls="qmE_${Number(e.ref_id)}" onclick="qmEintragZeigen(${Number(e.ref_id)})">Original #${qmE(original.nr)} anzeigen</button>` : (e.ref_id ? '<span class="crm-muted">Berichtigung · Original in dieser Ansicht nicht verfügbar</span>' : '')}</div>
            ${e.text ? `<div class="qm-eintrag-text">${qmE(e.text)}</div>` : ''}
            ${det ? `<div class="crm-sub">${qmE(det)}</div>` : ''}
            ${e.fotos?.length ? `<div class="qm-fotos">${e.fotos.map(f => `<img data-qm-src="${QM_API}/wachbuch/fotos/${f.id}" alt="Foto" onclick="qmFotoGross('${QM_API}/wachbuch/fotos/${f.id}', ${qmE(JSON.stringify((f.lat ? f.lat + ', ' + f.lng + ' ±' + (f.genauigkeit_m || 0) + ' m' : 'ohne GPS') + (f.entfernung_objekt_m != null ? ' · ' + f.entfernung_objekt_m + ' m vom Ort' : '') + (f.nicht_am_objekt ? ' · nicht am Objekt' : '')))})">`).join('')}</div>` : ''}
        </div>
        <div class="qm-eintrag-akt">
            ${qmCan('wachbuch_eintrag') && e.art !== 'berichtigung' && !e.berichtigt_durch && !e.auto ? `<md-icon-button title="Berichtigen (ggf. als Nachtrag)" onclick="qmEintragDialog(${e.id})"><md-icon>edit_off</md-icon></md-icon-button>` : ''}
            ${qmCan('wachbuch_eintrag') && !blattGesperrt && e.status ? `<md-icon-button title="${e.status === 'offen' ? 'Erledigt' : 'Wieder öffnen'}" onclick="qmVkErledigt(${e.id}, ${e.status !== 'offen'})"><md-icon>${e.status === 'offen' ? 'done' : 'undo'}</md-icon></md-icon-button>` : ''}
            ${qmCan('massnahme_bearbeiten') && ['vorkommnis', 'alarm'].includes(e.art) ? `<md-icon-button title="Maßnahme anlegen" onclick="qmMnNeu({quelle_typ:'wachbuch', quelle_id:'${e.id}', obj_id:'${qmE(e.obj_id)}', titel:${qmE(JSON.stringify((e.art_label + ': ' + (e.text || '')).slice(0, 200)))}})"><md-icon>add_task</md-icon></md-icon-button>` : ''}
        </div>
    </div>`;
}

async function qmGegenzeichnen(id, datum) {
    if (!(await mdConfirm('Dieses Blatt gegenzeichnen? Danach ist es eingefroren: Einträge, Berichtigungen und Statusänderungen sind nicht mehr möglich.', { title: 'Gegenzeichnen', confirmLabel: 'Gegenzeichnen' }))) return;
    const r = await qmReq('POST', QM_API + '/wachbuch/blaetter/' + id + '/gegenzeichnen');
    if (qmFehler(r)) return;
    showToast('Gegengezeichnet');
    qmTagLaden(datum, true);
}

/** Office entry; with refId = correction of that entry (append-only). */
function qmEintragDialog(refId = null) {
    const ref = refId ? (qm.cache.tag?.eintraege || []).find(e => e.id === refId) : null;
    // Signed sheets stay immutable; office corrections create an amendment
    // sheet instead of modifying the signed chain.
    const wbTag = qm.opt?.wachbuch_tag || qmHeute();
    const arten = { notiz: 'Notiz', vorkommnis: 'Vorkommnis', hinweis: 'Hinweis', besucher: 'Besucher', lieferung: 'Lieferung / Fremdfirma' };
    openModal(ref ? `Berichtigung zu #${ref.nr}` : 'Eintrag aus dem Büro', `
        <div class="crm-form">
            ${ref ? `<div class="crm-banner">${qmIcon('info')} Der ursprüngliche Eintrag bleibt durchgestrichen sichtbar: „${qmE((ref.text || ref.art_label).slice(0, 160))}“</div>`
                : `<md-outlined-select class="crm-fld" label="Art" id="qe_art">${qmSelectOptions(arten, 'notiz')}</md-outlined-select>
                   <md-outlined-text-field class="crm-fld" label="Datum" id="qe_datum" type="date" data-f="datum" max="${qmE(wbTag)}" value="${qmE(qm.wb.tag || wbTag)}"></md-outlined-text-field>
                   <md-outlined-text-field class="crm-fld" label="Ort" type="text" id="qe_ort" data-max="200"></md-outlined-text-field>`}
            ${ref ? '' : '<div id="qe_details"></div>'}
            <md-outlined-text-field class="crm-fld" label="${ref ? 'Richtigstellung *' : 'Text *'}" type="textarea" id="qe_text" rows="4" maxlength="4000" data-f="text"></md-outlined-text-field>
        </div>`,
        `<md-filled-button id="qeSave" onclick="qmEintragSpeichern(${refId || 'null'})"><md-icon slot="icon">save</md-icon>Speichern</md-filled-button>`);
    if (!ref) {
        document.getElementById('qe_art')?.addEventListener('change', qmEintragArt);
        qmEintragArt();
    }
}

function qmEintragArt() {
    const art = qmV('qe_art');
    const box = document.getElementById('qe_details');
    if (!box) return;
    const cfg = qm.cache.wbCfg || {};
    const entries = qm.cache.tag?.eintraege || [];
    const abgemeldet = new Set(entries.filter(e => e.art === 'besucher' && e.details?.vorgang === 'abmeldung').map(e => +e.details.anmeldung_id));
    const offen = entries.filter(e => e.art === 'besucher' && e.details?.vorgang !== 'abmeldung' && !abgemeldet.has(+e.id));
    const fields = {
        besucher: `<md-outlined-select class="crm-fld" id="qe_b_vorgang" label="Besuchervorgang">
                ${qmSelectOptions({ anmeldung: 'Anmelden', abmeldung: 'Abmelden' }, 'anmeldung')}</md-outlined-select>
            <md-outlined-select class="crm-fld" id="qe_b_id" label="Anmeldung (nur bei Abmeldung)">
                <md-select-option value=""><div slot="headline">Anmeldung auswählen</div></md-select-option>
                ${offen.map(e => `<md-select-option value="${e.id}"><div slot="headline">#${e.id} · ${qmE(e.details?.name || e.text || '')}</div></md-select-option>`).join('')}
            </md-outlined-select>
            <md-outlined-text-field class="crm-fld" id="qe_b_name" label="Besuchername *"></md-outlined-text-field>
            <md-outlined-text-field class="crm-fld" id="qe_b_ziel" label="Ziel / Ansprechpartner *"></md-outlined-text-field>
            ${cfg.besuchszeit_ende ? `<div class="crm-sub">Besuchszeit bis ${qmE(cfg.besuchszeit_ende)} Uhr; späte Besuche brauchen eine Begründung.</div>` : ''}
            <md-outlined-text-field class="crm-fld" id="qe_b_ausnahme" label="Ausnahme bei spätem Besuch"></md-outlined-text-field>
            <md-checkbox id="qe_b_angemeldet" checked></md-checkbox> Besucher angemeldet
            <md-checkbox id="qe_b_ausweis"></md-checkbox> Ausweis geprüft${cfg.besucher_ausweis_pflicht ? ' *' : ''}`,
        lieferung: `<md-outlined-text-field class="crm-fld" id="qe_l_firma" label="Firma *"></md-outlined-text-field>
            <md-outlined-text-field class="crm-fld" id="qe_l_zweck" label="Zweck"></md-outlined-text-field>
            <md-outlined-select class="crm-fld" id="qe_l_freigabe" label="Freigabe durch">
                ${qmSelectOptions({ ohne: 'Keine', objektleitung: 'Objektleitung', auftraggeber: 'Auftraggeber', haustechnik: 'Haustechnik', empfang: 'Empfang', liste_kunde: 'Kundenliste' }, 'ohne')}
            </md-outlined-select>
            <md-outlined-text-field class="crm-fld" id="qe_l_name" label="Freigebende Person${cfg.lieferung_freigabe_pflicht ? ' *' : ''}"></md-outlined-text-field>
            <md-checkbox id="qe_l_ok"></md-checkbox> Freigabe eingeholt und dokumentiert${cfg.lieferung_freigabe_pflicht ? ' *' : ''}`,
    };
    box.innerHTML = fields[art] || '';
    const text = document.getElementById('qe_text');
    if (text) text.label = ['besucher', 'lieferung'].includes(art) ? 'Bemerkung' : 'Text *';
    if (art === 'besucher') {
        const artSelect = document.getElementById('qe_b_vorgang');
        const toggle = () => {
            const checkout = qmV('qe_b_vorgang') === 'abmeldung';
            ['qe_b_name', 'qe_b_ziel', 'qe_b_ausnahme', 'qe_b_angemeldet', 'qe_b_ausweis'].forEach(id => {
                const field = document.getElementById(id);
                if (field) field.disabled = checkout;
            });
            document.getElementById('qe_b_id').disabled = !checkout;
        };
        artSelect?.addEventListener('change', toggle);
        toggle();
    }
}

async function qmEintragSpeichern(refId) {
    const body = refId ? { art: 'berichtigung', ref_id: refId, text: qmV('qe_text'), obj_id: qm.wb.obj }
        : { art: qmV('qe_art'), text: qmV('qe_text'), ort: qmV('qe_ort'), datum: qmV('qe_datum'), obj_id: qm.wb.obj, details: {} };
    if (body.art === 'besucher') body.details = qmV('qe_b_vorgang') === 'abmeldung'
        ? { vorgang: 'abmeldung', anmeldung_id: +qmV('qe_b_id') || null }
        : { vorgang: 'anmeldung', name: qmV('qe_b_name'), ziel: qmV('qe_b_ziel'),
            angemeldet: qmV('qe_b_angemeldet'), ausweis_geprueft: qmV('qe_b_ausweis'),
            ausnahme_grund: qmV('qe_b_ausnahme') };
    if (body.art === 'lieferung') body.details = { firma: qmV('qe_l_firma'), zweck: qmV('qe_l_zweck'),
        freigabe_durch: qmV('qe_l_freigabe'), freigabe_name: qmV('qe_l_name'), freigabe_bestaetigt: qmV('qe_l_ok') };
    const btn = document.getElementById('qeSave'); if (btn) btn.disabled = true;
    const r = await qmReq('POST', QM_API + '/wachbuch/eintraege', body);
    if (btn) btn.disabled = false;
    if (qmFehler(r)) return;
    closeModal();
    showToast(refId ? 'Berichtigung gespeichert' : 'Eintrag gespeichert');
    const datum = refId ? qm.wb.tag : body.datum;
    qm.wb.tag = datum; qm.wb.monat = datum.slice(0, 7);
    qmObjektLaden();
}
