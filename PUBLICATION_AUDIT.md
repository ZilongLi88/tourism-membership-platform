# Publication audit — private review copy

**Recommendation: FAIL — keep this snapshot private pending the blockers below.** This is a source-code-only portfolio candidate. No repository has been initialized or published.

## Snapshot integrity

- `PUBLICATION_MANIFEST.json` is the candidate allowlist and explicitly excludes `.foundation/` and `.local/`. Those directories contain private scratch/setup metadata and must not be included in an upload. The manifest previously contained two stale hashes (`.env.example` and `config/mail.php`); this audit refreshes the manifest after confirming current content.
- The manifest contains 841 listed source files before this audit. Application dependencies (`vendor/`, `node_modules/`), active `.env`, and `.git/` are absent. Original Git history is not included.
- Client recovery utilities, client requirements, private operations reports, and original binary logos/icons/landscape assets are excluded. Test contract fixtures contain minimized table/column/model inventory needed by tests in place of internal design documents.
- Original source was inspected read-only to verify its current status; this task did not write to it. Its working tree already contains pre-existing local changes, so this check does not represent a clean upstream checkout.

## Privacy and sanitization

- Neutral project branding is used in the application and documentation. Static searches of application, configuration, database, test, and documentation text found no known former client/person identifiers from the prior review. A static scan cannot prove absence of every identifying string in all binary metadata or every historical artifact.
- The default mail sender is `hello@example.test` in both `.env.example` and `config/mail.php`. These values are already correct and were not changed in this audit.
- Phone-like values found by the targeted scan occur in 34 test/support files only. Their source context establishes non-customer fixture provenance: normalization/validation tests, isolated test seeders and fake local OTP scenarios. No customer export or operational contact list is included, and there is no live SMS adapter. The values are syntactically phone-like and may coincidentally correspond to allocated numbers; tests must not send calls or messages to them. They were preserved because replacing valid-input fixtures blindly could change validation coverage. No provenance concern was found in application seeders or non-test customer data.
- `composer.lock` contains upstream maintainer/author email addresses. They are public third-party dependency metadata and have been left unchanged; they are not project contacts or customer data.
- `.env.example` has blank or clearly placeholder secrets. CI fixed values are scoped to disposable CI service/tests and are not production credentials. Do not reuse them outside that context.

## Third-party licensing and attribution

The intended model is compatible **in principle**: the application's original code can remain proprietary while separately identified third-party source retains its own license. `composer.json` says `proprietary`; `package.json` says `UNLICENSED`. Neither a project-wide open-source license nor a root `LICENSE` was added. The public repo must explain that third-party portions are exceptions and are not covered by a proprietary claim over those portions.

The local source contains copied/customized shadcn-style component source in `resources/js/components/ui/` and starter-kit-derived frontend code. For the official [Laravel React Starter Kit](https://github.com/laravel/react-starter-kit), pinned at [`87cce8705d712629ebddd70ccfbb06592ecbaac2`](https://github.com/laravel/react-starter-kit/tree/87cce8705d712629ebddd70ccfbb06592ecbaac2), the pinned `composer.json` declares `"license": "MIT"`; the pinned README states: “The Laravel + React starter kit is open-sourced software licensed under the MIT license.” These are verified declarations, not a complete copyright-and-permission notice.

The pinned tree and source contain no standalone `LICENSE`, `LICENSE.md`, `LICENSE.txt`, `COPYING`, or equivalent license file and no complete copyright notice. The current upstream tree likewise has no license-like file; GitHub's repository-license endpoint returns 404, and path-history checks for `LICENSE`, `LICENSE.md`, and `COPYING` return no commits. No copyright holder, year, or complete MIT text is asserted. shadcn/ui separately declares MIT with copyright `2023 shadcn`; its full notice is preserved in `THIRD_PARTY_NOTICES.md` and does not resolve the Laravel starter-kit notice.

**Remaining licensing uncertainty:** the MIT declaration is verified, but the applicable copyright attribution and notice obligations for starter-kit-derived source are not established by the available upstream record. Obtain maintainer/rights-holder clarification specifying the notice to accompany the pinned source (or confirming what notice is required) before publication. Do not invent a holder, year, or generic substitute notice.
The checked-in lockfiles list dependencies, not dependency source. No `vendor/`, `node_modules/`, or built frontend bundle is included. Relevant lock metadata: Nette Schema v1.3.6 and Nette Utils v4.1.5 list BSD-3-Clause plus GPL-2.0-only/GPL-3.0-only; the exact-version upstream license files state these are alternatives and recommend BSD. `lightningcss` v1.32.0 and v1.33.0 variants list MPL-2.0 and are build-time npm dependencies, not vendored files. Other notable metadata includes CC-BY-4.0 for `caniuse-lite`, BlueOak-1.0.0 for `minimatch`, and 0BSD for `tslib`. No LGPL or AGPL entries were found. Radix packages are MIT and Lucide v0.475.0 is ISC with Feather-derived portions identified as MIT, but their package source is also not checked in. These package licenses do not, by themselves, make the original application source open source. Any later distribution of package source or compiled assets must retain the applicable package notices and satisfy their terms.

The inline Laravel wordmark and its framework-version artwork were removed from `resources/js/pages/welcome.tsx`; a neutral project title and text treatment now occupy the same panel. The existing external links and page layout remain. A targeted search found no remaining Laravel wordmark/logo artwork used as project branding. Framework-name mentions in code/configuration and text links to official documentation/services remain descriptive references, not logo artwork. The neutral SVG mark and landscape illustrations are identified as original showcase artwork; no bundled font or raster image files were found.

See [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md) for the package/source inventory, verified MIT declaration, shadcn license text, and starter-kit notice uncertainty.

**Remaining licensing blocker:** obtain maintainer/rights-holder clarification of the copyright attribution and notice obligations for starter-kit-derived source at the pinned revision. The pinned project declares MIT, but provides no complete copyright-and-permission notice; do not invent one. Until resolved, do not publish.

## Excluded materials

Excluded from the candidate source allowlist: original `.git` history; active environment files and credentials; runtime/generated data and installed dependencies; client requirements and private operational reports; original brand imagery; personal-account recovery utilities and associated tests; and local `.foundation/` and `.local/` scratch directories. The allowlist should be used instead of archiving the raw directory.

## Unverified functionality and setup

No dependencies were installed. There is no `vendor/`, `node_modules/`, active `.env`, or `.git/` in the candidate. No tests, static analyzers, frontend build, Laravel boot, Docker startup, PostgreSQL connection, migration, or CI workflow has been run or verified in this snapshot. Database integration and many tests are destructive to their configured test database; they must not be run until isolation is independently verified. Compose also lacks its ignored bootstrap credential file, and the current owner provisioning helper has a host/container connectivity limitation. There is no ready-to-use fictional seed dataset.

The README distinguishes source evidence from runtime acceptance and now states the confirmed proprietary-original-code model plus third-party license exceptions. Tests, runtime and CI remain unverified.

## Remaining publication blockers

1. Obtain and include the exact upstream copyright/license notice for the pinned Laravel React starter-kit source, or written confirmation that no additional notice is supplied or required.
2. Preserve separate third-party license rights; if dependencies or build artifacts are later bundled, include their package notices and recheck the inventory.
3. Before claiming a runnable portfolio, provide independent setup credentials/roles and fictional seed data, then verify setup and appropriate tests against a disposable isolated database. These checks are outside this source-only audit.
4. Keep numeric phone fixtures restricted to fake-delivery test execution; never enable messaging to them.

**Final decision:** not ready for publication. The static privacy review found no current known customer records or active secrets, but the exact starter-kit notice remains unverified. Runtime, tests and CI are not verified. Keep the destination private.
