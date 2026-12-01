# Phase 9 Alternative Flow Test Matrix

This matrix contains 65 alternative-flow scenarios across the use cases implemented in GatePassQR. The repository does not contain the canonical UC-01 through UC-12 requirement sheets; those rows are reconstructed from the application behavior and existing test names. Confirm them against the signed-off requirements before treating the matrix as a contractual traceability baseline.

`Automated` links identify the current Pest file. `Manual` means no reliable automated browser/device test exists yet.

| # | Use case / alternative flow | Coverage |
|---:|---|---|
| 1 | UC-01: unknown login identifier or incorrect password | [AuthenticationFeatureTest.php](../tests/Feature/AuthenticationFeatureTest.php) |
| 2 | UC-01: repeated failures lock the account and slow further attempts | [AuthenticationFeatureTest.php](../tests/Feature/AuthenticationFeatureTest.php), [LoginAttemptServiceTest.php](../tests/Unit/LoginAttemptServiceTest.php) |
| 3 | UC-01: disabled account cannot create a session | [AuthenticationFeatureTest.php](../tests/Feature/AuthenticationFeatureTest.php) |
| 4 | UC-01: idle session expires | [SessionTimeoutTest.php](../tests/Unit/SessionTimeoutTest.php) |
| 5 | UC-01: forced password change blocks protected pages | [AuthenticationFeatureTest.php](../tests/Feature/AuthenticationFeatureTest.php) |
| 6 | UC-01: login rate limit returns 429 | [AuthenticationFeatureTest.php](../tests/Feature/AuthenticationFeatureTest.php) |
| 7 | UC-02: duplicate email or institutional number is rejected | [UserAccountManagementTest.php](../tests/Feature/UserAccountManagementTest.php) |
| 8 | UC-02: invalid account role or status is rejected | [UserAccountManagementTest.php](../tests/Feature/UserAccountManagementTest.php) |
| 9 | UC-02: unauthorized role cannot create, view, or edit accounts | [UserAccountManagementTest.php](../tests/Feature/UserAccountManagementTest.php), [SecurityReviewTest.php](../tests/Feature/SecurityReviewTest.php) |
| 10 | UC-02: role change is blocked while the account has an active session | [UserAccountManagementTest.php](../tests/Feature/UserAccountManagementTest.php) |
| 11 | UC-02: last admin cannot deactivate self; deactivation revokes sessions and credentials | [UserAccountManagementTest.php](../tests/Feature/UserAccountManagementTest.php) |
| 12 | UC-03: holder has no linked member record or digital ID | [DigitalIdManagementTest.php](../tests/Feature/DigitalIdManagementTest.php) |
| 13 | UC-03: inactive, suspended, or expired credential is unavailable | [DigitalIdManagementTest.php](../tests/Feature/DigitalIdManagementTest.php), [DigitalIdVerificationTest.php](../tests/Feature/DigitalIdVerificationTest.php) |
| 14 | UC-03: photo missing or invalid prevents live QR use | [DigitalIdManagementTest.php](../tests/Feature/DigitalIdManagementTest.php) |
| 15 | UC-03: secret is encrypted at rest and excluded from serialized output | [PhaseZeroFoundationTest.php](../tests/Feature/PhaseZeroFoundationTest.php) |
| 16 | UC-03: key rotation invalidates previously issued credentials | [DigitalIdManagementTest.php](../tests/Feature/DigitalIdManagementTest.php) |
| 17 | UC-03: unknown member/photo ID cannot be read by another holder | [SecurityReviewTest.php](../tests/Feature/SecurityReviewTest.php) |
| 18 | UC-04: malformed QR payload is denied and recorded | [DigitalIdVerificationTest.php](../tests/Feature/DigitalIdVerificationTest.php) |
| 19 | UC-04: modified HMAC forgery is denied | [DigitalIdVerificationTest.php](../tests/Feature/DigitalIdVerificationTest.php) |
| 20 | UC-04: expired time step is denied | [DigitalIdVerificationTest.php](../tests/Feature/DigitalIdVerificationTest.php) |
| 21 | UC-04: valid QR replay is denied online | [DigitalIdVerificationTest.php](../tests/Feature/DigitalIdVerificationTest.php), [GatePassWorkflowTest.php](../tests/Feature/GatePassWorkflowTest.php) |
| 22 | UC-04: offline snapshot expiry fails closed | [DigitalIdVerificationTest.php](../tests/Feature/DigitalIdVerificationTest.php) |
| 23 | UC-04: fabricated offline success is downgraded to denial | [DigitalIdVerificationTest.php](../tests/Feature/DigitalIdVerificationTest.php) |
| 24 | UC-04: scan from unauthorized operator or zone is denied | [DigitalIdVerificationTest.php](../tests/Feature/DigitalIdVerificationTest.php), [GatePassWorkflowTest.php](../tests/Feature/GatePassWorkflowTest.php) |
| 25 | UC-05: gate missing, inactive, or unselected | [DigitalIdVerificationTest.php](../tests/Feature/DigitalIdVerificationTest.php), [GateTransactionTest.php](../tests/Feature/GateTransactionTest.php) |
| 26 | UC-05: duplicate entry/missing exit is detected and repaired | [GateTransactionTest.php](../tests/Feature/GateTransactionTest.php) |
| 27 | UC-05: after-hours entry without a different active supervisor is denied | [GateTransactionTest.php](../tests/Feature/GateTransactionTest.php) |
| 28 | UC-05: invalid manual override/reason is denied and valid override is audited | [GateTransactionTest.php](../tests/Feature/GateTransactionTest.php) |
| 29 | UC-05: blacklist match raises a high-priority alert and denies access | [GateTransactionTest.php](../tests/Feature/GateTransactionTest.php) |
| 30 | UC-05: duplicate scan UUID is idempotent | [DigitalIdVerificationTest.php](../tests/Feature/DigitalIdVerificationTest.php) |
| 31 | UC-05: cached offline scans from another operator are rejected | [DigitalIdVerificationTest.php](../tests/Feature/DigitalIdVerificationTest.php) |
| 32 | UC-06: incomplete visitor registration is rejected | [VisitorPipelineTest.php](../tests/Feature/VisitorPipelineTest.php) |
| 33 | UC-06: closed destination office warns but permits request submission | [VisitorPipelineTest.php](../tests/Feature/VisitorPipelineTest.php) |
| 34 | UC-06: duplicate visitor details are linked rather than duplicated | [VisitorPipelineTest.php](../tests/Feature/VisitorPipelineTest.php) |
| 35 | UC-06: blacklist match flags the request for security review | [VisitorPipelineTest.php](../tests/Feature/VisitorPipelineTest.php) |
| 36 | UC-06: stale pending request cannot be approved | [GatePassWorkflowTest.php](../tests/Feature/GatePassWorkflowTest.php) |
| 37 | UC-06: expired, wrong-gate, or consumed pass is denied; override is audited | [GatePassWorkflowTest.php](../tests/Feature/GatePassWorkflowTest.php), [VisitorPipelineTest.php](../tests/Feature/VisitorPipelineTest.php) |
| 38 | UC-07: lab permit, schedule, or checklist failure denies access | [LabOfficeAccessTest.php](../tests/Feature/LabOfficeAccessTest.php) |
| 39 | UC-07: lab operator cannot access office/gate log endpoints | [LabOfficeAccessTest.php](../tests/Feature/LabOfficeAccessTest.php) |
| 40 | UC-07: office visitor must match approved destination and checked-in state | [LabOfficeAccessTest.php](../tests/Feature/LabOfficeAccessTest.php), [GatePassWorkflowTest.php](../tests/Feature/GatePassWorkflowTest.php) |
| 41 | UC-07: after-hours office entry requires a reason | [LabOfficeAccessTest.php](../tests/Feature/LabOfficeAccessTest.php) |
| 42 | UC-07: confidential access restrictions and walk-in fields are enforced | [LabOfficeAccessTest.php](../tests/Feature/LabOfficeAccessTest.php) |
| 43 | UC-08: occupancy count updates on entry and exit | [OccupancyTest.php](../tests/Feature/OccupancyTest.php), [GateTransactionTest.php](../tests/Feature/GateTransactionTest.php) |
| 44 | UC-08: manual reset requires reason and records an audit event | [OccupancyTest.php](../tests/Feature/OccupancyTest.php) |
| 45 | UC-08: closure audit warns about people still present | [OccupancyTest.php](../tests/Feature/OccupancyTest.php) |
| 46 | UC-08: capacity and emergency alerts are returned | [OccupancyTest.php](../tests/Feature/OccupancyTest.php) |
| 47 | UC-08: occupancy filters cannot reveal records outside role scope | [OccupancyTest.php](../tests/Feature/OccupancyTest.php) |
| 48 | UC-13: reversed date range is rejected | [AccessLogReportDashboardTest.php](../tests/Feature/AccessLogReportDashboardTest.php) |
| 49 | UC-13: name, ID, location, and date filters return matching records | [AccessLogReportDashboardTest.php](../tests/Feature/AccessLogReportDashboardTest.php) |
| 50 | UC-13: result set is capped at 1,000 with narrower-filter advice | [AccessLogReportDashboardTest.php](../tests/Feature/AccessLogReportDashboardTest.php) |
| 51 | UC-13: role-scoped logs hide outside-zone events | [AccessLogReportDashboardTest.php](../tests/Feature/AccessLogReportDashboardTest.php), [GatePassWorkflowTest.php](../tests/Feature/GatePassWorkflowTest.php) |
| 52 | UC-13: SQL injection text stays a parameterized search value | [SecurityReviewTest.php](../tests/Feature/SecurityReviewTest.php) |
| 53 | UC-14: empty report does not create an export | [AccessLogReportDashboardTest.php](../tests/Feature/AccessLogReportDashboardTest.php) |
| 54 | UC-14: date range validation and CSV/PDF output | [AccessLogReportDashboardTest.php](../tests/Feature/AccessLogReportDashboardTest.php) |
| 55 | UC-14: multi-month export is queued, completed, and emailed | [AccessLogReportDashboardTest.php](../tests/Feature/AccessLogReportDashboardTest.php) |
| 56 | UC-14: incident report is hidden from non-admin roles | [AccessLogReportDashboardTest.php](../tests/Feature/AccessLogReportDashboardTest.php) |
| 57 | UC-14: failed export can retry cached query and logs retry | [AccessLogReportDashboardTest.php](../tests/Feature/AccessLogReportDashboardTest.php) |
| 58 | UC-15: dashboard feed is scoped to security zone | [AccessLogReportDashboardTest.php](../tests/Feature/AccessLogReportDashboardTest.php) |
| 59 | UC-15: emergency alert is included and overrides activity feed | [AccessLogReportDashboardTest.php](../tests/Feature/AccessLogReportDashboardTest.php) |
| 60 | UC-15: custom widget order persists for authorized roles | [AccessLogReportDashboardTest.php](../tests/Feature/AccessLogReportDashboardTest.php) |
| 61 | UC-15: offline banner freeze/manual refresh behavior | Manual browser test; JavaScript state is not browser-automated |
| 62 | UC-16: filter audit trail by actor/date/action/record and view IP metadata | [AuditSecurityTest.php](../tests/Feature/AuditSecurityTest.php) |
| 63 | UC-16: repeated suspicious events and out-of-role zone grants are flagged; audit mutations blocked | [AuditSecurityTest.php](../tests/Feature/AuditSecurityTest.php), [PhaseZeroFoundationTest.php](../tests/Feature/PhaseZeroFoundationTest.php) |
| 64 | UC-17: full table snapshot restores a changed test database and verifies checksum | [BackupRecoveryTest.php](../tests/Feature/BackupRecoveryTest.php) |
| 65 | UC-17: tampered file aborts restore; explicit confirmation required | [BackupRecoveryTest.php](../tests/Feature/BackupRecoveryTest.php) |

## Known automation gaps

- UC-01 through UC-12 mappings need comparison against their canonical requirements, which are not checked into this repository.
- UC-15 offline/freeze, emergency flash rendering, reduced-motion behavior, tap-target sizing, and responsive holder/scanner layouts need a real browser/device accessibility pass.
- The Phase 9 load run is recorded separately in [LOAD-TEST.md](LOAD-TEST.md); it exercises the authenticated denial path, not a distribution of successful live credentials.
