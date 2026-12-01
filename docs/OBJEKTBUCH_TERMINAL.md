# Team-leader Objektwachbuch

## Operation

The office can opt each Objekt into **Ein Objektwachbuch - Teamleitung** in
Einstellungen > Qualitaet > Objekt-Terminals > Betriebsart & Teamleitung.
Create a terminal access first if none exists, explicitly select the responsible
active employee, review pending offline evidence, and confirm the cutover.
No leader is inferred from a name, schedule or the office user's identity.

The office receives a new six-digit terminal PIN exactly once. Give the Kennung
and PIN only to the named leader. One login opens the common Objekt log directly:
no employee roster, personal PIN, clock-in or clock-out. A leadership handover
requires the office to change the assignment; the replacement continues the same
book. Credential possession authorizes that assigned identity: sharing one PIN
between different people cannot establish who physically typed an entry.

Existing access stays in **Persoenliche Schichtbuecher** until explicitly changed.
Deploying the feature does not assign a leader, rotate any real site's PIN or
silently convert any customer to the new operating model.

## Data and Attendance

- `qm_terminals.betriebsart`: `schicht` (default) or `objektbuch`.
- `leitung_dienst_nr`: the office-assigned writer; active employee required.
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
