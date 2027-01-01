# TP-HR Mobile — Pilot 0.1.0 (iOS + Android)

โครงการต่อยอดจาก iOS Capacitor 8.5.0 เดิมของ TP-HR โดยคงโฟลเดอร์ `ios-app/`
เพื่อไม่เปลี่ยน path ที่ production web server ป้องกันไว้แล้ว ทั้ง iOS และ Android
รุ่นนี้เป็น **Pilot เท่านั้น** ไม่ใช่ release สำหรับพนักงานจริง

- ชื่อบนเครื่อง: **TP-HR Pilot**
- แยก Bundle ID/Application ID: `com.tpasset.tphr.pilot`
- สงวน ID เดิม `com.tpasset.tphr` สำหรับ release ที่ผ่านการทดสอบและ review ในอนาคต
- ค่าเริ่มต้น **local** ใช้หน้า bundled status เท่านั้น ไม่มีฐานข้อมูลหรือการล็อกอิน
- **staging** ต้องกำหนด URL และ profile อย่างชัดเจน (ดูด้านล่าง)
- ไม่ใช้ API key ของ `api/v1` ใน client; ไม่แตะ database, attendance, payroll หรือ SSO ของ production
- ใช้ไอคอนเดิมของ TP-HR; กำหนด camera/location permission เฉพาะขณะใช้แอป
- Android ปิด backup, cleartext traffic และ mixed content

## Prerequisites

- Node.js 22+ (CI uses 24), npm; Capacitor packages pinned at 8.5.0
- Android Studio + Android SDK platform 36 / build-tools 36.0.0 + JDK 21
- macOS + Xcode with iOS simulator runtime; iOS project already uses Swift Package Manager
- No signing account needed for Android debug APK or iOS simulator.

## Build / test (local profile)

Run the following inside `ios-app/`:

```bash
npm ci
npm test
npm run build:android:debug  # android/app/build/outputs/apk/debug/app-debug.apk
npm run build:sim            # macOS only, unsigned iOS simulator
```

Use `npm run open:android` / `npm run open:ios` to open native IDEs after
`npm run sync:android` / `npm run sync:ios`. The local screen verifies that the
app package and shell start; it does not run HR transactions.
A debug APK can be installed by a developer on an Android test device;
an unsigned iOS simulator build cannot be installed on a real iPhone.
The GitHub Mobile Pilot workflow builds both using the local profile without any deployment or secrets.

## Staging integration (must be provisioned first)

The following hosts are **proposed and not yet confirmed/deployed**:
`hr-staging.tp-asset.com`, `crm-staging.tp-asset.com`.

Only after the staging web applications, isolated/sanitized database, credentials, TLS,
cookie/session scope, and redirect targets are verified by the administrator:

```bash
export TPHR_MOBILE_PROFILE=staging
export TPHR_MOBILE_STAGING_URL=https://hr-staging.tp-asset.com/login.php
npm run sync:android
npm run sync:ios     # on macOS
```

This configuration loads existing HR web screens into the pilot only. It has
a strict allowlist; no production domains, wildcard navigation, arbitrary URL,
HTTP, or production profile may be used. Do **not** enable LINE login, shared
CRM redirects, real notification providers, or automatic attendance in staging
until they are isolated and confirmed. Use synthetic employee accounts.
The local profile is restored by clearing both environment variables and syncing.

Capacitor's `server.url` option is intended for development/live reload, **not
production**. The staging wrapper is solely for proving compatibility with the
existing application. It is not the production design. Native bridges and
privileged plugins must not be exposed to remote pages.

## Release boundary

`npm run archive` and `npm run export:adhoc` explicitly block signed builds in
this pilot. The old Ad Hoc build recipe and `ExportOptions.plist.example` are
retained as historical references only; do not upload or distribute the pilot as
production. The next phase creates a bundled mobile UI and user-scoped
authenticated API, then implements safe native integrations and signed builds.

See [MOBILE_ROADMAP.md](MOBILE_ROADMAP.md) for the technical and acceptance plan.
