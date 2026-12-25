# Third-Party Notices

Status: initial audit, 2026-11-28 ([#278](https://github.com/i12know/jlife-platform/issues/278)). Governance record only; nothing here changes behavior. The first-party software license is in [LICENSE](LICENSE) (GPL-2.0-or-later). Third-party components keep their own licenses, which this file does not replace.

How this was checked: versions come from `composer.lock` and `package-lock.json`. For npm, the lockfile was installed into a scratch directory (`npm ci --ignore-scripts`) and each package's own `LICENSE`/`COPYING` file was compared with its declared `license` field. For Composer dev tools, license files were read at the pinned commits on GitHub, because Composer was not available in the audit environment. Items that could not be verified from a license file say so.

This is not a legal opinion. The owner should have anything marked **open** reviewed before the affected thing is distributed.

## 1. Runtime dependencies (installed on a production site)

No plugin has a runtime Composer or npm dependency, and the root `composer.json` has no `require` entries. The sites themselves also run these separate programs:

- **WordPress** (GPL-2.0-or-later) and, on the command line, **WP-CLI** (MIT). Neither is redistributed: the operator downloads the pinned versions.
- **Polylang**, and optionally **FluentSMTP**: separate plugins installed next to ours from unmodified upstream ZIPs. See section 2.

## 2. Bundled or distributed with the plugins

These are copied into the repository and shipped inside the plugin bundle built by the `latoc` deploy workflow (`.github/workflows/deploy-latoc.yml`).

| Component | Where | Version | License | Verified | Notes |
|---|---|---|---|---|---|
| Parsedown (Emanuil Rusev) | `plugins/jlife-challenges/lib/parsedown/` | 1.8.0 | MIT | `LICENSE.txt` is present in the directory and ships in the bundle | Vendored unchanged (see the note in `phpcs.xml.dist`). The MIT notice must stay with the code. MIT is compatible with shipping it inside a GPL-2.0-or-later plugin. |
| Kinh Thánh 1925 text (eBible.org `vie1934`) | `plugins/jlife-scripture/data/vie1934/` | n/a | Public domain per eBible.org (NT since 2019-01-01, OT since 2021-01-01) | Source URL, edition and checksums are recorded in `data/bible-versions.json` and checked by `bin/validate-scripture.js` | Content, not software. Not covered by the software license; see [content-rights.md](docs/content-rights.md). |
| Home-screen launcher icons | `plugins/jlife-challenges/assets/launcher/` | n/a | **Open** | Not verified | Made from the owner's LATOC logo emblem (#251). A brand asset: not licensed under the software license. Rights holder wording: **[OWNER TO CONFIRM]**. |
| FluentSMTP (WPManageNinja) | LATOC installer bundle, `wp-content/plugins/fluent-smtp/` | 2.5.0 | GPL-2.0-or-later | Plugin header (`License: GPL2`) and `readme.txt` (`GPLv2 or later`) checked, 2026-12-11 | Not vendored in this repository. Included in an installer bundle when `fluent-smtp.2.5.0.zip` is supplied (the portable distribution always does); it must match the SHA-256 pinned in `bin/latoc/installer.php` (from `downloads.wordpress.org`); activated only for the delegated mail mode (#412). Compatible with GPL-2.0-or-later. |

**Portable LATOC distribution only** (#331; `bin/package/latoc-dist.sh`). Not in this repository or the plugin bundle:

| Component | Where | Version | License | Verified | Notes |
|---|---|---|---|---|---|
| Polylang (WP SYNTEX) | Unmodified upstream ZIP inside the distribution's `bundle/` | 3.9.2, pinned by SHA-256 | GPL-3.0-or-later | Plugin header, readme and license file in the pinned ZIP (independent review on PR 362, 2026-12-08) | A separate plugin that keeps its own license files. |
| FluentSMTP (WPManageNinja) | Unmodified upstream ZIP inside the distribution's `bundle/`; installed inactive | 2.5.0, pinned by SHA-256 | GPL-2.0-or-later | 2026-12-24: plugin header, readme and `composer.json`; all 935 files match wordpress.org's published checksums for 2.5.0 | Source: <https://github.com/WPManageNinja/fluent-smtp>. Contains the libraries below. |

Libraries inside the FluentSMTP ZIP, as found on 2026-12-24 (they are its authors' choice; we change nothing):

| Library | License | How checked |
|---|---|---|
| Google API client, API client services (Gmail), Google Auth | Apache-2.0 | File headers; `COPYING` in Google Auth |
| Firebase PHP-JWT | BSD-3-Clause | File headers |
| phpseclib | MIT | File headers |
| Composer autoloader; the database layer in `app/Services/DB` | MIT | `LICENSE` files in the ZIP |
| Guzzle, Guzzle Promises, Guzzle PSR-7, Monolog, PSR interfaces (cache, http-client, http-factory, http-message, log), `ralouphie/getallheaders`, `symfony/deprecation-contracts` | MIT per upstream | **Not from the ZIP:** it has no license text for these |
| DOMPurify 3.4.13 | Apache-2.0 or MPL-2.0 | File banner |
| Compiled admin JavaScript: Vue, Element Plus, Day.js, Lodash, Popper, async-validator, ECharts | MIT per upstream; ECharts Apache-2.0 per upstream | **Not from the ZIP:** recognized by name in the compiled file, which has no license comments; the list may be incomplete |

Apache-2.0 code can be combined with GPL-2.0-**or-later** code under GPL version 3.

**Open before any public release of the ZIP:** the upstream ZIP leaves out license texts that some of these libraries ask to be passed on. Decide with a reviewer whether to add those texts next to the ZIP, ask upstream, or let operators download FluentSMTP themselves like WordPress. This does not affect test builds, which are never shared.

WordPress and WP-CLI are not in the ZIP; the operator downloads them.

No JavaScript or CSS libraries are bundled: the files in `plugins/*/assets/` are first-party.

**Open (packaging):** the plugin bundle excludes `vendor/` and `composer.*` but does not include the root `LICENSE` or this file. Parsedown's own `LICENSE.txt` does ship. A follow-up should add `LICENSE` and `THIRD_PARTY_NOTICES.md` to the bundle. This PR does not touch the workflow.

## 3. Development-only (never deployed)

### 3a. Composer, root `composer.lock` (9 packages, all `require-dev`)

| Package | Version | Declared license | License file checked |
|---|---|---|---|
| dealerdirect/phpcodesniffer-composer-installer | v1.2.1 | MIT | Yes (MIT) |
| php-stubs/wordpress-stubs | v7.1.2 | MIT | Yes (MIT) |
| php-stubs/wp-cli-stubs | v2.12.0.1 | MIT | Yes (MIT) |
| phpcsstandards/phpcsextra | 1.5.1 | LGPL-3.0-or-later | Yes (LGPL v3 text) |
| phpcsstandards/phpcsutils | 1.2.3 | LGPL-3.0-or-later | Yes (LGPL v3 text) |
| phpstan/phpstan | 2.3.7 | MIT | No (metadata only) |
| squizlabs/php_codesniffer | 3.13.6 | BSD-3-Clause | No (metadata only) |
| szepeviktor/phpstan-wordpress | v2.0.4 | MIT | No (metadata only) |
| wp-coding-standards/wpcs | 3.4.1 | MIT | No (metadata only) |

The two LGPL-3.0-or-later packages are code-style tooling run in CI and locally. They are not linked into, combined with, or distributed with the plugins, so the LGPLv3 versus GPLv2 question does not arise for the shipped software.

### 3b. Composer, per-plugin test dependencies

Each of `jlife-auth`, `jlife-challenges`, `jlife-huddles`, `jlife-scripture` and `jlife-studies` declares `phpunit/phpunit ^9.6` and `yoast/phpunit-polyfills ^4.0` under `require-dev`. There is **no `composer.lock`** in these plugins, so exact versions are not pinned and were not inspected. Both are published as BSD-3-Clause. **Open:** confirm from the installed license files when the test image is next built, and consider pinning with a lockfile. `jlife-bridge` has no Composer file. These are excluded from the deploy bundle.

### 3c. npm, root `package-lock.json`

One direct dev dependency: `@wordpress/env` 12.2.0. It brings in 392 packages in total, all dev (`npm ci` is used only for local environment tooling). Declared licenses:

| Declared license | Packages |
|---|---|
| MIT | 317 |
| ISC | 28 |
| GPL-2.0-or-later | 23 (`@wordpress/env` 12.2.0, plus `@php-wasm/*` and `@wp-playground/*` 3.1.62) |
| BSD-3-Clause | 7 |
| Apache-2.0 | 5 |
| BlueOak-1.0.0 | 5 (`jackspeak`, `minipass`, `package-json-from-dist`, `path-scurry`, `sax`) |
| BSD-2-Clause | 2 |
| Combined expressions | 3 (`pako` MIT AND Zlib; `sha.js` MIT AND BSD-3-Clause; `zstddec` MIT AND BSD-3-Clause) |
| **No `license` field** | 2 (`@php-wasm/util` 3.1.62, `@wp-playground/blueprints` 3.1.62) |

Findings from the license files:

- **Missing metadata, resolved by file:** the two packages with no `license` field both ship a GPL version 2 text in `LICENSE`. Their sibling packages declare GPL-2.0-or-later. The file alone does not say "or later", so treat these two as GPL-2.0 (at least) until upstream clarifies. Dev-only, so no distribution impact.
- **Metadata and file disagree:** `@pkgjs/parseargs` 0.11.0 declares MIT but its `LICENSE` is the Apache-2.0 text. Dev-only.
- **No license file in the package:** `@nodable/entities` 3.1.0 (MIT), `@octokit/webhooks-types` 7.6.1 (MIT), `clean-git-ref` 2.0.1 (Apache-2.0), `cookie-signature` 1.0.7 (MIT), `diff3` 0.0.3 (MIT), `eastasianwidth` 0.2.0 (MIT), `keyv` 4.5.4 (MIT), `minimisted` 2.0.1 (MIT), `tmp-promise` 3.0.3 (MIT). The declared license is metadata only. Dev-only.
- No GPL-3.0-only, AGPL or non-commercial licenses were found in the npm tree. The Apache-2.0 packages (`before-after-hook`, `clean-git-ref`, `crc-32`, `ecdsa-sig-formatter`, `wasm-feature-detect`) are dev-only. Apache-2.0 is not compatible with GPL-2.0-only if it were ever combined and distributed, so keep them out of the plugin bundle.

The full per-package list is reproducible from the lockfile and is not duplicated here, so it cannot go stale. A license-audit script is proposed as a follow-up and is not added here.

## 4. Fetched into the local dev environment (not vendored, not deployed by this repo)

`bin/setup.js` downloads these pinned releases into the wp-env sandbox. They are not in this repository and not in the plugin bundle. Licenses were read from each tag's files on GitHub.

| Component | Pinned version | What the upstream says |
|---|---|---|
| Disciple.Tools theme | 1.82.2 | **Discrepancy, open.** `README.md` says GNU GPL v3.0. `style.css` says "GPL-2.0 or later". The `LICENSE` file is the GPL version 2 text. |
| Disciple.Tools Multisite | 1.17.0 | `LICENSE` file carries the "GPL version 2, or (at your option) any later version" notice. Plugin header not checked. |
| Bulk Magic Link Sender | 1.33.0 | Same notice as Multisite. |
| Demo Content | 0.6.7 | Same notice as Multisite. |

### D.T. theme 1.82.2 discrepancy (open item)

The three upstream statements disagree. J-Life's own plugins are GPL-2.0-or-later, which can be combined with GPLv3 material, so the practical risk is low. Even so, the project should not assert which license the theme is under. Suggested path: ask the upstream maintainers which license they intend and ask them to align the README; record their answer here. Until then, J-Life does not copy theme code into this repository, and the theme is not redistributed by it. Whether the staging site installs the same release is a deploy matter outside this PR.

## 5. Obligations summary

- Keep Parsedown's `LICENSE.txt` and copyright notice with its code.
- If any GPL-licensed component is ever distributed with the plugins, provide its license text and corresponding source as that license requires.
- When a new dependency or asset is added, record it here in the same pull request (see the PR template).
