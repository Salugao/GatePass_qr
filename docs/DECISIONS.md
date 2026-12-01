# GatePassQR Decisions

## UC-01 Authentication

- Account lockout is enforced by a per-user rate-limit key with a 15-minute decay window. The lock applies after five consecutive failed passwords and is cleared after a successful login.
- The login identifier is normalized for email lookup and also accepts a member ID number. Passwords and identifier values are never written to audit details.
- Sessions use an explicit `auth.last_activity_at` timestamp and expire after 30 minutes of inactivity. Persistent login is intentionally not offered because it would bypass the inactivity requirement.

## PH-00 Foundation

- The existing application is Laravel, so this phase uses Laravel migrations, Eloquent models, backed PHP enums, factories, seeders, Pint, and Pest rather than adding a second Node/Prisma application. Existing role values (`administrator`, `security`, `laboratory`, and `office`) are retained for compatibility; the `UserRole` enum names their corresponding domain roles.
- `audit_logs` remains append-only at the application layer: audit entries can be created and read, while model update and delete operations are rejected. The existing column names (`subject_type`, `subject_id`, `details`, `ip_address`, and `created_at`) carry the equivalent entity, metadata, IP, and timestamp data.
- The authentication API is cookie-session based. Session cookies are always `HttpOnly`, use `SameSite=Lax`, and are `Secure` in production. Role changes are blocked while a database-backed authenticated session has activity within the configured 30-minute lifetime; deactivation invalidates the account's stored sessions.

## Digital ID QR design

- Each `DigitalId` receives a distinct random secret. Store it encrypted at rest; `key_version` identifies the encryption/key generation needed for future rotation.
- The QR payload is `{ "idRef": "...", "timeStep": 12345678, "HMAC": "..." }`. `timeStep` is the Unix timestamp divided by 30, rounded down. Compute the full HMAC-SHA-256 over the canonical UTF-8 string `idRef.timeStep` using that DigitalId's secret, then encode the resulting bytes as base64url.
- A scanner verifies the payload by resolving `idRef`, checking status and validity, and comparing the supplied HMAC against a constant-time comparison. A QR image captured in a screenshot stops validating after its 30-second step, except for the one-step clock-skew window accepted by this implementation.
- An offline scanner receives precomputed HMAC values for the previous step and the next ten 30-second steps, plus per-ID status, validity, member details, access level, and revoked-ID references. The browser stores this verification snapshot and revocation list in IndexedDB; it never receives the raw per-ID secret. The snapshot expires five minutes after synchronization, is refreshed every minute while online, and offline scan results queue locally for authenticated upload.
- The scanner service worker caches the authenticated scanner shell, required local assets, the camera library, and photos loaded during the session. A successful logout clears the private shell, photo cache, and verification snapshot while retaining queued scan records for later authenticated upload. The scanner UI attempts to sync records before logout and prevents logout from the scanner screen if they cannot be uploaded.
- Offline operation cannot learn about a new revocation until synchronization, and local clocks can be wrong. A wider time-step tolerance improves usability but lengthens the replay window. A plain time-step HMAC also does not prevent repeated scans within a valid step; scanners need a local replay cache, which is not globally consistent while disconnected.
- A scanner cache does not reveal the reusable HMAC secrets, but its precomputed values can be inspected and used to reproduce a QR during the short cached time window. Offline verification cannot learn about a new revocation until synchronization, and local clocks can be wrong. The five-minute snapshot lifetime bounds this exposure and requires recent network contact; a public-key signature design would avoid distributing reusable HMAC material entirely, but is a separate design choice.

## UC-03 Digital IDs

- The Laravel implementation uses `App\Services\QrTokenService` for the `{idRef, timeStep, HMAC}` payload. Verification accepts the current step plus one adjacent step in either direction. A token can be replayed within that acceptance window; replay prevention belongs to the scanner and is intentionally not changed in this phase.
- Generate a key with `php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"` and set it as `DIGITAL_ID_ENCRYPTION_KEY` before issuing credentials. Per-ID secrets use AES-256-GCM at rest. `key_version` increments whenever the per-ID secret rotates. Rotating the application encryption key requires a planned re-encryption of existing secrets; do not replace it without that migration.
- Institutional photos are validated as JPEG, PNG, or WebP (maximum 2 MB), assigned generated filenames, stored on Laravel's private local disk, and served only to administrators or the matching member account. The separate account-management photo remains a legacy field.
- Member records match holder accounts by institutional ID. The portal is view-only; issuance, status changes, and key rotation are administrator-only. Suspension and revocation rotate the per-ID secret and are surfaced as a status notice in the holder portal.
- UC-04 verifies Digital ID HMAC payloads through `/api/verify`, records each scan with its operator, device, outcome, reason, and timestamp, and rate-limits requests per operator/device. The offline snapshot contains only precomputed HMAC values, not the underlying secrets. An offline scanner may not know about a revocation made after its last sync; it rejects snapshots older than five minutes and rejects tokens outside the one-step drift window.
