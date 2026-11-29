// WORKER MODAL — Create / Edit (with TABS)
// ============================================================
// Inputs covering identity-register fields (must mirror the backend
// WorkerController::IDENTITY_FIELDS list). Disabled post-render when the
// caller lacks stammdaten.mitarbeiter.identity.
const WK_IDENTITY_INPUTS = [
    'f_w_geburtsname', 'f_w_geburtsort', 'f_w_geburtsland', 'f_w_staat',
    'f_w_famstand', 'f_w_kinder',
    'f_w_pa_nr', 'f_w_pa_ab', 'f_w_pa_bis',
    'f_w_strasse', 'f_w_plz', 'f_w_ort', 'f_w_land', 'f_w_bundesland',
    'f_w_bewreg', 'f_w_dfbpin',
    'f_w_stklasse', 'f_w_faktor', 'f_w_kk',
];

async function openWorkerModal(id = null) {
    let w = {};
    if (id) w = await apiGet(WK_API.show(id));
    // Server strips payroll-critical fields without the sensitive permission;
    // the inputs are disabled so nobody mistakes them for editable (any
    // submitted value would be dropped server-side anyway). The gate uses the
    // caller's own permission — not just the masked-record flag — so the
    // CREATE dialog is covered too, where no record exists yet.
    const smasked = (typeof hasPermission === 'function')
        ? !hasPermission('stammdaten.mitarbeiter.sensitive')
        : !!w._sensitive_masked;
    const smaskAttr = smasked ? ' disabled supporting-text="Keine Berechtigung (sensible Daten)"' : '';
    // Identity register (address, ID documents, birth details, tax class,
    // health insurance). edit/sensitive holders derive the permission
    // server-side, so this gate effectively only locks pure view/edit-less
    // roles out. Inputs are disabled post-render (WK_IDENTITY_INPUTS) and
    // the server drops the fields even if a crafted payload sends them.
    const imasked = (typeof hasPermission === 'function')
        ? !hasPermission('stammdaten.mitarbeiter.identity')
        : !!w._identity_masked;

    const body = `
        <md-tabs class="cust-modal-tabs" id="wkModalTabs">
            <md-primary-tab data-pane="persoenlich" active><md-icon slot="icon">person</md-icon>Persönlich</md-primary-tab>
            <md-primary-tab data-pane="kontakt"><md-icon slot="icon">call</md-icon>Kontakt</md-primary-tab>
            <md-primary-tab data-pane="ausweis" id="wk_tab_sicherheit" style="display:none"><md-icon slot="icon">badge</md-icon>Sicherheit</md-primary-tab>
            <md-primary-tab data-pane="steuer"><md-icon slot="icon">account_balance</md-icon>Steuer</md-primary-tab>
            <md-primary-tab data-pane="bank"><md-icon slot="icon">account_balance_wallet</md-icon>Bank &amp; App</md-primary-tab>
        </md-tabs>

        <div class="wk-modal-pane active" id="pane-persoenlich">
            <div class="form-grid" style="grid-template-columns:1fr 1fr;gap:16px">
                <div class="form-group">
                    <md-outlined-select id="f_w_anrede" label="Anrede" style="width:100%">
                        <md-select-option value="" ${!w.anrede ? 'selected' : ''}><div slot="headline">–</div></md-select-option>
                        ${['Herr','Frau','Divers','neutral'].map(a => `<md-select-option value="${a}" ${w.anrede === a ? 'selected' : ''}><div slot="headline">${a}</div></md-select-option>`).join('')}
                    </md-outlined-select>
                </div>
                <div class="form-group">
                    <md-outlined-select id="f_w_geschlecht" label="Geschlecht" style="width:100%">
                        <md-select-option value="" ${!w.geschlecht ? 'selected' : ''}><div slot="headline">–</div></md-select-option>
                        <md-select-option value="m" ${w.geschlecht === 'm' ? 'selected' : ''}><div slot="headline">männlich</div></md-select-option>
                        <md-select-option value="w" ${w.geschlecht === 'w' ? 'selected' : ''}><div slot="headline">weiblich</div></md-select-option>
                        <md-select-option value="d" ${w.geschlecht === 'd' ? 'selected' : ''}><div slot="headline">divers</div></md-select-option>
                        <md-select-option value="k" ${w.geschlecht === 'k' ? 'selected' : ''}><div slot="headline">keine Angabe</div></md-select-option>
                    </md-outlined-select>
                </div>
                <div class="form-group"><md-outlined-text-field id="f_w_vorname" label="Vorname *" value="${escapeHtml(w.vorname || '')}" style="width:100%"></md-outlined-text-field></div>
                <div class="form-group"><md-outlined-text-field id="f_w_name" label="Nachname *" value="${escapeHtml(w.name || '')}" style="width:100%"></md-outlined-text-field></div>
                <div class="form-group"><md-outlined-text-field id="f_w_geburtsname" label="Geburtsname" value="${escapeHtml(w.geburtsname || '')}" placeholder="Mädchenname / Geburtsname" style="width:100%"></md-outlined-text-field></div>
                <div class="form-group"><md-outlined-text-field type="date" id="f_w_geburtstag" label="Geburtstag" value="${w.geburtstag || ''}" style="width:100%"></md-outlined-text-field></div>
                <div class="form-group"><md-outlined-text-field id="f_w_geburtsort" label="Geburtsort" value="${escapeHtml(w.geburtsort || '')}" style="width:100%"></md-outlined-text-field></div>
                <div class="form-group"><md-outlined-text-field id="f_w_geburtsland" label="Geburtsland" value="${escapeHtml(w.geburtsland || '')}" placeholder="z.B. Deutschland" style="width:100%"></md-outlined-text-field></div>
                <div class="form-group"><md-outlined-text-field id="f_w_staat" label="Staatsangehörigkeit" value="${escapeHtml(w.staatsangehoerigkeit || '')}" placeholder="z.B. Deutsch" style="width:100%"></md-outlined-text-field></div>
                <div class="form-group">
                    <md-outlined-select id="f_w_famstand" label="Familienstand" style="width:100%">
                        <md-select-option value="" ${!w.familienstand ? 'selected' : ''}><div slot="headline">–</div></md-select-option>
                        ${['Ledig','Verheiratet','Geschieden','Verwitwet'].map(f => `<md-select-option value="${f}" ${w.familienstand === f ? 'selected' : ''}><div slot="headline">${f}</div></md-select-option>`).join('')}
                    </md-outlined-select>
                </div>
                <div class="form-group"><md-outlined-text-field type="number" step="0.5" min="0" id="f_w_kinder" label="Kinderzahl / Freibetrag" value="${w.kinderzahl_freibetrag || ''}" style="width:100%"></md-outlined-text-field></div>
            </div>

            <div class="customer-form-section-title" style="margin:20px 0 12px">${wkIcon('work')} Beschäftigung</div>
            <div class="form-grid" style="grid-template-columns:1fr 1fr;gap:16px">
                <div class="form-group">
                    <md-outlined-select id="f_w_beschaeftigung" label="Art der Beschäftigung" style="width:100%">
                        <md-select-option value="" ${!w.art_der_beschaeftigung ? 'selected' : ''}><div slot="headline">–</div></md-select-option>
                        ${wkArtList(w.art_der_beschaeftigung).map(a => `<md-select-option value="${escapeHtml(a)}" ${w.art_der_beschaeftigung === a ? 'selected' : ''}><div slot="headline">${escapeHtml(a)}</div></md-select-option>`).join('')}
                    </md-outlined-select>
                </div>
                <div class="form-group">
                    <label style="display:block;font-size:0.8rem;color:var(--gray-600);margin-bottom:4px">Dienstleistungen (Mehrfachauswahl) — Bereiche mit „Bewachungsbereich“ aktivieren den Sicherheits-Tab</label>
                    <div id="f_w_bereiche" style="padding:4px 0" onchange="wkUpdateSicherheitTabVisibility();wkRenderQualFields()"></div>
                </div>
                <div class="form-group" id="f_w_quals_box" style="grid-column:1/-1;display:none"></div>
                <div class="form-group"><md-outlined-text-field type="date" id="f_w_eintritt" label="Eintritt" value="${w.eintritt || ''}" style="width:100%"></md-outlined-text-field></div>
                <div class="form-group"><md-outlined-text-field type="date" id="f_w_austritt" label="Austritt" value="${w.austritt || ''}" supporting-text="Austritt setzt den Status automatisch auf Inaktiv" onchange="wkAustrittChanged()" style="width:100%"></md-outlined-text-field></div>
                <div class="form-group"><md-outlined-text-field type="number" min="0" id="f_w_urlaub" label="Urlaubstage" value="${w.urlaubstage || ''}" style="width:100%"></md-outlined-text-field></div>
                <div class="form-group">
                    <md-outlined-select id="f_w_std_typ" label="Arbeitsstunden-Typ" onchange="document.getElementById('f_w_std_box').style.display=this.value?'block':'none'" style="width:100%">
                        <md-select-option value="" ${!w.arbeitsstunden_typ ? 'selected' : ''}><div slot="headline">–</div></md-select-option>
                        <md-select-option value="wöchentlich" ${w.arbeitsstunden_typ === 'wöchentlich' ? 'selected' : ''}><div slot="headline">Wöchentlich</div></md-select-option>
                        <md-select-option value="monatlich" ${w.arbeitsstunden_typ === 'monatlich' ? 'selected' : ''}><div slot="headline">Monatlich</div></md-select-option>
                    </md-outlined-select>
                </div>
                <div class="form-group" id="f_w_std_box" style="display:${w.arbeitsstunden_typ ? 'block' : 'none'}">
                    <md-outlined-text-field type="number" min="0" step="0.5" id="f_w_std" label="Arbeitsstunden" value="${w.arbeitsstunden || ''}" style="width:100%"></md-outlined-text-field>
                </div>
                <div class="form-group">
                    <md-outlined-select id="f_w_lohn_typ" label="Gehalt &amp; Lohn" supporting-text="Wird im Controlling als interne Kosten verrechnet" onchange="wkUpdateLohnInput()" style="width:100%">
                        <md-select-option value=""${!w.lohn_typ ? ' selected' : ''}><div slot="headline">– auswählen –</div></md-select-option>
                        <md-select-option value="gehalt"${w.lohn_typ === 'gehalt' ? ' selected' : ''}><div slot="headline">Gehalt (€/Monat)</div></md-select-option>
                        <md-select-option value="lohn"${w.lohn_typ === 'lohn' ? ' selected' : ''}><div slot="headline">Lohn (€/Std)</div></md-select-option>
                    </md-outlined-select>
                </div>
                <div class="form-group" id="f_w_lohn_box" style="display:${w.lohn_typ ? 'block' : 'none'}">
                    <md-outlined-text-field type="number" min="0" step="0.01" id="f_w_stundenlohn" label="${w.lohn_typ === 'gehalt' ? 'Gehalt (€/Monat)' : 'Lohn (€/Std)'}"${smaskAttr} value="${w.stundenlohn !== null && w.stundenlohn !== undefined ? w.stundenlohn : ''}" placeholder="${w.lohn_typ === 'gehalt' ? 'z. B. 2.800,00' : 'z. B. 15,00'}" style="width:100%"></md-outlined-text-field>
                </div>
            </div>
            <div class="customer-form-section-title" style="margin:18px 0 12px">${wkIcon('badge')} Personalausweis</div>
            <div class="form-grid" style="grid-template-columns:1fr 1fr 1fr;gap:16px">
                <div class="form-group" style="grid-column:1/-1"><md-outlined-text-field id="f_w_pa_nr" label="Personalausweisnummer" value="${escapeHtml(w.personalausweis_nr || '')}" maxlength="30" style="width:100%"></md-outlined-text-field></div>
                <div class="form-group"><md-outlined-text-field type="date" id="f_w_pa_ab" label="Gültig ab" value="${w.personalausweis_gueltig_ab || ''}" style="width:100%"></md-outlined-text-field></div>
                <div class="form-group"><md-outlined-text-field type="date" id="f_w_pa_bis" label="Gültig bis" value="${w.personalausweis_gueltig_bis || ''}" style="width:100%"></md-outlined-text-field></div>
                <div class="form-group"></div>
            </div>
        </div>

        <div class="wk-modal-pane" id="pane-kontakt">
            <div class="form-grid" style="grid-template-columns:1fr 1fr;gap:16px">
                <div class="form-group"><md-outlined-text-field type="tel" id="f_w_telefon" label="Telefon (Festnetz)" value="${escapeHtml(w.telefon || '')}" placeholder="+49 30 1234567" style="width:100%"><md-icon slot="trailing-icon">call</md-icon></md-outlined-text-field></div>
                <div class="form-group"><md-outlined-text-field type="tel" id="f_w_mobil" label="Mobil" value="${escapeHtml(w.mobil || '')}" placeholder="+49 170 1234567" style="width:100%"><md-icon slot="trailing-icon">smartphone</md-icon></md-outlined-text-field></div>
                <div class="form-group" style="grid-column:1/-1"><md-outlined-text-field type="email" id="f_w_email" label="E-Mail" value="${escapeHtml(w.email || '')}" placeholder="name@beispiel.de" style="width:100%"><md-icon slot="trailing-icon">alternate_email</md-icon></md-outlined-text-field></div>
                <div class="form-group" style="grid-column:1/-1"><md-outlined-text-field id="f_w_strasse" label="Straße" value="${escapeHtml(w.strasse || '')}" style="width:100%"></md-outlined-text-field></div>
                <div class="form-group"><md-outlined-text-field id="f_w_plz" label="PLZ" value="${escapeHtml(w.plz || '')}" maxlength="10" style="width:100%"></md-outlined-text-field></div>
                <div class="form-group"><md-outlined-text-field id="f_w_ort" label="Ort" value="${escapeHtml(w.ort || '')}" style="width:100%"></md-outlined-text-field></div>
                <div class="form-group">
                    <md-outlined-select id="f_w_land" label="Land" style="width:100%">
                        ${[
                            ['DE','Deutschland'],['AT','Österreich'],['CH','Schweiz'],
                            ['PL','Polen'],['CZ','Tschechien'],['NL','Niederlande'],
                            ['FR','Frankreich'],['IT','Italien'],['BE','Belgien'],
                            ['LU','Luxemburg'],['DK','Dänemark'],
                        ].map(([code,name]) => `<md-select-option value="${code}" ${(w.land || 'DE') === code ? 'selected' : ''}><div slot="headline">${name} (${code})</div></md-select-option>`).join('')}
                    </md-outlined-select>
                </div>
                <div class="form-group">
                    <md-outlined-select id="f_w_bundesland" label="Bundesland" style="width:100%">
                        <md-select-option value="" ${!w.bundesland ? 'selected' : ''}><div slot="headline">–</div></md-select-option>
                        ${[
                            'Baden-Württemberg','Bayern','Berlin','Brandenburg','Bremen',
                            'Hamburg','Hessen','Mecklenburg-Vorpommern','Niedersachsen',
                            'Nordrhein-Westfalen','Rheinland-Pfalz','Saarland',
                            'Sachsen','Sachsen-Anhalt','Schleswig-Holstein','Thüringen',
                        ].map(b => `<md-select-option value="${b}" ${w.bundesland === b ? 'selected' : ''}><div slot="headline">${b}</div></md-select-option>`).join('')}
                    </md-outlined-select>
                </div>
            </div>
        </div>

        <div class="wk-modal-pane" id="pane-ausweis">
            <div style="font-size:0.78rem;color:var(--wk-text-muted);margin-bottom:12px;line-height:1.5">
                ${wkIcon('shield', 'font-size:14px;vertical-align:-2px')} Sicherheitsrelevante Felder gemäß §34a GewO und BewachV — sichtbar für Bereiche mit „Bewachungsbereich“ (Konto &amp; Firma → Bereiche).
            </div>
            <div class="customer-form-section-title" style="margin:12px 0 12px">${wkIcon('shield')} Bewachung</div>
            <div class="form-grid" style="grid-template-columns:1fr 1fr;gap:16px">
                <div class="form-group">
                    <md-outlined-text-field id="f_w_bewreg" label="Bewacherregisternummer" supporting-text="BWR-Nr." value="${escapeHtml(w.bewacherregister_nr || '')}" maxlength="30" style="width:100%"></md-outlined-text-field>
                </div>
                <div class="form-group"><md-outlined-text-field id="f_w_funk" label="Funkrufname" value="${escapeHtml(w.funkrufname || '')}" maxlength="50" style="width:100%"></md-outlined-text-field></div>
            </div>
            <div id="wk_stadium_fields">
            <div class="customer-form-section-title" style="margin:18px 0 12px">${wkIcon('stadium')} Stadion- &amp; Veranstaltungsdienst</div>
            <div class="form-grid" style="grid-template-columns:1fr 1fr;gap:16px">
                <div class="form-group">
                    <md-outlined-text-field id="f_w_dfbpin" label="DFB-Pin" supporting-text="4-8 Zeichen (Ziffern/Buchstaben)" value="${escapeHtml(w.dfb_pin || '')}" maxlength="8" pattern="[A-Za-z0-9]{4,8}" style="width:100%"></md-outlined-text-field>
                </div>
                <div class="form-group">
                    <div style="display:flex;gap:6px;align-items:flex-start">
                        <md-outlined-text-field id="f_w_barcode" label="Barcode" supporting-text="Optional. 7 Zeichen empfohlen — muss eindeutig sein." value="${escapeHtml(w.barcode || '')}" maxlength="50" style="flex:1;font-family:ui-monospace,monospace;text-transform:uppercase"></md-outlined-text-field>
                        <md-outlined-button onclick="wkSuggestBarcode(this)" title="Eindeutigen 7-stelligen Barcode vorschlagen" data-perm="edit" style="white-space:nowrap;margin-top:8px"><md-icon slot="icon">casino</md-icon>Vorschlag</md-outlined-button>
                    </div>
                </div>
                <div class="form-group"><md-outlined-text-field id="f_w_ordner" label="Ordnernummer" value="${escapeHtml(w.ordnernummer || '')}" maxlength="30" style="width:100%"></md-outlined-text-field></div>
                <div class="form-group" style="grid-column:1/-1">
                    <md-outlined-select id="f_w_gesperrt" label="Stadionverbot" supporting-text="Ja = für Stadion-/DFB-Einsätze gesperrt — rote Warnung im Profil und im Einsatz-Briefing" style="width:100%">
                        <md-select-option value="0"${w.stadion_gesperrt == 1 ? '' : ' selected'}><div slot="headline">Nein</div></md-select-option>
                        <md-select-option value="1"${w.stadion_gesperrt == 1 ? ' selected' : ''}><div slot="headline">Ja — gesperrt</div></md-select-option>
                    </md-outlined-select>
                </div>
            </div>
            </div>
        </div>

        <div class="wk-modal-pane" id="pane-steuer">
            <div class="form-grid" style="grid-template-columns:1fr 1fr;gap:16px">
                <div class="form-group"><md-outlined-text-field id="f_w_steuer" label="Steuer-ID (11 Ziffern)"${smaskAttr} value="${escapeHtml(w.steuer_id || '')}" maxlength="11" style="width:100%"></md-outlined-text-field></div>
                <div class="form-group"><md-outlined-text-field id="f_w_sv" label="SV-Nummer"${smaskAttr} value="${escapeHtml(w.sv_nummer || '')}" placeholder="12345678A123" style="width:100%"></md-outlined-text-field></div>
                <div class="form-group">
                    <md-outlined-select id="f_w_stklasse" label="Steuerklasse" onchange="wkUpdateSteuerFaktor()" style="width:100%">
                        <md-select-option value="" ${!w.steuerklasse ? 'selected' : ''}><div slot="headline">–</div></md-select-option>
                        ${[1,2,3,4,5,6].map(n => `<md-select-option value="${n}" ${w.steuerklasse == n ? 'selected' : ''}><div slot="headline">${n}</div></md-select-option>`).join('')}
                    </md-outlined-select>
                </div>
                <div class="form-group" id="f_w_faktor_box" style="display:${w.steuerklasse == 4 ? '' : 'none'}">
                    <md-outlined-text-field type="number" id="f_w_faktor" label="Faktor (optional)" min="0.001" max="1" step="0.001" value="${escapeHtml(w.steuer_faktor || '')}" supporting-text="Nur bei Steuerklasse IV mit Faktorverfahren" style="width:100%"></md-outlined-text-field>
                </div>
                <div class="form-group"><md-outlined-text-field id="f_w_kk" label="Krankenkasse" value="${escapeHtml(w.krankenkasse || '')}" style="width:100%"></md-outlined-text-field></div>
            </div>
        </div>

        <div class="wk-modal-pane" id="pane-bank">
            <div class="form-grid" style="grid-template-columns:1fr;gap:16px">
                <div class="form-group">
                    <md-outlined-text-field id="f_w_bank" label="IBAN"${smaskAttr} value="${escapeHtml(w.bank_verbindung || '')}" placeholder="DE12 3456 7890 1234 5678 90" style="width:100%;font-family:ui-monospace,monospace"></md-outlined-text-field>
                </div>
                <div class="form-grid" style="grid-template-columns:1fr 1fr;gap:16px">
                    <div class="form-group">
                        <md-outlined-select id="f_w_aktiv" label="Aktiv" style="width:100%">
                            <md-select-option value="1" ${w.aktiv == 1 || !id ? 'selected' : ''}><div slot="headline">Ja</div></md-select-option>
                            <md-select-option value="0" ${w.aktiv == 0 ? 'selected' : ''}><div slot="headline">Nein</div></md-select-option>
                        </md-outlined-select>
                    </div>
                    <div class="form-group">
                        <md-outlined-select id="f_w_app" label="App-Zugang" style="width:100%">
                            <md-select-option value="1" ${(w.app_zugang == 1 || !id) ? 'selected' : ''}><div slot="headline">Ja</div></md-select-option>
                            <md-select-option value="0" ${w.app_zugang == 0 ? 'selected' : ''}><div slot="headline">Nein</div></md-select-option>
                        </md-outlined-select>
                    </div>
                </div>
                ${!id ? `
                    <div style="background:var(--wk-accent-soft);border:1px solid var(--wk-accent-line);border-radius:8px;padding:11px 14px;font-size:0.82rem;color:var(--wk-accent-hover)">
                        ${wkIcon('info', 'font-size:14px;vertical-align:-2px')}
                        Beim Anlegen wird ein zufälliges <strong>Initial-Passwort</strong> generiert und einmalig angezeigt.
                    </div>
                ` : ''}
            </div>
        </div>
    `;

    const footer = `
<md-filled-button onclick="saveWorker(${hmsJsStr(id || '')})" style="--md-filled-button-container-color:var(--wk-accent)">${id ? 'Aktualisieren' : 'Erstellen'}</md-filled-button>
    `;
    openWorkersDialog(id ? 'Mitarbeiter bearbeiten — ' + id : 'Neuen Mitarbeiter anlegen', body, footer, true);
    const absent = wkAbsentFields(w);
    for (const [key, inputId] of Object.entries(WK_OPTIONAL_INPUTS)) {
        const input = document.getElementById(inputId);
        if (!input) continue;
        const label = document.createElement('label');
        label.style.cssText = 'display:flex;align-items:center;gap:7px;margin-top:6px;font-size:0.78rem;color:var(--wk-text-muted);cursor:pointer';
        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.dataset.absentField = key;
        checkbox.checked = absent.has(key);
        checkbox.addEventListener('change', () => wkToggleAbsent(input, checkbox));
        label.append(checkbox, document.createTextNode('Nicht vorhanden'));
        input.closest('.form-group')?.appendChild(label);
        wkToggleAbsent(input, checkbox);
    }
    // Lock the identity-register inputs when the caller lacks the
    // permission. Values never arrived from the server (masked there), so
    // the inputs are empty anyway — disabling + hint text makes the reason
    // visible instead of looking like missing data.
    if (imasked) {
        WK_IDENTITY_INPUTS.forEach(elId => {
            const el = document.getElementById(elId);
            if (!el) return;
            el.disabled = true;
            try { el.setAttribute('supporting-text', 'Keine Berechtigung (Identitätsdaten)'); } catch (e) {}
        });
    }
    // md-tabs drives the panes: sync on user tab change.
    const tabsEl = document.getElementById('wkModalTabs');
    tabsEl?.addEventListener('change', () => {
        const t = tabsEl.activeTab;
        if (t) wkSwitchModalPane(t.dataset.pane);
    });
    // Multi-service tags — the checkbox group is filled async from the
    // tenant's Bereich catalog.
    if (typeof renderBereicheChecks === 'function') {
        Promise.resolve(renderBereicheChecks('f_w_bereiche', w.bereiche || (w.bereich ? [w.bereich] : []), w.bereich || null))
            .then(async () => { await wkRenderQualFields(w); wkUpdateSicherheitTabVisibility(); });
    }
    // The Sicherheits-Tab is opt-in (Bereich switches in Konto & Firma).
    // The checkboxes arrive async — until then the stored tags decide.
    _wkModalWorker = w;
    wkUpdateSicherheitTabVisibility((typeof bereichTagsOf === 'function') ? bereichTagsOf(w) : [w.bereich]);
}

/* ── Qualifikationen (lists maintained per Hauptbereich in Konto & Firma) ──
   Every chosen Dienstleistung reveals its lists (e.g. Sicherheit → „§34a“)
   as multi-selects. The worker stores option IDS; selections of a Bereich
   that is unticked stay stored (hidden) so nothing is lost by accident. */
const _wkQual = { ready: false, mains: [], selected: new Set() };

async function wkLoadQualCatalog() {
    try {
        const d = await apiGet(API.bereich_catalog);
        return (d && Array.isArray(d.mains)) ? d.mains : [];
    } catch (e) { return []; }
}

function _wkParseIds(v) {
    let a = v;
    if (typeof a === 'string') { try { a = JSON.parse(a); } catch { a = []; } }
    return Array.isArray(a) ? a.map(Number).filter(n => n > 0) : [];
}

// Lists shown in the form right now: [{main, list, opts:[{id,name,aktiv}]}]
function _wkVisibleQualLists() {
    const chosen = new Set((typeof collectBereicheChecks === 'function' ? collectBereicheChecks('f_w_bereiche') : [])
        .map(s => String(s).trim().toLowerCase()));
    const out = [];
    for (const m of _wkQual.mains) {
        if (!chosen.has(String(m.name).trim().toLowerCase())) continue;
        for (const l of (m.quals || [])) {
            const opts = (l.options || []).filter(o => o.aktiv || _wkQual.selected.has(o.id));
            if ((l.aktiv || opts.some(o => _wkQual.selected.has(o.id))) && opts.length) out.push({ main: m, list: l, opts });
        }
    }
    return out;
}

// Read the rendered multi-selects back into _wkQual.selected.
function _wkSyncQualSelection() {
    document.querySelectorAll('#f_w_quals_box [data-qual-list]').forEach(box => {
        const listId = Number(box.dataset.qualList);
        const main = _wkQual.mains.find(m => (m.quals || []).some(l => l.id === listId));
        const list = main && main.quals.find(l => l.id === listId);
        if (!list) return;
        const checked = new Set(collectBereicheChecks(box.id).map(s => s.toLowerCase()));
        for (const o of list.options || []) {
            checked.has(String(o.name).toLowerCase()) ? _wkQual.selected.add(o.id) : _wkQual.selected.delete(o.id);
        }
    });
}

async function wkRenderQualFields(w) {
    const box = document.getElementById('f_w_quals_box');
    if (!box) return;
    if (w) {
        _wkQual.ready = false;
        _wkQual.selected = new Set(_wkParseIds(w.qualifikationen));
        _wkQual.mains = await wkLoadQualCatalog();
        _wkQual.ready = true;
    } else {
        if (!_wkQual.ready) return;
        _wkSyncQualSelection();
    }
    const lists = _wkVisibleQualLists();
    box.style.display = lists.length ? '' : 'none';
    if (!lists.length) { box.innerHTML = ''; return; }
    box.innerHTML = `
        <label style="display:block;font-size:0.8rem;color:var(--gray-600);margin-bottom:6px">Qualifikationen &amp; Nachweise</label>
        <div class="wk-qual-grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:12px">
            ${lists.map(({ main, list }) => `
            <div>
                <div style="display:flex;align-items:center;gap:6px;font-size:0.78rem;font-weight:600;color:var(--wk-text);margin-bottom:4px">
                    ${typeof bereichDotHtml === 'function' ? bereichDotHtml(main.name, false) : ''}${escapeHtml(list.name)}
                    <span style="font-weight:400;color:var(--wk-text-muted)">· ${escapeHtml(main.name)}</span>
                </div>
                <div id="f_w_q_${list.id}" data-qual-list="${list.id}"></div>
            </div>`).join('')}
        </div>`;
    for (const { list, opts } of lists) {
        const selectedNames = opts.filter(o => _wkQual.selected.has(o.id)).map(o => o.name);
        _mselBuild('f_w_q_' + list.id, opts.map(o => o.name), selectedNames, 'Auswählen…', 'Keine Einträge');
    }
}

function wkCollectQuals() {
    _wkSyncQualSelection();
    return [..._wkQual.selected];
}

/**
 * Which security fields a worker gets — from the Hauptbereich switches in
 * Konto & Firma → Bereiche ("Bewachungsbereich", "Stadion-/Veranstaltungs-
 * dienst"). Catalog without switches (not migrated / no catalog) → the old
 * name rule "Sicherheit". Data already stored keeps its fields visible, so
 * nothing disappears (e.g. a Bereich that is not in the catalog).
 */
function wkSecMode(tags, mains, w) {
    const set = new Set((tags || []).filter(Boolean).map(t => String(t).trim().toLowerCase()));
    let bew = false, std = false;
    if ((mains || []).some(m => 'bewachung' in m)) {
        const known = new Set(mains.map(m => String(m.name).trim().toLowerCase()));
        for (const m of mains) {
            if (!set.has(String(m.name).trim().toLowerCase())) continue;
            if (m.bewachung) bew = true;
            if (m.stadiondienst) { bew = true; std = true; }
        }
        // Legacy tags outside the catalog ("Verwaltung & Sicherheit") keep the old name rule.
        if ([...set].some(t => !known.has(t) && t.includes('sicherheit'))) bew = std = true;
    } else {
        bew = std = [...set].some(t => t.includes('sicherheit'));
    }
    if (w) {
        if (w.dfb_pin || w.ordnernummer || w.barcode || w.stadion_gesperrt == 1) { bew = true; std = true; }
        if (w.bewacherregister_nr || w.funkrufname) bew = true;
    }
    return { bew, std };
}

// Profile → Stammdaten: "§34a: Sachkunde, Unterrichtung" per list.
let _wkQualCatalogCache = null;
function wkQualViewHtml(w) {
    const ids = _wkParseIds(w.qualifikationen);
    if (!ids.length) return '';
    // Each chosen option as a chip, grouped per list ("§34a · Sicherheit").
    const render = (mains) => {
        const rows = [];
        for (const m of mains) for (const l of (m.quals || [])) {
            const names = (l.options || []).filter(o => ids.includes(o.id)).map(o => o.name);
            if (names.length) rows.push([`${l.name} · ${m.name}`, names.map(n => `<span class="wk-sd-chip">${escapeHtml(n)}</span>`).join(''), { wide: true, info: true }]);
        }
        return rows.length ? wkSdSection('workspace_premium', 'Qualifikationen & Nachweise', rows) : '';
    };
    const slot = 'wkQualView_' + Math.random().toString(36).slice(2);
    const fill = (mains) => { const el = document.getElementById(slot); if (el) el.outerHTML = render(mains); };
    if (_wkQualCatalogCache) return render(_wkQualCatalogCache);
    wkLoadQualCatalog().then(m => { _wkQualCatalogCache = m; setTimeout(() => fill(m), 0); });
    return `<section id="${slot}" class="wk-sd-sec"><header class="wk-sd-head"><span class="wk-sd-ic">${wkIcon('workspace_premium')}</span><h4 class="wk-sd-title">Qualifikationen &amp; Nachweise</h4></header><div class="wk-sd-fields"><div class="wk-sd-field is-wide is-empty"><span class="wk-sd-value">Lade…</span></div></div></section>`;
}
if (window.HMSRealtime && typeof HMSRealtime.on === 'function') {
    HMSRealtime.on('bereiche', () => { _wkQualCatalogCache = null; });
}

function wkSwitchModalPane(pane) {
    document.querySelectorAll('.wk-modal-pane').forEach(p => p.classList.toggle('active', p.id === 'pane-' + pane));
}

function wkUpdateSteuerFaktor() {
    const visible = document.getElementById('f_w_stklasse')?.value === '4';
    const box = document.getElementById('f_w_faktor_box');
    if (box) box.style.display = visible ? '' : 'none';
    if (!visible) document.getElementById('f_w_faktor').value = '';
}

/**
 * Austritt ↔ Status coupling: entering an exit date flips the Aktiv
 * select to „Nein“ immediately (and clearing it flips back to „Ja“),
 * so Dispo never has to remember the second field. saveWorker() also
 * enforces this server-bound, in case the select is touched afterwards.
 */
function wkAustrittChanged() {
    const austritt = document.getElementById('f_w_austritt')?.value;
    const aktivSel = document.getElementById('f_w_aktiv');
    if (!aktivSel) return;
    if (austritt) {
        if (aktivSel.value !== '0') {
            aktivSel.value = '0';
            showToast('Austritt gesetzt — Status automatisch auf Inaktiv gestellt', 'info');
        }
    } else if (aktivSel.value === '0') {
        aktivSel.value = '1';
        showToast('Austritt entfernt — Status wieder Aktiv', 'info');
    }
}

/**
 * Show / hide the Gehalt-/Lohn-Betrag input depending on the Lohn-Typ
 * select. When „Gehalt" is chosen the field is interpreted as a monthly
 * salary (€/Monat); when „Lohn" is chosen it's an hourly wage (€/Std).
 * The numeric value lives in the existing `stundenlohn` column either way.
 */
function wkUpdateLohnInput() {
    const sel  = document.getElementById('f_w_lohn_typ');
    const box  = document.getElementById('f_w_lohn_box');
    const inp  = document.getElementById('f_w_stundenlohn');
    if (!sel || !box) return;
    const v = sel.value;
    box.style.display = v ? 'block' : 'none';
    if (v === 'gehalt') {
        if (inp) { inp.label = 'Gehalt (€/Monat)'; inp.placeholder = 'z. B. 2.800,00'; }
    } else if (v === 'lohn') {
        if (inp) { inp.label = 'Lohn (€/Std)'; inp.placeholder = 'z. B. 15,00'; }
    } else if (inp) {
        inp.value = '';
    }
}

/**
 * Show / hide the „Sicherheit" tab depending on the Bereich field.
 *
 * Stadium- and event-security companies care about §34a GewO data;
 * cleaning / building-services companies don't. We keep the pane in
 * the DOM so any pre-existing security-guard data is still posted on
 * save — only the tab button is hidden.
 */
let _wkModalWorker = null;
function wkUpdateSicherheitTabVisibility(fallbackTags) {
    const tab = document.getElementById('wk_tab_sicherheit');
    if (!tab) return;
    const rendered = !!document.querySelector('#f_w_bereiche input[type=checkbox], #f_w_bereiche md-checkbox');
    const tags = rendered && typeof collectBereicheChecks === 'function'
        ? collectBereicheChecks('f_w_bereiche') : (fallbackTags || []);
    const sec = wkSecMode(tags, _wkQual.mains.length ? _wkQual.mains : (_wkQualCatalogCache || []), _wkModalWorker);
    const isSecurity = sec.bew;
    tab.style.display = isSecurity ? '' : 'none';
    const st = document.getElementById('wk_stadium_fields');
    if (st) st.style.display = sec.std ? '' : 'none';
    if (!isSecurity && tab.active) {
        const tabsEl = document.getElementById('wkModalTabs');
        const fallback = tabsEl?.querySelector('[data-pane="persoenlich"]');
        if (tabsEl && fallback) { tabsEl.activeTab = fallback; wkSwitchModalPane('persoenlich'); }
    }
}

async function saveWorker(id) {
    // Pull a value off an optional input (returns null when empty/missing).
    // Used so the modal can be safely opened on tenants that haven't yet
    // applied the 2026_05_19 security-guard migration.
    const v = (elId) => {
        const el = document.getElementById(elId);
        if (!el) return null;
        const val = String(el.value ?? '').trim();
        return val === '' ? null : val;
    };

    const data = {
        // ---- Persönlich ----
        name:                   document.getElementById('f_w_name').value,
        vorname:                document.getElementById('f_w_vorname').value,
        anrede:                 v('f_w_anrede'),
        geschlecht:             v('f_w_geschlecht'),
        geburtstag:             v('f_w_geburtstag'),
        geburtsort:             v('f_w_geburtsort'),
        geburtsname:            v('f_w_geburtsname'),
        geburtsland:            v('f_w_geburtsland'),
        staatsangehoerigkeit:   v('f_w_staat'),
        familienstand:          v('f_w_famstand'),
        kinderzahl_freibetrag:  v('f_w_kinder'),

        // ---- Kontakt + Adresse ----
        telefon:                v('f_w_telefon'),
        mobil:                  v('f_w_mobil'),
        email:                  v('f_w_email'),
        strasse:                v('f_w_strasse'),
        plz:                    v('f_w_plz'),
        ort:                    v('f_w_ort'),
        land:                   v('f_w_land'),
        bundesland:             v('f_w_bundesland'),

        // ---- Ausweis & Sicherheit ----
        personalausweis_nr:          v('f_w_pa_nr'),
        personalausweis_gueltig_ab:  v('f_w_pa_ab'),
        personalausweis_gueltig_bis: v('f_w_pa_bis'),
        bewacherregister_nr:    v('f_w_bewreg'),
        dfb_pin:                v('f_w_dfbpin'),
        stadion_gesperrt:       v('f_w_gesperrt') || '0',
        funkrufname:            v('f_w_funk'),
        barcode:                v('f_w_barcode'),
        ordnernummer:           v('f_w_ordner'),

        // ---- Beschäftigung (now part of the merged „Persönlich“ tab) ----
        bereich:                (typeof mselPrimary === 'function') ? mselPrimary('f_w_bereiche') : null,
        bereiche:               (typeof collectBereicheChecks === 'function') ? collectBereicheChecks('f_w_bereiche') : [],
        eintritt:               v('f_w_eintritt'),
        austritt:               v('f_w_austritt'),
        art_der_beschaeftigung: v('f_w_beschaeftigung'),
        urlaubstage:            v('f_w_urlaub'),
        arbeitsstunden_typ:     v('f_w_std_typ'),
        arbeitsstunden:         v('f_w_std'),
        stundenlohn:            v('f_w_stundenlohn'),
        lohn_typ:               v('f_w_lohn_typ'),

        // ---- Steuer & Bank ----
        steuer_id:              v('f_w_steuer'),
        sv_nummer:              v('f_w_sv'),
        krankenkasse:           v('f_w_kk'),
        bank_verbindung:        v('f_w_bank'),
        steuerklasse:           v('f_w_stklasse'),
        steuer_faktor:          v('f_w_stklasse') === '4' ? v('f_w_faktor') : null,
        nicht_vorhanden:        [...document.querySelectorAll('[data-absent-field]:checked')].map(el => el.dataset.absentField),

        // ---- Status ----
        aktiv:                  document.getElementById('f_w_aktiv').value,
        app_zugang:             document.getElementById('f_w_app').value,
    };
    // Qualifikationen — only once the catalog loaded, never clear by accident.
    if (_wkQual.ready) data.qualifikationen = wkCollectQuals();

    // An Austritt date always means the worker is inactive — enforce it
    // regardless of what the Aktiv select currently shows.
    if (data.austritt) data.aktiv = '0';

    // Client-side quick checks
    if (!data.name?.trim() || !data.vorname?.trim()) {
        showToast('Vor- und Nachname sind erforderlich', 'error');
        const tabsEl = document.getElementById('wkModalTabs');
        const first = tabsEl?.querySelector('[data-pane="persoenlich"]');
        if (tabsEl && first) { tabsEl.activeTab = first; wkSwitchModalPane('persoenlich'); }
        return;
    }

    let result;
    if (id) {
        result = await apiPut(WK_API.update(id), data);
    } else {
        result = await apiPost(WK_API.create, data);
    }

    if (!result || result.error) {
        showToast(result?.error || 'Fehler beim Speichern', 'error');
        return;
    }

    closeWorkersDialog();

    if (typeof invalidateBereichCache === 'function') invalidateBereichCache();
    if (!id && result.initial_password) {
        // Show generated password ONCE — the app login is E-MAIL + password,
        // so the email is what the worker actually needs on the sheet.
        wkShowInitialPassword(result.dienst_nr, result.initial_password, data.email || '');
    } else {
        showToast(id ? 'Aktualisiert' : 'Erstellt');
    }

    if (id && document.querySelector('.wk-profile')) {
        wkOpenProfile(id);
    } else {
        renderWorkers();
    }
}

function wkShowInitialPassword(dienstNr, password, email = '') {
    // IMPORTANT: the worker app authenticates with E-MAIL + password
    // (WorkerAppAuthController validates an email address). Showing the
    // Dienst-Nr. as the login identifier — as this dialog once did — meant
    // every onboarded worker tried the wrong credential and could never
    // log in.
    const code = (v) => `<code style="background: var(--white, var(--md-sys-color-surface-container-lowest));padding:1px 6px;border-radius:4px;border:1px solid var(--wk-border)">${escapeHtml(v)}</code>`;
    const loginRows = email
        ? `<span style="color:var(--wk-text-muted)">E-Mail:</span> ${code(email)}<br>
           <span style="color:var(--wk-text-muted)">Passwort:</span> ${code(password)}`
        : `<span style="display:inline-flex;align-items:center;gap:5px;color:var(--wk-danger,#dc2626);font-weight:600">${wkIcon('warning', 'font-size:15px')} Keine E-Mail hinterlegt — ohne E-Mail ist kein App-Login möglich!</span><br>
           <span style="color:var(--wk-text-muted)">Passwort:</span> ${code(password)}`;
    const body = `
        <div class="wk-pw-show-card">
            <div class="wk-pw-show-label">Initial-Passwort für ${escapeHtml(dienstNr)}</div>
            <div class="wk-pw-show-value" id="wkInitPw" onclick="wkCopyInitialPw()">${escapeHtml(password)}</div>
            <div class="wk-pw-show-hint">${wkIcon('warning', 'font-size:14px;vertical-align:-2px')} Bitte kopieren — wird nicht erneut angezeigt!</div>
        </div>
        <div style="background:var(--wk-bg-soft);border:1px solid var(--wk-border);border-radius:8px;padding:12px;font-size:0.83rem;color:var(--wk-text);line-height:1.5">
            <strong>Login-Daten für die Mitarbeiter-App:</strong><br>
            ${loginRows}
        </div>
    `;
    const footer = `
        <md-outlined-button onclick="wkCopyInitialPw()"><md-icon slot="icon">content_copy</md-icon>Kopieren</md-outlined-button>
        <md-filled-button onclick="closeWorkersDialog()" style="--md-filled-button-container-color:var(--wk-accent)">Verstanden</md-filled-button>
    `;
    openWorkersDialog('Mitarbeiter erstellt — Initial-Passwort', body, footer);
}

function wkCopyInitialPw() {
    const el = document.getElementById('wkInitPw');
    if (!el) return;
    const text = el.textContent;
    if (navigator.clipboard) {
        navigator.clipboard.writeText(text).then(() => showToast('Passwort kopiert', 'success'));
    } else {
        const r = document.createRange();
        r.selectNode(el);
        const sel = window.getSelection();
        sel.removeAllRanges(); sel.addRange(r);
        document.execCommand('copy');
        sel.removeAllRanges();
        showToast('Passwort kopiert', 'success');
    }
}

// ============================================================
// Lifecycle: Deactivate / Reactivate / Delete
// ============================================================
async function deactivateWorker(id) {
    if (!await mdConfirm('Mitarbeiter deaktivieren?\n(Austrittsdatum wird auf heute gesetzt, falls leer)', { title: 'Deaktivieren', confirmLabel: 'Deaktivieren' })) return;
    const result = await apiDelete(WK_API.delete(id));
    if (result.success) {
        const lg = result.lager_offen || 0;
        if (lg > 0) showToast(`Achtung: ${lg} Ausrüstungsteil${lg === 1 ? '' : 'e'} noch ausgegeben — bitte Rückgabe im Lager erfassen.`, 'warning');
        const n = result.future_shifts || 0;
        if (n > 0) showToast(`Deaktiviert — noch in ${n} kommende${n === 1 ? 'm' : 'n'} ${n === 1 ? 'Einsatz' : 'Einsätzen'} eingeplant. Bitte in der Disposition umplanen.`, 'warning');
        else showToast('Deaktiviert');
        if (document.querySelector('.wk-profile')) wkOpenProfile(id);
        else renderWorkers();
    } else showToast(result.error || 'Fehler', 'error');
}

async function reactivateWorker(id) {
    const result = await apiPut(WK_API.update(id), { aktiv: 1, austritt: null });
    if (result.success) {
        showToast('Reaktiviert');
        if (document.querySelector('.wk-profile')) wkOpenProfile(id);
        else renderWorkers();
    } else showToast(result.error || 'Fehler', 'error');
}

async function deleteWorker(id) {
    if (!await mdConfirm('„' + id + '“ endgültig löschen?\n\nAlle Dokumente, Abwesenheiten und Fotos werden unwiderruflich gelöscht!', { title: 'Endgültig löschen', confirmLabel: 'Löschen' })) return;
    const result = await apiDelete(WK_API.delete(id), { permanent: true });
    if (result.success) {
        showToast('Endgültig gelöscht');
        renderWorkers();
    } else showToast(result.error || 'Fehler', 'error');
}

// ============================================================
// Reset Password modal
// ============================================================
function wkResetPasswordModal(dienstNr) {
    const body = `
        <div style="background:var(--wk-warn-soft);border: 1px solid var(--md-ext-color-warning-container);border-left:3px solid var(--wk-warn);border-radius:8px;padding:11px 14px;font-size:0.82rem;color: var(--md-ext-color-on-warning-container);margin-bottom:18px">
            ${wkIcon('shield', 'font-size:14px;vertical-align:-2px')}
            <strong>Hinweis:</strong> Aus Sicherheitsgründen wird das aktuelle Passwort nicht angezeigt. Setzen Sie ein neues Passwort.
        </div>
        <div class="form-grid" style="grid-template-columns:1fr;gap:18px">
            <div class="form-group" style="display:flex;gap:6px;align-items:center">
                <md-outlined-text-field type="password" id="wkNewPassword" label="Neues Passwort *" placeholder="Mind. 8 Zeichen" autocomplete="new-password" style="flex:1">
                    <md-icon-button toggle slot="trailing-icon" onclick="wkTogglePwVisibility('wkNewPassword',this)" title="Anzeigen"><md-icon>visibility</md-icon><md-icon slot="selected">visibility_off</md-icon></md-icon-button>
                </md-outlined-text-field>
                <md-icon-button onclick="wkGenRandomPw()" title="Zufällig generieren"><md-icon>casino</md-icon></md-icon-button>
            </div>
            <div class="form-group">
                <md-outlined-text-field type="password" id="wkConfirmPassword" label="Passwort bestätigen *" placeholder="Wiederholen" autocomplete="new-password" style="width:100%">
                    <md-icon-button toggle slot="trailing-icon" onclick="wkTogglePwVisibility('wkConfirmPassword',this)" title="Anzeigen"><md-icon>visibility</md-icon><md-icon slot="selected">visibility_off</md-icon></md-icon-button>
                </md-outlined-text-field>
            </div>
        </div>
    `;
    const footer = `
<md-filled-button onclick="wkSavePassword(${hmsJsStr(dienstNr)})" style="--md-filled-button-container-color:var(--wk-accent)"><md-icon slot="icon">key</md-icon>Passwort setzen</md-filled-button>
    `;
    openWorkersDialog('Passwort ändern — ' + dienstNr, body, footer);
}

function wkGenRandomPw() {
    // 10-char: 2 upper, 4 lower, 2 digits, 2 symbols
    const u = 'ABCDEFGHJKLMNPQRSTUVWXYZ', l = 'abcdefghjkmnpqrstuvwxyz', d = '23456789', s = '!@#$%&*';
    // crypto.getRandomValues — Math.random() must never generate credentials.
    const rnd = (max) => { const b = new Uint32Array(1); crypto.getRandomValues(b); return b[0] % max; };
    const pick = (chars, len) => Array.from({length: len}, () => chars[rnd(chars.length)]).join('');
    const arr = (pick(u, 2) + pick(l, 4) + pick(d, 2) + pick(s, 2)).split('');
    // Fisher-Yates with crypto randomness (biased sort-shuffle is neither uniform nor secure).
    for (let i = arr.length - 1; i > 0; i--) { const j = rnd(i + 1); [arr[i], arr[j]] = [arr[j], arr[i]]; }
    const pw = arr.join('');
    document.getElementById('wkNewPassword').value = pw;
    document.getElementById('wkConfirmPassword').value = pw;
    document.getElementById('wkNewPassword').type = 'text';
    document.getElementById('wkConfirmPassword').type = 'text';
    showToast('Zufälliges Passwort generiert', 'success');
}

function wkTogglePwVisibility(inputId) {
    const input = document.getElementById(inputId);
    if (!input) return;
    input.type = input.type === 'password' ? 'text' : 'password';
}

async function wkSavePassword(dienstNr) {
    const pw = document.getElementById('wkNewPassword').value;
    const pw2 = document.getElementById('wkConfirmPassword').value;
    if (!pw || pw.length < 8) return showToast('Mindestens 8 Zeichen erforderlich', 'error');
    if (pw !== pw2) return showToast('Passwörter stimmen nicht überein', 'error');
    const result = await apiPost(WK_API.resetPassword, { dienst_nr: dienstNr, password: pw });
    if (result?.success) {
        closeWorkersDialog();
        showToast('Passwort geändert — App-Sitzungen abgemeldet, Mitarbeiter muss es beim nächsten Login selbst neu setzen');
    } else showToast(result?.error || 'Fehler', 'error');
}

// ============================================================
// CSV Export
// ============================================================
function wkExportCsv() {
    // Payroll-grade export (Steuer-ID, SV-Nummer, IBAN of every in-scope
    // worker in one file) — an explicit confirmation step, mirroring the
    // server-side audit log + throttle. The dialog states WHAT is exported
    // so the click is an informed decision, not an accident.
    const body = `
        <div style="padding:4px 2px;line-height:1.55">
            <div style="display:flex;gap:10px;align-items:flex-start;background:var(--wk-warn-soft,var(--md-ext-color-warning-container));border:1px solid var(--md-ext-color-warning-container);border-radius:8px;padding:12px 14px;margin-bottom:12px">
                ${wkIcon('warning', 'color:var(--wk-warn);font-size:20px;flex-shrink:0')}
                <div style="font-size:0.85rem">
                    <strong>Sensible Lohn- &amp; Personaldaten</strong><br>
                    Der Export enthält Steuer-ID, SV-Nummer, IBAN und Krankenkasse
                    aller sichtbaren Mitarbeiter in einer Datei.
                </div>
            </div>
            <ul style="margin:0 0 8px;padding-left:20px;font-size:0.83rem;color:var(--wk-text-muted)">
                <li>Datei nur verschlüsselt speichern / weitergeben</li>
                <li>Nach Verwendung löschen (GDPR Art. 5)</li>
                <li>Der Export wird protokolliert (Audit-Log)</li>
            </ul>
        </div>`;
    const footer = `
        <md-outlined-button onclick="closeWorkersDialog()">Abbrechen</md-outlined-button>
        <md-filled-button id="wkCsvConfirmBtn" style="--md-filled-button-container-color:var(--wk-accent)"><md-icon slot="icon">download</md-icon>Export starten</md-filled-button>`;
    openWorkersDialog('CSV-Export bestätigen', body, footer);
    document.getElementById('wkCsvConfirmBtn').onclick = () => {
        closeWorkersDialog();
        wkDownloadCsv();
    };
}

function wkDownloadCsv() {
    const url = WK_API.export;
    const token = (typeof getAuthToken === 'function') ? getAuthToken() : null;
    if (!token) {
        window.location.href = url;
        return;
    }
    fetch(url, { headers: { 'Authorization': 'Bearer ' + token } })
        .then(r => {
            if (!r.ok) {
                throw new Error(r.status === 403
                    ? 'Export nicht erlaubt — Berechtigung „sensible Daten“ erforderlich'
                    : 'Export fehlgeschlagen (HTTP ' + r.status + ')');
            }
            return r.blob();
        })
        .then(blob => {
            const a = document.createElement('a');
            const objUrl = URL.createObjectURL(blob);
            a.href = objUrl;
            a.download = 'mitarbeiter_' + new Date().toISOString().slice(0, 10) + '.csv';
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            URL.revokeObjectURL(objUrl);
            showToast('Export gestartet', 'success');
        })
        .catch((err) => showToast(err?.message || 'Export fehlgeschlagen', 'error'));
}

// ============================================================
// Legacy wrappers (called from app.js / nav)
// ============================================================
function openWorkerDocs(dienstNr) {
    wkOpenProfile(dienstNr);
    setTimeout(() => {
        const tab = document.querySelector('.wk-tab[data-tab="dokumente"]');
        if (tab) wkSwitchTab(tab);
    }, 250);
}

function openWorkerAbsences(dienstNr) {
    wkOpenProfile(dienstNr);
    setTimeout(() => {
        const tab = document.querySelector('.wk-tab[data-tab="abwesenheiten"]');
        if (tab) wkSwitchTab(tab);
    }, 250);
}

function uploadWorkerPhoto(dienstNr) { wkUploadPhoto(dienstNr); }
