# Test Case Step Text Drift — Modernized

**Issue:** #2216  
**Screen:** `gui/templates/testcases/tcStepTextDrift.html` (Dashio, standalone)  
**BFF:** `api/tcsteptextdrift/index.php` (`init`/`report`/`detail`/`csv`, `GET|HEAD`)  
**ASIDE:** Test Case Design → Step Text Drift (`tcStepTextDrift`)  
**Code:** `lib/functions/common.php` `$actions->tcStepTextDrift`, `api/aside/index.php`

## Purpose
Net-new read-only project report answering whether a test case's step specification survived design rework: for every test case of the addressed project it compares the active step `actions` and `expected_results` of the LATEST design version against the union of those texts across all earlier design versions, using normalized Unicode word tokens to measure text retention and lost/added vocabulary. 1.9.20 could only inspect one version at a time.

## Algorithm
- Active steps only (`tcsteps.active = 1`, `nodes_hierarchy.node_type_id = 9` under the version node `node_type_id = 4`); inactive steps are ignored.
- `field` ∈ `both` (actions + expected results), `actions`, `expected`; texts are normalized (entity decode, strip tags, UTF-8 scrub, whitespace collapse) and split into lowercased Unicode word tokens.
- `shared` = token intersection of latest vs union of earlier versions; `retention = 100 * shared / earlier_count`; `lost_tokens = earlier_count - shared`; `added_tokens = latest_count - shared`.

## Bands / verdicts
- **Bands (7, precedence order):** `single` (one design version), `no_steps` (no step text in ANY version), `lost_all` (earlier text existed, all lost), `added` (earlier text fully retained, new text added), `lost_some`, `stable`, `changed` (both lost and added tokens).
- **Verdicts (5):** `no_data`, `lost` (any `lost_all`), `drift` (any `lost_some`/`changed`), `watch` (any `added`), `stable`.

## KPIs (16)
Cases (suite scope), matching filters, design versions, latest active steps, avg. text retention, step text drift cases, drift rate, lost all, lost some, reworded, added, stable, single version, no step text, lost tokens, added tokens.

## Filters / UI
- Project context (GET deep-link `?tproject_id=`), recursive suite scope (`suite_id`), band, comparison field (`both`/`actions`/`expected`), search (external ID/name/suite/summary); all deep-linkable via URL (`suite_id`, `band`, `field`, `q`, `tcase_id`).
- 13-column DataTable (external ID, test case, suite path, latest version, versions, steps, prev steps, retention, lost tokens, added tokens, band, modified, History button).
- Accessible per-case `Step text history` modal listing every design version (version, latest marker, changed?, steps, lost/added tokens, full actions and expected results, retention vs earlier and vs previous version, modification timestamp), with Escape/Close and focus restore.
- Guarded UTF-8 CSV (BOM + `;` + formula guard), Refresh, locale switcher (TLi18n).

## Security / contract
- `bffSameOriginGuard()` + `bffEnforceSession()`; `mgt_view_tc` checked on the ADDRESSED project **before** resolution (#1697 no-oracle), denials AUDIT.
- Localized 400/401/403/404/405 state cards; `init`/`report`/`detail`/`csv` GET|HEAD only.

## i18n
`tssd.*` (110 keys) + `footers.tcStepTextDrift` in all 10 client bundles (gate 9/9, 18334 keys, 0 missing; Romanian fully translated) + `$TLS_href_tc_step_text_drift` in 19 server locales.

## Verification
- Browser: EN/RO render, 8-case/16-version fixture `tmp/fixtures_2216.php` covering all 7 bands (plus inactive step row, no-step case and formula-guard step text), deep-linked and interactive suite/band/field/search filters, empty state, step-text history modal, Refresh, CSV, no-right 403 card, console clean.
- BFF: 200 init/report/detail/csv/HEAD, 401 unauth, 403 no-right, 404 unknown project/case, 405 POST, 400 bad parameters.
- Event Viewer: AUDIT only (no new Error/Warning).
- Suite: `Issue #2216` 16/16 PASS (`tmp/TLU_Test_Cases.md`).
- Fixed defect: #2217 (`no_steps` band shadowed `lost_all` when the latest version blanked step text → precedence fixed so `no_steps` requires no text anywhere and `lost_all` catches earlier text lost).
