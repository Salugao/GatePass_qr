# Security Review

Reviewed the authenticated routes, visitor pass flow, Digital ID QR verification, member/photo access, access-log search, uploads, and browser output on 20 Nov 2026.

## Findings and fixes

| Check | Result | Control / evidence |
|---|---|---|
| QR forgery | Fixed / tested | HMAC-SHA-256 is checked with `hash_equals`; altered HMAC and malformed payloads are denied in [DigitalIdVerificationTest.php](../tests/Feature/DigitalIdVerificationTest.php). Encrypted legacy credentials use Laravel `Crypt`. |
| QR/pass replay | Fixed / tested | Online HMAC IDs reserve `(digital_id, time_step)` once in the database. Encrypted scanner tokens use a shared cache nonce reservation. Visitor pass QR tokens expire after 30 seconds and refresh with a new nonce. Replay attempts are tested in [DigitalIdVerificationTest.php](../tests/Feature/DigitalIdVerificationTest.php), [GatePassWorkflowTest.php](../tests/Feature/GatePassWorkflowTest.php), and [VisitorPipelineTest.php](../tests/Feature/VisitorPipelineTest.php). Offline HMAC scans reserve the same time step when synced; offline operation still cannot detect a replay across disconnected scanners until sync. |
| Role escalation | Fixed / tested | Account mutation endpoints are administrator-only, role values are allow-listed server-side, and self-service routes do not accept role updates. Student role escalation is attempted in [SecurityReviewTest.php](../tests/Feature/SecurityReviewTest.php). |
| SQL injection | Fixed / tested | Search terms are passed as query-builder bindings. Injection-shaped log filters are exercised in [SecurityReviewTest.php](../tests/Feature/SecurityReviewTest.php). |
| XSS | Fixed / tested | Blade output is escaped; dynamic scanner messages are assigned through `textContent`. Inline event handlers were removed to support a restrictive script policy. Stored markup rendering is tested in [SecurityReviewTest.php](../tests/Feature/SecurityReviewTest.php). |
| CSRF | Fixed / tested | State-changing browser routes use Laravel request-forgery protection and forms include tokens. The missing-token rejection is tested directly in [SecurityReviewTest.php](../tests/Feature/SecurityReviewTest.php); Laravel intentionally skips this check during ordinary feature requests. |
| Member/log IDOR | Fixed / tested | Account and institutional-member management are administrator-only. Member photos are limited to operators and the matching holder. Log queries derive zone access from the authenticated role on the server; there is no arbitrary log-record detail route. Denials are tested in [SecurityReviewTest.php](../tests/Feature/SecurityReviewTest.php) and [AccessLogReportDashboardTest.php](../tests/Feature/AccessLogReportDashboardTest.php). |
| File upload abuse | Fixed / tested | Institutional photos require image content, JPEG/PNG/WebP extensions and MIME types, and a 2 MB maximum; stored names are generated and files are private. Executable upload rejection is tested in [SecurityReviewTest.php](../tests/Feature/SecurityReviewTest.php). |
| Audit mutation | Fixed / tested | Eloquent rejects changes and records a blocked attempt; SQLite/MySQL/MariaDB/PostgreSQL migrations install database triggers to reject direct UPDATE/DELETE. Covered in [PhaseZeroFoundationTest.php](../tests/Feature/PhaseZeroFoundationTest.php). |
| Restore tampering | Fixed / tested | Restore checks both the envelope hash and the database-record hash before changing tables; checksum mismatch halts. Covered in [BackupRecoveryTest.php](../tests/Feature/BackupRecoveryTest.php). |

## Request hardening

- Login: 10 attempts/minute per source IP, plus the existing per-account lockout.
- Digital ID verification and scanner operations: 660/minute per authenticated operator/device and 1,800/minute per operator/source IP. This permits 10 scans/sec at each of three gates with a small per-device margin.
- Visitor pass token issuance: 60/minute per source IP. Keep the application cache shared across web nodes so nonce and rate-limit state is consistent.
- Production always redirects HTTP to HTTPS. `APP_FORCE_HTTPS=true` enables the same behavior in a non-production deployment. Configure trusted proxies correctly so Laravel reads forwarded HTTPS safely.
- Browser responses include CSP, `X-Content-Type-Options`, `X-Frame-Options`, `Permissions-Policy`, `Referrer-Policy`, and HSTS on secure requests. CSP allows the current QR/camera libraries from unpkg and cdnjs and inline styles; pin or self-host these scripts before tightening the policy further.

## Residual risks

- Offline scanners trust a five-minute local snapshot. A disconnected device cannot learn about a new revocation or another scanner's consumed token until it reconnects. Treat scanner devices and authenticated browser storage as sensitive; revoke sessions and clear device storage when a device is lost.
- A successful restore replaces application table data with the selected snapshot. Keep restore permission administrator-only, retain an independent copy of the pre-restore database, and rehearse recovery first.
- Backups are JSON data snapshots on the local Laravel disk. The payload includes personal information and is not encrypted by this feature. Production must use encrypted volume/object storage and restricted read access. Store an off-site copy separately.
- The photo content rule depends on PHP's fileinfo/image validation support. Production should retain those extensions and scan uploads at the edge if the deployment threat model requires it.
- Browser checks are not a substitute for an external penetration test, proxy/TLS configuration review, or a real mobile accessibility audit.
