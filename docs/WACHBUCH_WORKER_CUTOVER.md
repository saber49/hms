# Wachbuch: one worker account

Workers use their own account in the native app, Desktop or `/worker/` in a
browser. In `Dienst`, Wachbuch opens for their own running or paused shift at
a site with Wachbuch enabled. Browser check-in and check-out require location
permission and the normal site distance check. Dienstanweisungen are still
available independently of the active Wachbuch. Office reporting, PDFs,
permissions and customer access remain in place.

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
   legacy API endpoints return not found. Check the browser serves worker
   cache v100. Build the native and Desktop releases separately.

Local regression coverage: `WachbuchAccessTest`, `WachbuchWorkerFlowTest`,
`QmAuthorizationTest`, and `node --test tests/*.cjs` in `clood-x-1`.
