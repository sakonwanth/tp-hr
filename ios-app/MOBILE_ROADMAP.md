# TP-HR Mobile delivery roadmap

## Phase 1 — Pilot foundation

Source snapshot: main `d008fe394dcf807441d51d5267a7a34a6593baed`.

The existing system is PHP/MySQL with SharedSession from TP-COMMON, separate
session-based ESS APIs, and a scoped external service-to-service API. The iOS
Capacitor shell previously opened the production login directly. Android had
no native project. This phase keeps the production website and its API intact,
adds the Android platform, an isolated pilot identity, safe local screen,
explicit staging profile, camera/location declarations, and mobile build CI.

Acceptance: dependency lock; Android project generated from official
Capacitor; both platform IDs match; default build is offline/local; staging
requires an exact approved URL; native permissions require consent and no
background tracking; npm tests pass. Native compile, install, and device tests
are separate gates, not implied by source checks.

## Phase 2 — Staging and full function inventory

1. Provision staging HR and CRM, separate sanitized DB and storage, separate
   cookie/session scope, LINE/web push sandbox or disabled, no real payroll or
   attendance writes; verify redirects cannot cross into production.
2. Inventory employee and manager/HR routes, permission checks and cross-system
   dependencies, including automatic WFH stamp and payroll.
3. Test existing login/logout/re-auth, ESS dashboard, attendance, leave,
   overtime, outside attendance, corrections, certificates and payslips
   on both platforms using synthetic users and isolated staging.
4. Resolve existing web camera header conflict (review actual staging headers),
   WKWebView POST/new-tab PDF defect, LINE OAuth callback and WebView sessions.
   Do not claim Web Push works in a native WebView: verify APNs/FCM separately.

## Phase 3 — Store-ready architecture and features

- Bundled mobile UI with API calls to TP-HR; no production server.url. Reuse
  business rules and services from PHP/TP-COMMON, don't duplicate payroll,
  attendance, role/approval rules or employee finance calculations in JS.
- Design versioned **mobile user auth** and per-user APIs; never embed
  service-to-service API keys or trust client-supplied user/company identity.
  Use short-lived scoped credentials, protected refresh/session handling, secure
  device storage, revocation, CSRF where session auth applies, TLS, rate limits.
  Audit permissions and membership for both TP-ASSET and KP-CONSTRUCTION;
  cross-company access must be explicitly authorized and tested server-side.
- GPS and camera: use only on request, foreground location with accuracy
  bounds, server-authoritative time and geofence/evidence policy. Handle denied
  permissions, interrupted upload, no duplicate timestamps, and retry
  idempotency without silently marking attendance.
- Native file/PDF: server enforces own-payslip/approved-paid status; retrieve
  through protected endpoint; app-private temp storage, safe share/export with
  user action, clear temporary files. Existing endpoint returns HTML attachment,
  so validate real PDF generation and UX before claiming native PDF support.
- Notifications: separate authenticated device token registration/rotation/
  revocation; APNs and FCM; no salary or sensitive details in lock-screen text;
  validate click route and authorization. No background location by default.
- Optional biometric app lock: OS biometrics only; no face template collection;
  preserve login and server authorization, fall back to existing re-auth flow.
- Thai UI, adaptive phone/tablet safe areas, 48px touch targets, accessible
  status and errors, light/dark readability; preserve TP design rules.

## Phase 4 — Release checklist

| Gate | Evidence required |
|---|---|
| Functional | Test matrix covers ESS, HR/admin, approvals, PDFs, login, logout, push, GPS/camera and failure handling |
| Data | No production impact from tests; approved company/role scopes, audit trail, no embedded credentials or PII caches |
| Devices | Physical iPhone, iPad and representative Android devices; simulator/emulator checks; denied permissions, offline and slow network |
| Integration | TP-CRM payroll parity, company isolation and attendance accuracy; rollback plan |
| Distribution | Organization-owned Apple Developer and Play Console; stable IDs, signing; privacy/data safety forms; support and review demo account |
| Beta | TestFlight and Google Play Internal Testing with approved test accounts; no production rollout until user approval |

Production publishing must be explicitly approved. Keep source code in version
control, signed keys in company-owned secure settings, and CI separate from
the existing deployment workflow.
