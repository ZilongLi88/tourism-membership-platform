# Showcase plan — source-code-first strategy

Status: private source snapshot; publication review required.
Date: 2026-11-29.

## Strategy

Preserve the implemented application and its technical depth in an independently branded source-code portfolio. Improve the runnable demo and CI later.

This supersedes the earlier selective-module extraction plan. The abandoned reduced schema, five-day qualification rule, flat credit award and simplified services are not part of this snapshot. The existing 52 migrations, models, services, business rules, transaction boundaries and policies are retained.

## Source selection

Use the complete current application working-tree source, including relevant uncommitted registration UX, local-only OTP capture, navigation, member presentation, styles and tests. Do not copy only tracked changes while omitting their new-file dependencies.

The commercial source and its history remain untouched. No original Git history is copied. Generic technical names such as LittleSunService remain to avoid redesigning contracts. Identifying namespaces are renamed consistently in application code, SQL and tests.

## Current preparation scope

- Application, routes, migrations, UI, tests and packaging/configuration copied into a separate source tree.
- Client branding and personal recovery tools excluded or replaced.
- Original requirements/private reports omitted.
- Technical expectations required by tests preserved as minimal fixtures.
- Original binary images replaced with neutral authored SVGs.
- English README, configuration notes, attribution notes and publication audit prepared.
- Public-file allowlist and source-integrity/static safety checks recorded.
- No dependency installation, database access, tests, Docker startup, Git initialization, publishing or deployment.

## Publication boundary

Keep this directory private until the owner reviews PUBLICATION_AUDIT.md and explicitly approves publication. The manifest defines the candidate public files. Private scratch folders .foundation/ and .local/ remain untouched and excluded; never upload a raw directory archive.

## Follow-up phases

1. **Publication review:** resolve licensing/attribution and any sensitive-content findings. Approval is a future decision, not implied by source preparation.
2. **Independent demo environment:** generated local secrets, separate owner/runtime roles and volumes, guarded fictional seeding and documented startup.
3. **Verification:** install locked dependencies in the independent environment and execute PHP/frontend/schema/concurrency/browser checks. Record source revision and actual results.
4. **CI improvement:** wire dedicated stateful and Node tests; isolate reset fixtures; document runtime/image checks.
5. **Optional presentation/deployment:** screenshots, English UI improvements and any hosted demo under separate authorization.

## Acceptance criteria for this preparation

- Preserve source business logic and schema; no module extraction or new business policy.
- Include relevant new files referenced by the latest working tree.
- Exclude original Git metadata, local credentials, runtime data, generated artifacts, private documents and real-account recovery utilities.
- Replace branding and original binary assets.
- Keep test contracts available without publishing client documents.
- Report static checks separately from unperformed runtime verification.
- Leave original source unchanged and create no Git repository or deployment.
- Retain publication hold until audit review and approval.

## Known remaining work

No complete demonstration seeder exists. Existing owner/runtime setup is manual. Database tests are destructive on their isolated target. Default browser CI omits dedicated stateful suites. Local-only OTP capture is retained behind its existing gates, not made publicly accessible. Project licensing and upstream notices require review. See PUBLICATION_AUDIT.md for exact results and boundaries.
