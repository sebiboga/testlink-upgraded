# Test Case Step Continuity Drift (tcStepDrift)

**Issue:** #2203  
**Screen:** `gui/templates/testcases/tcStepDrift.html`  
**BFF:** `api/tcstepdrift/index.php`  
**Wiring:** `api/aside/index.php` (Test Design), `lib/functions/common.php` (`$actions->tcStepDrift`)

## Purpose
Net-new read-only project report that reconstructs the active steps of **every design version of every test case** of the addressed project and compares the latest design version against the union of all earlier versions. It surfaces step loss, expected-result drift and step growth after redesign — patterns invisible in 1.9.20's one-version-at-a-time screens.

Complements **Test Case Step Readiness** (#2197), which only profiles the latest design version.

## Evaluated fields
| Field | Source | Meaning |
|---|---|---|
| Design versions | `nodes_hierarchy` (`node_type_id = 4`) joined to `tcversions`, ordered by `version, id` | every design revision, active and retired |
| Latest design | highest `tcversions.version`, then highest `tcversion_id` | current design unit |
| Active steps | `tcsteps` joined to `nodes_hierarchy` (`node_type_id = 9`, `active = 1`), ordered by `step_number`, `id` | `actions` and `expected_results` per version |
| Lost steps | older step signatures absent from the latest version | steps dropped after redesign |
| Expected-result drift | step signature retained on the latest version but `expected_results` changed | same action, different expected result |
| Added steps | step signatures on the latest version not present in any older version (only for ≥2 versions) | steps introduced on the latest design |
| Suite path | recursive `nodes_hierarchy` CTE (2 = suite, 3 = case, depth cap 32) | suite hierarchy |

Step signature = normalized `actions` text; `expected_results` is compared separately for drift.

## Drift bands
| Band | Rule |
|---|---|
| `lost_all` | older versions had active steps but the latest has none |
| `lost_some` | at least one older step signature is missing from the latest |
| `expected_drift` | no lost steps, but at least one retained step changed its expected result |
| `added` | ≥2 versions, no lost or drifted steps, at least one new step on the latest |
| `stable` | ≥2 versions, no lost/drifted/added steps, latest has steps |
| `single` | one version with steps (no history, therefore no drift) |
| `no_steps` | no active steps on any version |

## Project verdicts
| Verdict | Rule |
|---|---|
| `no_data` | no test cases in scope |
| `at_risk` | at least one case lost steps |
| `watch` | no losses, but expected-result drift present |
| `growing` | no losses or drift, at least one case gained steps |
| `stable` | all cases have stable steps |

## Screen
- Teal Dashio header, dark toolbar and TLi18n locale switcher.
- Toolbar filters: Suite, Band, Search (deep-linkable), Apply, Export CSV, Refresh, Close.
- Report context panel, 10 KPI cards, verdict banner and 13-column searchable / sortable DataTable.
- Accessible per-case per-version step-history modal (`inert` background, focus trap, Escape, focus restore): version-by-version active step list with `actions` / `expected_results`, latest and band summary.
- Guarded UTF-8 CSV export (BOM, `;` separator, formula-injection guard).
- Localized 400 / 401 / 403 / 404 / 405 state cards.

## BFF contract
`api/tcstepdrift/index.php` — `GET|HEAD` only:

| Action | Parameters | Response |
|---|---|---|
| `init` | `tproject_id=P` | context, suite/band/verdict catalogues, current filter |
| `report` | `tproject_id=P[&suite_id=S][&band=B][&q=TEXT]` | context, filters, summary, rows |
| `detail` | `tproject_id=P&tcase_id=C[&suite_id=S]` | full case with per-version active step history |
| `csv` | `tproject_id=P[&suite_id=S][&band=B][&q=TEXT]` | `text/csv; charset=utf-8` attachment |

Security: `bffSameOriginGuard()` + `bffEnforceSession()`; `mgt_view_tc` checked on the **addressed** project before project resolution (no existence oracle); denials logged as `AUDIT`; machine codes `no_right`, `tproject_not_found`, `tcase_not_found`, `invalid_request`, `invalid_parameter`, `method_not_allowed`, `not_authenticated`, `session_expired`.

## Wiring and i18n
- ASIDE `Test Case Design` entry via `$TLS_href_tc_step_drift` (19 server locales).
- `$actions->tcStepDrift` in `lib/functions/common.php`.
- `tsd.*` (85 keys) + `footers.tcStepDrift` in all 10 client locale bundles (`ai/verify_i18n_coverage.sh`: 9/9 PASS, 17622 keys, 0 missing).

## Verification
Fixture `tmp/fixtures_2203.php` (2 suites, 7 cases, 12 design versions covering all 7 bands, 1 no-rights user). Suite `Issue #2203` 19/19 PASS; browser-verified EN/RO normal, filters, deep links, empty state, step-history modal, Escape, CSV, 403 and negative API states; console clean; Event Viewer AUDIT only. Screenshots: normal, filtered, detail, RO, no-rights. Bug #2204 (`TLi18n.ready` undefined → raw keys on load) fixed with `TLi18n.load`.

**Refs #2203**
