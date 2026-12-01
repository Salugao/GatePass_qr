# GatePassQR mobile client

This Flutter client connects to the existing Laravel API and its central GatePassQR database. It does not connect to a separate database or duplicate access rules in the phone app. Laravel verifies account roles and scanner workspaces.

## Architecture

- Flutter provides Android and iOS clients; Laravel remains the authentication, QR validation, authorization, transaction, notification, reporting, and database layer.
- Mobile sessions use hashed, revocable bearer tokens stored on-device with `flutter_secure_storage`.
- QR payloads are short-lived server tokens and contain no profile details.
- `mobile_scanner` reads camera QR codes; scanner screens also accept keyboard-wedge or pasted tokens.
- The app discovers active lab and office workspaces through `GET /api/mobile/workspaces`.

## Included workflows

- Student, faculty, staff, and visitor sign-in and rotating QR display.
- Public mobile visitor requests using the existing registration service, secure local tracking reference, live approval status, and an automatically refreshed pass QR after approval.
- Security sign-in, gate selection, QR preview, scan confirmation, visitor physical-ID confirmation, visitor request decisions, notifications, and scan history.
- Laboratory sign-in, assigned-lab scanning, required safety checklist, attendance, and scan history.
- Office sign-in with account and office passwords, office-scoped visitor arrival/completion, notifications, and scan history.
- Temporary and regular password changes, token revocation on sign-out, and a secure per-operator pending scan for network retry. Retries reuse their scan ID.
- Password recovery through Laravel's one-time reset email. Resetting a password revokes the account's mobile sessions.

Push notifications are not implemented. Security and office unread badge counts refresh every 30 seconds; open notification lists can be refreshed with pull-to-refresh.

## API endpoints used

| Area | Endpoints |
|---|---|
| Workspace discovery and login | `GET /api/mobile/workspaces`, `POST /api/mobile/login` |
| Visitor request and tracking | `GET /api/mobile/visitor/offices`, `POST /api/mobile/visitor-requests`, `GET /api/mobile/visitor-requests/{tracking_code}` |
| Session and password | `GET /api/mobile/user`, `POST /api/mobile/logout`, `PUT /api/mobile/password`, `POST /api/mobile/password/forgot` |
| Account QR | `GET /api/mobile/qr-code`, `POST /api/mobile/qr-code/refresh` |
| QR validation | `POST /api/mobile/qr/validate` |
| Security | `GET /api/mobile/security/gates`, `/notifications`, `/visitor-requests`, `/scan-history`; `POST /api/mobile/security/notifications/{id}/read`, `/visitor-requests/{id}/decision`, `/scan` |
| Laboratory | `GET /api/mobile/laboratory/workspace`, `/active-attendance`, `/scan-history`; `POST /api/mobile/laboratory/scan` |
| Office | `GET /api/mobile/office/workspace`, `/notifications`, `/incoming-visitors`, `/scan-history`; `POST /api/mobile/office/notifications/{id}/read`, `/scan`, `/visitors/{id}/complete` |
| Reports | `GET /api/mobile/reports` for role-authorized report previews from the same `ReportExportService` used by the web dashboards |

Scanner endpoints write the existing gate, access-event, lab attendance, office access, visitor, and alert records used by web dashboards. Requests include stable scan and device IDs for safe retries.

Mobile report previews use the same visitor, gate, office, and occupancy queries as the web reports. Administrators can view cross-campus reports; security, laboratory, and office accounts receive only report types allowed for their role. Office and laboratory reports are scoped to the workspace on the authenticated mobile token. Export formats remain available through the existing web report workflow.

Password recovery starts with `POST /api/mobile/password/forgot`. The email opens the Laravel web form at `GET /reset-password/{token}`, which submits to `POST /reset-password`. Reset links expire after the configured Laravel broker window (60 minutes by default), work once, and revoke all mobile bearer tokens for that account.

## Database and history

Two additive migrations support the integration:

- `2026_11_28_230419_create_mobile_access_tokens_table.php` stores hashed, expiring, revocable API sessions.
- `2026_11_28_231614_add_visitor_account_links_to_users_table.php` links visitor accounts to their existing visitor records.

Password recovery uses Laravel's existing `password_reset_tokens` table. No additional migration is required for reset links. Existing visitor, gate, office, laboratory, access-log, and historical Digital ID tables remain. The unused Digital ID controller and UI are removed, and legacy Digital ID scans are rejected. No historical rows are deleted.

## Run Laravel

From the repository root:

```powershell
C:\xampp\php\php.exe artisan migrate --force
C:\xampp\php\php.exe artisan db:seed --class=Database\Seeders\GateSeeder --no-interaction
C:\xampp\php\php.exe artisan serve --host=0.0.0.0
```

Use the current project `.env` database settings. The mobile API uses the same Laravel connection as the web app. `GateSeeder` adds the standard Main and East gates only when their codes are missing; it does not overwrite existing gate names, locations, or statuses. `DatabaseSeeder` also invokes it for fresh local and testing databases.

Password reset emails use Laravel's configured mailer. The example environment defaults to the `log` mailer, which writes a reset link to `storage/logs/laravel.log` for local development. Configure `MAIL_MAILER`, SMTP/provider credentials, and the sender address in `.env` for real delivery.

## Platform projects and requirements

Android and iOS runner projects are included. Android has camera and internet permissions; iOS has a camera-use description. Debug Android builds allow local HTTP for development. Production deployments must use HTTPS. `flutter_secure_storage` 10.x requires Android API 23 or newer.

This workspace was verified with Flutter 3.50.1 and Dart 3.14.0. Flutter tests pass using the project's already resolved packages. Analysis reports no errors or warnings; it reports four informational Flutter Material API deprecation notices across the app and tests.

An earlier Android debug APK was built with Android Platform 36, Build Tools 36.0.0, and Android Studio's bundled JDK. That APK was installed on an Android 16 emulator; sign-in and loading the lab/office workspace list were visually checked. Current password, notification, and visitor-status UI updates pass Flutter tests but have not been checked on the emulator. Rebuilding the current source was attempted; the sandbox denied launching the Android NDK compiler, including from a writable temporary SDK copy. The existing APK is therefore older than the current source. iOS builds require macOS and Xcode.

The `GatePassQR mobile integration CI` workflow runs the Laravel test suite, Flutter tests, Android debug build, and unsigned iOS build on pushes and pull requests. Successful Android runs upload the APK as a downloadable workflow artifact. Device runtime checks are still required for camera and full visitor workflows.

## Connect a device

1. Install Flutter, Android Studio with the Android SDK, and connect an Android device with USB debugging enabled (or create an Android emulator). Run `flutter doctor` and accept the Android SDK licenses if prompted.
2. In `GatePass_qr`, resolve packages with `flutter pub get`.
3. Start Laravel with `php artisan serve --host=0.0.0.0`; ensure the phone and computer can reach each other on the same network.
4. For an Android emulator, run in `GatePass_qr`:

   ```powershell
   flutter run --dart-define=GATEPASS_API_URL=http://10.0.2.2:8000/api
   ```

5. For a physical Android device, replace `10.0.2.2` with the computer's LAN address (for example `192.168.1.20`) and allow port 8000 through the firewall. Android cleartext HTTP is enabled only for debug builds.
6. For an iOS simulator, use `http://127.0.0.1:8000/api`. For a physical iPhone on the same Wi-Fi network, use the computer's LAN address and allow GatePassQR local-network access when prompted. The iOS ATS exception applies only to local network addresses; use HTTPS for non-local servers.
7. Sign in with an existing account. Lab logins use the selected lab and its password; office logins require the account and office passwords. Security and member accounts use their existing credentials.

## Verification status

The complete Laravel suite passed **171 tests and 1,218 assertions**, including an end-to-end mobile visitor request, security approval, campus entry, office arrival and completion, campus exit, visitor QR issue, and role-scoped reports. All eleven Flutter API client and widget tests passed, including multiple saved visitor references, visitor request and QR display, administrator report-filter submission, password changes, invalid-session cleanup, and pending-scan isolation. Dart analysis reports no errors or warnings; it reports four informational Flutter Material import deprecations. Live checks against the configured `gatepass` database confirmed all migrations are applied, 14 laboratory and 6 office scanner workspaces are returned by the mobile API, and the security API login/gate-list/logout flow works after adding the missing standard gates. Six historical Digital ID rows remain present. An earlier APK compiled successfully; the current-source rebuild and camera device workflow are not verified because the Android NDK/device tools are unavailable in this environment. Mobile-created gate, laboratory, and office activity is checked in the corresponding web dashboards.

The emulator check covered sign-in and workspace discovery. Camera scanning, full gate-to-office-to-exit flows, and iOS builds have not been verified end to end. After connecting a device or starting the configured emulator, verify these flows:

1. Sign in as a member or visitor, display the QR, and scan it with a security account.
2. Confirm physical visitor ID at the gate, then scan again for exit with a fresh QR.
3. Sign in to a lab, complete its safety checklist, test an authorized member entry/exit, and verify lab history.
4. Sign in to an office, scan a visitor after gate entry, complete the visit, and verify office alerts/history.
5. Refresh the matching Laravel web dashboards and confirm the transactions appear there.

The backend enforces QR expiration and records accepted transactions. If connectivity drops, the app retains one pending scanner request per authenticated operator and offers a retry using the same scan ID. An expired QR must be scanned again.
