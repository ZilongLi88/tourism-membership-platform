# Third-party code and attribution notices

This file records known third-party source, assets, and package licensing for the Tourism Membership Platform source snapshot. It is not a project-wide license grant. The original application code remains proprietary, as recorded in `composer.json` (`proprietary`) and `package.json` (`UNLICENSED`). Third-party components retain their own license terms; nothing in this repository is offered under a blanket MIT or other open-source license.

## Third-party source included in this repository

### shadcn/ui component source — MIT

The UI component source in `resources/js/components/ui/` follows the copied/customized shadcn/ui component patterns included with the official Laravel React starter kit. The upstream shadcn/ui project declares MIT and its license carries this notice. The MIT license applies to those third-party portions; it does not relicense the original application code.

Source: [shadcn/ui](https://github.com/shadcn-ui/ui), [license](https://github.com/shadcn-ui/ui/blob/main/LICENSE.md). Radix primitives are separately maintained under MIT; the [Radix license](https://github.com/radix-ui/primitives/blob/main/LICENSE) applies to dependency source obtained from npm, not code copied into this repository.

```text
MIT License

Copyright (c) 2023 shadcn

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
```

### Laravel React starter kit — MIT declared; exact notice unresolved

Source: official [Laravel React Starter Kit repository](https://github.com/laravel/react-starter-kit), pinned to commit [`87cce8705d712629ebddd70ccfbb06592ecbaac2`](https://github.com/laravel/react-starter-kit/tree/87cce8705d712629ebddd70ccfbb06592ecbaac2).

At that pinned revision, [`composer.json`](https://github.com/laravel/react-starter-kit/blob/87cce8705d712629ebddd70ccfbb06592ecbaac2/composer.json) declares `"license": "MIT"`. The pinned upstream [`README.md`](https://github.com/laravel/react-starter-kit/blob/87cce8705d712629ebddd70ccfbb06592ecbaac2/README.md) states: “The Laravel + React starter kit is open-sourced software licensed under the MIT license.” These establish the upstream MIT declaration; they are not a full license notice.

Inspection of the pinned tree and source found no standalone `LICENSE`, `LICENSE.md`, `LICENSE.txt`, `COPYING`, or equivalent license file, and no complete copyright-and-permission notice. The current upstream tree also has no license-like file; GitHub reports no license file for the repository, and path-history checks for `LICENSE`, `LICENSE.md`, and `COPYING` returned no commits. No copyright holder, year, or full MIT text is stated here because none could be verified in the pinned source or those upstream records.

**Remaining uncertainty:** the MIT declaration is verified, but the exact copyright attribution and notice obligations for the starter-kit-derived source are not established by the available upstream files. The existing shadcn/ui notice below is separate and does not serve as the starter kit's notice. Obtain maintainer/rights-holder clarification supplying the applicable notice, or confirming what notice should accompany this source, before publication. Starter-kit-derived frontend structure and code remain in `resources/js/components/ui/`, `resources/js/pages/welcome.tsx`, and related frontend setup.
### Laravel trademark artwork

The inline Laravel wordmark and associated framework-version illustration have been removed from `resources/js/pages/welcome.tsx` and replaced with neutral project text. The remaining textual links to Laravel documentation, Laracasts, and Laravel Cloud are labeled as external learning/deployment references; no Laravel logo artwork remains in the page. Laravel's [trademark policy](https://laravel.com/legal/trademark) applies separately to any other use of Laravel marks and must be observed if the project later adds logos or endorsement-like branding.

## Dependency declarations only; package source is not bundled

`composer.lock` and `package-lock.json` record package versions and license metadata. They do not contain package source. This snapshot has no `vendor/`, `node_modules/`, or generated `public/build/` directory. Normal dependency installation will download those packages separately; their own license files and notices must remain with any later redistribution that includes their source or binaries.

| Locked package(s) | Lockfile license metadata | Snapshot status and handling |
|---|---|---|
| `nette/schema` v1.3.6, `nette/utils` v4.1.5 | `BSD-3-Clause`, `GPL-2.0-only`, `GPL-3.0-only` | Dual/multi-licensed upstream packages; no Nette source is included. The exact-version [Nette Schema license](https://github.com/nette/schema/blob/v1.3.6/license.md) and [Nette Utils license](https://github.com/nette/utils/blob/v4.1.5/license.md) offer New BSD or GPL v2/v3, recommend BSD for most projects, and state that copyright headers remain intact. If these packages are installed, use the BSD option for this proprietary application context and retain notices in the packages. |
| `lightningcss` v1.32.0 and nested v1.33.0 plus platform packages | `MPL-2.0` | Build dependency in the npm lockfile; package source is not included in this repository and no built bundle is checked in. The exact [v1.32.0](https://github.com/parcel-bundler/lightningcss/blob/v1.32.0/LICENSE) and [v1.33.0](https://github.com/parcel-bundler/lightningcss/blob/v1.33.0/LICENSE) upstream files are MPL-2.0. If Lightning CSS source or binaries are redistributed, preserve MPL notices and comply with its source-form obligations for covered files; do not apply the app's proprietary terms to Lightning CSS. |
| `@radix-ui/*` locked React packages | `MIT` | Imported by local UI wrappers; Radix implementation source is installed from npm and is not vendored. Retain upstream package license notices if distributing installed/build artifacts that include Radix code. |
| `lucide-react` v0.475.0 | `ISC`; its exact license notes Feather portions under MIT | Used through imports in React source; icon package implementation is not vendored and no Lucide-generated bundle is checked in. The [locked release notice](https://github.com/lucide-icons/lucide/blob/0.475.0/LICENSE) identifies Lucide contributor copyright and Feather-derived portions. Preserve the notices if later shipping copied icons or compiled assets. |
| `caniuse-lite` v1.0.30001810 | `CC-BY-4.0` | Browser-compatibility data used by build tooling; dev dependency and not included as source/data here. Retain attribution/license if redistributing that data. |
| `minimatch` v10.2.6 | `BlueOak-1.0.0` | Transitive development tooling; source is not bundled. Preserve upstream terms if redistributed. |
| `tslib` v2.8.1 | `0BSD` | Dependency package source is not bundled. No material restriction identified from the SPDX identifier; retain upstream terms if redistributing it. |

Composer license fields also list MIT, Apache-2.0, and BSD-3-Clause packages; npm metadata includes MIT, Apache-2.0, ISC, BSD, CC-BY-4.0, BlueOak-1.0.0, 0BSD, and MPL-2.0. Nette's GPL identifiers are alternative terms for the same two packages; they are not evidence that GPL source has been copied here. Lightning CSS's MPL entries are package/platform records, not included source. No LGPL or AGPL package metadata was found in the inspected locks.

## Other bundled assets reviewed

- `public/images/branding/platform-mark.svg`, `public/favicon.svg`, and the four `public/images/member/*.svg` illustrations are neutral, self-authored SVG assets according to the snapshot's preparation record. They contain no embedded raster data or external asset URLs.
- No bundled font files (`.woff`, `.woff2`, `.ttf`, `.otf`) or raster image files were found in `public/` or `resources/`.
- UI icons are imported from `lucide-react`; the package source is not copied into this repository. The neutral project mark and landing-page treatment contain no Laravel wordmark or framework-version artwork.

## Publication conditions

1. Keep original application code proprietary; do not add a root open-source `LICENSE` or change the root package declarations to MIT/Apache. State clearly that third-party source portions remain governed by their separate terms.
2. Resolve the pinned Laravel React starter kit notice uncertainty with maintainer/rights-holder clarification; do not invent a holder, year, or license text.
3. Retain upstream notices with any future vendored dependencies, generated bundles, or copied icons/assets. Re-run a license inventory if lockfiles or copied source change.

This review is limited to the checked-in source tree and lockfile metadata. It is not a legal opinion or a complete package-level SBOM/license scan.
