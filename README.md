# Tourism Membership & Booking Platform

**Full-stack portfolio source snapshot · PHP 8.4 · Laravel 13 · React 19 · TypeScript · Inertia · PostgreSQL 18**

A tourism booking and membership application that demonstrates how to model real operational workflows: capacity-controlled bookings, travel completion, membership qualification, referral rewards, and an auditable loyalty-credit ledger.

> **Review status:** This is a sanitized source-code portfolio adapted from rights-cleared commercial work. The repository is currently private. The source has not been validated as a clean-machine demo: dependency installation, application runtime, database setup, automated tests, Docker startup, and CI are unverified for this snapshot. No live customer dataset or client identity is included.

**Portfolio focus:** backend and frontend integration, transactional domain services, PostgreSQL concurrency control, idempotent operations, relational integrity, and clear separation of business evidence from resulting financial and membership records.

## Project overview

The application supports customer and operator workflows for tours, departures, bookings, travel records, membership, referrals, loyalty credits, and operational notifications. It distinguishes a booking from completed travel, and a reward decision from the ledger entry that records it. Those boundaries preserve the source evidence used when work is corrected, reviewed, or retried.

This repository is presented as engineering evidence, not as a hosted product or a claim of production readiness. Feature descriptions below reflect the checked-in source. Runtime behavior has not been re-verified after sanitization.

## Core business features

The following workflows are **implemented in source**. External integrations and runtime acceptance have the limits shown here.

| Area | Implemented in source | Boundary or limitation |
|---|---|---|
| Accounts and authorization | Separate customer and operator sign-in flows, session handling, request policies, portal middleware, and service-level access checks | Registration and recovery OTP flows are for controlled local/test use; no live SMS adapter is configured |
| Tours and departures | Public catalog, operator catalog management, publication state, departure capacity, and lifecycle controls | No public deployment is provided |
| Booking | Guest, member, and operator booking paths; server-side price review; confirmation and cancellation; participant-level travel and booking records | Payment records are operational evidence; there is no payment gateway or money-transfer execution |
| Membership | Rolling twelve-month evaluation using qualifying travel and bonus days, dated history, and reviewed manual VIP grants | Membership changes depend on trusted business evidence and configuration |
| Travel and rewards | Travel completion and correction workflows; source-linked own-travel and referral reward decisions | Referral activation requires trusted configuration |
| Suns ledger | Append-oriented credit transactions, exact balance calculation, source references, and database guards | Suns are loyalty credits, not cash or cryptocurrency. Current authority disables redemption/spending |
| Financial operations | Payment receipt, refund authorization, execution evidence, and reconciliation records | No payment processor or bank transfer integration |
| Audit and replay | Actor, reason, operation identity, input/result evidence, and before/after values recorded with business changes | Audit correctness still requires database setup and runtime verification |
| Notifications | In-app inbox and database-backed notification outbox with claims, leases, retry/failure handling, and scheduled dispatch | External customer email is disabled; the outbox is implemented, but delivery setup is unverified |
| Member activities | Activity publication, eligibility, capacity, and participant registration workflows | No real customer dataset is included |

## Engineering highlights

These are specific implementation choices visible in the codebase:

- **Transaction boundaries:** `Transactions` requires an outer PostgreSQL transaction with a single owner. Domain services keep related booking, membership, reward, audit, and notification writes inside that boundary.
- **Concurrency control:** `PostgresLocks` takes transaction-scoped advisory locks for operation/source identities and acquires customer row locks in a stable order. Booking creation checks departure capacity after the locks are held.
- **Idempotency:** `ServiceEvidence` compares the operation identity and canonical input with saved evidence. A matching retry can replay the prior result; conflicting reuse is rejected.
- **Database-enforced integrity:** migrations add unique constraints, foreign keys, check constraints, and PostgreSQL triggers to protect reward sources, financial allocations, and lifecycle evidence.
- **Auditable decisions:** operation records include actor and reason information, rule version, effective/performed timestamps, and before/after evidence. Corrective workflows retain history instead of silently overwriting business facts.
- **Historical rules:** business dates are handled separately from UTC instants. Membership evaluation uses Auckland business dates, while snapshots retain the prices and reward rules used at the time.
- **Layered authorization:** controllers apply request validation and policies; domain services re-check access and ownership before writes.

### Useful source entry points

- [BookingService](app/Services/BookingService.php) and [BookingCreateController](app/Http/Controllers/Admin/BookingCreateController.php) — booking creation, price review, capacity checks, and lifecycle operations.
- [Transactions](app/Support/Services/Transactions.php), [PostgresLocks](app/Support/Services/PostgresLocks.php), and [ServiceEvidence](app/Support/Services/ServiceEvidence.php) — transaction ownership, lock ordering, and replay evidence.
- [MembershipService](app/Services/MembershipService.php) and [TravelCompletionService](app/Services/TravelCompletionService.php) — qualification and travel evidence.
- [LittleSunService](app/Services/LittleSunService.php) and [ReferralService](app/Services/ReferralService.php) — loyalty postings and referral settlement.
- [AuditWriter](app/Support/Services/AuditWriter.php) — operation audit records.
- [Migrations](database/migrations) — schema, constraints, triggers, and database-role boundaries.
- [Notification job](app/Jobs/DeliverNotificationJob.php) — notification claim and delivery lifecycle.

## Technology stack

Versions below are taken from the checked-in lockfiles and project configuration. They have not been installed or runtime-verified in this snapshot.

| Layer | Technology |
|---|---|
| Backend | PHP 8.4; Laravel 13.31 |
| Frontend | React 19.3; TypeScript 5.9 |
| Server-driven pages | Inertia Laravel 3.3; Inertia React 3.7 |
| Styling and assets | Tailwind CSS 4.3; Radix-based UI components; Lucide icons |
| Build tooling | Vite 8.3; Node.js 22.12+ (CI targets Node 24) |
| Database | PostgreSQL 18 (Compose/CI target PostgreSQL 18.6) |
| Background work | Laravel database queue, scheduler, shared database cache/locks, notification outbox |
| PHP quality and tests | Pest 4.7, PHPUnit 12.5, Pint, Larastan/PHPStan |
| Frontend quality and tests | ESLint, Prettier, TypeScript checks, Node test runner, Playwright |
| Local packaging | Docker Compose development services and PHP-FPM/Nginx image definitions |

## System architecture

React pages use Inertia for server-driven navigation and form submissions. Laravel routes, middleware, request validation, and policies hand work to read/query classes or domain services. Services coordinate transactional changes in PostgreSQL; database constraints provide a second layer of integrity. Queue workers and scheduled commands process notification records after they are committed.

```mermaid
flowchart LR
    Person[Customer or operator] --> Browser[Web browser]
    Browser <-->|Render and interaction| React[React 19 and TypeScript pages]
    React --> InertiaClient[Inertia React adapter]
    InertiaClient -->|Visits and form requests| Routes[Laravel routes and middleware]
    Routes --> Validation[Form requests and policies]
    Validation --> Controllers[Laravel controllers]
    Controllers --> ReadModels[Queries and DTOs]
    Controllers --> Services[Domain services]
    Controllers -->|Inertia responses and page props| InertiaClient

    Services --> Booking[Bookings and departure capacity]
    Services --> Travel[Travel and membership qualification]
    Services --> Rewards[Referrals and Suns ledger]
    Services --> Audit[Audit and idempotency evidence]
    Services --> Notices[Notification outbox]

    ReadModels <--> PostgreSQL[(PostgreSQL 18)]
    Booking <--> PostgreSQL
    Travel <--> PostgreSQL
    Rewards <--> PostgreSQL
    Audit <--> PostgreSQL
    Notices <--> PostgreSQL

    Scheduler[Laravel scheduler and queue worker] --> Jobs[Notification jobs]
    Jobs --> PostgreSQL
    Jobs -. external email is disabled .-> External[External delivery]
    Vite[Vite build tooling] -. compiles .-> React
```

## Project structure

| Path | Purpose |
|---|---|
| `app/Http/` | Controllers, middleware, form requests, and request-facing authorization |
| `app/Services/` | Booking, membership, travel, referral, loyalty, payment, and activity workflows |
| `app/Support/` | Transaction scopes, PostgreSQL locks, operation evidence, audit, dates, and domain value objects |
| `app/Models/` | Eloquent models and persistence relationships |
| `database/migrations/` | Business and technical schema, constraints, triggers, and role setup |
| `resources/js/` | Inertia React pages, layouts, reusable components, and frontend utilities |
| `routes/` | Public catalog, authentication, booking entry, member, and operator routes |
| `tests/Unit/` | Focused value-object and domain tests |
| `tests/Feature/` | Application, service, authorization, and schema tests |
| `tests/e2e/` | Playwright browser scenarios; dedicated stateful specs use separate setup |
| `tests/frontend/` | Node-based frontend rendering and navigation tests |
| `scripts/` | Local database and test-support utilities |
| `docs/` | Configuration and setup limitations |

## Development and testing

A local setup requires PHP 8.4 with PostgreSQL support, Composer, Node.js 22.12 or later, npm, and an isolated PostgreSQL 18 database. See [configuration notes](docs/CONFIGURATION.md) before setup. The project does not currently provide a verified one-command installer or a ready-to-use fictional demonstration dataset.

The repository declares these checks:

```sh
composer check
npm run lint
npm run format:check
npm run types:check
npm run build
npm run test:e2e
```

`composer check` includes Pint, PHPStan, and Pest. PHP feature/schema tests use PostgreSQL and some reset their configured test database. The default Playwright configuration excludes 23 dedicated stateful specs; those have separate fixture/server setup. Any database-backed tests may reset their configured test database. Use a disposable, separately provisioned test database; never point tests at production, shared, or personal data.

**Verification status:** dependencies are not installed in this snapshot. Laravel boot, PostgreSQL setup, migrations, tests, frontend build, Docker startup, and GitHub Actions have not been verified after sanitization. No passing test result is claimed. The workflow and test suites are included as source, not presented as a completed CI run. Current workflow gaps include the 23 excluded stateful Playwright specs and frontend Node tests that are not invoked by CI. See [the publication audit](PUBLICATION_AUDIT.md) for setup and coverage limitations.

## Implemented, unavailable, and planned

**Implemented in source:** the workflows listed above, including transaction-scoped booking and reward changes, PostgreSQL concurrency control, operation replay, business audit evidence, and the queue/outbox processing path.

**Unavailable or intentionally constrained:** live SMS, external customer email, payment processing, bank transfers, and Suns redemption/spending are not enabled. Referral operation requires trusted configuration. These are explicit integration and policy boundaries, not verified production capabilities.

**Planned or unverified:** clean-machine setup, fictional seed data, full English localization (some UI copy remains Chinese with partial English translations), repeatable runtime validation, test/CI results for this sanitized snapshot, and any hosted demonstration. A successful run or deployment must not be inferred from the included source or workflow files.

## Portfolio and licensing notices

This is a sanitized portfolio snapshot derived from rights-cleared commercial source. Client branding, private requirements, operational reports, original Git history, active environment files, and runtime data were excluded. The snapshot contains no real client identity or live customer dataset.

The original application code remains **proprietary**; this repository grants no MIT, Apache, or other open-source license for that code. The root package metadata is marked `proprietary` (`composer.json`) and `UNLICENSED` (`package.json`). Third-party source retains its own licenses and notices; see [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).

The pinned Laravel React Starter Kit declares MIT in `composer.json` and its README, but the upstream revision provides no standalone license file or complete copyright-and-permission notice. The applicable attribution and notice obligations remain unresolved; this is documented in the third-party notices and publication audit. **The repository remains private pending that clarification and owner review.**

## Further reading

- [Configuration and setup limitations](docs/CONFIGURATION.md)
- [Third-party notices](THIRD_PARTY_NOTICES.md)
- [Publication audit](PUBLICATION_AUDIT.md)
- [Showcase plan](SHOWCASE_PLAN.md)
