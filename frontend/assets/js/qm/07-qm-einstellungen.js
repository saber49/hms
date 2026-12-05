/* ============================================
   QM 07 — tab "Einstellungen" (spec §6.9)
   Every setting is a question with a simple choice, saved at once and
   logged. Sub-tabs: Allgemein, Zuständigkeit & Rechte, Kundenzugänge.
   ============================================ */

const QM_FRAGEN = [
    ['Wachbuch', [
        ['modul_wachbuch', 'Soll das digitale Wachbuch genutzt werden?', 'Mitarbeiter führen das Wachbuch mit ihrem eigenen Konto in der App oder im Browser. Je Objekt wird es zusätzlich unter „Objekte & Dienstanweisungen" aktiviert. Vorhandene Blätter bleiben im Büro lesbar.', { 0: 'Nein', 1: 'Ja' }],
        ['tag_beginn', 'Wann beginnt der Wachbuch-Tag?', 'Büro-Einträge und Kundenhinweise vor dieser Uhrzeit zählen noch zum Vortag; der Tagesbericht wird zu dieser Uhrzeit versendet.', { '00:00': '00:00 Uhr', '05:00': '05:00 Uhr', '06:00': '06:00 Uhr', '07:00': '07:00 Uhr' }],
    ], 'menu_book', 'wachbuch'],
    ['Dienstanweisungen', [
        ['modul_qm', 'Müssen Dienstanweisungen vor dem Check-in bestätigt werden?', 'Bei Ja ist der Check-in erst nach Bestätigung der gültigen Anweisung möglich. Das gilt auch für ältere Apps. Fehlt dort die Bestätigungsfunktion, öffnen Sie im Mitarbeiterportal im Browser den Bereich „Dienst“.', { 0: 'Nein', 1: 'Ja' }],
        ['da_freigabe_pflicht', 'Muss der QMB Dienstanweisungen der Objektleiter freigeben?', 'Ohne Freigabe sieht niemand außer Büro und Objektleitung den Entwurf.', { 0: 'Nein', 1: 'Ja' }],
        ['da_pruefung_monate', 'Wie oft wird jede Dienstanweisung geprüft?', 'Gezählt ab „Gültig ab". Ab dem Fälligkeitstag bekommt die Objektleitung (sonst der QMB) eine Erinnerung. Gilt für Versionen, die ab jetzt freigegeben werden.', { 6: 'alle 6 Monate', 12: 'jährlich', 24: 'alle 2 Jahre' }],
    ], 'description', 'anweisungen'],
    ['Kundenportal', [
        ['portal_dienstanweisungen', 'Dienstanweisungen im Portal anzeigen?', 'Bei Nein sind auch PDF und Bestätigung für alle Kundenzugänge gesperrt.', { 0: 'Nein', 1: 'Ja' }],
        ['portal_reklamationen', 'Reklamationen im Portal anzeigen?', 'Bei Nein sind auch das Melden von Reklamationen und freigegebene Maßnahmen gesperrt.', { 0: 'Nein', 1: 'Ja' }],
        ['portal_fotos', 'Fotos aus dem Mitarbeiter-Chat im Portal anzeigen?', 'Bei Nein sind Foto-Rubrik und direkter Zugriff gesperrt. Wachbuch-Fotos sind davon nicht betroffen.', { 0: 'Nein', 1: 'Ja' }],
    ], 'badge', 'portal'],
    ['Reklamationsfristen', [
        ['rek_bestaetigung_std', 'Wie schnell muss der Eingang einer Reklamation bestätigt sein?', 'Danach erscheint sie als „Bestätigung überfällig" und Zuständiger und QMB werden benachrichtigt. Gilt für neue Reklamationen.', { 4: 'in 4 Stunden', 8: 'in 8 Stunden', 24: 'in 24 Stunden', 48: 'in 2 Tagen' }],
        ['rek_frist_kritisch', 'Erledigungsfrist: kritisch', 'Die Erledigungsfristen für neue Reklamationen zählen in Kalendertagen ab Eingang. Wird die Frist überschritten, werden Zuständiger und QMB benachrichtigt.', { 1: 'in 1 Tag', 2: 'in 2 Tagen' }],
        ['rek_frist_hoch', 'Erledigungsfrist: hoch', '', { 1: 'in 1 Tag', 2: 'in 2 Tagen', 3: 'in 3 Tagen', 5: 'in 5 Tagen' }],
        ['rek_frist_mittel', 'Erledigungsfrist: mittel', '', { 3: 'in 3 Tagen', 5: 'in 5 Tagen', 7: 'in 1 Woche', 14: 'in 2 Wochen' }],
        ['rek_frist_gering', 'Erledigungsfrist: gering', '', { 7: 'in 1 Woche', 14: 'in 2 Wochen', 30: 'in 1 Monat' }],
    ], 'forum', 'reklamationen'],
    ['Maßnahmen', [
        ['mn_wirksam_tage', 'Wann wird die Wirksamkeit einer Maßnahme geprüft?', 'Gezählt ab der Erledigung. Am Fälligkeitstag wird der QMB erinnert.', { 14: 'nach 2 Wochen', 30: 'nach 30 Tagen', 60: 'nach 60 Tagen', 90: 'nach 90 Tagen' }],
        ['mn_max_verlaengerung', 'Wie oft darf eine Frist verlängert werden?', 'Danach muss eine Folgemaßnahme angelegt werden.', { 1: '1-mal', 2: '2-mal', 3: '3-mal' }],
    ], 'task_alt', 'massnahmen'],
    ['E-Mail', [], 'mail', 'email'],
];

const QM_ST_TABS = [['allgemein', 'tune', 'Allgemein', 'einstellungen_lesen'], ['rechte', 'admin_panel_settings', 'Zuständigkeit & Rechte', 'einstellungen_lesen'],
    ['kunden', 'badge', 'Kundenzugänge', 'kundenzugaenge']];

/** Settings sub-tabs this user may open (also used by the central Einstellungen page to hide an empty section). */
function qmEinstTabs() {
    return QM_ST_TABS.filter(t => t[3] === 'einstellungen_lesen' ? qm.opt?.ich?.alle_objekte : qmCan(t[3]));
}

function qmEinstRender() {
    const tabs = qmEinstTabs();
    if (!tabs.length) { document.getElementById('qmBody').innerHTML = qmEmpty('lock', 'Keine Einstellungen freigegeben.'); return; }
    if (!tabs.some(t => t[0] === qm.st.tab)) qm.st.tab = tabs[0][0];
    document.getElementById('qmBody').innerHTML = `
        ${qmTabs('qmStSetTab', tabs, qm.st.tab, 'crm-tabs-bar qm-subtabs')}
        <div id="qmStBody">${qmLoading()}</div>`;
    qmWire(document.getElementById('qmBody'));
    qmStRender();
}
function qmStSetTab(v) { qm.st.tab = v; qmStRender(); }
function qmStRender() {
    ({ allgemein: qmStAllgemein, rechte: qmStRechte, kunden: qmStKunden }[qm.st.tab])();
}

// ---------- Allgemein ----------
async function qmStAllgemein() {
    const box = document.getElementById('qmStBody');
    const r = await qmGet(QM_API + '/einstellungen');
    if (!r.ok) { box.innerHTML = qmFehlerBox(r, 'qmStAllgemein()'); return; }
    qm.cache.st = r.data;
    const w = r.data.werte, darf = r.data.darf_aendern;
    const standard = qmE(r.data.objektbuch_standard || 'Wachbuch');
    const extra = {
        wachbuch: `<div class="qm-frage"><div><strong>Name des Wachbuchs</strong><div class="crm-sub">Erscheint im Menü, in der Mitarbeiter-App und im Kundenportal. Ohne eigenen Namen gilt „${standard}“.</div></div>
            <md-outlined-text-field aria-label="Name des Wachbuchs" class="crm-fld is-sm" type="text" maxlength="30" placeholder="${standard}" value="${qmE(w.objektbuch_label || '')}" ${darf ? '' : 'disabled'} onchange="qmStSetzen('objektbuch_label', this.value)"></md-outlined-text-field></div>`,
        email: `<div class="qm-frage"><div><strong>Antwortadresse für QM-E-Mails</strong><div class="crm-sub">An diese Adresse gehen Antworten von Kunden. Ohne eigene Adresse gilt der Systemstandard.</div></div>
            <md-outlined-text-field aria-label="Antwortadresse für QM-E-Mails" class="crm-fld is-sm" type="email" value="${qmE(w.absender_email || '')}" ${darf ? '' : 'disabled'} onchange="qmStSetzen('absender_email', this.value)"></md-outlined-text-field></div>`,
    };
    box.innerHTML = `
        <div class="crm-banner">${qmIcon(darf ? 'info' : 'lock')} ${darf ? 'Änderungen werden automatisch gespeichert und im Verlauf protokolliert.' : 'Sie können die Einstellungen einsehen. Änderungen nimmt der QMB vor.'}</div>
        <div class="qm-fragen-grid">${QM_FRAGEN.map(([gruppe, fragen, icon, id]) => `
            <section class="crm-card crm-settings-card" aria-labelledby="qm-st-${id}">
                <h3 class="crm-card-title" id="qm-st-${id}">${qmIcon(icon)} ${qmE(gruppe)}</h3>
                ${fragen.map(([k, frage, hilfe, wahl]) => `<div class="qm-frage">
                    <div><strong>${qmE(frage)}</strong>${hilfe ? `<div class="crm-sub">${qmE(hilfe)}</div>` : ''}</div>
                    <md-outlined-select aria-label="${qmE(frage)}" class="crm-fld is-sm" ${darf ? '' : 'disabled'} onchange="qmStSetzen('${k}', this.value)">${Object.entries(wahl).map(([v, l]) => `<md-select-option value="${v}" ${String(w[k]) === String(v) ? 'selected' : ''}><div slot="headline">${qmE(l)}</div></md-select-option>`).join('')}</md-outlined-select>
                </div>`).join('')}
                ${extra[id] || ''}
            </section>`).join('')}
        </div>
        <details class="crm-card qm-mt"><summary class="crm-card-title">${qmIcon('receipt_long')} Verlauf der Einstellungen</summary>
            <table class="crm-proto"><tbody>${(r.data.verlauf || []).map(v => { const a = JSON.parse(v.alt || '{}'), n = JSON.parse(v.neu || '{}');
                return `<tr><td class="crm-muted">${qmE(qmDT(v.zeit))}</td><td>${qmE(v.benutzer_name || '')}</td><td>${qmE(qmStVerlaufText(v.datensatz_id, a.wert, n.wert, r.data))}</td></tr>`; }).join('') || '<tr><td class="crm-muted">Noch keine Änderungen</td></tr>'}</tbody></table></details>`;
}
/** One Verlauf line in plain words: the question and the chosen answers instead of keys and raw values. */
function qmStVerlaufText(key, alt, neu, data) {
    if (key === 'rechte') {
        const lese = j => { try { return JSON.parse(j || '{}') || {}; } catch (e) { return {}; } };
        const a = lese(alt), n = lese(neu), rollen = data.rollen || {};
        const teile = Object.keys(n).filter(k => JSON.stringify([...(a[k] || data.rechte?.[k]?.rollen || [])].sort()) !== JSON.stringify([...(n[k] || [])].sort()))
            .map(k => (data.rechte?.[k]?.label || k) + ': ' + ((n[k] || []).map(x => rollen[x] || x).join(', ') || 'niemand'));
        return 'Rechte geändert' + (teile.length && Object.keys(a).length ? ' — ' + teile.join(' · ') : '');
    }
    const frage = QM_FRAGEN.flatMap(g => g[1]).find(f => f[0] === key);
    const wert = v => v === '' || v == null ? '–' : (frage?.[3]?.[v] ?? v);
    const name = frage ? frage[1] : ({ absender_email: 'Antwortadresse für QM-E-Mails', objektbuch_label: 'Name des Schichtbuchs' }[key] || key);
    return name + ' ' + wert(alt) + ' → ' + wert(neu);
}
async function qmStSetzen(k, v) {
    const r = await qmReq('PUT', QM_API + '/einstellungen', { [k]: v });
    if (qmFehler(r)) return qmStAllgemein();
    showToast('Gespeichert');
    await qmLoadOpt(true);
    if (k === 'objektbuch_label') {
        // the name is cached with the tenant — refresh it so menu and titles follow at once
        try {
            const t = JSON.parse(localStorage.getItem('hms_tenant') || '{}'); t.objektbuch_label = qm.opt.label; localStorage.setItem('hms_tenant', JSON.stringify(t));
            if (typeof CURRENT_TENANT !== 'undefined' && CURRENT_TENANT) CURRENT_TENANT.objektbuch_label = qm.opt.label;
        } catch (e) { /* cache only */ }
        const nav = document.getElementById('navQmWachbuchLabel'); if (nav) nav.textContent = qm.opt.label;
    }
    qmStAllgemein();   // also refreshes the Verlauf
}

// ---------- Rechte ----------
async function qmStRechte() {
    const box = document.getElementById('qmStBody');
    const r = qm.cache.st ? { ok: true, data: qm.cache.st } : await qmGet(QM_API + '/einstellungen');
    if (!r.ok) { box.innerHTML = qmFehlerBox(r, 'qmStRechte()'); return; }
    qm.cache.st = r.data;
    const rollen = r.data.rollen, darf = r.data.darf_aendern;
    box.innerHTML = `
        <div class="crm-banner">${qmIcon('lightbulb')} <strong>Kurz erklärt:</strong> Die Rollen QMB, Objektleiter und Büro vergibt der Inhaber in der Benutzerverwaltung (Block „Qualitätsmanagement & Wachbuch"). Hier legen Sie fest, was Objektleiter und Büro dürfen — der QMB darf immer alles. Objektleiter sehen immer nur die Objekte (und deren Kunden), für die sie zuständig sind.</div>
        <div class="data-table-card"><div class="crm-settings-tablewrap"><table class="crm-table crm-settings-table">
            <thead><tr><th>Recht</th>${Object.values(rollen).map(l => `<th class="crm-num">${qmE(l)}</th>`).join('')}</tr></thead>
            <tbody>${Object.entries(r.data.rechte).map(([k, v]) => `<tr><td>${qmE(v.label)}</td>${Object.keys(rollen).map(rl => `
                <td class="crm-num"><md-checkbox data-recht="${k}" data-rolle="${rl}" ${v.rollen.includes(rl) ? 'checked' : ''} ${darf && k !== 'einstellungen' && rl !== 'qmb' ? '' : 'disabled'}></md-checkbox></td>`).join('')}</tr>`).join('')}</tbody>
        </table></div></div>
        ${darf ? `<div class="crm-form-actions qm-mt"><md-filled-button onclick="qmRechteSpeichern()"><md-icon slot="icon">save</md-icon>Rechte speichern</md-filled-button></div>` : ''}`;
}
async function qmRechteSpeichern() {
    const body = {};
    document.querySelectorAll('md-checkbox[data-recht]').forEach(i => { (body[i.dataset.recht] ||= []); if (i.checked) body[i.dataset.recht].push(i.dataset.rolle); });
    const r = await qmReq('PUT', QM_API + '/einstellungen/rechte', body);
    if (qmFehler(r)) return;
    qm.cache.st = r.data;
    showToast('Rechte gespeichert');
    await qmLoadOpt(true);
    qmStRechte();
}

// ---------- Kundenzugänge (the Kundenportal is part of the QM module) ----------
async function qmStKunden() {
    const box = document.getElementById('qmStBody');
    const r = await qmGet(QM_API + '/kundenzugaenge');
    if (!r.ok) { box.innerHTML = qmFehlerBox(r, 'qmStKunden()'); return; }
    qm.cache.kz = r.data;
    box.innerHTML = `
        <div class="crm-banner">${qmIcon('lightbulb')} <strong>Kurz erklärt:</strong> Jeder Ansprechpartner eines Kunden bekommt einen eigenen Zugang zum Kundenportal, beschränkt auf ausgewählte Objekte.
            Sie vergeben ein Start-Passwort (nur einmal sichtbar); beim ersten Login muss es geändert werden. Nach 5 Fehlversuchen wird gesperrt.
            Anmeldung: <a href="${qmE(r.data.login_url)}" target="_blank" rel="noopener">${qmE(r.data.login_url)}</a>
            <md-text-button onclick="qmCopy('${qmE(r.data.login_url)}','Link kopiert')"><md-icon slot="icon">content_copy</md-icon>Kopieren</md-text-button></div>
        <div class="data-toolbar"><div class="data-toolbar-left"></div><div class="crm-toolbar-actions">
            <md-filled-button onclick="qmKzDialog()"><md-icon slot="icon">person_add</md-icon>Neuer Zugang</md-filled-button></div></div>
        <div class="data-table-card"><div class="table-container"><table class="crm-table qm-table">
            <thead><tr><th>Kunde</th><th>Ansprechpartner</th><th>Benutzername</th><th>Objekte</th><th>Status</th><th>Letzte Anmeldung</th><th></th></tr></thead>
            <tbody>${(r.data.zugaenge || []).map(z => {
                const objs = (r.data.kunden_objekte[z.kunde_id] || []);
                const sicht = z.objekte === null ? 'alle (' + objs.length + ')' : objs.filter(o => z.objekte.includes(o.obj_id)).map(o => o.objektname).join(', ');
                return `<tr><td>${qmE(z.kundenname)}</td><td><span class="qm-name">${qmE(z.name || '–')}</span><div class="crm-sub">${qmE(z.email || '')}</div></td><td><code>${qmE(z.username)}</code></td>
                    <td class="qm-clip">${qmE(sicht)}</td>
                    <td>${z.gesperrt ? qmBadge('gesperrt', 'err') : (z.aktiv ? (z.passwort_aendern ? qmBadge('Start-Passwort', 'warn') : qmBadge('aktiv', 'ok')) : qmBadge('deaktiviert'))}</td>
                    <td>${z.last_login_at ? qmE(qmDT(z.last_login_at)) : '–'}</td>
                    <td class="crm-actions"><md-icon-button title="Bearbeiten" onclick="qmKzDialog(${z.id})"><md-icon>edit</md-icon></md-icon-button>
                        <md-icon-button title="Neues Start-Passwort" onclick="qmKzAktion(${z.id},'passwort')"><md-icon>lock_reset</md-icon></md-icon-button>
                        ${z.gesperrt ? `<md-text-button onclick="qmKzAktion(${z.id},'entsperren')">Entsperren</md-text-button>` : ''}</td></tr>`;
            }).join('') || '<tr><td colspan="7" class="crm-muted">Noch keine Kundenzugänge</td></tr>'}</tbody></table></div></div>`;
}

async function qmKzDialog(id = null) {
    const z = id ? (qm.cache.kz?.zugaenge || []).find(x => x.id === id) : null;
    if (!qm.cache.kzKunden) {
        const r = await qmGet(QM_API + '/kundenzugaenge/kunden');
        if (qmFehler(r, 'Kunden konnten nicht geladen werden')) return;
        qm.cache.kzKunden = r.data.kunden;
    }
    const kunden = qm.cache.kzKunden;
    const objHtml = (kid, sel) => {
        const objs = (kunden.find(k => k.kunde_id === kid)?.objekte) || [];
        const einzeln = !!qm.cache.kz?.nur_eigene_objekte;   // Objektleiter: only his objects, never "alle"
        if (einzeln && sel === null) sel = objs.map(o => o.obj_id);
        return `${einzeln ? '' : `<label class="crm-switch-row"><md-checkbox id="qk_alle" ${sel === null ? 'checked' : ''} onchange="document.querySelectorAll('.qk-obj').forEach(c=>c.disabled=this.checked)"></md-checkbox> alle Objekte des Kunden (auch künftige)</label>`}
            ${objs.map(o => `<label class="crm-switch-row"><md-checkbox class="qk-obj" value="${qmE(o.obj_id)}" ${sel === null ? 'disabled' : ''} ${sel && sel.includes(o.obj_id) ? 'checked' : ''}></md-checkbox> ${qmE(o.objektname)}</label>`).join('') || '<div class="crm-muted">Kunde hat keine aktiven Objekte</div>'}`;
    };
    window._qmKzObj = objHtml;
    openModal(z ? 'Kundenzugang bearbeiten' : 'Neuer Kundenzugang', `
        <div class="crm-form crm-form-grid">
            <md-outlined-select class="crm-fld crm-span2" label="Kunde *" id="qk_kunde" data-f="kunde_id" ${z ? 'disabled' : ''} onchange="document.getElementById('qk_objekte').innerHTML=window._qmKzObj(this.value, null)">
                <md-select-option value=""><div slot="headline">— wählen —</div></md-select-option>${kunden.map(k => `<md-select-option value="${qmE(k.kunde_id)}" ${z?.kunde_id === k.kunde_id ? 'selected' : ''}><div slot="headline">${qmE(k.kundenname)}</div></md-select-option>`).join('')}</md-outlined-select>
            <md-outlined-text-field class="crm-fld" label="Ansprechpartner *" type="text" id="qk_name" data-f="name" data-max="200" value="${qmE(z?.name || '')}"></md-outlined-text-field>
            <md-outlined-text-field class="crm-fld" label="E-Mail (für Benachrichtigungen)" id="qk_mail" type="email" data-f="email" data-max="200" value="${qmE(z?.email || '')}"></md-outlined-text-field>
            <md-outlined-text-field class="crm-fld" label="Benutzername *" type="text" id="qk_user" data-f="username" data-max="50" value="${qmE(z?.username || '')}" placeholder="z. B. mueller.lager"></md-outlined-text-field>
            ${z ? `<label class="crm-switch-row"><md-checkbox id="qk_aktiv" ${z.aktiv ? 'checked' : ''}></md-checkbox> Zugang aktiv</label>` : '<div></div>'}
            <div class="crm-span2"><div class="crm-sec">Sichtbare Objekte</div><div id="qk_objekte" data-f="objekte">${z ? objHtml(z.kunde_id, z.objekte) : '<div class="crm-muted">Bitte zuerst den Kunden wählen</div>'}</div></div>
        </div>`,
        `<md-filled-button id="qkSave" onclick="qmKzSpeichern(${id || 'null'})"><md-icon slot="icon">save</md-icon>${z ? 'Speichern' : 'Anlegen & Start-Passwort erzeugen'}</md-filled-button>`, 'modal-lg');
}

async function qmKzSpeichern(id) {
    const alle = document.getElementById('qk_alle')?.checked;
    const body = {
        kunde_id: qmV('qk_kunde'), name: qmV('qk_name'), email: qmV('qk_mail') || null, username: qmV('qk_user'),
        objekte: alle ? null : [...document.querySelectorAll('md-checkbox.qk-obj')].filter(c => c.checked).map(c => c.value),
    };
    if (id) body.aktiv = qmV('qk_aktiv');
    const btn = document.getElementById('qkSave'); if (btn) btn.disabled = true;
    const r = await qmReq(id ? 'PUT' : 'POST', QM_API + '/kundenzugaenge' + (id ? '/' + id : ''), body);
    if (btn) btn.disabled = false;
    if (qmFehler(r)) return;
    closeModal();
    if (r.data.passwort) qmGeheim('Zugang zum Kundenportal', [['Benutzername', r.data.username], ['Start-Passwort', r.data.passwort], ['Anmeldung', qm.cache.kz?.login_url || '']],
        'Nur jetzt sichtbar. Beim ersten Login muss der Kunde ein eigenes Passwort festlegen.');
    else showToast('Gespeichert');
    qmStKunden();
}

async function qmKzAktion(id, aktion) {
    if (aktion === 'passwort' && !(await mdConfirm('Neues Start-Passwort erzeugen? Das alte gilt sofort nicht mehr, alle Sitzungen werden beendet.', { title: 'Start-Passwort', confirmLabel: 'Erzeugen' }))) return;
    const r = await qmReq('POST', QM_API + '/kundenzugaenge/' + id + '/' + aktion);
    if (qmFehler(r)) return;
    if (r.data.passwort) qmGeheim('Neues Start-Passwort', [['Benutzername', r.data.username], ['Start-Passwort', r.data.passwort]]);
    else showToast('Entsperrt');
    qmStKunden();
}
