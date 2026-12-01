/* ============================================
   QM 07 — tab "Einstellungen" (spec §6.9)
   Every setting is a question with a simple choice, saved at once and
   logged. Sub-tabs: Allgemein · Zuständigkeit & Rechte · Objekt-Terminals ·
   Mitarbeiter-PIN · Kundenzugänge. Objektleiter only see Terminals + PINs
   of their objects.
   ============================================ */

const QM_FRAGEN = [
    ['Wachbuch', [
        ['modul_wachbuch', 'Soll das digitale Wachbuch genutzt werden?', 'Nein = es entstehen keine neuen Einträge mehr (App, Terminal, Büro, Kundenportal) und Kunden sehen es nicht. Vorhandene Blätter bleiben im Büro lesbar. Je Objekt wird es zusätzlich unter „Objekte & Dienstanweisungen" aktiviert.', { 0: 'Nein', 1: 'Ja' }],
        ['tag_beginn', 'Wann beginnt der Wachbuch-Tag?', 'Büro-Einträge und Kundenhinweise vor dieser Uhrzeit zählen noch zum Vortag; der Tagesbericht wird zu dieser Uhrzeit versendet.', { '00:00': '00:00 Uhr', '05:00': '05:00 Uhr', '06:00': '06:00 Uhr', '07:00': '07:00 Uhr' }],
        ['terminal_sitzung_std', 'Wie lange bleibt ein Objekt-Terminal angemeldet?', 'Danach ist eine neue Anmeldung mit den vom Büro ausgegebenen Zugangsdaten nötig. Im Objektbuch-Modus erhält nur die zugewiesene Teamleitung diese PIN. Maximal 24 Stunden; gilt ab der nächsten Anmeldung.', { 8: '8 Stunden', 12: '12 Stunden', 24: '24 Stunden' }],
        ['terminal_max_fehl', 'Nach wie vielen falschen Terminal-PINs wird gesperrt?', 'Die Objektleitung bekommt eine Meldung und kann den Zugang wieder freigeben.', { 3: '3 Versuchen', 5: '5 Versuchen', 10: '10 Versuchen' }],
        ['pin_max_fehl', 'Nach wie vielen falschen Mitarbeiter-PINs wird gesperrt?', 'Gilt für die persönliche 4-stellige PIN der Wachperson.', { 3: '3 Versuchen', 5: '5 Versuchen' }],
    ]],
    ['Qualität', [
        ['modul_qm', 'Sollen Dienstanweisungen vor dem Check-in bestätigt werden müssen?', 'Ohne Bestätigung der aktuellen Version ist kein Check-in am Objekt möglich (Nachweis DIN 77200).', { 0: 'Nein', 1: 'Ja' }],
        ['da_freigabe_pflicht', 'Muss der QMB Dienstanweisungen der Objektleiter freigeben?', 'Ohne Freigabe sieht niemand außer Büro und Objektleitung den Entwurf.', { 0: 'Nein', 1: 'Ja' }],
        ['portal_dienstanweisungen', 'Sollen Kunden im Kundenportal Dienstanweisungen sehen?', 'Nein = auch PDF und Bestätigung sind für alle Kundenzugänge gesperrt.', { 0: 'Nein', 1: 'Ja' }],
        ['portal_reklamationen', 'Sollen Kunden im Kundenportal Reklamationen sehen?', 'Nein = auch das Melden von Reklamationen und freigegebene Maßnahmen sind gesperrt.', { 0: 'Nein', 1: 'Ja' }],
        ['portal_fotos', 'Sollen Kunden im Kundenportal Fotos aus dem Mitarbeiter-Chat sehen?', 'Nein = die Foto-Rubrik und der direkte Zugriff auf diese Bilder sind gesperrt. Fotos im Wachbuch bleiben beim Wachbuch.', { 0: 'Nein', 1: 'Ja' }],
        ['da_pruefung_monate', 'Wie oft wird jede Dienstanweisung geprüft?', 'Gezählt ab „Gültig ab". Ab dem Fälligkeitstag bekommt die Objektleitung (sonst der QMB) eine Erinnerung. Gilt für Versionen, die ab jetzt freigegeben werden.', { 6: 'alle 6 Monate', 12: 'jährlich', 24: 'alle 2 Jahre' }],
        ['rek_bestaetigung_std', 'Wie schnell muss der Eingang einer Reklamation bestätigt sein?', 'Danach erscheint sie als „Bestätigung überfällig" und Zuständiger und QMB werden benachrichtigt. Gilt für neue Reklamationen.', { 4: 'in 4 Stunden', 8: 'in 8 Stunden', 24: 'in 24 Stunden', 48: 'in 2 Tagen' }],
        ['rek_frist_kritisch', 'Wie schnell muss eine kritische Reklamation erledigt sein?', 'Alle Erledigungsfristen zählen in Kalendertagen ab Eingang (Wochenenden zählen mit) und gelten für neue Reklamationen. Bei Überschreitung werden Zuständiger und QMB benachrichtigt.', { 1: 'in 1 Tag', 2: 'in 2 Tagen' }],
        ['rek_frist_hoch', 'Wie schnell muss eine Reklamation mit hoher Schwere erledigt sein?', '', { 1: 'in 1 Tag', 2: 'in 2 Tagen', 3: 'in 3 Tagen', 5: 'in 5 Tagen' }],
        ['rek_frist_mittel', 'Wie schnell muss eine Reklamation mittlerer Schwere erledigt sein?', '', { 3: 'in 3 Tagen', 5: 'in 5 Tagen', 7: 'in 1 Woche', 14: 'in 2 Wochen' }],
        ['rek_frist_gering', 'Wie schnell muss eine geringe Reklamation erledigt sein?', '', { 7: 'in 1 Woche', 14: 'in 2 Wochen', 30: 'in 1 Monat' }],
        ['mn_wirksam_tage', 'Wann wird die Wirksamkeit einer Maßnahme geprüft?', 'Gezählt ab der Erledigung. Am Fälligkeitstag wird der QMB erinnert.', { 14: 'nach 2 Wochen', 30: 'nach 30 Tagen', 60: 'nach 60 Tagen', 90: 'nach 90 Tagen' }],
        ['mn_max_verlaengerung', 'Wie oft darf eine Frist verlängert werden?', 'Danach muss eine Folgemaßnahme angelegt werden.', { 1: '1-mal', 2: '2-mal', 3: '3-mal' }],
    ]],
];

const QM_ST_TABS = [['allgemein', 'tune', 'Allgemein', 'einstellungen_lesen'], ['rechte', 'admin_panel_settings', 'Zuständigkeit & Rechte', 'einstellungen_lesen'],
    ['terminals', 'tablet', 'Objekt-Terminals', 'terminal_pin'], ['pins', 'pin', 'Mitarbeiter-PIN', 'terminal_pin'], ['kunden', 'badge', 'Kundenzugänge', 'kundenzugaenge']];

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
    ({ allgemein: qmStAllgemein, rechte: qmStRechte, terminals: qmStTerminals, pins: qmStPins, kunden: qmStKunden }[qm.st.tab])();
}

// ---------- Allgemein ----------
async function qmStAllgemein() {
    const box = document.getElementById('qmStBody');
    const r = await qmGet(QM_API + '/einstellungen');
    if (!r.ok) { box.innerHTML = qmFehlerBox(r, 'qmStAllgemein()'); return; }
    qm.cache.st = r.data;
    const w = r.data.werte, darf = r.data.darf_aendern;
    box.innerHTML = `
        <div class="crm-banner">${qmIcon('lightbulb')} <strong>Kurz erklärt:</strong> Jede Einstellung ist eine Frage. Änderungen werden sofort gespeichert und im Verlauf protokolliert. ${darf ? '' : 'Ändern darf nur der QMB.'}</div>
        <div class="qm-fragen-grid">${QM_FRAGEN.map(([gruppe, fragen]) => `
            <div class="crm-card crm-settings-card"><div class="crm-card-title">${qmIcon(gruppe === 'Wachbuch' ? 'menu_book' : 'verified')} ${qmE(gruppe)}</div>
                ${fragen.map(([k, frage, hilfe, wahl]) => `<div class="qm-frage">
                    <div><strong>${qmE(frage)}</strong>${hilfe ? `<div class="crm-sub">${qmE(hilfe)}</div>` : ''}</div>
                    <md-outlined-select class="crm-fld is-sm" ${darf ? '' : 'disabled'} onchange="qmStSetzen('${k}', this.value)">${Object.entries(wahl).map(([v, l]) => `<md-select-option value="${v}" ${String(w[k]) === String(v) ? 'selected' : ''}><div slot="headline">${qmE(l)}</div></md-select-option>`).join('')}</md-outlined-select>
                </div>`).join('')}
            </div>`).join('')}
            <div class="crm-card crm-settings-card"><div class="crm-card-title">${qmIcon('mail')} System</div>
                <div class="qm-frage"><div><strong>Wie heißt das Schichtbuch in Ihrer Firma?</strong><div class="crm-sub">Erscheint im Menü, in der Mitarbeiter-App, am Terminal und im Kundenportal. Leer = „${qmE(r.data.objektbuch_standard || 'Wachbuch')}" (Standard Ihrer Branche).</div></div>
                    <md-outlined-text-field class="crm-fld is-sm" type="text" maxlength="30" placeholder="${qmE(r.data.objektbuch_standard || 'Wachbuch')}" value="${qmE(w.objektbuch_label || '')}" ${darf ? '' : 'disabled'} onchange="qmStSetzen('objektbuch_label', this.value)"></md-outlined-text-field></div>
                <div class="qm-frage"><div><strong>An welche Adresse sollen Kunden auf QM-E-Mails antworten?</strong><div class="crm-sub">Leer = Standard-Absender des Systems.</div></div>
                    <md-outlined-text-field class="crm-fld is-sm" type="email" value="${qmE(w.absender_email || '')}" ${darf ? '' : 'disabled'} onchange="qmStSetzen('absender_email', this.value)"></md-outlined-text-field></div>
            </div>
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

// ---------- Objekt-Terminals ----------
async function qmStTerminals() {
    const box = document.getElementById('qmStBody');
    const r = await qmGet(QM_API + '/terminals');
    if (!r.ok) { box.innerHTML = qmFehlerBox(r, 'qmStTerminals()'); return; }
    qm.cache.terminals = r.data.terminals || [];
    box.innerHTML = `
        <div class="crm-banner">${qmIcon('lightbulb')} <strong>Kurz erklärt:</strong> Ein Gerät an der Pforte (Tablet, PC, Objekt-Handy) meldet sich unter
            <a href="${qmE(r.data.adresse)}" target="_blank" rel="noopener">${qmE(r.data.adresse)}</a> mit Objekt-Kennung und 6-stelliger PIN an und sieht nur das ${qmE(qmLabel())} dieses Objekts.
            Im Modus „Objektwachbuch" schreibt die zugewiesene Teamleitung direkt in ein gemeinsames Buch — ohne Zeiterfassung.
            Im bisherigen Schichtmodus meldet sich jede Wachperson zusätzlich mit ihrer persönlichen PIN an.</div>
        <div class="data-table-card"><div class="table-container"><table class="crm-table qm-table">
            <thead><tr><th>Objekt</th><th>Kennung</th><th>Status</th><th>Zuletzt genutzt</th><th class="crm-num">Offene Sitzungen</th><th></th></tr></thead>
            <tbody>${(r.data.terminals || []).map(o => { const t = o.terminal; return `<tr>
                <td><strong>${qmE(o.objektname)}</strong><div class="crm-sub">${qmE(o.kundenname || '')}${o.wachbuch_aktiv ? '' : ' · ' + qmE(qmLabel()) + ' nicht aktiv'}</div></td>
                <td>${t ? `<code>${qmE(t.kennung)}</code><div class="crm-sub">${t.betriebsart === 'objektbuch' ? 'Objektwachbuch · ' + ((t.leitungen || []).filter(l => l.aktiv).length) + ' Teamleitung(en)' : 'Persönliche Schichtbücher'}</div>` : '–'}</td>
                <td>${!t ? qmBadge('kein Zugang') : (t.gesperrt_seit ? qmBadge('gesperrt seit ' + qmDT(t.gesperrt_seit), 'err') : (t.aktiv ? qmBadge('aktiv', 'ok') : qmBadge('deaktiviert')))}</td>
                <td>${t?.letzte_anmeldung ? qmE(qmDT(t.letzte_anmeldung)) : '–'}</td><td class="crm-num">${t ? t.sitzungen : ''}</td>
                <td class="crm-actions">
                    ${!t || t.betriebsart !== 'objektbuch' ? `<md-outlined-button onclick="qmTerminalPin('${qmE(o.obj_id)}', ${t ? 1 : 0})"><md-icon slot="icon">key</md-icon>${t ? 'Neue PIN' : 'Zugang anlegen'}</md-outlined-button>` : ''}
                    ${t && r.data.objektbuch_bereit ? `<md-outlined-button onclick="qmTerminalModusDialog('${qmE(o.obj_id)}')"><md-icon slot="icon">menu_book</md-icon>Betriebsart & Teamleitung</md-outlined-button>` : ''}
                    ${t ? `<md-text-button onclick="qmTerminalAktiv('${qmE(o.obj_id)}', ${t.aktiv && !t.gesperrt_seit ? 0 : 1})">${t.aktiv && !t.gesperrt_seit ? 'Sperren' : 'Entsperren'}</md-text-button>` : ''}
                </td></tr>`; }).join('') || `<tr><td colspan="6" class="crm-muted">Keine Objekte</td></tr>`}</tbody></table></div></div>`;
}
async function qmTerminalModusDialog(objId) {
    const objekt = (qm.cache.terminals || []).find(o => o.obj_id === objId);
    if (!objekt?.terminal) return;
    const r = await qmGet(QM_API + '/pins');
    if (qmFehler(r)) return;
    qm.cache.terminalModus = { objId, version: objekt.terminal.kontext_version, mitarbeiter: r.data.mitarbeiter || [] };
    openModal('Terminal · ' + objekt.objektname, '<div id="qtBody"></div>',
        `<md-filled-button id="qtSave" onclick="qmTerminalModusSpeichern()"><md-icon slot="icon">save</md-icon>Betriebsart speichern</md-filled-button>`, 'modal-lg');
    qmTerminalModusRender();
}
function qmTerminalModusRender() {
    const setup = qm.cache.terminalModus;
    const objekt = (qm.cache.terminals || []).find(o => o.obj_id === setup?.objId);
    const box = document.getElementById('qtBody');
    if (!setup || !objekt?.terminal || !box) return;
    const t = objekt.terminal;
    const leitungen = t.leitungen || [];
    const aktive = leitungen.filter(l => l.aktiv && l.worker_aktiv);
    box.innerHTML = `<div class="crm-form crm-form-grid">
        <md-outlined-select class="crm-fld crm-span2" label="Betriebsart" id="qt_modus">
            <md-select-option value="objektbuch" ${t.betriebsart === 'objektbuch' ? 'selected' : ''}><div slot="headline">Ein Objektwachbuch · Teamleitungen</div></md-select-option>
            <md-select-option value="schicht" ${t.betriebsart !== 'objektbuch' ? 'selected' : ''}><div slot="headline">Persönliche Schichtbücher (bisheriger Modus)</div></md-select-option>
        </md-outlined-select>
        <div class="crm-banner crm-span2">Im Objektwachbuch schreiben die zugewiesenen Teamleitungen in ein gemeinsames Buch — jede mit ihrem eigenen Zugang, ohne Zeiterfassung.
            Das Entfernen einer Teamleitung beendet nur ihren Zugang; Buch und andere Teamleitungen bleiben unverändert.
            Neue persönliche Schichtbücher entstehen hier nicht. Alte Einträge und Signaturen bleiben erhalten.</div>
        <div class="crm-span2"><strong>Teamleitungen dieses Objekts</strong>
            ${leitungen.length ? `<div class="table-container"><table class="crm-table qm-table"><tbody>${leitungen.map(l => `<tr>
                <td><strong>${qmE(l.name)}</strong><div class="crm-sub">${qmE(l.dienst_nr)}</div></td>
                <td>${!l.aktiv ? qmBadge('Zugang entzogen', 'err') : (!l.worker_aktiv ? qmBadge('Mitarbeiter inaktiv', 'warn') : qmBadge('aktiv', 'ok'))}</td>
                <td class="crm-actions"><md-outlined-button onclick="qmLeitungPin('${qmE(setup.objId)}','${qmE(l.dienst_nr)}')"><md-icon slot="icon">key</md-icon>Neue PIN</md-outlined-button>
                    ${l.aktiv ? `<md-text-button onclick="qmLeitungEntfernen('${qmE(setup.objId)}','${qmE(l.dienst_nr)}','${qmE(l.name)}')">Entfernen</md-text-button>` : ''}</td></tr>`).join('')}</tbody></table></div>`
                : '<div class="crm-muted" style="margin:8px 0">Noch keine Teamleitung zugewiesen.</div>'}
            <div style="display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;margin-top:10px">
                <md-outlined-select class="crm-fld" label="Teamleitung hinzufügen" id="qt_neu" style="min-width:260px">
                    <md-select-option value=""><div slot="headline">Bitte ausdrücklich auswählen</div></md-select-option>
                    ${setup.mitarbeiter.map(m => `<md-select-option value="${qmE(m.dienst_nr)}"><div slot="headline">${qmE(m.name)} · ${qmE(m.dienst_nr)}</div></md-select-option>`).join('')}
                </md-outlined-select>
                <md-outlined-button onclick="qmLeitungPin('${qmE(setup.objId)}')"><md-icon slot="icon">person_add</md-icon>Hinzufügen & PIN erzeugen</md-outlined-button>
            </div>
        </div>
        <label class="crm-switch-row crm-span2"><md-checkbox id="qt_bestaetigt"></md-checkbox>
            Offene Offline-Einträge geprüft. Beim Wechsel der Betriebsart enden alle Terminal-Sitzungen und die Zugänge müssen sich neu anmelden.</label>
    </div>`;
}
async function qmTerminalleitungenNeuLaden(objId) {
    const r = await qmGet(QM_API + '/terminals');
    if (r.ok) {
        qm.cache.terminals = r.data.terminals || [];
        const setup = qm.cache.terminalModus;
        const objekt = qm.cache.terminals.find(o => o.obj_id === objId);
        if (setup && objekt?.terminal) setup.version = objekt.terminal.kontext_version;
    }
    qmTerminalModusRender();
}
async function qmLeitungPin(objId, dn) {
    const dienstNr = dn || qmV('qt_neu');
    if (!dienstNr) return showToast('Bitte zuerst eine Teamleitung auswählen.', 'error');
    const r = await qmReq('POST', QM_API + '/terminals/' + encodeURIComponent(objId) + '/leitung', { dienst_nr: dienstNr });
    if (qmFehler(r)) return;
    const name = ((qm.cache.terminalModus?.mitarbeiter || []).find(m => m.dienst_nr === dienstNr)?.name) || dienstNr;
    qmGeheim('Terminal-Zugang für ' + name, [['Objekt-Kennung', r.data.kennung], ['Persönliche PIN', r.data.pin]],
        'Nur jetzt sichtbar. Ausschließlich an diese Teamleitung weitergeben — jede Teamleitung hat ihren eigenen Zugang. Ihre bisherigen Sitzungen sind beendet.');
    qmTerminalleitungenNeuLaden(objId);
}
async function qmLeitungEntfernen(objId, dn, name) {
    if (!(await mdConfirm('Zugang von ' + name + ' entziehen? Nur seine Sitzungen enden; das gemeinsame Buch und die anderen Teamleitungen bleiben unverändert. Seine bisherigen Einträge bleiben erhalten.',
        { title: 'Teamleitung entfernen', confirmLabel: 'Entfernen' }))) return;
    const r = await qmReq('POST', QM_API + '/terminals/' + encodeURIComponent(objId) + '/leitung/' + encodeURIComponent(dn) + '/entfernen');
    if (qmFehler(r)) return;
    showToast('Zugang entzogen');
    qmTerminalleitungenNeuLaden(objId);
}
async function qmTerminalModusSpeichern() {
    const setup = qm.cache.terminalModus;
    if (!setup) return;
    const objekt = (qm.cache.terminals || []).find(o => o.obj_id === setup.objId);
    const aktive = (objekt?.terminal?.leitungen || []).filter(l => l.aktiv && l.worker_aktiv);
    const body = { betriebsart: qmV('qt_modus'), kontext_version: setup.version, bestaetigt: !!document.getElementById('qt_bestaetigt')?.checked };
    if (!body.bestaetigt) return showToast('Bitte die Hinweise prüfen und bestätigen.', 'error');
    if (body.betriebsart === 'objektbuch' && !aktive.length) return showToast('Bitte zuerst mindestens eine Teamleitung mit eigenem Zugang hinzufügen.', 'error');
    const button = document.getElementById('qtSave');
    if (!button || button.disabled) return;
    button.disabled = true;
    const r = await qmReq('POST', QM_API + '/terminals/' + encodeURIComponent(setup.objId) + '/modus', body);
    button.disabled = false;
    if (qmFehler(r)) return;
    closeModal();
    if (r.data.pin) qmGeheim('Terminal-Zugang', [['Objekt-Kennung', r.data.kennung], ['Neue PIN', r.data.pin]],
        'Nur jetzt sichtbar. Die bisherige PIN und alle bisherigen Sitzungen sind ungültig.');
    else showToast('Betriebsart gespeichert. Alle Sitzungen wurden beendet.');
    qmStTerminals();
}
async function qmTerminalPin(objId, vorhanden) {
    if (vorhanden && !(await mdConfirm('Neue PIN erzeugen? Die alte PIN gilt sofort nicht mehr und laufende Sitzungen werden beendet.', { title: 'Neue Terminal-PIN', confirmLabel: 'Neue PIN' }))) return;
    const r = await qmReq('POST', QM_API + '/terminals/' + encodeURIComponent(objId) + '/pin');
    if (qmFehler(r)) return;
    qmGeheim('Terminal-Zugang', [['Objekt-Kennung', r.data.kennung], ['PIN', r.data.pin]]);
    qmStTerminals();
}
async function qmTerminalAktiv(objId, aktiv) {
    const r = await qmReq('POST', QM_API + '/terminals/' + encodeURIComponent(objId) + '/aktiv', { aktiv: !!aktiv });
    if (qmFehler(r)) return;
    showToast(aktiv ? 'Entsperrt' : 'Gesperrt');
    qmStTerminals();
}

// ---------- Mitarbeiter-PIN ----------
hmsPagerDef('qmPinPager', 'Mitarbeiter', () => qmPinApply());
async function qmStPins() {
    const box = document.getElementById('qmStBody');
    const r = await qmGet(QM_API + '/pins');
    if (!r.ok) { box.innerHTML = qmFehlerBox(r, 'qmStPins()'); return; }
    qm.cache.pins = r.data.mitarbeiter || [];
    box.innerHTML = `
        <div class="crm-banner">${qmIcon('lightbulb')} <strong>Kurz erklärt:</strong> Jede Wachperson meldet sich am Objekt-Terminal mit einer persönlichen 4-stelligen PIN an. Sie erzeugen eine Start-PIN (wird nur einmal angezeigt, bitte persönlich weitergeben); bei der ersten Anmeldung legt die Wachperson ihre eigene PIN fest.</div>
        <div class="data-toolbar"><div class="data-toolbar-left"><md-outlined-text-field class="cust-search" label="Mitarbeiter suchen" id="qmPinQ"><md-icon slot="leading-icon">search</md-icon></md-outlined-text-field></div></div>
        <div class="data-table-card"><div id="qmPinRows"></div><div id="qmPinPager" class="be-pager"></div></div>`;
    document.getElementById('qmPinQ').addEventListener('input', e => { qm.cache.pinQ = e.target.value.toLowerCase(); qmPinApply(); });
    qmPinApply();
}
function qmPinApply() {
    const q = qm.cache.pinQ || '';
    const list = (qm.cache.pins || []).filter(m => !q || (m.name + ' ' + m.dienst_nr).toLowerCase().includes(q));
    const pg = hmsPage(list, HMS_PAGERS.qmPinPager.st, q + '|' + list.length);
    hmsPagerFill('qmPinPager', pg);
    const st = { keine: ['keine PIN', ''], start: ['Start-PIN vergeben', 'warn'], aktiv: ['eigene PIN', 'ok'], gesperrt: ['gesperrt', 'err'] };
    qmPaint(document.getElementById('qmPinRows'), `<div class="table-container"><table class="crm-table qm-table">
        <thead><tr><th>Mitarbeiter</th><th>Status</th><th>Zuletzt geändert</th><th></th></tr></thead>
        <tbody>${pg.rows.map(m => `<tr><td><strong>${qmE(m.name)}</strong><div class="crm-sub">${qmE(m.dienst_nr)}</div></td>
            <td>${qmBadge(...st[m.status])}${m.fehlversuche && m.status !== 'gesperrt' ? ` <span class="crm-muted">${m.fehlversuche} Fehlversuch(e)</span>` : ''}</td>
            <td>${m.geaendert_am ? qmE(qmDT(m.geaendert_am)) + `<div class="crm-sub">${qmE(m.geaendert_von || '')}</div>` : '–'}</td>
            <td class="crm-actions"><md-outlined-button onclick="qmPinAktion('${qmE(m.dienst_nr)}','neu')"><md-icon slot="icon">pin</md-icon>${m.status === 'keine' ? 'Start-PIN' : 'Neue Start-PIN'}</md-outlined-button>
                ${m.status === 'gesperrt' ? `<md-text-button onclick="qmPinAktion('${qmE(m.dienst_nr)}','entsperren')">Entsperren</md-text-button>`
                    : (m.status !== 'keine' ? `<md-text-button onclick="qmPinAktion('${qmE(m.dienst_nr)}','sperren')">Sperren</md-text-button>` : '')}</td></tr>`).join('')
            || '<tr><td colspan="4" class="crm-muted">Keine Mitarbeiter</td></tr>'}</tbody></table></div>`);
}
async function qmPinAktion(dn, aktion) {
    if (aktion === 'neu' && !(await mdConfirm('Neue Start-PIN erzeugen? Eine bestehende PIN gilt sofort nicht mehr.', { title: 'Start-PIN', confirmLabel: 'Erzeugen' }))) return;
    const r = await qmReq('POST', QM_API + '/pins/' + encodeURIComponent(dn) + '/' + aktion);
    if (qmFehler(r)) return;
    if (r.data.pin) qmGeheim('Start-PIN für ' + ((qm.cache.pins || []).find(m => m.dienst_nr === dn)?.name || dn), [['Start-PIN', r.data.pin]],
        'Nur jetzt sichtbar. Bei der ersten Anmeldung am Terminal legt die Wachperson ihre eigene PIN fest.');
    else showToast(aktion === 'sperren' ? 'Gesperrt' : 'Entsperrt');
    qmStPins();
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
