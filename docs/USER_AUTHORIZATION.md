# Office User Authorization

## Permission Model

- `users.view` allows opening Benutzerverwaltung and reading visible user
  records. It does not permit account or role mutations.
- `users.manage` retains existing management access and implies `users.view`.
  Existing stored permission lists need no backfill.
- Explicit `permissions: []` means no module permissions. Only `null` falls
  back to a built-in preset. Custom roles resolve live; a missing role grants
  nothing rather than restoring stale personal permissions.
- Inactive accounts have no effective permissions. Owner-only QM grants
  remain separate from ordinary roles.

## Delegation Boundary

The API enforces the rules independently of the frontend:

- Non-owners may create or assign only roles strictly below their own rank.
  This check applies to both account creation and account updates.
- Delegated permissions must be a subset of the actor's effective permissions.
  The check includes reusable custom roles and built-in presets.
- Delegated Bereiche must be a subset of the actor's scope. A restricted
  administrator cannot clear another account's scope to grant company-wide
  access.
- Managing an existing account also checks its current permissions and scope,
  including when it is inactive. Resetting a password or reactivating an
  account cannot be used to take over access the actor does not hold.
- Non-owners cannot modify their own accounts through this API, or edit/delete
  the custom role they hold. Shared roles are protected if any holder is not
  manageable by the actor.
- All account and role lookups stay inside the authenticated user's tenant.
  The owner remains protected from changes by delegated administrators.

Scope changes record both `allowed_bereiche` and `zugriff_modus` before/after
values, including scope-only edits. The UI preserves stored scope names that
are no longer in the catalog so unrelated edits do not erase restrictions.
Role labels and account text are HTML-escaped; delete handlers use numeric IDs
and look up display text rather than embedding it in JavaScript.

## Unchanged Product Semantics

The company owner and Administrator remain full-access roles. Administrator
accounts bypass Bereich restrictions by design, so use a non-admin/custom
role for a scoped employee. Ordinary module edit permissions still include
deletion where the corresponding module defines it. Bereich scope is one
shared allow-list, not a separate view/edit matrix per Bereich. These are
product semantics, not implicit promises of the user-management permission
picker.

## Verification

From `backend/`, with Composer dependencies and PHP SQLite support installed:

```sh
php vendor/bin/phpunit tests/Feature/UserAuthorizationTest.php
```

The feature tests use separate in-memory SQLite connections for central and
tenant data. They exercise the real API routes, authentication and permission
middleware; tenant provisioning, subscription checks and throttling are
disabled only in this test class. They do not replace live MySQL or tenant
boundary integration checks.

From the repository root:

```sh
node --test scripts/test-users-security.cjs
```

No schema migration is required for this change. Deploy backend and frontend
together; the HTML shell and lazy-loaded user module have new asset versions.
