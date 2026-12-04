> Historical reference only. The terminal and Mitarbeiter-PIN are retired in
> the worker-account release. See [the cutover guide](WACHBUCH_WORKER_CUTOVER.md).

# Team-leader Objektwachbuch

## Operation

The office can opt each Objekt into **Ein Objektwachbuch - Teamleitung** in
Einstellungen > Qualitaet > Objekt-Terminals > Betriebsart & Teamleitung.
Create a terminal access first if none exists, explicitly select the responsible
active employee, review pending offline evidence, and confirm the cutover.
No leader is inferred from a name, schedule or the office user's identity.

The office assigns ONE OR MORE team leaders per site (e.g. day and night shift).
Each leader receives the Objekt-Kennung plus his OWN six-digit PIN exactly once.
One login opens the common Objekt log directly: no employee roster, personal
worker PIN, clock-in or clock-out. All leaders write into the SAME book — every
entry keeps its actual writer. Revoking one leader ends only his sessions; the
book and the other leaders are untouched. Rotating a leader's PIN never affects
the others. Credential possession authorizes that assigned identity: a PIN must
never be shared between two people.

Existing access stays in **Persoenliche Schichtbuecher** until explicitly changed.
Deploying the feature does not assign a leader, rotate any real site's PIN or
silently convert any customer to the new operating model.

## Data and Attendance

- `qm_terminals.betriebsart`: `schicht` (default) or `objektbuch`.
- `qm_terminal_zugaenge`: per-leader credentials (terminal_id + dienst_nr,
  own pin_hash, aktiv). Several leaders share one book; the legacy
  `leitung_dienst_nr` field is migrated here (hash copied — issued PINs keep
  working) and is no longer authoritative.
- `kontext_version`: increments on mode/leader changes, with an audit entry,
  PIN rotation and atomic termination of the terminal's existing sessions.
- `objektbuch_ab`: first activation time, retained through later handovers.
- `qm_wb_blaetter.objektbuch_tag`: nullable daily-book marker. A unique index on
  `(obj_id, objektbuch_tag)` guarantees one canonical book per Objekt/Buchtag.
  Historical shift/office sheets retain NULL and are not rewritten or merged.

The Buchtag follows the existing tenant `tag_beginn` (Berlin time, default 06:00),
including daylight-saving changes. Daily partitioning is internal; the leader
sees a single chronological site log, can select a historical day in read-only
mode, and exports the selected site's entire day, not a personal shift. Legacy
entries remain visible in their original day alongside new canonical entries.
PDF rendering and the office's signed Tagesbericht remain distinct workflows.

New shift sheets are suppressed only for Objekte in this operating mode.
Worker-app entry/photo/hint writes cannot bypass this policy. Office/customer
workflows remain scoped as before, with current office entries using the same
canonical book. Existing open legacy shift sheets may still receive their normal
automatic checkout closure; signed sheets remain immutable.

Neither terminal login nor an Objektbook entry creates/edits attendance. Employee
schedules, worker-app clock-in/out, recorded hours, DA attendance requirements,
billing approval gates and payroll logic are not replaced by a leader's login.
Do not infer staff presence or site coverage from the leader's session.

## Authorization and Offline Evidence

QmTerminalAuth binds tenant/database, session/token, terminal/Objekt, configured
mode/version and active leader on the server. Client employee, Objekt and sheet
IDs cannot enlarge that scope. The existing X-QM-Wachperson header is only a
stale-context check; it does not choose the writer. Attendance/guard-switch routes
reject Objektbook credentials. Current instructions are available for the assigned
Objekt even without a planned shift; signed DA links carry the terminal version
and fail after reassignment.

Writes serialize against reassignment/logout using the terminal row lock.
Canonical books use the existing append-only hash chain and sheet lock; retries
are idempotent without letting a different writer take over an old client UUID.
Photo additions re-check author, Objekt, book, counter-signature and limits.

The server-issued offline namespace separates tenant, employee, API environment,
Objekt and terminal-policy version; the initial legacy namespace is unchanged.
Mode/leader changes quarantine the previous queue rather than transferring it.
Every queued Objektbook entry carries its confirmed Buchtag. An old `einsatz_id`
payload or missing Buchtag is never silently redirected into the shared book.
Same-policy reauthentication can recover its own queue. Previous-day catch-ups
require an existing canonical book, are allowed at most 12 hours after that
Buchtag ends, and are marked late using server time. Counter-signatures still
freeze the book. Failed/expired queues stay on the originating device for review;
there is no automatic reassignment or evidence-deleting migration.

## Release and Rollback

Apply the additive tenant migration before enabling the mode. It adds columns and
one unique index, updates no employee, attendance, assignment or historical entry,
and is idempotent. Inspect migration state per tenant and retain deployment/DB
backups. There is intentionally no destructive automatic `down()`.

Verify on staging, then deploy the same commit to production. Activation remains
an explicit office action per site. Test an assigned leader login, attendance
rejection, a note/photo, selected-day PDF, logout/reauthentication and leadership
handover before broader activation. Reverting to shift mode uses the same office
control and revocation rules; it does not delete the shared history.

Do not roll old, feature-unaware backend code over activated Objekte. Coordinate
an explicit mode change/queue review first or deploy a compatible forward fix.
Installed native/desktop bundles need separate builds for UI changes; a web deploy
does not release new binaries. Backend site-policy enforcement applies to old
clients too, without replacing their attendance APIs.

Terminal discovery still searches tenant databases. This feature is not a
centralized lookup index or a load-test result; those remain separate prerequisites
for claiming capacity for hundreds of simultaneous subscribing companies.

## Tagesbericht-Layout für den Terminal-Export (Stand 2026-12-02)

Der Objektbuch-Terminal-Export verwendet jetzt das vollständige Tagesbericht-Layout
(`WachbuchTagesberichtPdf` / `pdf.wachbuch-tagesbericht`) statt des einfachen
`pdf.wachbuch`-Layouts. Er wird ohne freigegebene Version erzeugt und ist deshalb immer
ein interner **ENTWURF** mit Berichtsnummer, KPI-Kacheln, kategorisierten Tabellen,
Anwesenheit aus der Zeiterfassung, chronologischem Wachbuch, Prüfprotokoll und
Seitenzahlen. Die verbindliche Freigabe, unveränderliche Version und finale Prüfsumme
bleiben ausdrücklich dem Büro-Workflow vorbehalten; ein Entwurf zeigt bewusst keine
endgültige Prüfsumme, weil nachgereichte oder berichtigte Einträge ihn noch verändern
können. Die Antwort bleibt privat und `no-store`.

Der Bericht ist bewusst ein vollständiger Objekt-Tag, kein persönliches Schichtblatt:
das gemeinsame Objektbuch und bestehende Schichtblätter aus der Zeit vor der
Umstellung erscheinen chronologisch mit ihrem ursprünglichen Ersteller. Client-gesendete
Objekt-, Wachpersonen- oder Blatt-IDs können den serverseitig gebundenen Terminal-Scope
nicht erweitern; fremde Objekte werden nicht ausgegeben. Im aktiven Leitung-Modus wird
die irreführende Warnung «Schichtblatt ist noch offen» nicht mehr als Mangel ausgegeben.
Prüfkettenverletzungen, fehlende Originalzeitstempel, Berichtigungen und offline
nachgereichte Einträge bleiben weiterhin sichtbare Prüfhinweise. Im Schicht-Modus ist das
bisherige offene-Schichtblatt-Verhalten unverändert.

Das Tagesbericht-Template wurde zusätzlich für dichte Tage gehärtet: Tabellenköpfe
werden auf Folgeseiten wiederholt, Zeilen brechen nicht auseinander, und kleine
Kategorietabellen bleiben mit ihrer Überschrift zusammen, damit kein verwaister
Tabellenkopf am Seitenende steht.

Verifikation lokal (2026-12-02): `ObjektbuchTerminalTest`, `QmAuthorizationTest` und
`TerminalIsolationTest` gemeinsam grün (45 Tests / 225 Assertions); die vollständige
Backend-Suite ist grün (73 Tests / 338 Assertions, mit Test-`APP_KEY`). Ein End-to-end
Render-Test über die echte Terminal-Route mit 72 Einträgen und 24 Fotos erzeugte fünf
A4-Seiten (ca. 892 KB, etwa 0,5 s im In-memory-Test); 20 Fotos wurden eingebettet und
vier weitere systemseitig angemerkt. Der visuelle Abgleich zeigte korrekte ENTWURF-
Kennzeichnung, Seitenzahlen, Fußzeilen, wiederholte Tabellenköpfe und keine überlappenden
Inhalte.

Deployment 2026-12-02: Commit `568e6fb` wurde zuerst auf staging und anschließend auf
production ausgerollt. Staging bestand den transaktionalen Zwei-Mandanten-Roundtrip
(105 Assertions) und die authentifizierten HTTP-Prüfungen (10 Checks). Auf beiden
Umgebungen waren Octane und Queue aktiv, die relevanten deployed Dateihashes stimmten mit
dem Repository überein, die öffentliche Seite antwortete mit HTTP 200 und der geschützte
Terminal-PDF-Endpunkt ohne Anmeldung weiterhin korrekt mit HTTP 401.

## Einheitliches Tagesbericht-Layout im Büro-Export (Stand 2026-12-02)

Der Büro-Endpunkt `GET /api/qm/wachbuch/objekte/{objId}/tag/{datum}/pdf` — also der
PDF-Download aus der Büro-Tages-/Monatsansicht — verwendet jetzt ebenfalls immer
`WachbuchTagesberichtPdf` und nicht mehr bedingt das alte `pdf.wachbuch`-Layout.
Die Entscheidung hängt nicht von `bericht_pflicht` ab, damit PDF-Layout und gesetzlicher
Freigabeprozess nicht vermischt werden. Ist eine freigegebene Version vorhanden, bleibt
deren Snapshot unverändert Grundlage des PDFs; ohne Freigabe wird bewusst ein interner
ENTWURF ohne endgültige Prüfsumme erzeugt.

Das Template folgt dem kompakten Ziel-Layout: schmaler Kopfbereich, Meta-Tabelle,
KPI-Raster, faktenbasierte Zusammenfassung, klare Anwesenheits-, Besucher-, Lieferungs-,
Schlüssel- und Chronologie-Tabellen, kompakter Fußbereich und Seitenzahlen. Die
Zusammenfassung wird nur aus den im Entwurf bzw. eingefrorenen Snapshot vorhandenen
Fakten gebildet. Für Kunden bleibt die bestehende Whitelist erhalten; interne
Prüfprotokolle und ausweisbezogene Details werden nicht in die Kundenfassung übernommen.
Objektart/Leistung wird zusätzlich in interne und freigegebene Berichtsdaten aufgenommen.
Übergaben werden oben kurz zusammengefasst, bleiben aber vollständig im chronologischen
Wachbuch erhalten.

Verifikation 2026-12-02: vollständige Backend-Suite grün (74 Tests / 347 Assertions).
Ein dichter Render-Test mit 72 Einträgen und 24 Fotos erzeugte zehn A4-Seiten ohne
Footer-Überlappung; die visuelle Prüfung zeigte Anwesenheit bereits auf Seite eins,
wiederholte Tabellenköpfe und ein korrektes ENTWURF-Footer. Zusätzlich wurde ein reales
Production-PDF für `O098` serverseitig gerendert (zwei Seiten, ca. 482 KB) und visuell
geprüft: Objekt, Leistung `Objektschutz/Werkschutz`, Meta-Daten, KPIs, Zusammenfassung,
Anwesenheit und leere Kategorien erscheinen im Ziel-Layout.

Deployment 2026-12-02: Commit `b4025f1` wurde auf staging und production ausgerollt.
Staging bestand erneut den Zwei-Mandanten-Roundtrip (105 Assertions) und die
authentifizierten HTTP-Prüfungen (10 Checks). In production waren Octane und Queue aktiv,
die deployed SHA-256-Hashes der vier geänderten Laufzeitdateien stimmten mit dem Repository
überein, die öffentliche Seite antwortete mit HTTP 200 und der geschützte
Terminal-PDF-Endpunkt ohne Anmeldung mit HTTP 401.

## Gehärteter Freigabe- und Prüfsummen-Workflow (Stand 2026-12-02)

Die Tagesbericht-Freigabe ist jetzt eine serverseitig erzwungene Objekt-Policy statt
einer reinen UI-Bedingung. Sowohl der Office-Controller als auch der Domain-Service
`WachbuchTagesbericht::freigeben` prüfen `bericht_pflicht` und `bericht_ab`; ein direkter
Service- oder API-Aufruf kann die Aktivierungsgrenze daher nicht umgehen. Ungültige
Kalenderdaten werden bereits als 422 abgelehnt. Beim erneuten Speichern einer aktiven,
aber datumsbeschädigten Konfiguration setzt die Objekteinstellung `bericht_ab` nur dann
neu, wenn der Wert fehlt — ein bestehender Starttermin wird nicht versehentlich
überschrieben.

Die Bedeutung des Dokument-Designs ist jetzt bewusst festgelegt: der Tagesbericht ist ein
kanonisches Nachweis-Layout mit fixer Struktur. Mandantenbranding ist auf Logo, Farben,
Schriftart/-größe und Tabellenstreifen begrenzt; `layout_variant` und `header_style`
verändern die rechtlich relevante Berichtsstruktur nicht. Diese Varianten bleiben den
übrigen kaufmännischen Dokumenten vorbehalten. Das verhindert, dass gleiche revisionierte
Tagesberichte je nach Designprofil strukturell unterschiedlich aussehen.

Neu freigegebene Berichte frieren zusätzlich die faktenbasierte, kundensichere
`zusammenfassung` direkt im gehashten JSON-Snapshot ein. Dadurch ist nicht nur der
Datenbestand, sondern auch die ausgewiesene Kurzinterpretation revisionsfest. Ältere
Snapshots ohne dieses Feld bleiben kompatibel und erhalten beim Rendern weiterhin eine
dynamisch abgeleitete Zusammenfassung. Die interne Zusammenfassung enthält keine
Ausweis- oder Lieferfreigabe-Details, die nicht auch in der Kundenfassung erlaubt wären.

Der PDF-Fußbereich bezeichnet die Prüfsumme jetzt ausdrücklich als
`Daten-Prüfsumme (SHA-256)` und zeigt den vollständigen Hash statt einer Kurzform. Damit
ist unmissverständlich, dass die Prüfsumme den eingefrorenen Daten-Snapshot bezeichnet;
sie ist keine digitale Signatur der PDF-Datei selbst. Für ein späteres höheres
Archivierungsniveau kann zusätzlich die erzeugte PDF-Rendition versionsbezogen abgelegt
und separat gehasht werden, ohne den vorhandenen Daten-Prüfsummenvertrag zu verändern.

Die Meta-Tabelle zeigt `Dienstanweisung` jetzt stabil an: eine vorhandene Version mit
Gültigkeitsdatum, `nicht nachgewiesen` bei fehlendem Nachweis oder `nicht ausgewiesen`,
wenn die Kundenprojektion dieses Feld bewusst nicht enthält. Die Objekteinstellung im
Office erklärt die nicht-rückwirkende Aktivierung der Freigabe; die geänderte Frontend-
Datei und `app.js` erhielten neue Cache-Busting-Versionen.

Verifikation 2026-12-02: vollständige Backend-Suite grün (75 Tests / 358 Assertions).
Ein dichter approved-report Render mit gefrorener Zusammenfassung und vollständigem
SHA-256 erzeugte neun A4-Seiten ohne Footer-Überlappung; die erste Seite zeigte
`Freigegeben · Version 1`, volle Daten-Prüfsumme und Anwesenheit, die letzte Seite das
vollständige Prüfprotokoll ohne abgeschnittene Zeilen.

Deployment 2026-12-03: Commit `34ad26b` wurde auf staging und production ausgerollt.
Staging bestand erneut den Zwei-Mandanten-Roundtrip (105 Assertions) und die
authentifizierten HTTP-Prüfungen (10 Checks). Die neue Office-Frontend-Version
`20261202freigabe1` wurde auf beiden Umgebungen anhand des öffentlich ausgelieferten
Inhalts verifiziert. In production waren Octane und Queue aktiv, die deployed
SHA-256-Hashes der zentralen PDF-Dateien stimmten mit dem Repository überein, die
öffentliche Seite antwortete mit HTTP 200 und der geschützte Terminal-PDF-Endpunkt
ohne Anmeldung mit HTTP 401.
