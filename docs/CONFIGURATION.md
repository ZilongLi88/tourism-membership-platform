# Configuration and local setup

This document describes the snapshot as it exists. It is not a verified quickstart. No dependency installation, Docker startup, database connection, migration, or application boot has been performed for this review.

## Requirements

- PHP 8.4 with PDO and `pdo_pgsql` extensions. Composer 2 is needed to install the PHP lockfile.
- Node.js 22.12 or later (the project target is Node 24) and npm, to install `package-lock.json` and build the Vite frontend.
- PostgreSQL 18 for application and test databases. Docker Compose is an optional way to provision the isolated PostgreSQL service, but its startup has not been verified.
- A process runner for Laravel HTTP requests; a queue worker and scheduler are needed to exercise asynchronous notifications.

The source includes Laravel 13, Inertia, React 19, TypeScript, Tailwind CSS 4 and Vite. The tests include Pest/PHPUnit, Playwright and Node-based checks. `vendor/` and `node_modules/` are not present, so none of these tools are currently runnable from this directory.

## Environment variables

Start from `.env.example`; it contains placeholders, not usable credentials. Generate a fresh `APP_KEY` and independent `AUTH_PROOF_KEY`, and set a new `AUTH_PROOF_KEY_ID`. Never reuse commercial credentials or secrets.

Important groups are:

- **Application:** `APP_NAME`, `APP_ENV`, `APP_KEY`, `APP_URL`, locale and logging settings.
- **Database:** `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `DB_SSLMODE`; role names are `SCHEMA_OWNER_ROLE` and `SCHEMA_RUNTIME_ROLE`. Runtime credentials are also exposed as `DB_RUNTIME_USERNAME` and `DB_RUNTIME_PASSWORD` for the provisioning/configuration paths.
- **Bootstrap:** `POSTGRES_ADMIN_ENV_FILE` points at a private, ignored host-side credentials file. `SCHEMA_OWNER_ENV_FILE` selects the separate owner credentials. Neither should be committed or passed to the web/worker containers.
- **Sessions, queue and cache:** `SESSION_*`, `QUEUE_CONNECTION`, `DB_QUEUE_*`, `QUEUE_FAILED_DRIVER`, `CACHE_STORE`, `DB_CACHE_*`, and `CACHE_PREFIX`. The defaults use PostgreSQL tables and require the matching migrations.
- **Mail and storage:** `MAIL_MAILER`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`, `FILESYSTEM_DISK`, and optional `AWS_*` settings. The default sender is `hello@example.test`; no mail provider is enabled by default. Production cloud settings are blank placeholders and are not needed for local use.
- **Authentication and feature gates:** `AUTH_PROOF_KEY`, `AUTH_PROOF_KEY_ID`, `REGISTRATION_*`, `RECOVERY_*`, `ADMIN_REVIEW_ENABLED`, and `LOCAL_REGISTRATION_OTP_*`. Registration/recovery and OTP capture default off.
- **Referral activation:** `REFERRAL_REWARDS_ENABLED`, `REFERRAL_REWARDS_ACTIVATION_DATE`, and `REFERRAL_REWARDS_APPROVAL_REFERENCE` remain unset until an explicit fictional demo setup is designed.
- **Compose/frontend:** `FORWARD_DB_PORT` and `VITE_APP_NAME`. Cloud deployment placeholders in `.env.example` are not configured or required for local development.

Check `.env.example`, `compose.yaml`, and the corresponding `config/*.php` files for current defaults. Do not paste credentials into documentation, shell history, screenshots, or issue reports.

## Database isolation

The intended local names are `tourism_platform_dev` and `tourism_platform_test`, with separate `tourism_schema_owner` and `tourism_runtime` roles. The example Compose service publishes PostgreSQL only on loopback (default host port 55438) and uses a project-specific Compose volume. Confirm the actual resolved Compose project, volume and host port before starting it. Never reuse the commercial database, its credentials, volume, or a shared development database.

Migrations must be applied using the schema-owner role; the application should use the restricted runtime role. The test configuration targets the dedicated test database, but several schema and integration tests call `migrate:fresh`, reset tables, or otherwise mutate the configured database. Treat the test database as disposable and verify its identity and isolation before any test run. Never point tests at production or personal data.

No application data seeder or reviewed fictional demonstration dataset is currently supplied. Database setup also requires initial settings and valid audit provenance, so an empty database is not yet a supported end-to-end demo.

## Setup limitations

- The Compose bootstrap expects a private admin env file under ignored `.local/credentials/`; it is absent. The owner credential flow is separate.
- The role-provisioning helper currently accepts localhost connections; the Compose hostname path has not been made into a verified container bootstrap flow.
- This snapshot has no installed PHP or JavaScript dependencies. No package install, frontend build, Laravel boot, Docker start, database connection, migration, test or CI run has been verified.
- The default mail driver is `log`; there is no live SMS adapter. Local OTP capture is an explicitly gated testing aid and must not be exposed as a public service.
- A queue worker and scheduler must be run separately to observe queued delivery behavior. Customer email remains denied by application authority.
- No production cloud, payment, SMS or customer-email credentials are supplied or required for the source review.

## Current verification status

Static source/configuration inspection only. The configured sender is `hello@example.test`. Dependency installation, runtime, migrations, PostgreSQL behavior, Docker, frontend build, automated tests and CI remain unverified. See [the publication audit](../PUBLICATION_AUDIT.md) for release blockers.
