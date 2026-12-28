# Test Case Requirement Link Drift (tcReqDrift)

**Issue:** #2207  
**Screen:** `gui/templates/testcases/tcReqDrift.html`  
**BFF:** `api/tcreqdrift/index.php`  
**Wiring:** `api/aside/index.php` (Test Design), `lib/functions/common.php` (`$actions->tcReqDrift`)

## Purpose
Net-new read-only project report that reconstructs the **active requirement links** of **every design version of every test case** of the addressed project and compares the latest design version against the union of all earlier versions. It surfaces silent requirement-traceability loss, newly added links and unlinked cases after redesign — patterns invisible in 1.9.20's one-version-at-a-time screens.

Complements **Test Case Requirement Coverage** (#1828), **Test Case Custom Field Value Drift** (#2205), **Test Case Step Continuity Drift** (#2203), **Test Case Keyword Tagging Drift** (#2202) and **Test Case Narrative Drift** (#2206), which profile other parts of the design history.

## Evaluated data
| Field | Source | Meaning |
|---|---|---|
| Design versions | `nodes_hierarchy` (`node_type_id = 4`) joined to `tcversions`, ordered by `version, id` | every design revision, active and retired |
| Latest design | highest `tcversions.version`, then highest `tcversion_id` | current design unit |
| Requirement link | `req_coverage` (`is_active = 1`) joined through `requirements` and `req_specs` | active trace from a `tcversion_id` to a requirement in the addressed project |
| Requirement identity | `req_id` with `req_doc_id` + requirement title | links survive requirement re-titling; display uses `DOCID : Title` |
| Suite path | recursive `nodes_hierarchy` CTE (`node_type_id IN (2, 3)`, depth cap 32) | suite hierarchy |
| Search haystack | case name, full external ID, suite path, version summary and linked requirement displays | case-insensitive substring match |

## Drift bands
| Band | Rule |
|---|---|
| `lost_all` | older versions had active links but the latest has none |
| `lost_some` | at least one requirement linked in older versions is missing from the latest |
| `added` | ≥2 versions, no losses, and at least one new requirement in the latest |
| `stable` | ≥2 versions, no lost/added links, latest has links |
| `single` | one version with links (no history, therefore no drift) |
| `unlinked` | no active links on any version |

## Project verdicts
| Verdict | Rule |
|---|---|
| `no_data` | no test cases in scope |
| `lost` | at least one case lost requirement links |
| `growing` | no losses, but new links were added |
| `watch` | only single-version or unlinked cases |
| `stable` | all cases have stable requirement links |

## Screen
- Teal Dashio header, dark toolbar and TLi18n locale switcher.
- Toolbar filters: Suite, Band, Requirement, Search (deep-linkable via `tproject_id`, `suite_id`, `band`, `req_id`, `q`), Apply, Export CSV, Refresh.
- Report context panel, 12 KPI cards, verdict banner and 11-column searchable / sortable DataTable.
- Accessible per-case per-version requirement-link history modal (`inert` background, focus trap, Escape, focus restore): lost/added/stable breakdown plus version-by-version requirement lists.
- Guarded UTF-8 CSV export (BOM, `;` separator, formula-injection guard).
- Localized 400 / 401 / 403 / 404 / 405 state cards.

## BFF contract
`api/tcreqdrift/index.php` — `GET|HEAD` only:

| Action | Parameters | Response |
|---|---|---|
| `init` | `tproject_id=P` | context, suite/band/requirement/verdict catalogues, current filter |
| `report` | `tproject_id=P[&suite_id=S][&band=B][&req_id=R][&q=TEXT]` | context, filters, summary (12 KPIs), rows |
| `detail` | `tproject_id=P&tcase_id=C[&suite_id=S]` | full case with per-version requirement-link history |
| `csv` | `tproject_id=P[&suite_id=S][&band=B][&req_id=R][&q=TEXT]` | `text/csv; charset=utf-8` attachment |

Security: `bffSameOriginGuard()` + `bffEnforceSession()`; `mgt_view_tc` checked on the **addressed** project before project resolution (no existence oracle); denials logged as `AUDIT`; machine codes `no_right`, `tproject_not_found`, `tcase_not_found`, `invalid_request`, `invalid_parameter`, `method_not_allowed`, `not_authenticated`, `session_expired`.

## Wiring and i18n
- ASIDE `Test Design` entry via `$TLS_href_tc_req_drift` (19 server locales).
- `$actions->tcReqDrift` in `lib/functions/common.php`.
- `trdr.*` (91 keys incl. `footers.tcReqDrift`) in all 10 client locale bundles (`ai/verify_i18n_coverage.sh`: 9/9 PASS, 17899 keys, 0 missing).

## Verification
Fixture `tmp/fixtures_2207.php` (2 suites, 3 requirements, 7 cases, 12 design versions covering all 6 bands plus a formula-guard case, 1 no-rights user). Suite `Issue #2207` 18/18 PASS; browser-verified EN/RO normal, filters, deep links, empty state, history modal, Escape, Refresh, CSV, 403 and negative API states; console clean; Event Viewer AUDIT only, 0 new Error/Warning. Screenshots: normal, filtered, detail, no-right, RO, shell.

**Refs #2207**
