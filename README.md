<<<<<<< HEAD
# GatePassQR Technical Handover

GatePassQR is a Laravel 13 application for campus identity, gate transactions, visitor passes, laboratory/office access, occupancy, reporting, audit, and backup recovery. It requires PHP 8.5 and the PHP extensions in `composer.json`; browser assets are in `resources/`.

## Local setup

1. Copy `.env.example` to `.env`; generate `APP_KEY` with `php artisan key:generate`.
2. Set a separate 32-byte base64 `DIGITAL_ID_ENCRYPTION_KEY` before issuing Digital IDs. Do not reuse `APP_KEY` for this key.
3. Configure the database, session, cache, queue, and mail drivers.
4. Run `php artisan migrate --seed` in a local environment. The seed users use a temporary development password and must change it at first sign-in.
5. Run `composer install`, `npm install`, `npm run build`, then serve `public/` through Apache/Nginx or `php artisan serve` for local use.

## Runtime operations

- Run the scheduler continuously with `php artisan schedule:work`, or configure the host scheduler to invoke `php artisan schedule:run` every minute. Database backup is scheduled daily at midnight application time; confirm that this is an off-peak time for the deployment.
- Run a queue worker for multi-month report exports: `php artisan queue:work --tries=3`.
- Set `APP_ENV=production`, `APP_DEBUG=false`, `APP_FORCE_HTTPS=true`, a public `APP_URL=https://…`, `SESSION_SECURE_COOKIE=true`, and `LOG_CHANNEL=daily`. Current default log retention is 14 days (`LOG_DAILY_DAYS`).
- Keep secrets in the host secret manager, not source control: `APP_KEY`, `DIGITAL_ID_ENCRYPTION_KEY`, database credentials, mail credentials, and cloud-storage credentials. Restrict backup and private-photo storage to the application account.
- Use a shared Redis/database cache across web nodes for rate limits, sessions as configured, and replay nonces. Use a shared queue backend for background exports.
- Current backups are checksummed JSON table snapshots on the Laravel `local` disk. Protect that disk with encrypted storage and access controls, and copy completed backups off-host. Check the audit trail for `backup.failed` and `backup.scheduled_created` events.

## Release and rollback

1. Deploy an immutable release directory and take an off-host database backup.
2. Run `php artisan down`, apply migrations with `php artisan migrate --force`, build assets, then switch the web-server release symlink and restart queue workers.
3. Run health checks, sign-in, QR verification, visitor-pass, report, and backup smoke checks; then run `php artisan up`.
4. For application rollback, switch the symlink to the previous release, restore its compatible environment/configuration, and restart workers. Do not automatically roll back destructive database migrations. If data/schema rollback is required, keep the application in maintenance mode, take a copy of the current database, then use the administrator restore flow with a verified matching-schema backup.
5. Rehearse restore against a disposable database before production release. A schema mismatch is rejected; never edit the backup checksum to bypass it.

## Verification

Run the focused suites with `php artisan test --compact tests/Feature/SecurityReviewTest.php tests/Feature/DigitalIdVerificationTest.php tests/Feature/BackupRecoveryTest.php`. See [the test matrix](docs/TEST-MATRIX.md), [security review](docs/SECURITY.md), and [role guides](docs/USER-GUIDES.md).
=======
hiii
hello
>>>>>>> 808e3b1874f413b97a0eec13b974d6df2ecb91f3
