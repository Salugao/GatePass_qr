# Phase 9 Load Test

## Result

The five-minute run using normal cookie updates sent 9,000 requests across three authenticated gate streams in 300 seconds (30.0 requests/second). The p95 response latency was 104.63 ms. It returned 8,981 expected HTTP 422 invalid-credential denials and 19 HTTP 401 unauthenticated responses. The unexpected error count was 19, so the load run **failed acceptance** despite meeting the request-rate target. It used a disposable MariaDB database seeded from the project migrations and only invalid-format QR payloads; it did not include valid credential scans.

A 30-second corrected-session smoke run completed 902 requests at 29.96 requests/second with p95 latency of 105.14 ms and zero unexpected responses. A later experiment that pinned cookies rather than allowing normal browser cookie updates produced many more authentication errors and is excluded. Earlier harness runs also had CSRF/session setup errors and are excluded from the five-minute result above.

## Required rerun

Resolve and capture the intermittent authentication failures, then repeat with a valid/denied scan mix. Record request count, p50/p95/p99 latency, HTTP status/error counts, and server resource usage. Do not run against production or a database containing live personal data.

The configured rate limits permit 660 verification requests/minute per device (11/second) and 1,800/minute per operator/source IP (30/second), so the intended 10/second per gate is within the configured limits.
