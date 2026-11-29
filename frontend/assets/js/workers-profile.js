// PROFILE VIEW
// ============================================================
async function wkOpenProfile(dienstNr) {
    const content = document.getElementById('content');
    // Same profile already open (after a save): keep it on screen, patch in
    // place and stay on the current tab — no spinner, no jump to the top.
    const soft = document.querySelector('#content > .wk-profile')?.dataset.mk === String(dienstNr) && typeof hmsMorph === 'function';
    const tabNow = soft ? (document.querySelector('.wk-tab.active')?.dataset.tab || 'stammdaten') : 'stammdaten';
    if (!soft) content.innerHTML = `<div style="text-align:center;padding:60px;color:var(--wk-text-muted)">${wkSpinner(44)}</div>`;

    const [w, cat] = await Promise.all([
        apiGet(WK_API.show(dienstNr)),
        // Bereich switches decide the security sections (cached per page).
        _wkQualCatalogCache ? Promise.resolve(_wkQualCatalogCache) : wkLoadQualCatalog(),
    ]);
    if (!w || w.error) { showToast('Mitarbeiter nicht gefunden', 'error'); renderWorkers(); return; }
    _wkQualCatalogCache = cat;

    const color = wkAvatarColor(w.vorname + w.name);
    const initials = wkInitials(w.vorname, w.name);

    const html = `
        <div class="wk-profile" data-mk="${escapeHtml(dienstNr)}">
            <div class="wk-profile-sidebar">
                <div class="wk-profile-avatar" style="background:${color}" onclick="document.getElementById('wkPhotoInput').click()" title="Foto ändern">
                    ${w.foto ? `<img src="${escapeHtml(w.foto)}" alt="" id="wkProfileImg">` : escapeHtml(initials)}
                </div>
                <input type="file" id="wkPhotoInput" accept=".jpg,.jpeg,.png,.webp" style="display:none" onchange="wkUploadPhoto('${w.dienst_nr}')">
                <div class="wk-profile-name">${escapeHtml(w.vorname)} ${escapeHtml(w.name)}</div>
                <div class="wk-profile-role">${escapeHtml(w.art_der_beschaeftigung || 'Mitarbeiter')}</div>
                <div class="wk-profile-dienst">${escapeHtml(w.dienst_nr)}</div>
                ${w.stadion_gesperrt == 1 ? `<div style="display:flex;align-items:center;justify-content:center;gap:6px;margin:10px 0 4px;padding:8px 10px;border-radius:10px;font-size:0.8rem;font-weight:700;color: var(--md-sys-color-error);background: color-mix(in srgb, var(--md-sys-color-error) 12%, transparent);border: 1px solid color-mix(in srgb, var(--md-sys-color-error) 35%, transparent)">${wkIcon('block')} Gesperrt — keine Stadion-/DFB-Einsätze</div>` : ''}
                ${w.eintritt ? `<div class="wk-profile-eintritt">${wkIcon('work', 'font-size:13px')} Eintritt: ${formatDate(w.eintritt)}</div>` : ''}
                <div class="wk-profile-actions">
                    <md-filled-tonal-icon-button class="wk-profile-action-btn" onclick="openWorkerModal(${hmsJsStr(w.dienst_nr)})" title="Bearbeiten" aria-label="Bearbeiten"><md-icon>edit</md-icon></md-filled-tonal-icon-button>
                    <md-filled-tonal-icon-button class="wk-profile-action-btn" onclick="document.getElementById('wkPhotoInput').click()" title="Foto hochladen" aria-label="Foto hochladen"><md-icon>photo_camera</md-icon></md-filled-tonal-icon-button>
                    <md-filled-tonal-icon-button class="wk-profile-action-btn is-warning" onclick="wkResetPasswordModal(${hmsJsStr(w.dienst_nr)})" title="Passwort ändern" aria-label="Passwort ändern"><md-icon>key</md-icon></md-filled-tonal-icon-button>
                    <md-filled-tonal-icon-button class="wk-profile-action-btn is-danger" onclick="${w.aktiv == 1 ? `deactivateWorker(${hmsJsStr(w.dienst_nr)})` : `reactivateWorker(${hmsJsStr(w.dienst_nr)})`}" title="${w.aktiv == 1 ? 'Deaktivieren' : 'Reaktivieren'}" aria-label="${w.aktiv == 1 ? 'Deaktivieren' : 'Reaktivieren'}"><md-icon>${w.aktiv == 1 ? 'block' : 'undo'}</md-icon></md-filled-tonal-icon-button>
                    <md-filled-tonal-icon-button class="wk-profile-action-btn is-danger" onclick="deleteWorker(${hmsJsStr(w.dienst_nr)})" title="Endgültig löschen" aria-label="Endgültig löschen"><md-icon>delete</md-icon></md-filled-tonal-icon-button>
                </div>
                <md-outlined-button class="wk-profile-back" onclick="renderWorkers()"><md-icon slot="icon">arrow_back</md-icon>Zurück zur Übersicht</md-outlined-button>
            </div>
            <div class="wk-profile-main">
                <md-tabs class="wk-tabs">
                    <md-secondary-tab data-seg inline-icon class="wk-tab active"  data-tab="stammdaten"   onclick="wkSwitchTab(this)"><md-icon slot="icon">person</md-icon>Stammdaten</md-secondary-tab>
                    <md-secondary-tab data-seg inline-icon class="wk-tab"         data-tab="analyse"      onclick="wkSwitchTab(this)"><md-icon slot="icon">monitoring</md-icon>Analyse</md-secondary-tab>
                    <md-secondary-tab data-seg inline-icon class="wk-tab"         data-tab="dokumente"    onclick="wkSwitchTab(this)"><md-icon slot="icon">folder_open</md-icon>Dokumente <span class="wk-tab-count" id="wkTabCountDocs">${(w.dokumente || []).length}</span></md-secondary-tab>
                    <md-secondary-tab data-seg inline-icon class="wk-tab"         data-tab="compliance"   onclick="wkSwitchTab(this)"><md-icon slot="icon">fact_check</md-icon>Compliance</md-secondary-tab>
                    <md-secondary-tab data-seg inline-icon class="wk-tab"         data-tab="abwesenheiten" onclick="wkSwitchTab(this)"><md-icon slot="icon">event_busy</md-icon>Abwesenheiten</md-secondary-tab>
                    <md-secondary-tab data-seg inline-icon class="wk-tab"         data-tab="urlaub"        onclick="wkSwitchTab(this)"><md-icon slot="icon">beach_access</md-icon>Urlaub</md-secondary-tab>
                </md-tabs>
                <div class="wk-tab-content active" id="tab-stammdaten">${wkStammdatenTabHtml(w)}</div>
                <div class="wk-tab-content" id="tab-analyse"><div class="ph-loading" style="padding:40px;text-align:center">${wkSpinner()}</div></div>
                <div class="wk-tab-content" id="tab-dokumente"><div class="ph-loading" style="padding:40px;text-align:center">${wkSpinner()}</div></div>
                <div class="wk-tab-content" id="tab-compliance"><div class="ph-loading" style="padding:40px;text-align:center">${wkSpinner()}</div></div>
                <div class="wk-tab-content" id="tab-abwesenheiten"><div class="ph-loading" style="padding:40px;text-align:center">${wkSpinner()}</div></div>
                <div class="wk-tab-content" id="tab-urlaub"><div class="ph-loading" style="padding:40px;text-align:center">${wkSpinner()}</div></div>
            </div>
        </div>
    `;
    if (soft) {
        // Lazy tabs keep their content (the loaders below refresh it) instead
        // of falling back to the spinner.
        hmsMorph(content, html, { keep: el => el.classList.contains('wk-tab-content') && el.id !== 'tab-stammdaten' });
        const btn = document.querySelector(`.wk-tab[data-tab="${tabNow}"]`);
        if (btn) wkSwitchTab(btn);
    } else {
        content.innerHTML = html;
    }

    window._wkCurrentWorker = w;
    wkLoadDocs(dienstNr, w);
    wkLoadChecklist(dienstNr);
    await wkLoadAbsences(dienstNr);
    wkLoadActivity(dienstNr);
    wkLoadLager(dienstNr);
}

function wkSwitchTab(btn) {
    document.querySelectorAll('.wk-tab').forEach(t => t.classList.remove('active'));
    document.querySelectorAll('.wk-tab-content').forEach(c => c.classList.remove('active'));
    btn.classList.add('active');
    document.getElementById('tab-' + btn.dataset.tab).classList.add('active');
}

// ============================================================
// Stammdaten Tab
// ============================================================
/**
 * One Stammdaten section card. fields = [label, valueHtml, {wide, mono, info}].
 * Empty values render a soft "Nicht hinterlegt"; the header pill counts the
 * filled data fields (info fields such as Status are not counted).
 */
const WK_OPTIONAL_FIELDS = {
    geburtsname: 'Geburtsname', geburtsort: 'Geburtsort', geburtsland: 'Geburtsland',
    kinderzahl_freibetrag: 'Kinder / Freibetrag', telefon: 'Telefon (Festnetz)',
    mobil: 'Mobil', strasse: 'Straße', plz: 'PLZ', ort: 'Ort',
    personalausweis_nr: 'Personalausweis-Nr.', personalausweis_gueltig_ab: 'Gültig ab',
    personalausweis_gueltig_bis: 'Gültig bis', bewacherregister_nr: 'Bewacherregister-Nr.',
    funkrufname: 'Funkrufname', dfb_pin: 'DFB-Pin', barcode: 'Barcode',
    ordnernummer: 'Ordnernummer',
};
const WK_OPTIONAL_INPUTS = {
    geburtsname: 'f_w_geburtsname', geburtsort: 'f_w_geburtsort', geburtsland: 'f_w_geburtsland',
    kinderzahl_freibetrag: 'f_w_kinder', telefon: 'f_w_telefon', mobil: 'f_w_mobil',
    strasse: 'f_w_strasse', plz: 'f_w_plz', ort: 'f_w_ort',
    personalausweis_nr: 'f_w_pa_nr', personalausweis_gueltig_ab: 'f_w_pa_ab',
    personalausweis_gueltig_bis: 'f_w_pa_bis', bewacherregister_nr: 'f_w_bewreg',
    funkrufname: 'f_w_funk', dfb_pin: 'f_w_dfbpin', barcode: 'f_w_barcode',
    ordnernummer: 'f_w_ordner',
};
function wkAbsentFields(w) {
    try { return new Set(Array.isArray(w.nicht_vorhanden) ? w.nicht_vorhanden : JSON.parse(w.nicht_vorhanden || '[]')); }
    catch { return new Set(); }
}
function wkToggleAbsent(input, checkbox) {
    input.disabled = checkbox.checked;
    if (checkbox.checked) input.value = '';
}

function wkSdSection(icon, title, fields) {
    const isEmpty = (html) => String(html ?? '').replace(/<[^>]*>/g, '').trim() === '';
    const counted = fields.filter(x => !(x[2] && x[2].info));
    const filled = counted.filter(x => !isEmpty(x[1]) || x[2]?.absent).length;
    const pill = counted.length
        ? `<span class="wk-sd-meta ${filled === counted.length ? 'is-done' : ''}" title="${filled} von ${counted.length} Feldern ausgefüllt">${filled === counted.length ? wkIcon('check_circle') : ''}${filled}/${counted.length}</span>`
        : '';
    return `
        <section class="wk-sd-sec">
            <header class="wk-sd-head">
                <span class="wk-sd-ic">${wkIcon(icon)}</span>
                <h4 class="wk-sd-title">${escapeHtml(title)}</h4>
                ${pill}
            </header>
            <div class="wk-sd-fields">
                ${fields.map(([label, html, o = {}]) => {
                    const empty = isEmpty(html) && !o.absent;
                    return `<div class="wk-sd-field${o.wide ? ' is-wide' : ''}${empty ? ' is-empty' : ''}">
                        <span class="wk-sd-label">${escapeHtml(label)}</span>
                        <span class="wk-sd-value${o.mono && !empty ? ' is-mono' : ''}">${o.absent ? 'Nicht vorhanden' : (empty ? 'Nicht hinterlegt' : html)}</span>
                    </div>`;
                }).join('')}
            </div>
        </section>`;
}

function wkStammdatenTabHtml(w) {
    const absent = wkAbsentFields(w);
    const f = (v) => v || '';
    const adresse = [w.strasse, [w.plz, w.ort].filter(Boolean).join(' '), w.bundesland, w.land].filter(Boolean).join(', ');
    const geschlechtLabel = { m: 'männlich', w: 'weiblich', d: 'divers', k: 'keine Angabe' }[w.geschlecht] || '';
    // Bewachung / DFB block per Bereich switches — same rule as the edit
    // modal's Sicherheits-Tab (wkSecMode).
    const sec = wkSecMode((typeof bereichTagsOf === 'function') ? bereichTagsOf(w) : [w.bereich], _wkQualCatalogCache || [], w);
    const e = (v) => escapeHtml(f(v));
    const smasked = !!w._sensitive_masked;
    const smask = (hasFlag) => hasFlag
        ? '<span style="color:var(--gray-500);letter-spacing:2px" title="Keine Berechtigung: stammdaten.mitarbeiter.sensitive">••••••</span>'
        : '';
    // Identity register — same bullets pattern as payroll, so a view-only
    // user sees "filled but not yours" instead of a misleading "empty".
    const imasked = !!w._identity_masked;
    const imask = (hasFlag) => hasFlag
        ? '<span style="color:var(--gray-500);letter-spacing:2px" title="Keine Berechtigung: stammdaten.mitarbeiter.identity">••••••</span>'
        : '';
    const im = (hasFlag, html) => imasked ? imask(hasFlag) : html;
    const lohnHtml = smasked
        ? smask(w.has_stundenlohn)
        : ((w.stundenlohn !== null && w.stundenlohn !== undefined && w.stundenlohn !== '' && Number(w.stundenlohn) > 0)
            ? formatCurrency(w.stundenlohn) + (w.lohn_typ === 'gehalt' ? ' / Monat' : ' / Std') : '');
    const appLoginHtml = w.app_last_login
        ? formatDate(String(w.app_last_login).substring(0, 10)) + (w.app_first_login ? ` <small style="color:var(--gray-500);font-weight:400">(erstmals ${formatDate(String(w.app_first_login).substring(0, 10))})</small>` : '')
        : '<span class="status status-nein">Noch kein App-Login</span>';

    const section = (icon, title, fields) => wkSdSection(icon, title, fields.map(([label, html, opts = {}]) => {
        const key = Object.keys(WK_OPTIONAL_FIELDS).find(k => WK_OPTIONAL_FIELDS[k] === label);
        return [label, html, { ...opts, absent: (!!key && absent.has(key))
            || (label === 'Adresse' && ['strasse', 'plz', 'ort'].every(k => absent.has(k))) }];
    }));
    const sections = [
        section('person', 'Persönliche Daten', [
            ['Anrede', e(w.anrede)],
            ['Geschlecht', escapeHtml(geschlechtLabel)],
            ['Vorname', e(w.vorname)],
            ['Nachname', e(w.name)],
            ['Geburtsname', im(w.has_geburtsname, e(w.geburtsname))],
            ['Geburtstag', w.geburtstag ? formatDate(w.geburtstag) : ''],
            ['Geburtsort', im(w.has_geburtsort, e(w.geburtsort))],
            ['Geburtsland', im(w.has_geburtsland, e(w.geburtsland))],
            ['Staatsangehörigkeit', im(w.has_staatsangehoerigkeit, e(w.staatsangehoerigkeit))],
            ['Familienstand', im(w.has_familienstand, e(w.familienstand))],
            ['Kinder / Freibetrag', im(w.has_kinderzahl_freibetrag, f(w.kinderzahl_freibetrag))],
        ]),
        section('call', 'Kontakt', [
            ['E-Mail', w.email ? `<a href="mailto:${escapeHtml(w.email)}" style="color:var(--wk-accent)">${escapeHtml(w.email)}</a>` : '', { wide: true }],
            ['Telefon (Festnetz)', e(w.telefon)],
            ['Mobil', e(w.mobil)],
            ['Adresse', im(w.has_strasse || w.has_plz || w.has_ort, escapeHtml(adresse)), { wide: true }],
        ]),
        section('work', 'Beschäftigung', [
            ['Art', e(w.art_der_beschaeftigung)],
            ['Bereich', e(((typeof bereichTagsOf === 'function') ? bereichTagsOf(w) : [w.bereich].filter(Boolean)).join(', '))],
            ['Eintritt', w.eintritt ? formatDate(w.eintritt) : ''],
            ['Austritt', w.austritt ? formatDate(w.austritt) : '', { info: true }],
            ['Std-Typ', e(w.arbeitsstunden_typ)],
            ['Std', w.arbeitsstunden ? w.arbeitsstunden + ' Std' : ''],
            [w.lohn_typ === 'gehalt' ? 'Gehalt' : 'Lohn', lohnHtml],
            ['Urlaubstage', f(w.urlaubstage)],
            ['Status', w.aktiv == 1 ? '<span class="status status-ja">Aktiv</span>' : '<span class="status status-nein">Inaktiv</span>', { info: true }],
            ['App-Zugang', w.app_zugang == 1 ? '<span class="status status-ja">Ja</span>' : '<span class="status status-nein">Nein</span>', { info: true }],
            ...(w.app_zugang == 1 ? [['App zuletzt genutzt', appLoginHtml, { info: true }]] : []),
        ]),
        section('badge', 'Personalausweis', [
            ['Personalausweis-Nr.', im(w.has_personalausweis_nr, e(w.personalausweis_nr)), { mono: true, wide: true }],
            ['Gültig ab', imasked ? '' : (w.personalausweis_gueltig_ab ? formatDate(w.personalausweis_gueltig_ab) : '')],
            ['Gültig bis', imasked ? '' : (w.personalausweis_gueltig_bis ? formatDate(w.personalausweis_gueltig_bis) : '')],
        ]),
        // Security-specific block — only for workers whose Bereich contains
        // "Sicherheit" (same rule as the edit modal's Sicherheits-Tab).
        sec.bew ? section('shield', sec.std ? 'Bewachung & DFB' : 'Bewachung', [
            ['Bewacherregister-Nr.', im(w.has_bewacherregister_nr, e(w.bewacherregister_nr))],
            ['Funkrufname', e(w.funkrufname)],
            ...(sec.std ? [
            ['DFB-Pin', im(w.has_dfb_pin, e(w.dfb_pin)), { mono: true }],
            ['Barcode', e(w.barcode), { mono: true }],
            ['Ordnernummer', e(w.ordnernummer)],
            ['Stadionverbot', w.stadion_gesperrt == 1 ? `<span style="display:inline-flex;align-items:center;gap:4px;padding:2px 10px;border-radius:999px;font-weight:700;color: var(--md-sys-color-error);background: color-mix(in srgb, var(--md-sys-color-error) 12%, transparent)">${wkIcon('block', 'font-size:14px')} Gesperrt</span>` : 'Nein', { info: true }],
            ] : []),
        ]) : '',
        wkQualViewHtml(w),
        // Issued equipment (Lager & Ausrüstung) — filled async by wkLoadLager().
        '<div id="wkLagerBox"></div>',
        wkSdSection('account_balance', 'Steuer & Sozialversicherung', [
            ['Steuer-ID', smasked ? smask(w.has_steuer_id) : e(w.steuer_id), { mono: true }],
            ['SV-Nummer', smasked ? smask(w.has_sv_nummer) : e(w.sv_nummer), { mono: true }],
            ['Steuerklasse', im(w.has_steuerklasse, w.steuerklasse ? `${escapeHtml(w.steuerklasse)}${w.steuerklasse == 4 && w.steuer_faktor ? ' · Faktor ' + escapeHtml(w.steuer_faktor) : ''}` : '')],
            ['Krankenkasse', im(w.has_krankenkasse, e(w.krankenkasse))],
        ]),
        wkSdSection('account_balance_wallet', 'Bankverbindung', [
            ['IBAN', smasked ? smask(w.has_bank_verbindung) : e(w.bank_verbindung), { mono: true, wide: true }],
        ]),
    ];
    return `
        <div class="wk-data-card">
            <div class="wk-sd">${sections.join('')}</div>
            <div class="wk-data-actions">
                <md-filled-button onclick="openWorkerModal(${hmsJsStr(w.dienst_nr)})" style="--md-filled-button-container-color:var(--wk-accent)"><md-icon slot="icon">edit</md-icon>Bearbeiten</md-filled-button>
            </div>
        </div>
    `;
}

// ============================================================
// Lager — equipment currently issued to the worker (Stammdaten tab)
// ============================================================
async function wkLoadLager(dienstNr) {
    const box = document.getElementById('wkLagerBox');
    if (!box || typeof hasPermission !== 'function' || !hasPermission('stammdaten.lager.view')) return;
    let rows = [];
    try {
        const r = await apiGet(API_BASE + '/lager/ausgaben?status=offen&mitarbeiter=' + encodeURIComponent(dienstNr));
        rows = (r && Array.isArray(r.data)) ? r.data : [];
    } catch (e) { return; }
    if (!document.getElementById('wkLagerBox')) return;
    const eur = v => (Number(v) || 0).toLocaleString('de-DE', { style: 'currency', currency: 'EUR' });
    const wert = rows.reduce((s, r) => s + (r.einzelpreis != null ? r.menge * r.einzelpreis : 0), 0);
    const fields = rows.map(r => [
        r.artikel_name + (r.art_nr ? ' · ' + r.art_nr : ''),
        `<strong>${r.menge}×</strong> <small style="color:var(--gray-500);font-weight:400">seit ${formatDate(String(r.ausgegeben_am).substring(0, 10))}${r.einzelpreis != null ? ' · ' + eur(r.menge * r.einzelpreis) : ''}</small>`,
        { info: true },
    ]);
    const html = rows.length
        ? wkSdSection('inventory_2', 'Ausrüstung (Lager)' + (wert > 0 ? ' · ' + eur(wert) : ''), fields)
        : wkSdSection('inventory_2', 'Ausrüstung (Lager)', [['Ausgegeben', 'Keine Ausrüstung ausgegeben', { info: true, wide: true }]]);
    box.outerHTML = html;
}

// ============================================================