# Wachbuch / Terminal Isolation

> Historical terminal verification. The terminal and Mitarbeiter-PIN are
> retired; use [the worker-account cutover checks](WACHBUCH_WORKER_CUTOVER.md).

## Trust Boundaries

- Terminal tokens resolve a tenant from the central token table, never from a
  request body, URL parameter or browser-selected database.
- `QmTerminalAuth` starts and finishes with a cleared tenant context, including
  failures and exceptions. The token must also match the tenant-local session's
  `token_hash`; colliding session IDs across companies are insufficient.
- `EnsureTenantBoundary` requires an authoritative tenant ID and checks both the
  active tenant and the configured database. QM queries reject a missing active
  tenant.
- Guard-protected terminal requests require `X-QM-Wachperson` to match the
  currently PIN-authenticated guard. This is a stale-context check, NOT a
  substitute for token authentication or the personal PIN.
- The terminal PDF endpoint ignores client-selected tenant, Objekt, sheet and
  date. It exports only the authenticated guard's running sheet at this device's
  Objekt. Responses are private/no-store; export limits have tenant/session
  buckets, not a shared IP bucket.

## Browser State And Offline Evidence

- Requests capture credentials at their start. After every asynchronous
  boundary, a different token/guard context invalidates old results.
- Switching context clears in-memory entries, instructions, dialogs and photo
  object URLs. Old responses cannot populate the new account or sign it out.
- The server issues an opaque HMAC namespace for tenant + guard + terminal
  Objekt (or worker-app context). The client additionally partitions it by API
  base. Identical local IDs or staging/production IDs do not merge queues.
- A hash of the authentication context maps to this namespace locally; raw
  bearer tokens are not copied into queue metadata or namespace keys.
  Reauthentication can resume evidence only after the server resolves the same
  principal namespace.
- IndexedDB v2 adds an `owner` index. Replay reads only that owner's queue,
  rather than scanning every local subscriber's entries.
- UUID/photo mappings and handover drafts use the same namespace. Global
  legacy drafts/mappings are not adopted into the current account.
- Legacy queue records without an owner are retained but quarantined. Do NOT
  bulk-label or replay them as the next person to log in. Recovery requires
  verified attribution and an explicit operational procedure.
- Offline, validation, authorization, throttling and server failures do not
  silently delete evidence. Rejected items remain for recovery. Existing
  server-side shift and offline catch-up windows still apply.
- This is application-level separation, not encryption against someone with
  access to browser developer tools, the OS profile, or same-origin injected
  JavaScript. Device access controls, CSP/XSS prevention and secure native token
  storage remain separate requirements. APP_KEY rotation also changes opaque
  namespaces; do not rotate it without planning recovery of pending evidence.

## Compatibility And Rollout

- Deploy the backend and versioned web assets together. Old terminal tabs that
  do not send the guard header fail closed with 409 and need a reload.
- The new UI needs the authenticated `offline_owner` response field for offline
  persistence; it must not guess an owner when connected to an older backend.
- Sync canonical `clood-x-1/www` assets to PWA/Desktop using
  `scripts/sync-worker-ui.sh`. Web assets and SW URLs must use fresh versions.
  Native/Desktop installed applications still require separate builds/releases.
- No database migration is needed on the server. The browser upgrades its
  queue index without deleting legacy records.

## Verification

Run with an isolated test APP_KEY, not production credentials:

```sh
# hms/backend
php vendor/bin/phpunit
# hms
node --test scripts/test-terminal-security.cjs
# clood-x-1
node --test tests/wachbuch-isolation.test.cjs
node tests/wachbuch-ui.test.cjs
```

The isolation suite uses two temporary SQLite databases with deliberately
colliding IDs and alternating requests in one PHP process. Browser-state tests
cover tenant/guard/API changes, delayed responses, reauthentication, legacy
quarantine, and failed replay. These are correctness checks, not a load test or
a complete security audit of the platform.

## Capacity Gates Before Hundreds Of Tenants

- Terminal discovery/login still searches tenant databases by Kennung in
  `TerminalService::login`. Replace that O(tenant count) discovery with a
  centrally indexed, uniquely registered terminal directory and a verified
  backfill before certifying large-scale onboarding. No unsafe fallback or
  silent registry migration is part of this change.
- Verify a shared production rate-limit/cache backend across all API workers.
  Local test limits do not establish distributed enforcement.
- Measure concurrent login, offline catch-up and PDF generation against staging
  with realistic sheet/photo volumes. Monitor worker saturation, database
  connections, p95/p99 latency, error rates and tenant fairness.
- Test lost devices, revoked sessions, key rotation and recovery of quarantined
  evidence. Preserve tenant-scoped audit records and backups.

Production deployment, installed app versions and capacity are not verified by
local source changes.
