# Phase 2: actual TP-HR authentication integration, CI-only

This is an integration test adapter, **not a replacement HR app and not a Plesk deployment**. It exercises the unmodified `core/Auth.php` from this branch, using the existing reviewed HR baseline plus minimal synthetic CRM identity tables. `last_login` and `last_login_ip` come from the CRM base schema and are required by Auth. The service container is discarded after CI. Fixture passwords are randomly created per run, sent through stdin, and disabled/reset at the end; the committed SQL has no active accounts.

CI uses PHP 8.4 and both MariaDB 10.11 (same major version reported by Plesk) and MySQL 8.0. The loopback-only router refuses requests unless the CLI development server and explicit CI flags are present. It never loads the normal bootstrap, shared TP-CRM/LINE classes, production secrets, device sessions or app integrations. It tests genuine password validation, role lookup, session/CSRF regeneration and logout, audit events, and a read-only own-record adapter for attendance/leave. The secure host-only cookie is deliberately replayed by a loopback test client; this is **not an end-to-end HTTPS browser test**. Rate limiting, real CRM SSO, ACL, mobile refresh/session lifecycle, and the real attendance/leave API remain untested. Never deploy this adapter, fixtures script, or test passwords.

## Migration review checkpoint

`../schema/migration-inventory.json` lists the 30 migrations at the prior branch commit and heuristic reference/rewrite flags. This is an inventory, not approval or an ordered deployment manifest. Examples needing attention:

- 2026-04-21 source-of-truth migration copies legacy CRM attendance; archive migration renames legacy CRM tables. For an empty environment, create required new structures without copying real data or running destructive archive operations.
- 2026-04-30 additive reconciliation depends on multiple CRM tables and payroll/settings/token tables not present in the HR baseline.
- 2026-05-04 holidays deletes and replaces rows; review test-only data and date rules before import.
- Employee finance, payroll, and organization tables require coordinated CRM/ERP schema ownership and are not covered by this test.
- The actual Auth uses last-login fields and audit log. Its optional DeviceSessions and LoginAlertNotifier integrations were deliberately excluded; no common/LINE classes are loaded.

## Gate for next deployment step

1. Complete dependency review for CRM identity, shared-session, permissions, attendance/leave and required migrations; produce a schema-only ordered staging manifest and verify it on MariaDB 10.11.
2. Establish isolated CRM staging and staging-only configuration outside web roots, restricted local DB credentials, independent session name/storage, and disable all production outbound notifications, webhooks, ERP/CRM integrations and scheduled jobs. No production data, credentials or session cookies. Verify secure HTTPS on both hosts.
3. Use a staging-only deployment identity; never merge or deploy main. On the server run the CLI preflight against the empty database and verify grants and storage. Load reviewed SQL only into the dedicated staging database. Create test identities via a protected administrator-only process, not a public seed endpoint.
4. Review real bootstrap/API and test the actual HR/CRM login on HTTPS (including disabled users, role checks, CSRF, session expiry and TP/KP tenant boundaries). Mobile smoke tests follow only after the real API works. Keep `core/StagingActivationGate.php` fail-closed until those criteria are satisfied.

The existing public maintenance page and full application 503 gate remain unchanged by this phase.
