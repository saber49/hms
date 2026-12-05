# Shared HMS web login

The public `/login.php` accepts the existing Clood-X account credentials for
the office, worker, customer and subcontractor portals. It sends a single
same-origin request to `/api/web-login`. There is no external identity provider,
credential migration or new account database. The app uses the same portal
sessions and server-side access controls as the existing login endpoints.

The API first searches for eligible accounts with the submitted identifier.
When unscoped, this uses indexed identity lookups where available, including
checking the active companies because usernames are not globally unique.
Passwords are verified only for one unambiguous account. On a collision no
session is issued and no customer lockout counter is advanced. The form asks
for the account type and, if needed, the company slug from the old login URL.
The API never returns candidate names or company records to disambiguate an
unauthenticated request. Scoped links restrict the lookup to the given portal
and company and do not grant access by themselves.

## Rollout

- Releases go through `deploy/deploy.sh` and are verified on staging before
  production. Test valid credentials for all four account types, ambiguous
  usernames across companies, bad passwords, disabled accounts, required
  password changes and portal logout. Check that a session cannot be used at
  another portal's API.
- Old URLs remain compatible and link to the new page, prefilling the account
  type and company where known. Mobile/desktop binaries and old authentication
  APIs remain compatible. Do not remove legacy endpoints while those apps use
  them.
- The earlier opt-in OIDC pilot is retired. Its migration was already applied
  on staging and is retained as history; this release does not read or write
  its table and does not require a central migration or OIDC configuration.
- Use scoped links for organizations whose usernames collide frequently.
  If the number of tenants grows substantially, measure directory lookup
  latency and consider a maintained central identifier index. A last-login
  hint alone cannot safely establish that an identifier is unique.
