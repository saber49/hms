# Wachbuch: one worker account

Workers use their own account in the native app, Desktop or `/worker/` in a
browser. In `Dienst`, Wachbuch opens for their own running or paused shift at
a site with Wachbuch enabled. Browser check-in and check-out require location
permission and the normal site distance check. Dienstanweisungen are still
available independently of the active Wachbuch. Office reporting, PDFs,
permissions and customer access remain in place.

## Planning and writing access

- Enable the Wachbuch on the object under `Qualitätsmanagement > Objekte &
  Dienstanweisungen`. The object is listed in the Leitstand even before a
  team is assigned. Worker use also requires the company-wide switch.
- The calendar highlights dates with a staffed shift, including shifts
  still marked `Ausstehend` in Planning. Dates with an existing Wachbuch
  sheet remain accessible without a highlight if no staffed plan exists.
- `Geplantes Team` shows the Planning roster and profile photos by shift.
  Use `Wachbuch freigeben` on one eligible member; this does not publish the
  shift. During the running shift, only that person sees the Wachbuch section
  under `Dienst` in updated worker clients. Service instructions remain
  available to other workers.
- `Standards für dieses Objekt` lists the selected day's staffed time slots.
  A standard applies to future shifts at that object with the same planned
  start and end times, including overnight shifts. The first check-in fixes
  the writer only if the person is active and assigned; a manual assignment
  takes precedence. Editing standards does not change shifts already started.
  Previously saved early and evening standards remain as fallbacks until
  overridden for a time slot. Choosing `Kein Standard` overrides the fallback.

## Attendance and daily reports

- With confirmation enabled, a valid, unconfirmed service instruction blocks
  check-in. Workers can confirm it in `Dienst` in the browser if their installed
  app does not offer confirmation.
- At a Wachbuch site with the handover checklist enabled, the designated writer
  must save the outgoing checklist before a manual check-out. Automatic safety
  closure still runs and records a missing checklist for review.
- New daily reports group shift entries by the configured Wachbuch day and
  prefer the captured event time. Historical shared sheets and approved report
  snapshots are not rewritten.

## Before deploying to each environment

- Identify sites using the former terminal, particularly `Objektwachbuch`
  sites that previously did not need check-in. Verify active worker accounts,
  app access, scheduled shifts, site geocoding and browser geolocation on the
  actual devices. Do not reuse a team leader's credentials for multiple people.
- Reconnect former terminal devices and confirm their evidence has synced
  before retiring the endpoints. The new worker flow does not replay legacy
  terminal queues. If evidence is still pending, preserve the browser profile
  and review the original author, site and timestamp with the office; do not
  clear storage or transfer the queue to a different identity.
- Deploy the backend and web assets together. Replace old device bookmarks
  with `/worker/`. The old web entry points redirect there, but old API
  routes and terminal tokens do not provide worker access.

## Historical data

There is no destructive migration. Existing shared books, entries, photos,
signatures and reports remain linked to their original records. New worker
entries use personal shift sheets even if a site's old terminal settings are
still present. New office entries do not append to a former shared sheet;
corrections go on a separate office sheet. Attendance is not manufactured for
historical terminal entries. Previous worker-account queues keep their
existing namespace.

## Verify after deploy

1. On staging, sign in through `/worker/` with a test worker and check that a
   scheduled shift at a former terminal site supports ordinary check-in,
   Wachbuch entry, photo and check-out. Repeat with native and Desktop clients.
2. Confirm the entry appears in the office under the right site and author.
   Open a historical shared sheet and its PDF, and check that customer access
   still follows the existing settings.
3. Verify old bookmarks redirect, Terminal/PIN settings are absent, and
   legacy API endpoints return not found. Check that the worker page and service
   worker use the same new cache version. Build native and Desktop separately.

Local regression coverage: `WachbuchAccessTest`, `WachbuchWorkerFlowTest`,
`QmAuthorizationTest`, and `node --test tests/*.cjs` in `clood-x-1`.
