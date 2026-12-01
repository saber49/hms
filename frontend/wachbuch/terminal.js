/* ============================================
   Objekt-Terminal (QM module, spec §5)
   1. Objekt login: Kennung + 6-digit PIN (12 h session, only this Objekt)
   2. Objektbuch mode: assigned team leader writes directly, no attendance.
   Legacy shift mode: only workers planned here today + personal 4-digit PIN
      (start PIN → own PIN on first use)
   3. Dienstanweisung gate → Check-in → Wachbuch (shared WQm module) → Check-out
   ============================================ */
const T_API = window.location.origin + '/api/qm-terminal';
const T = { status: null, epoch: 0, startTurn: 0 };

const tEsc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const tToken = () => localStorage.getItem('qmt_token');
const tAutor = () => T.status?.leitung?.dienst_nr ?? T.status?.wachperson?.dienst_nr;
function tHeaders(json) {
    const h = { Accept: 'application/json', Authorization: 'Bearer ' + tToken() };
    if (tAutor() != null) h['X-QM-Wachperson'] = String(tAutor());
    if (json) h['Content-Type'] = 'application/json';
    return h;
}
window.showToast = function (msg, type) {
    const t = document.createElement('div');
    t.className = 't-toast' + (type === 'error' ? ' t-toast-err' : '');
    t.textContent = msg;
    document.body.appendChild(t);
    setTimeout(() => t.remove(), 3500);
};

async function tReq(method, path, body) {
    const token = tToken(), epoch = T.epoch;
    try {
        const res = await fetch(T_API + path, { method, headers: tHeaders(method !== 'GET'), cache: 'no-store', body: method === 'GET' ? undefined : JSON.stringify(body || {}) });
        const data = await res.json().catch(() => ({}));
        if (token !== tToken() || epoch !== T.epoch) return { ok: false, stale: true, data: {} };
        if (data.code === 'qm_context_changed') { window.WQm?.reset(); tStart(); return { ok: false, data }; }
        if (res.status === 401 && data.abgemeldet !== false && path !== '/wachperson') { localStorage.removeItem('qmt_token'); tLogin(data.error); return { ok: false, data }; }
        return { ok: res.ok, status: res.status, data };
    } catch (e) { return { ok: false, status: 0, data: { error: 'Keine Verbindung' } }; }
}

// ---------- 1. Objekt login ----------
function tLogin(msg = '') {
    T.epoch++;
    window.WQm?.reset();
    window.CxQmLive?.stop();
    T.live = false;
    T.status = null;
    document.getElementById('tObjekt').textContent = 'Objekt-Terminal';
    document.getElementById('tSub').textContent = '';
    document.getElementById('tTopActions').innerHTML = '';
    document.getElementById('tMain').innerHTML = `
        <form class="t-card t-login" onsubmit="tLoginSenden(event)">
            <h1><i class="fas fa-book"></i> Wachbuch</h1>
            <p class="wqm-muted">Objekt-Zugang · Zugangsdaten erhalten Sie vom Büro.</p>
            <label class="wqm-label">Objekt-Kennung</label><input id="tKennung" class="wqm-input" autocomplete="username" autocapitalize="characters" placeholder="z. B. HMS-LAGER-01" required>
            <label class="wqm-label">PIN (6 Ziffern)</label><input id="tPin" class="wqm-input" type="password" inputmode="numeric" maxlength="6" pattern="\\d{6}" autocomplete="current-password" required>
            <div class="wqm-err">${tEsc(msg)}</div>
            <button class="wqm-primary">Anmelden</button>
        </form>`;
}
async function tLoginSenden(e) {
    e.preventDefault();
    const epoch = T.epoch;
    const r = await fetch(T_API + '/login', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ kennung: document.getElementById('tKennung').value, pin: document.getElementById('tPin').value }) })
        .then(async x => ({ ok: x.ok, data: await x.json().catch(() => ({})) })).catch(() => ({ ok: false, data: { error: 'Keine Verbindung' } }));
    if (epoch !== T.epoch) return;
    if (!r.ok) return tLogin(r.data.error || 'Anmeldung fehlgeschlagen');
    localStorage.setItem('qmt_token', r.data.token);
    tStart();
}
async function tLogout() {
    if (!confirm('Gerät vom Objekt abmelden?')) return;
    T.epoch++;
    window.WQm?.reset();
    await tReq('POST', '/logout');
    localStorage.removeItem('qmt_token');
    tLogin();
}

// ---------- 2. Wer bist du? ----------
async function tStart() {
    const turn = ++T.startTurn;
    if (!tToken()) return tLogin();
    const r = await tReq('GET', '/status');
    if (r.stale || turn !== T.startTurn) return;
    if (!r.ok) return r.status === 0 ? (document.getElementById('tMain').innerHTML = '<div class="wqm-empty"><i class="fas fa-wifi"></i><p>Keine Verbindung</p><button class="wqm-secondary" onclick="tStart()">Erneut versuchen</button></div>') : null;
    T.status = r.data;
    if (window.CxQmLive && !T.live) { T.live = true; CxQmLive.start({ base: T_API, headers: tHeaders, onChange: () => { if (document.getElementById('wqmSheet')) return; if (tAutor() != null && window.WQm) WQm.refresh(); } }); }
    const o = r.data.objekt || {};
    document.getElementById('tObjekt').textContent = o.objektname || r.data.kennung;
    document.getElementById('tSub').textContent = [o.adresse, [o.plz, o.stadt].filter(Boolean).join(' ')].filter(Boolean).join(', ');
    document.getElementById('tTopActions').innerHTML = r.data.wachperson
        ? `<span class="t-person"><i class="fas fa-user-shield"></i> ${tEsc(r.data.wachperson.name)}</span><button class="t-btn" onclick="tWechseln()"><i class="fas fa-user-group"></i> Wachperson wechseln</button>`
        : `<button class="t-btn" onclick="tLogout()"><i class="fas fa-power-off"></i> Gerät abmelden</button>`;
    if (r.data.leitung) {
        document.getElementById('tTopActions').insertAdjacentHTML('afterbegin', `<span class="t-person"><i class="fas fa-user-shield"></i> Teamleitung: ${tEsc(r.data.leitung.name)}</span>`);
    }
    if (!r.data.wachbuch_aktiv) { document.getElementById('tMain').innerHTML = '<div class="wqm-empty"><i class="fas fa-book"></i><p>Für dieses Objekt ist das Wachbuch nicht aktiv.</p></div>'; return; }
    return r.data.betriebsart === 'objektbuch' ? tObjektbuch() : (r.data.wachperson ? tDienst() : tWerBistDu());
}

function tObjektbuch() {
    document.getElementById('tMain').innerHTML = `<div class="t-card"><h2>Objektwachbuch</h2>
        <p class="wqm-muted">Ein gemeinsames Buch für dieses Objekt · Verantwortlich: ${tEsc(T.status.leitung.name)}.
        Diese Anmeldung erfasst keine Arbeitszeit.</p><div id="tWqm"></div></div>`;
    return WQm.mount(document.getElementById('tWqm'), tWqmCfg('wachbuch'));
}

function tGeplantePersonen() {
    const personen = new Map();
    for (const schicht of T.status?.geplant || []) {
        const dn = String(schicht.dienst_nr ?? '');
        if (!dn) continue;
        if (!personen.has(dn)) personen.set(dn, []);
        personen.get(dn).push(schicht);
    }
    return [...personen.values()].map(schichten => {
        // Keep all assignments; the active shift takes precedence on the card.
        const aktuell = schichten.find(p => p.status === 'aktiv' || p.status === 'pause')
            || schichten.find(p => !p.status) || schichten[0];
        return { ...aktuell, schichten };
    });
}

function tWerBistDu() {
    window.WQm?.reset();
    const g = tGeplantePersonen();
    document.getElementById('tMain').innerHTML = `<div class="t-card"><h2>Wer bist du?</h2>
        <p class="wqm-muted">Wähle deinen Namen und melde dich mit deiner persönlichen PIN an.</p>
        ${T.status.notfallkontakte ? `<details class="wqm-notfall"><summary><i class="fas fa-phone"></i> Notfallkontakte</summary><div>${tEsc(T.status.notfallkontakte).replace(/\n/g, '<br>')}</div></details>` : ''}
        ${g.length ? `<div class="t-people">${g.map((p, i) => `<button class="t-p" data-t-idx="${i}">
            <i class="fas fa-user"></i><strong>${tEsc(p.name)}</strong><span>${tEsc(p.plan_von)}–${tEsc(p.plan_bis)}${p.status === 'aktiv' ? ' · im Dienst' : p.status === 'pause' ? ' · Pause' : p.status === 'beendet' ? ' · beendet' : ''}${p.schichten.length > 1 ? ' · ' + p.schichten.length + ' Schichten' : ''}</span></button>`).join('')}</div>`
            : '<p class="wqm-muted">Heute ist für dieses Objekt niemand eingeplant.</p>'}</div>`;
    // Names/numbers stay in JS memory and are bound through listeners — never
    // interpolated into handler code (HTML escaping is not JS escaping).
    document.querySelectorAll('.t-p[data-t-idx]').forEach(b => b.addEventListener('click', () => {
        const p = g[+b.dataset.tIdx];
        if (p) tPinDialog(p.dienst_nr, p.name);
    }));
}

function tPinDialog(dn, name, neu = false, fehler = '') {
    document.getElementById('tMain').innerHTML = `<form class="t-card t-login" id="tPinForm">
        <h2>${tEsc(name)}</h2>
        <label class="wqm-label">${neu ? 'Start-PIN' : 'Deine PIN'}</label><input id="tP1" class="wqm-input t-pin" type="password" inputmode="numeric" maxlength="4" pattern="\\d{4}" required autofocus>
        ${neu ? `<p class="wqm-muted">Lege jetzt deine eigene 4-stellige PIN fest (keine gleichen Ziffern, keine Folgen wie 1234).</p>
            <label class="wqm-label">Neue PIN</label><input id="tP2" class="wqm-input t-pin" type="password" inputmode="numeric" maxlength="4" pattern="\\d{4}" required>
            <label class="wqm-label">Neue PIN wiederholen</label><input id="tP3" class="wqm-input t-pin" type="password" inputmode="numeric" maxlength="4" pattern="\\d{4}" required>` : ''}
        <div class="wqm-err">${tEsc(fehler)}</div>
        <button class="wqm-primary">Anmelden</button>
        <button type="button" class="wqm-secondary" onclick="tWerBistDu()">Zurück</button></form>`;
    document.getElementById('tPinForm').addEventListener('submit', e => tPinSenden(e, dn, name, neu));
}
async function tPinSenden(e, dn, name, neu) {
    e.preventDefault();
    const epoch = T.epoch;
    const body = { dienst_nr: dn, pin: document.getElementById('tP1').value };
    if (neu) {
        if (document.getElementById('tP2').value !== document.getElementById('tP3').value) return tPinDialog(dn, name, true, 'Die neuen PINs stimmen nicht überein.');
        body.neue_pin = document.getElementById('tP2').value;
    }
    const r = await tReq('POST', '/wachperson', body);
    if (r.stale || epoch !== T.epoch) return;
    if (r.data.neue_pin_noetig) return tPinDialog(dn, name, true, neu ? r.data.error : '');
    if (!r.ok) return tPinDialog(dn, name, false, r.data.error || 'Anmeldung fehlgeschlagen');
    tStart();
}
async function tWechseln() {
    T.epoch++;
    window.WQm?.reset();
    const r = await tReq('POST', '/wachperson/abmelden');
    if (!r.ok) return showToast(r.data.error || 'Abmelden fehlgeschlagen. Bitte erneut versuchen.', 'error');
    tStart();
}

// ---------- 3. Dienst ----------
function tWqmCfg(view) {
    return {
        base: T_API, label: T.status.label, view, uebergabe: false, headers: tHeaders,
        onAuthLost: () => tStart(), hinweisOhneDienst: 'Bitte zuerst einchecken.',
        nachBestaetigung: () => T.status?.betriebsart === 'objektbuch' ? tObjektbuch() : tDienst(),
        wachbuchPdf: tWachbuchPdf,
    };
}
async function tWachbuchPdf(button, datum) {
    if (button.disabled || T.pdfBusy) return;
    const original = button.innerHTML;
    const token = tToken(), dienstNr = tAutor(), epoch = T.epoch;
    button.disabled = true;
    T.pdfBusy = true;
    button.textContent = 'PDF wird erstellt...';
    try {
        const query = T.status?.betriebsart === 'objektbuch' && datum ? '?datum=' + encodeURIComponent(datum) : '';
        const res = await fetch(T_API + '/wachbuch/pdf' + query, {
            headers: { ...tHeaders(false), Accept: 'application/pdf, application/json' }, cache: 'no-store',
        });
        if (token !== tToken() || epoch !== T.epoch || dienstNr !== tAutor()) return;
        if (res.status === 401) { localStorage.removeItem('qmt_token'); tLogin('Sitzung abgelaufen. Bitte erneut anmelden.'); return; }
        if (!res.ok) {
            const data = await res.json().catch(() => ({}));
            if (res.status === 403) tStart();
            throw new Error(data.error || (res.status === 429 ? 'Zu viele Exporte. Bitte kurz warten.' : 'PDF konnte nicht erstellt werden.'));
        }
        const blob = await res.blob();
        if (!res.headers.get('Content-Type')?.includes('application/pdf') || await blob.slice(0, 5).text() !== '%PDF-') {
            throw new Error('Der Server hat keine gültige PDF-Datei geliefert.');
        }
        // A download on a shared device must not outlive a change of identity.
        if (token !== tToken() || epoch !== T.epoch || dienstNr !== tAutor()) return;
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        const filename = /filename="([^"]+)"/i.exec(res.headers.get('Content-Disposition') || '')?.[1];
        link.download = filename ? filename.replace(/[^A-Za-z0-9_.-]/g, '_') : 'Wachbuch_Schicht.pdf';
        document.body.appendChild(link);
        link.click();
        link.remove();
        setTimeout(() => URL.revokeObjectURL(url), 60000);
    } catch (e) {
        showToast(e instanceof TypeError ? 'Keine Verbindung. PDF-Export benötigt eine Internetverbindung.' : e.message, 'error');
    } finally {
        T.pdfBusy = false;
        button.disabled = false;
        button.innerHTML = original;
    }
}
async function tDienst() {
    const ich = tGeplantePersonen().find(p => String(p.dienst_nr) === String(T.status.wachperson.dienst_nr)) || {};
    const imDienst = ich.status === 'aktiv' || ich.status === 'pause';
    const main = document.getElementById('tMain');
    main.innerHTML = `<div class="t-bar">
            ${imDienst ? `<button class="t-big t-out" onclick="tCheckOut()"><i class="fas fa-right-from-bracket"></i> Check-out</button>`
                : (ich.status === 'beendet' ? '<span class="wqm-muted">Dienst beendet</span>' : `<button class="t-big t-in" onclick="tCheckIn()"><i class="fas fa-right-to-bracket"></i> Check-in</button>`)}
        </div><div id="tWqm"></div>`;
    WQm.mount(document.getElementById('tWqm'), tWqmCfg(imDienst ? 'wachbuch' : 'dienstanweisungen'));
}
async function tCheckIn() {
    const r = await tReq('POST', '/check-in');
    if (r.data.da_sperre) { showToast('Check-in noch nicht möglich — bitte zuerst die Dienstanweisung lesen und bestätigen.', 'error'); return WQm.zeige('dienstanweisungen', r.data.da_sperre.id); }
    if (!r.ok) return showToast(r.data.error || 'Check-in fehlgeschlagen', 'error');
    showToast('Dienstbeginn ' + new Date().toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' }));
    tStart();
}
function tCheckOut() {
    WQm.oeffne('Check-out', `<div class="wqm-sheet-body">
        <label for="tUebergabe" class="wqm-label">Hinweis an die Folgeschicht (optional)</label><textarea id="tUebergabe" class="wqm-input" rows="3" maxlength="2000"></textarea></div>
        <div class="wqm-sheet-footer"><button type="button" class="wqm-primary" id="tCheckOutSave" data-wqm-submit onclick="tCheckOutSenden()">Dienst beenden</button></div>`);
}
async function tCheckOutSenden() {
    const button = document.getElementById('tCheckOutSave');
    if (!button || button.disabled) return;
    button.disabled = true;
    const r = await tReq('POST', '/check-out', { uebergabe: document.getElementById('tUebergabe').value.trim() || null });
    button.disabled = false;
    if (!r.ok) return showToast(r.data.error || 'Check-out fehlgeschlagen', 'error');
    WQm.zu(true);
    showToast('Dienstende — du bist abgemeldet');
    tStart();
}

document.addEventListener('DOMContentLoaded', tStart);
