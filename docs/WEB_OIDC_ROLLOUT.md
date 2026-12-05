# Shared web sign-in (OIDC pilot)

The main `login.php` shows **Mit Clood-X-Konto anmelden** when OIDC is enabled on
the configured HTTPS origin. The hosted identity provider presents the branded
**E-Mail oder Benutzername** and password/passwordless UI. HMS does not handle
the provider's password or use email as a cross-company account key.

The hosted provider authenticates a subject; HMS maps the exact issuer and
subject to explicitly linked, existing accounts. One account opens directly;
multiple memberships get a company/portal choice **after authentication**.
Only the selected portal receives a session. HMS still decides all company,
role and record permissions. Office access through OIDC additionally requires
the provider's configured MFA assurance (`acr`). Platform super-admin accounts
are not eligible for this pilot.

## Staging

1. Register a **confidential web client** in an existing managed identity
   provider. Set the exact callback
   `https://staging.clood-x.com/api/sso/callback`, authorization code flow with
   PKCE S256, query callback, RS256 ID tokens and the appropriate token endpoint
   authentication method. Disable implicit/password grants for this client.
   Use a different client and secret in production. Configure the Clood-X
   hosted sign-in branding, the username/email capability, password reset and
   the provider's MFA policy. Only set `OIDC_OFFICE_ACR` to a verified assertion
   value that **requires** MFA; leave it unset to keep office on legacy login.
2. Deploy the HMS changes with the normal dry-run and staging deployment.
   Apply the **central** migration on the staging backend via the regular
   release operator account (not `tenant:migrate`, which only applies the
   tenant migrations):

   ```sh
   php artisan migrate --database=mysql --path=database/migrations/2026_12_05_050000_create_oidc_portal_memberships.php --force
   php artisan migrate:status --database=mysql
   ```

3. Set `OIDC_ISSUER`, `OIDC_CLIENT_ID`, `OIDC_CLIENT_SECRET`, `OIDC_TOKEN_AUTH`,
   `OIDC_REDIRECT_URI` and optionally `OIDC_OFFICE_ACR` as runtime settings.
   Keep the secret server-side. Set `SESSION_SECURE_COOKIE=true` and leave
   `SESSION_DOMAIN` unset for a host-only cookie. Use a shared Laravel session
   store and cache with atomic locks (e.g. Redis) before running multiple web
   replicas. A single node can use the existing file stores. Staging and
   production must not share their sessions/cache namespace.
4. Inventory eligible test accounts and confirm each account association out
   of band. Link the **OIDC `sub` for this issuer and client**, not an email,
   display name or unrelated provider directory ID. Do not import or copy
   local password hashes. Commands ask for confirmation:

   ```sh
   php artisan oidc:portal-access link example worker 123 --subject='<verified-sub>'
   php artisan oidc:portal-access revoke example worker 123
   ```

   Possible portals: `office`, `customer`, `subcontractor`, `worker`. The
   numeric account ID belongs to that portal and company. Revoking a link
   invalidates only the web SSO sessions issued by that link; it does not
   disable the legacy account. A user leaving a company must still be
   deactivated in HMS (and in the provider if appropriate).
5. Enable `OIDC_WEB_ENABLED=true`, refresh runtime config and restart Octane
   through the normal release workflow. Verify distinct users in each portal
   and a user with two company memberships, rejected unlinked/disabled users,
   office MFA, logout and account switching, and recovery through the existing
   legacy URLs. Test Safari/Chrome, including the web worker app. Compare
   provider round-trip and sign-in p95 against the current login. Exclude
   `/api/sso/*` from edge caching and do not capture callback query strings
   or response bodies in observability tools.

## Compatibility and cutover

- Pilot is off by default. The existing login URLs, password/reset behavior
  and native/desktop authentication stay available. Do not redirect those
  URLs until the real provider integration and account onboarding have been
  verified. To roll back new sign-ins, disable the flag; legacy access is
  unaffected. Explicitly revoke affected links to invalidate already-issued
  sessions immediately.
- The one-time, CSRF-protected handoff supplies a 12-hour portal token in the
  same-origin response body, never in a URL or in the HTML. It uses the
  current web portals' browser storage and present-day API guards. Moving
  those apps to HttpOnly session-only APIs is a separate cutover. No OIDC ID
  or access token is stored in the browser.
- The current logout paths revoke the local portal session. The next explicit
  SSO sign-in requests provider reauthentication; global upstream logout and
  automatic provider-driven logout are not included. Provider-originated
  account removal is enforced on the next sign-in, or immediately through
  HMS account deactivation / link revocation.
- Promote only after real staging verification. Configure production
  separately with its own issuer/client policy and exact callback. Do not
  infer that an App Store, Google Play or packaged desktop build has changed.
