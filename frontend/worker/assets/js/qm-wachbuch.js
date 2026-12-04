/* ============================================
   Clood-X — Wachbuch + Dienstanweisungen (QM module), shared UI
   One worker account flow in the app and browser (base …/worker-app/qm):
     GET  /wachbuch · POST /wachbuch/eintraege · POST /wachbuch/eintraege/{id}/fotos
     GET  /wachbuch/fotos/{id} · POST /wachbuch/hinweise/{id}/umgesetzt
     GET  /dienstanweisungen · GET /dienstanweisungen/{id}/link · POST …/bestaetigen
   Offline is mandatory (spec §11): entries and photos go into an IndexedDB
   queue and are sent automatically; the device time is kept (nachgereicht).
   ============================================ */
(function () {
    'use strict';

    const ARTEN_BUTTONS = [
        ['notiz', 'Notiz', 'fa-pen'], ['vorkommnis', 'Vorkommnis', 'fa-triangle-exclamation'], ['alarm', 'Alarm', 'fa-bell'],
        ['besucher', 'Besucher', 'fa-id-badge'], ['lieferung', 'Lieferung', 'fa-truck'],
        ['uebergabe', 'Übergabe', 'fa-right-left'], ['foto', 'Foto', 'fa-camera'],
    ];
    const ICON = { dienstbeginn: 'fa-right-to-bracket', dienstende: 'fa-right-from-bracket', notiz: 'fa-pen', vorkommnis: 'fa-triangle-exclamation', alarm: 'fa-bell',
        besucher: 'fa-id-badge', lieferung: 'fa-truck', foto: 'fa-camera', uebergabe: 'fa-right-left', hinweis: 'fa-bullhorn', berichtigung: 'fa-eraser' };
    const FREIGABE = { objektleitung: 'Objektleitung', auftraggeber: 'Auftraggeber', haustechnik: 'Haustechnik', empfang: 'Empfang', liste_kunde: 'Liste des Kunden', ohne: 'ohne' };

    let cfg = null;           // { base, headers(json), onAuthLost(), label }
    let state = { data: null, view: 'wachbuch', das: null, root: null };
    let session = null, mountTurn = 0;
    const photoUrls = new Set();

    function contextKey(options) {
        const h = options?.headers(false) || {};
        const auth = h.Authorization || h.authorization;
        if (!auth || /^Bearer (null|undefined)?$/.test(auth)) return null;
        // Keep the existing worker cache key; the empty slot was reserved for terminal guards.
        return JSON.stringify([options.base, auth, '']);
    }
    const current = ctx => !!ctx && session === ctx && contextKey(ctx.options) === ctx.key;
    const stale = () => ({ ok: false, status: -1, stale: true, data: {} });
    function releasePhotos() {
        photoUrls.forEach(url => URL.revokeObjectURL(url));
        photoUrls.clear();
    }
    function reset() {
        session = null;
        cfg = null;
        mountTurn++;
        zu(true);
        if (state.root) state.root.innerHTML = '';
        releasePhotos();
        state = { data: null, view: 'wachbuch', das: null, root: null };
    }

    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const zeit = ts => { const d = new Date(ts); return isNaN(d) ? '' : d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' }); };
    const uuid = () => (crypto.randomUUID ? crypto.randomUUID() : Date.now().toString(36) + Math.random().toString(36).slice(2));
    const toast = (m, t) => (typeof window.showToast === 'function' ? window.showToast(m, t) : alert(m));

    async function req(method, path, body, isForm, ctx = session) {
        if (!current(ctx)) return stale();
        const h = !isForm && method !== 'GET' ? ctx.jsonHeaders : ctx.headers;
        try {
            const res = await fetch(ctx.options.base + path, { method, headers: h, cache: 'no-store', body: method === 'GET' ? undefined : (isForm ? body : JSON.stringify(body || {})) });
            if (!current(ctx)) return stale();
            const data = await res.json().catch(() => ({}));
            if (!current(ctx)) return stale();
            if (res.status === 401) {
                const onAuthLost = ctx.options.onAuthLost;
                reset();
                onAuthLost && onAuthLost();
                return stale();
            }
            if (res.ok && path.split('?')[0] === '/wachbuch' && /^[a-f0-9]{64}$/.test(data.offline_owner || '')) {
                const hash = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(JSON.stringify([ctx.options.base, data.offline_owner])));
                if (!current(ctx)) return stale();
                const owner = [...new Uint8Array(hash)].map(x => x.toString(16).padStart(2, '0')).join('');
                if (ctx.owner && ctx.owner !== owner) {
                    try { localStorage.removeItem('cx_qm_owner:' + ctx.cacheKey); } catch (e) { /* storage unavailable */ }
                    const onAuthLost = ctx.options.onAuthLost;
                    reset();
                    onAuthLost && onAuthLost();
                    return stale();
                }
                ctx.owner = owner;
                try { localStorage.setItem('cx_qm_owner:' + ctx.cacheKey, ctx.owner); } catch (e) { /* session-only cache */ }
            }
            if (res.status === 413) data.error = data.error || 'Das Foto ist für den Server zu groß. Bitte ein kleineres Bild wählen.';
            return { ok: res.ok, status: res.status, data };
        } catch (e) {
            if (!current(ctx)) return stale();
            return { ok: false, status: 0, data: { error: 'offline' } };   // status 0 = no network
        }
    }

    // ---------------------------------------------------------------
    // Offline queue (IndexedDB) — entries first, then their photos
    // ---------------------------------------------------------------
    const DB = { db: null };
    function idb() {
        if (DB.db) return Promise.resolve(DB.db);
        return new Promise((res, rej) => {
            const r = indexedDB.open('cx-qm', 2);
            r.onupgradeneeded = () => {
                const store = r.result.objectStoreNames.contains('queue')
                    ? r.transaction.objectStore('queue')
                    : r.result.createObjectStore('queue', { keyPath: 'id', autoIncrement: true });
                if (!store.indexNames.contains('owner')) store.createIndex('owner', 'owner');
            };
            r.onsuccess = () => { DB.db = r.result; res(DB.db); };
            r.onerror = () => rej(r.error);
        });
    }
    async function qAdd(item, ctx) {
        const db = await idb();
        if (!current(ctx) || !ctx.owner) throw new Error('Sicherer Offline-Kontext nicht verfügbar.');
        return new Promise((resolve, reject) => {
            const tx = db.transaction('queue', 'readwrite');
            tx.objectStore('queue').add({ ...item, owner: ctx.owner });
            tx.oncomplete = resolve;
            tx.onerror = tx.onabort = () => reject(tx.error || new Error('Offline-Speicher nicht verfügbar.'));
        });
    }
    async function qAll(ctx = session) {
        if (!current(ctx) || !ctx.owner) return [];
        const db = await idb();
        if (!current(ctx)) return [];
        return new Promise((resolve, reject) => {
            // Unscoped legacy records stay quarantined; never infer an owner.
            const q = db.transaction('queue').objectStore('queue').index('owner').getAll(ctx.owner);
            // Retired drafts stay in storage but no longer count or block synchronization.
            q.onsuccess = () => resolve((q.result || []).filter(it => it.kind !== 'eintrag' || it.body?.art !== 'schluessel'));
            q.onerror = () => reject(q.error);
        });
    }
    async function qDel(id) { const db = await idb(); return new Promise((resolve, reject) => { const tx = db.transaction('queue', 'readwrite'); tx.objectStore('queue').delete(id); tx.oncomplete = resolve; tx.onerror = tx.onabort = () => reject(tx.error); }); }
    async function qCount(ctx) { try { return (await qAll(ctx)).length; } catch (e) { return 0; } }
    const uuidMap = ctx => { try { return JSON.parse(localStorage.getItem('cx_qm_uuid:' + ctx.owner) || '{}'); } catch (e) { return {}; } };
    const uuidSet = (ctx, u, id) => { const m = uuidMap(ctx); m[u] = id; localStorage.setItem('cx_qm_uuid:' + ctx.owner, JSON.stringify(m)); };

    let flushing = false;
    async function flush() {
        const ctx = session;
        if (flushing || !current(ctx) || !ctx.owner) return;
        flushing = true;
        try {
            const items = (await qAll(ctx)).sort((a, b) => (a.kind === 'foto') - (b.kind === 'foto') || a.id - b.id);
            for (const it of items) {
                if (!current(ctx)) break;
                if (it.kind === 'eintrag') {
                    const r = await sendEintrag(it.body, it.blob, it.meta, ctx);
                    if (!current(ctx) || r.status === 0 || r.status >= 500 || [401, 403, 429].includes(r.status)) break;
                    if (r.ok && r.data.eintrag) uuidSet(ctx, it.body.client_uuid, r.data.eintrag.id);
                    if (r.ok) await qDel(it.id);
                    else break; // Keep rejected evidence for recovery, not silent deletion.
                } else {
                    const id = uuidMap(ctx)[it.eintrag_uuid];
                    if (!id) continue;
                    const r = await sendFoto(id, it.blob, it.meta, ctx);
                    if (!current(ctx) || !r.ok) break;
                    await qDel(it.id);
                }
            }
        } catch (e) { /* storage unavailable — retry later */ }
        finally { flushing = false; }
        if (!current(ctx)) { if (current(session)) flush(); return; }
        if (state.root && state.view === 'wachbuch') render();
    }
    window.addEventListener('online', () => flush());
    window.addEventListener('storage', () => { if (session && !current(session)) reset(); });

    // ---------------------------------------------------------------
    // Photos: camera → GPS (max 5 s) → scaled to 1600 px
    // ---------------------------------------------------------------
    function gps() {
        return new Promise(res => {
            if (!navigator.geolocation) return res(null);
            const t = setTimeout(() => res(null), 5000);
            navigator.geolocation.getCurrentPosition(p => { clearTimeout(t); res({ lat: p.coords.latitude, lng: p.coords.longitude, genauigkeit_m: Math.round(p.coords.accuracy) }); },
                () => { clearTimeout(t); res(null); }, { enableHighAccuracy: true, timeout: 5000, maximumAge: 0 });
        });
    }
    function dataUrlBlob(dataUrl) {
        const [kopf, daten] = String(dataUrl || '').split(',');
        if (!daten) return null;
        const bin = atob(daten);
        const bytes = new Uint8Array(bin.length);
        for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
        return new Blob([bytes], { type: (kopf.match(/data:([^;,]+)/) || [])[1] || 'image/jpeg' });
    }
    function canvasBlob(c, quality) {
        return new Promise(resolve => {
            let done = false;
            const finish = b => { if (!done) { done = true; resolve(b); } };
            const fallback = () => {
                if (done) return;
                try { finish(dataUrlBlob(c.toDataURL('image/jpeg', quality))); } catch (e) { finish(null); }
            };
            // WKWebView can return null from toBlob for very large camera
            // images. toDataURL uses a separate implementation and the image
            // is already scaled down here, so this is a safe fallback.
            try { c.toBlob(b => b ? finish(b) : fallback(), 'image/jpeg', quality); } catch (e) { fallback(); }
            setTimeout(fallback, 1200);
        });
    }
    function bildElement(file) {
        return new Promise((resolve, reject) => {
            const url = URL.createObjectURL(file);
            const img = new Image();
            img.onload = () => resolve({ quelle: img, width: img.naturalWidth, height: img.naturalHeight, freigeben: () => URL.revokeObjectURL(url) });
            img.onerror = () => { URL.revokeObjectURL(url); reject(new Error('Bild konnte nicht gelesen werden')); };
            img.src = url;
        });
    }
    async function bildQuelle(file) {
        if (typeof createImageBitmap === 'function') {
            try {
                const bmp = await createImageBitmap(file);
                return { quelle: bmp, width: bmp.width, height: bmp.height, freigeben: () => bmp.close && bmp.close() };
            } catch (e) { /* WKWebView sometimes fails here although <img> can decode the file */ }
        }
        return bildElement(file);
    }
    async function verkleinern(file) {
        // Never silently send an oversized original when mobile Safari cannot
        // transcode it: PHP would drop the invalid upload and the entry looked
        // as if no photo had been selected at all.
        const ORIGINAL_FALLBACK_MAX = 14 * 1024 * 1024;
        for (const [maxPx, quality] of [[1600, 0.85], [1200, 0.78]]) {
            let bild = null;
            try {
                bild = await bildQuelle(file);
                const f = Math.min(1, maxPx / Math.max(bild.width, bild.height));
                const c = document.createElement('canvas');
                c.width = Math.max(1, Math.round(bild.width * f));
                c.height = Math.max(1, Math.round(bild.height * f));
                c.getContext('2d').drawImage(bild.quelle, 0, 0, c.width, c.height);
                const blob = await canvasBlob(c, quality);
                if (blob && blob.size > 0 && blob.size <= 15 * 1024 * 1024) return blob;
            } catch (e) { /* next size / original fallback */ } finally {
                if (bild && bild.freigeben) bild.freigeben();
            }
        }
        if (file.size > 0 && file.size <= ORIGINAL_FALLBACK_MAX) return file;
        throw new Error('Das Foto ist zu groß und konnte auf diesem Gerät nicht verkleinert werden. Bitte erneut mit geringerer Auflösung aufnehmen.');
    }
    function sendFoto(eintragId, blob, meta, ctx) {
        const fd = new FormData();
        fd.append('foto', blob, 'foto.jpg');
        Object.entries(meta || {}).forEach(([k, v]) => { if (v != null) fd.append(k, v); });
        return req('POST', '/wachbuch/eintraege/' + eintragId + '/fotos', fd, true, ctx);
    }
    function sendEintrag(body, blob, meta, ctx) {
        if (!blob) return req('POST', '/wachbuch/eintraege', body, false, ctx);
        const fd = new FormData();
        Object.entries(body || {}).forEach(([k, v]) => {
            if (v != null) fd.append(k, typeof v === 'object' ? JSON.stringify(v) : v);
        });
        fd.append('foto', blob, 'foto.jpg');
        Object.entries(meta || {}).forEach(([k, v]) => { if (v != null) fd.append(k, v); });
        return req('POST', '/wachbuch/eintraege', fd, true, ctx);
    }

    // ---------------------------------------------------------------
    // Render
    // ---------------------------------------------------------------
    async function konfig(options) {
        const key = contextKey(options);
        let fresh = false;
        if (!session || session.key !== key) {
            reset();
            const turn = ++mountTurn;
            try {
                if (!key || !crypto.subtle) throw new Error('Sicherer Sitzungskontext nicht verfügbar. Bitte neu anmelden.');
                const hash = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(key));
                if (turn !== mountTurn || contextKey(options) !== key) return;
                const cacheKey = [...new Uint8Array(hash)].map(x => x.toString(16).padStart(2, '0')).join('');
                const cachedOwner = localStorage.getItem('cx_qm_owner:' + cacheKey);
                session = { key, cacheKey, owner: /^[a-f0-9]{64}$/.test(cachedOwner || '') ? cachedOwner : null,
                    headers: { ...options.headers(false) }, jsonHeaders: { ...options.headers(true) }, options };
                fresh = true;
            } catch (e) {
                return null;
            }
        }
        session.options = options;
        cfg = options;
        if (fresh || !session.owner) {
            const ctx = session;
            await req('GET', '/wachbuch', undefined, false, ctx);
            if (!current(ctx)) return null;
        }
        return session;
    }

    async function mount(root, options) {
        root.innerHTML = '<div class="wqm-loading"><i class="fas fa-spinner fa-spin"></i></div>';
        const ctx = await konfig(options);
        if (!current(ctx)) {
            if (!session) root.innerHTML = '<div class="wqm-empty">Sicherer Sitzungskontext nicht verfügbar. Bitte neu anmelden.</div>';
            return;
        }
        const turn = ++mountTurn;
        state.root = root;
        state.view = options.view || state.view;
        root.innerHTML = '<div class="wqm-loading"><i class="fas fa-spinner fa-spin"></i></div>';
        flush();
        if (state.view === 'dienstanweisungen') return renderDa();
        const r = await req('GET', '/wachbuch');
        if (!current(ctx) || turn !== mountTurn || r.stale) return;
        if (r.status === 0 && state.data) return render(true);
        state.data = r.ok ? r.data : null;
        return render(r.status === 0);
    }

    function tabs() {
        const offen = (state.das || []).filter(d => !d.bestaetigt_am).length;
        return `<div class="wqm-tabs">
            <button class="${state.view === 'wachbuch' ? 'on' : ''}" onclick="WQm.zeige('wachbuch')"><i class="fas fa-book"></i> ${esc(cfg.label || 'Wachbuch')}</button>
            <button class="${state.view === 'dienstanweisungen' ? 'on' : ''}" onclick="WQm.zeige('dienstanweisungen')"><i class="fas fa-file-shield"></i> Dienstanweisungen${offen ? ` <span class="wqm-badge">${offen}</span>` : ''}</button>
        </div>`;
    }

    async function render(offline = false) {
        const ctx = session;
        if (!current(ctx)) return;
        const turn = mountTurn;
        const d = state.data;
        const pending = await qCount(ctx);
        if (!current(ctx) || turn !== mountTurn || d !== state.data || state.view !== 'wachbuch') return;
        releasePhotos();
        if (cfg.label == null && d?.label) cfg.label = d.label;
        if (!d) { state.root.innerHTML = tabs() + `<div class="wqm-empty"><i class="fas fa-wifi"></i><p>Keine Verbindung. Einträge werden gespeichert, sobald das Netz zurück ist.</p></div>`; return; }
        if (!d.aktiv) {
            state.root.innerHTML = tabs() + `<div class="wqm-empty"><i class="fas fa-book"></i><p>${esc(d.hinweis || 'Kein laufender Dienst an einem Objekt mit ' + (d.label || 'Wachbuch') + '.')}</p>
                ${d.hinweis ? '' : `<p class="wqm-muted">${esc(cfg.hinweisOhneDienst || 'Nach dem Check-in kannst du hier dein ' + (d.label || 'Wachbuch') + ' führen.')}</p>`}</div>`;
            return;
        }
        const s = d.schicht;
        const schreibbar = d.schreibbar !== false;
        const offeneHinweise = (d.hinweise || []).filter(h => !h.umgesetzt_am);
        const struck = new Set(d.eintraege.filter(e => e.berichtigt_durch).map(e => e.id));
        state.root.innerHTML = tabs() + `
            <div class="wqm-head">
                <div><strong>${esc(s.objektname)}</strong><div class="wqm-muted">Plan ${esc(s.plan_von)}–${esc(s.plan_bis)} · ${s.status === 'pause' ? 'Pause' : 'im Dienst'}</div></div>
                ${pending || offline ? `<span class="wqm-pending"><i class="fas fa-cloud-arrow-up"></i> ${pending} wartet auf Netz</span>` : ''}
            </div>
            ${Array.isArray(d.team) ? `<div class="wqm-hinweis"><i class="fas fa-users" aria-hidden="true"></i><div><strong>Team-Wachbuch</strong>
                <ul>${d.team.map(m => `<li>${esc(m.name)}${m.beginn ? ' · Beginn ' + esc(m.beginn) : ''}</li>`).join('')}</ul></div>
                ${schreibbar ? '<button type="button" onclick="WQm.teamBearbeiten()">Team bearbeiten</button>' : ''}</div>` : ''}
            ${d.notfallkontakte ? `<details class="wqm-notfall"><summary><i class="fas fa-phone"></i> Notfallkontakte</summary><div>${esc(d.notfallkontakte).replace(/\n/g, '<br>')}</div></details>` : ''}
            ${offeneHinweise.map(h => `<div class="wqm-hinweis"><i class="fas fa-bullhorn"></i><div><strong>Hinweis vom Kunden · ${zeit(h.zeit)}</strong><div>${esc(h.text)}</div></div>
                ${schreibbar ? `<button onclick="WQm.umgesetzt(${h.id})">Umgesetzt</button>` : ''}</div>`).join('')}
            ${(d.offene_besucher || []).length ? `<div class="wqm-hinweis"><i class="fas fa-id-badge"></i><div><strong>Offene Besucheranmeldungen</strong>
                ${(d.offene_besucher || []).map(v => `<div>${esc(v.name)} · ${esc(v.ziel)} · ${zeit(v.zeit)}
                    ${schreibbar ? `<button onclick="WQm.neu('besucher',null,${v.id})">Abmelden</button>` : ''}</div>`).join('')}</div></div>` : ''}
            ${d.uebergabe_checkliste && (d.offene_uebergaben || []).length ? `<div class="wqm-hinweis"><i class="fas fa-right-left"></i>
                <div><strong>Übergabe zur Übernahme</strong> · ${esc(d.offene_uebergaben.map(h => h.von).join(', '))}</div></div>` : ''}
            ${schreibbar ? `<div class="wqm-grid">${ARTEN_BUTTONS.map(([a, l, i]) => `<button class="wqm-art wqm-art-${a}" onclick="WQm.neu('${a}')"><i class="fas ${i}"></i><span>${l}</span></button>`).join('')}</div>` : '<p class="wqm-muted">Dieses Schichtblatt ist gegengezeichnet und schreibgeschützt.</p>'}
            ${cfg.uebergabe ? `<label class="wqm-label">Hinweis an die Folgeschicht (wird beim Check-out übergeben)</label>
                <textarea class="wqm-input" rows="2" maxlength="2000" oninput="WQm.hinweis(this.value)">${esc(localStorage.getItem('cx_qm_uebergabe:' + ctx.owner) || '')}</textarea>` : ''}
            <div class="wqm-list">${d.eintraege.filter(e => e.art !== 'teamliste').reverse().map(e => `
                <div class="wqm-e wqm-e-${esc(e.art)}${struck.has(e.id) ? ' wqm-struck' : ''}">
                    <div class="wqm-e-time">${zeit(e.zeit)}<small>#${e.nr}</small></div>
                    <div class="wqm-e-body">
                        <div class="wqm-e-head"><i class="fas ${ICON[e.art] || 'fa-pen'}"></i> <strong>${esc(e.art_label)}</strong>${e.ort ? ' · ' + esc(e.ort) : ''}
                            ${e.nachgereicht ? '<span class="wqm-chip">nachgereicht</span>' : ''}${e.ref_id ? '<span class="wqm-chip">Berichtigung</span>' : ''}</div>
                        ${e.text ? `<div class="wqm-e-text">${esc(e.text)}</div>` : ''}
                        ${e.fotos.length ? `<div class="wqm-e-fotos">${e.fotos.map(f => `<img data-wqm-foto="${f.id}" alt="">`).join('')}</div>` : ''}
                    </div>
                    ${schreibbar && !e.auto && e.art !== 'berichtigung' && !struck.has(e.id) && e.dienst_nr ? `<button class="wqm-e-fix" title="Berichtigen" onclick="WQm.neu('berichtigung', ${e.id})"><i class="fas fa-eraser"></i></button>` : ''}
                </div>`).join('')}</div>`;
        state.root.querySelectorAll('img[data-wqm-foto]').forEach(async img => {
            try {
                const res = await fetch(ctx.options.base + '/wachbuch/fotos/' + img.dataset.wqmFoto, { headers: ctx.headers, cache: 'no-store' });
                if (res.ok && current(ctx)) {
                    const blob = await res.blob();
                    if (!current(ctx) || !img.isConnected) return;
                    const url = URL.createObjectURL(blob);
                    photoUrls.add(url);
                    img.src = url;
                }
            } catch (e) { /* offline */ }
        });
    }

    // ---------------------------------------------------------------
    // Entry sheet
    // ---------------------------------------------------------------
    function feld(id, label, attrs = '') { return `<label for="${id}" class="wqm-label">${label}</label><input id="${id}" class="wqm-input" ${attrs}>`; }
    function janein(id, label) { return `<label class="wqm-check"><input type="checkbox" id="${id}"> ${label}</label>`; }

    function neu(art, refId = null, besucherId = null) {
        if (!current(session) || !state.data?.aktiv || state.data.schreibbar === false) return;
        const d = state.data;
        const fotoPflicht = d?.fotopflicht && art === 'vorkommnis';
        const ref = refId ? d.eintraege.find(e => e.id === refId) : null;
        const besucher = besucherId ? (d.offene_besucher || []).find(v => v.id === besucherId) : null;
        if (besucherId && !besucher) return toast('Besucheranmeldung nicht mehr offen.', 'error');
        const spezifisch = {
            besucher: feld('wq_name', 'Name *') + feld('wq_firma', 'Firma') + feld('wq_ziel', 'Ziel / Ansprechpartner *') + feld('wq_kennz', 'Kennzeichen', 'maxlength="20"')
                + (d.besuchszeit_ende ? `<p class="wqm-muted">Besuchszeit bis ${esc(d.besuchszeit_ende)} Uhr. Späte Besuche begründen.</p>` : '')
                + feld('wq_ausnahme', 'Ausnahme bei spätem Besuch')
                + janein('wq_angemeldet', 'angemeldet') + janein('wq_ausweis', d.besucher_ausweis_pflicht ? 'Ausweis geprüft *' : 'Ausweis geprüft'),
            lieferung: feld('wq_firma', 'Firma *') + feld('wq_person', 'Person') + feld('wq_kennz', 'Kennzeichen', 'maxlength="20"') + feld('wq_zweck', 'Zweck')
                + `<label class="wqm-label">Freigabe durch</label><select id="wq_freigabe" class="wqm-input">${Object.entries(FREIGABE).map(([k, v]) => `<option value="${k}">${v}</option>`).join('')}</select>`
                + feld('wq_freigabe_name', d.lieferung_freigabe_pflicht ? 'Name der freigebenden Person *' : 'Name der freigebenden Person')
                + janein('wq_freigabe_ok', d.lieferung_freigabe_pflicht ? 'Freigabe eingeholt und dokumentiert *' : 'Freigabe eingeholt')
                + janein('wq_ausweis', 'Ausweis geprüft'),
            uebergabe: `<label class="wqm-label">Vorgang</label><select id="wq_uebergabe_art" class="wqm-input">
                    <option value="uebergeben">An Folgeschicht übergeben</option>
                    <option value="uebernommen">Von vorheriger Schicht übernommen</option></select>
                <label class="wqm-label">Vorherige Übergabe (bei Übernahme)</label><select id="wq_uebergabe_ref" class="wqm-input">
                    <option value="">Bitte auswählen</option>${(d.offene_uebergaben || []).map(h => `<option value="${h.id}">${esc(h.von)} · ${zeit(h.zeit)}</option>`).join('')}</select>
                ${['funk', 'objekt'].map(x => `<label class="wqm-label">${{ funk: 'Funkgerät', objekt: 'Objektzustand' }[x]} geprüft *</label>
                    <select id="wq_${x}_ok" class="wqm-input"><option value="">Bitte wählen</option><option value="ja">In Ordnung</option><option value="nein">Abweichung</option></select>`).join('')}`,
            vorkommnis: `<label class="wqm-label">Maßnahmen</label><textarea id="wq_mass" class="wqm-input" rows="2"></textarea>`
                + `<label class="wqm-label">Benachrichtigt (Stelle + Uhrzeit)</label><div class="wqm-row"><input id="wq_stelle" class="wqm-input" placeholder="z. B. Polizei, Objektleitung"><input id="wq_bzeit" class="wqm-input wqm-time" placeholder="HH:MM" maxlength="5"></div>`,
        };
        spezifisch.alarm = spezifisch.vorkommnis;
        const titel = ref ? 'Berichtigung zu #' + ref.nr : (besucher ? 'Besucher abmelden' : (ARTEN_BUTTONS.find(a => a[0] === art) || [, art])[1]);
        oeffne(titel, `<div class="wqm-sheet-body">
                ${ref ? `<div class="wqm-muted">Der ursprüngliche Eintrag bleibt durchgestrichen sichtbar: „${esc((ref.text || ref.art_label).slice(0, 120))}“</div>` : feld('wq_ort', 'Ort', 'maxlength="200"')}
                ${besucher ? `<p>${esc(besucher.name)} · ${esc(besucher.ziel)} · angemeldet ${zeit(besucher.zeit)}</p>` : spezifisch[art] || ''}
                <label for="wq_text" class="wqm-label">${ref ? 'Richtigstellung *' : (['notiz', 'vorkommnis', 'alarm'].includes(art) ? 'Text *' : 'Bemerkung')}</label>
                <textarea id="wq_text" class="wqm-input" rows="4" maxlength="4000"></textarea>
                ${ref ? '' : `<label class="wqm-label">Foto${fotoPflicht || art === 'foto' ? ' *' : ''}</label><input id="wq_foto" type="file" accept="image/jpeg,image/png,image/webp" capture="environment" class="wqm-input">`}
                <div class="wqm-err" id="wq_err" role="alert"></div></div>
                <div class="wqm-sheet-footer"><button type="button" class="wqm-primary" id="wq_save" data-wqm-submit onclick="WQm.speichern('${art}', ${refId || 'null'}, ${fotoPflicht || art === 'foto'}, ${besucherId || 'null'})">Speichern</button></div>`);
        if (art === 'foto') setTimeout(() => document.getElementById('wq_foto')?.click(), 100);
    }

    function wert(id) { const el = document.getElementById(id); return el ? (el.type === 'checkbox' ? el.checked : el.value.trim()) : undefined; }

    async function speichern(art, refId, fotoNoetig, besucherId = null) {
        if (state.data?.schreibbar === false) return;
        const ctx = session;
        if (!current(ctx)) return;
        const err = m => { document.getElementById('wq_err').textContent = m; };
        const file = document.getElementById('wq_foto')?.files?.[0];
        if (fotoNoetig && !file) return err('Bitte ein Foto aufnehmen.');
        if (file && !file.size) return err('Das Foto ist leer. Bitte erneut aufnehmen.');
        const details = {
            besucher: besucherId ? { vorgang: 'abmeldung', anmeldung_id: besucherId } :
                { vorgang: 'anmeldung', name: wert('wq_name'), firma: wert('wq_firma'), ziel: wert('wq_ziel'), kennzeichen: wert('wq_kennz'),
                    angemeldet: wert('wq_angemeldet'), ausweis_geprueft: wert('wq_ausweis'), ausnahme_grund: wert('wq_ausnahme') },
            lieferung: { firma: wert('wq_firma'), person: wert('wq_person'), kennzeichen: wert('wq_kennz'), zweck: wert('wq_zweck'),
                freigabe_durch: wert('wq_freigabe'), freigabe_name: wert('wq_freigabe_name'),
                freigabe_bestaetigt: wert('wq_freigabe_ok'), ausweis_geprueft: wert('wq_ausweis') },
            uebergabe: { vorgang: wert('wq_uebergabe_art'), referenz_id: +wert('wq_uebergabe_ref') || null,
                funk_ok: wert('wq_funk_ok') === 'ja',
                objekt_ok: wert('wq_objekt_ok') === 'ja' },
            vorkommnis: { massnahmen: wert('wq_mass'), benachrichtigt: wert('wq_stelle') ? [{ stelle: wert('wq_stelle'), zeit: wert('wq_bzeit') || null }] : [] },
        };
        details.alarm = details.vorkommnis;
        const text = wert('wq_text');
        if (art === 'besucher' && !besucherId && (!details.besucher.name || !details.besucher.ziel)) return err('Name und Ziel / Ansprechpartner sind Pflicht.');
        if (art === 'besucher' && !besucherId && state.data.besucher_ausweis_pflicht && !details.besucher.ausweis_geprueft) return err('Ausweisprüfung ist für dieses Objekt Pflicht.');
        if (art === 'lieferung' && !details.lieferung.firma) return err('Firma ist Pflicht.');
        if (art === 'lieferung' && state.data.lieferung_freigabe_pflicht &&
            (!details.lieferung.freigabe_bestaetigt || !details.lieferung.freigabe_name || details.lieferung.freigabe_durch === 'ohne')) return err('Freigabe durch benannte Person dokumentieren.');
        if (art === 'uebergabe' && state.data.uebergabe_checkliste &&
            ['funk', 'objekt'].some(k => !wert('wq_' + k + '_ok'))) return err('Bitte beide Prüfungen bewerten.');
        if (art === 'uebergabe' && details.uebergabe.vorgang === 'uebernommen' && !details.uebergabe.referenz_id) return err('Vorherige Übergabe auswählen.');
        if ((['notiz', 'vorkommnis', 'alarm'].includes(art) || refId) && !text) return err('Bitte einen Text eingeben.');
        const body = {
            art: refId ? 'berichtigung' : (art === 'foto' ? 'foto' : art), text, ort: wert('wq_ort'), ref_id: refId,
            details: details[art] || {}, client_uuid: uuid(), erfasst_am: new Date().toISOString(),
            einsatz_id: state.data?.schicht?.einsatz_id,
        };
        const btn = document.getElementById('wq_save'); btn.disabled = true;
        const meta = file ? await gps() : null;
        let blob = null;
        try {
            blob = file ? await verkleinern(file) : null;
        } catch (e) {
            if (!current(ctx)) return;
            btn.disabled = false;
            return err(e.message || 'Das Foto konnte nicht vorbereitet werden.');
        }
        if (!current(ctx)) return;
        const r = await sendEintrag(body, blob, meta, ctx);
        if (!current(ctx) || r.stale) return;
        if (r.status === 0) {
            try {
                await qAdd({ kind: 'eintrag', body, blob, meta: { ...meta, erfasst_am: body.erfasst_am }, t: Date.now() }, ctx);
            } catch (e) {
                if (current(ctx)) { btn.disabled = false; err('Offline-Speichern fehlgeschlagen. Bitte Eingaben behalten und erneut versuchen.'); }
                return;
            }
            if (!current(ctx)) return;
            zu(true); toast('Offline gespeichert — wird automatisch gesendet');
            state.data.eintraege.push({ id: -Date.now(), nr: '…', art: body.art, art_label: (ARTEN_BUTTONS.find(a => a[0] === art) || [, art])[1], zeit: body.erfasst_am,
                text, ort: body.ort, fotos: [], nachgereicht: true, auto: false });
            return render(true);
        }
        btn.disabled = false;
        if (!r.ok) return err(r.data.error || Object.values(r.data.errors || {}).flat()[0] || 'Speichern fehlgeschlagen');
        zu(true); toast((art === 'alarm' ? 'Alarm gemeldet — die Objektleitung ist informiert' : 'Gespeichert'));
        mount(state.root, cfg);
    }

    function teamZeile(member = {}) {
        return `<div class="wqm-team-row">
            <label class="wqm-label">Name <input class="wqm-input" data-team-name maxlength="200" value="${esc(member.name || '')}"></label>
            <label class="wqm-label">Beginn <input type="time" class="wqm-input" data-team-start value="${esc(member.beginn || '')}"></label>
            <button type="button" onclick="WQm.teamEntfernen(this)" aria-label="Person aus der Liste entfernen">Entfernen</button>
        </div>`;
    }

    function teamBearbeiten() {
        const d = state.data;
        if (!current(session) || !Array.isArray(d?.team) || d.schreibbar === false) return;
        oeffne('Teamliste bearbeiten', `<div class="wqm-sheet-body">
            <p class="wqm-muted">Namen und Beginn gelten nur für dieses Wachbuch. Einsatzplanung und Zeiterfassung bleiben unverändert.</p>
            <div id="wqmTeamRows">${(d.team.length ? d.team : [{}]).map(teamZeile).join('')}</div>
            <button type="button" onclick="WQm.teamHinzufuegen()">Person hinzufügen</button>
            <p id="wqmTeamError" role="alert"></p>
            <button type="button" data-wqm-submit id="wqmTeamSave" onclick="WQm.teamSpeichern()">Teamliste speichern</button>
        </div>`);
    }

    async function teamSpeichern() {
        const ctx = session;
        if (!current(ctx) || !Array.isArray(state.data?.team) || state.data.schreibbar === false) return;
        const rows = document.getElementById('wqmTeamRows');
        const btn = document.getElementById('wqmTeamSave');
        const error = document.getElementById('wqmTeamError');
        if (!rows || !btn || btn.disabled || !error) return;
        const team = [...rows.querySelectorAll('.wqm-team-row')].map(row => ({
            name: row.querySelector('[data-team-name]').value.trim(),
            beginn: row.querySelector('[data-team-start]').value || null,
        }));
        if (!team.length || team.some(m => !m.name)) {
            error.textContent = 'Bitte für jede Person einen Namen eingeben.';
            return;
        }
        btn.disabled = true;
        const r = await req('PUT', '/wachbuch/team', { einsatz_id: state.data.schicht.einsatz_id, team }, false, ctx);
        if (!current(ctx)) return;
        btn.disabled = false;
        if (!r.ok) {
            error.textContent = r.data.error || Object.values(r.data.errors || {}).flat()[0] || 'Teamliste konnte nicht gespeichert werden. Bitte bei bestehender Verbindung erneut versuchen.';
            return;
        }
        zu(true);
        toast('Teamliste gespeichert');
        await mount(state.root, cfg);
    }

    let sheetState = null;
    function oeffne(titel, inhalt) {
        if (document.getElementById('wqmSheet') && !zu()) return false;
        const opener = document.activeElement;
        document.body.insertAdjacentHTML('beforeend', `<div class="wqm-sheet-overlay" id="wqmSheet">
            <div class="wqm-sheet" role="dialog" aria-modal="true" aria-labelledby="wqmSheetTitle" tabindex="-1">
                <div class="wqm-sheet-title"><span id="wqmSheetTitle">${esc(titel)}</span><button type="button" onclick="WQm.zu()" aria-label="Schließen">&times;</button></div>
                ${inhalt}
            </div></div>`);
        const overlay = document.getElementById('wqmSheet');
        const dialog = overlay.querySelector('.wqm-sheet');
        sheetState = { opener, dirty: false };
        document.body.classList.add('wqm-modal-open');
        ['input', 'change'].forEach(type => overlay.addEventListener(type, () => { if (sheetState) sheetState.dirty = true; }));
        overlay.addEventListener('keydown', e => {
            if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); zu(); }
            if (e.key !== 'Tab') return;
            const items = [...dialog.querySelectorAll('button:not(:disabled), input:not(:disabled), select:not(:disabled), textarea:not(:disabled), a[href]')]
                .filter(el => el.getClientRects().length);
            const first = items[0], last = items[items.length - 1];
            if (!first) { e.preventDefault(); dialog.focus(); return; }
            if (e.shiftKey && (document.activeElement === first || document.activeElement === dialog)) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && (document.activeElement === last || document.activeElement === dialog)) { e.preventDefault(); first.focus(); }
        });
        dialog.focus();
        return true;
    }

    function zu(force = false) {
        const overlay = document.getElementById('wqmSheet');
        if (!force && overlay?.querySelector('[data-wqm-submit]:disabled')) return false;
        if (!force && sheetState?.dirty && !window.confirm('Ungespeicherte Eingaben verwerfen?')) return false;
        const opener = sheetState?.opener;
        overlay?.remove();
        sheetState = null;
        document.body.classList.remove('wqm-modal-open');
        if (opener?.isConnected) opener.focus();
        return true;
    }

    async function umgesetzt(id) {
        if (state.data?.schreibbar === false) return;
        const ctx = session;
        const r = await req('POST', '/wachbuch/hinweise/' + id + '/umgesetzt');
        if (!current(ctx) || r.stale) return;
        if (!r.ok) return toast(r.data.error || 'Keine Verbindung', 'error');
        toast('Als umgesetzt vermerkt');
        mount(state.root, cfg);
    }

    // ---------------------------------------------------------------
    // Dienstanweisungen (spec §6.7)
    // ---------------------------------------------------------------
    async function ladeDa() {
        const ctx = session;
        const r = await req('GET', '/dienstanweisungen');
        if (!current(ctx)) return stale();
        if (r.ok) state.das = r.data.dienstanweisungen || [];
        return r;
    }
    async function renderDa(fokusId) {
        const ctx = session;
        const r = await ladeDa();
        if (!current(ctx) || r.stale || state.view !== 'dienstanweisungen' || !state.root) return;
        if (!r.ok) { state.root.innerHTML = tabs() + `<div class="wqm-empty"><i class="fas fa-wifi"></i><p>Dienstanweisungen konnten nicht geladen werden.</p></div>`; return; }
        const das = state.das;
        state.root.innerHTML = tabs() + (das.length ? das.map(d => `
            <div class="wqm-da${fokusId === d.id ? ' wqm-fokus' : ''}" id="wqmDa_${d.id}">
                <div class="wqm-da-head"><div><strong>${esc(d.objektname)}</strong><div class="wqm-muted">Version ${d.version} · gültig ab ${esc(d.gueltig_ab.split('-').reverse().join('.'))}</div></div>
                    ${d.bestaetigt_am ? '<span class="wqm-chip wqm-ok"><i class="fas fa-check"></i> bestätigt</span>' : '<span class="wqm-chip wqm-warn">offen</span>'}</div>
                <div class="wqm-label">Das Wichtigste</div>
                <ul class="wqm-kurz">${d.kurz.map(k => `<li>${esc(k)}</li>`).join('')}</ul>
                <button class="wqm-secondary" onclick="WQm.pdf(${d.id})"><i class="fas fa-file-pdf"></i> Vollständige Dienstanweisung öffnen (${d.seiten} Seite${d.seiten === 1 ? '' : 'n'})</button>
                ${d.bestaetigt_am ? '' : `<button class="wqm-primary" onclick="WQm.bestaetigen(${d.id})" ${d.pdf_geoeffnet_am ? '' : 'disabled'} id="wqmDaOk_${d.id}">Gelesen und verstanden</button>
                    ${d.pdf_geoeffnet_am ? '' : '<div class="wqm-muted">Erst die vollständige Dienstanweisung öffnen.</div>'}`}
            </div>`).join('') : `<div class="wqm-empty"><i class="fas fa-file-shield"></i><p>Für deine Objekte liegt keine Dienstanweisung vor.</p></div>`);
        if (fokusId) document.getElementById('wqmDa_' + fokusId)?.scrollIntoView({ block: 'center' });
    }
    async function pdf(id) {
        const ctx = session;
        const r = await req('GET', '/dienstanweisungen/' + id + '/link');
        if (!current(ctx) || r.stale) return;
        if (!r.ok || !r.data.url) return toast(r.data.error || 'PDF konnte nicht geöffnet werden', 'error');
        if (typeof window.openDocument === 'function') window.openDocument(r.data.url, 'Dienstanweisung');
        else window.open(r.data.url, '_blank');
        // The server marks the PDF as opened when the signed link is fetched.
        setTimeout(() => { if (!current(ctx)) return; const b = document.getElementById('wqmDaOk_' + id); if (b) b.disabled = false; }, 1500);
    }
    async function bestaetigen(id) {
        const ctx = session;
        const r = await req('POST', '/dienstanweisungen/' + id + '/bestaetigen');
        if (!current(ctx) || r.stale) return;
        if (!r.ok) return toast(r.data.error || 'Keine Verbindung', 'error');
        toast('Bestätigt');
        cfg.nachBestaetigung ? cfg.nachBestaetigung(id) : renderDa();
    }

    window.WQm = {
        mount, flush, reset, neu, speichern, oeffne, zu, umgesetzt, pdf, bestaetigen, ladeDa, _verkleinern: verkleinern,
        teamBearbeiten, teamSpeichern,
        teamHinzufuegen() {
            const rows = document.getElementById('wqmTeamRows');
            if (!sheetState || !rows || rows.children.length >= 100) return;
            rows.insertAdjacentHTML('beforeend', teamZeile());
            rows.lastElementChild.querySelector('input').focus();
            sheetState.dirty = true;
        },
        teamEntfernen(button) {
            if (!sheetState) return;
            button.closest('.wqm-team-row')?.remove();
            document.getElementById('wqmTeamSave')?.focus();
            sheetState.dirty = true;
        },
        hinweis(value) {
            if (!current(session) || !session.owner) return null;
            const key = 'cx_qm_uebergabe:' + session.owner;
            if (value !== undefined) localStorage.setItem(key, value);
            return localStorage.getItem(key) || null;
        },
        konfig,
        /** Live update (Reverb): re-fetch the open view without spinner; never while a form is open. */
        async refresh() {
            const ctx = session;
            if (!cfg || !state.root || !document.body.contains(state.root) || document.getElementById('wqmSheet')) return;
            if (state.view === 'dienstanweisungen') return renderDa();
            const turn = ++mountTurn;
            const r = await req('GET', '/wachbuch');
            if (current(ctx) && turn === mountTurn && r.ok && state.view === 'wachbuch') { state.data = r.data; return render(); }
        },
        zeige(v, fokusId) { state.view = v; return v === 'dienstanweisungen' ? (state.root.innerHTML = '<div class="wqm-loading"><i class="fas fa-spinner fa-spin"></i></div>', renderDa(fokusId)) : mount(state.root, cfg); },
        offeneDa: async () => { const r = await ladeDa(); return r.ok ? state.das.filter(d => !d.bestaetigt_am).length : 0; },
    };
})();
