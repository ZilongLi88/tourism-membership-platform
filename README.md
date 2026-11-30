# Tourism Membership Platform

A source-code portfolio of a tourism membership CRM, developed from a commercial application and adapted with neutral branding. It preserves the implemented Laravel/React architecture, PostgreSQL schema and business workflows.

**Status: source snapshot prepared for review.** This is not a verified runnable demo or production release. Dependencies have not been installed in this snapshot, and its tests, Docker startup and GitHub Actions have not been executed. No live customer dataset is included.

## Project overview

The system separates booking intent, actual travel, financial records, membership qualification and loyalty rewards. Those distinctions allow multi-person bookings, cancellations, delayed evidence and corrections to retain an auditable history.

The public-facing project identity is **Tourism Membership Platform**. Illustrations are newly authored neutral SVGs. The UI retains its existing Chinese copy and partial English member translations; a complete English UI is future work. The domain term **Suns** remains in code and some screens to preserve existing contracts; it describes loyalty credits, not cryptocurrency or money.

## Technology stack

Versions are read from the included lockfiles, not newly installed or verified:

| Layer | Stack |
|---|---|
| Backend | PHP 8.4 target; Laravel 13.31.0 |
| Frontend | React 19.3.0, TypeScript 5.9.3 |
| Server-driven UI | Inertia Laravel 3.3.4 / Inertia React 3.7.1 |
| Styling/build | Tailwind CSS 4.3.3, Vite 8.3.0, Radix-based components |
| Database | PostgreSQL 18; Compose and CI target 18.6 |
| Background processing | Laravel database queue, shared database cache/locks, scheduler and notification outbox |
| Test tooling | Pest 4.7.0 / PHPUnit 12.5.24, Playwright 1.63.0, Node test runner |
| Quality tooling | Larastan/PHPStan level 6, Pint, ESLint, Prettier |
| Local packaging | Docker development services and separate PHP-FPM/Nginx production image definitions |

## Implemented functionality

| Area | Implementation and boundary |
|---|---|
| Authentication/authorization | Operator login, customer identity-based login, session handling, throttling, portal separation, Admin policies and service-level ownership checks |
| Registration/recovery | OTP proof and assisted workflows are implemented for controlled local/testing use; no live SMS adapter |
| Customer administration | Customer lookup, profiles, operational history and reviewed historical evidence |
| Tours/departures | Catalog, publication, capacity and lifecycle administration |
| Booking | Guest/member/admin entry, server-authoritative pricing review, confirmation/cancellation and participant-level operations |
| Membership | Rolling twelve-month qualification with twelve qualifying days, manual VIP grants and dated evaluation history |
| Loyalty ledger | Own-travel/referral reward mechanisms, source-linked transactions, exact balances and audit evidence; spending remains policy-gated |
| Financial administration | Receipt recording, refund authorization, execution evidence and reconciliation; no payment gateway or bank transfer execution |
| Referrals | Relationship history, eligibility and settlement mechanisms; activation requires explicit trusted configuration |
| Activities | Publication, eligibility, capacity and participant registration |
| Notifications | In-app inbox plus transactional outbox, claims, leases, retries and scheduled dispatch; external customer email disabled |

Implementation is evidenced by source. This table does not claim current runtime acceptance of the sanitized snapshot.

## System architecture

React/Inertia pages call Laravel routes, controllers and validated requests. Policies establish action permissions; services recheck persisted authority and own business transactions. Read queries shape bounded DTOs for the UI.

The schema includes **52 migrations, 23 business tables and nine technical tables**, plus Laravel's migration registry. Models preserve relationships, exact decimal representations, immutable dates and guarded ownership.

Key code entry points:

- [BookingService](app/Services/BookingService.php) — booking creation, capacity and lifecycle.
- [MembershipService](app/Services/MembershipService.php) — qualification and evidence.
- [TravelCompletionService](app/Services/TravelCompletionService.php) — actual travel and downstream settlement.
- [LittleSunService](app/Services/LittleSunService.php) — source-linked loyalty ledger.
- [Transactions](app/Support/Services/Transactions.php), [PostgresLocks](app/Support/Services/PostgresLocks.php) — transaction ownership and concurrency.
- [AuditWriter](app/Support/Services/AuditWriter.php), [ServiceEvidence](app/Support/Services/ServiceEvidence.php) — provenance and durable operation replay.
- [ServiceAccess](app/Support/Services/ServiceAccess.php) — service authorization.
- [DeliverNotificationJob](app/Jobs/DeliverNotificationJob.php) — outbox processing.
- [Migrations](database/migrations) — database constraints, triggers and runtime privilege separation.

### Suggested source-review path

1. Follow booking creation from [BookingCreateController](app/Http/Controllers/Admin/BookingCreateController.php) into BookingService.
2. Inspect ordered locks, the post-lock capacity check and operation replay.
3. Follow confirmed travel into membership evidence and ledger postings.
4. Read the corresponding [service tests](tests/Feature/Services) and [schema tests](tests/Feature/Schema).
5. Inspect the [workflow definition](.github/workflows/ci.yml) and its documented coverage limits below.

## Key engineering challenges

**Concurrent capacity allocation.** Transaction-scoped advisory locks and ordered row locks protect the capacity decision. Existing independent-process tests target competing requests for the last seat.

**Idempotency beyond an HTTP retry.** Operation identities, canonical request evidence and source uniqueness prevent duplicate writes and reject conflicting reuse. Original receipts preserve the result of a completed operation.

**Historical correctness.** Calendar dates and UTC instants are distinct. Qualification uses Auckland business dates; price, setting and reward snapshots preserve the evidence used at the time.

**Financial precision and provenance.** Exact numeric representations avoid floating-point financial calculations. Receipts, refund decisions, execution records, allocations and loyalty transactions remain separate concepts.

**Database-backed integrity.** Restrictive foreign keys, check constraints, deferred guards, append-only histories and restricted runtime privileges complement service validation.

**Transactional side effects.** Audit and notification records participate in the business transaction. Delivery happens later through a leased, replay-aware outbox.

## Testing approach

- Pest unit tests cover pure dates, numbers, contracts and qualification.
- Feature tests cover schema invariants, models, authorization, application workflows, replay and rollback.
- Separate-process helpers exercise PostgreSQL contention.
- Playwright includes both full-stack stateful scenarios and isolated component-rendering tests. Those are different forms of evidence.
- Node tests cover selected frontend rendering/navigation behavior.

Technical contract fixtures under [tests/Fixtures/Contracts](tests/Fixtures/Contracts) retain only the table inventories, column expectations, casts and relationships consumed by tests. Client design documents and private reports are not included.

**No test results are claimed for this snapshot.** Historical results from a different source state are deliberately not presented as current validation. The personal-account recovery utility and its two associated test files were excluded.

### CI status

The included workflow defines PHP/frontend checks, PostgreSQL role provisioning, migrations, Pest and generic Playwright execution. It has not run for this snapshot.

Important gaps:

- Default Playwright configuration excludes 23 dedicated stateful specs.
- Node frontend suites are not currently invoked by the workflow.
- Stateful fixtures reset their isolated database and must not overlap.
- Dedicated browser launchers require owner/runtime credential preparation.
- No image/dependency security review or production acceptance is claimed.

## Local setup status

A reproducible fictional demo installer is **future work**. This snapshot requires PHP 8.4+, Composer, Node 24, PostgreSQL 18, and a suitably configured isolated environment.

The intended setup sequence is: install locked dependencies; generate new application/proof keys; provision separate bootstrap, schema-owner and runtime credentials; create an isolated development/test database; run owner migrations; provision fictional accounts/settings/data; build frontend assets; start the web application and optional worker/scheduler.

This sequence has not been validated here. See [configuration notes](docs/CONFIGURATION.md) before attempting it. Do not treat plain `docker compose up` as a complete installer.

The database suite includes `migrate:fresh` and destructive fixture setup. It must never target shared, production or personal data. No production secrets are needed or supplied.

## Current limitations

- Registration/recovery SMS and attended review remain local/testing-only.
- Customer email is disabled; referral activation requires explicit configuration.
- Current Suns authority refuses redemption/spending capabilities.
- Payment/refund workflows record evidence; they do not transfer money.
- No ready-made demonstration dataset or automatic clean-machine setup.
- Docker builds/startup, dependency installation, test outcomes and CI are unverified after sanitization.
- English documentation is provided, but UI localization is incomplete.
- No public deployment, production telemetry or production readiness claim.
- The original application source remains proprietary; copied third-party portions retain their own licenses. The pinned Laravel React starter kit declares MIT, but its copyright attribution and exact notice obligations remain unresolved; see [third-party notices](THIRD_PARTY_NOTICES.md). Laravel logo artwork has been removed.

## Future improvements

1. Review the [publication audit](PUBLICATION_AUDIT.md) and resolve release gates.
2. Provide guarded fictional seeding and a reproducible isolated setup.
3. Execute baseline PHP/frontend/schema/concurrency checks and record exact results.
4. Add dedicated stateful browser and Node suites to CI.
5. Improve English UI coverage, onboarding and architecture diagrams.
6. Evaluate hosted demonstration only under a separate deployment decision.

## Publication and licensing

This directory remains **private and unpublished pending owner review**. It contains a local source snapshot only; no GitHub remote has been configured and nothing has been published.

The original application source remains proprietary; this repository grants no MIT, Apache, or other open-source license for that original code. `composer.json` is marked `proprietary` and `package.json` is marked `UNLICENSED`. Third-party source portions remain under their separate licenses and required notices; see [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).

Pre-existing `.foundation/` and `.local/` folders are private scratch material, not application source. They are excluded by ignore rules and the [publication manifest](PUBLICATION_MANIFEST.json). Do not upload an unfiltered directory archive.
