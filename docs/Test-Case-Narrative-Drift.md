# Test Case Narrative Drift (tcTextDrift)

**Issue:** #2206  
**Screen:** `gui/templates/testcases/tcTextDrift.html`  
**BFF:** `api/tctextdrift/index.php`  
**Wiring:** `api/aside/index.php` (Test Design), `lib/functions/common.php` (`$actions->tcTextDrift`)

## Purpose
Net-new read-only project report that reconstructs the **design narrative** (`summary` + `preconditions`) of **every design version of every test case** of the addressed project and compares the latest design version against the union of all earlier versions. It surfaces silent narrative loss, rewrites and newly introduced narrative after redesign — patterns invisible in 1.9.20's one-version-at-a-time screens.

Complements **Test Case Custom Field Value Drift** (#2205), **Test Case Step Continuity Drift** (#2203) and **Test Case Keyword Tagging Drift** (#2202), which profile other parts of the design history.

## Evaluated data
| Field | Source | Meaning |
|---|---|---|
| Design versions | `nodes_hierarchy` (`node_type_id = 4`) joined to `tcversions`, ordered by `version, id` | every design revision, active and retired |
| Latest design | highest `tcversions.version`, then highest `tcversion_id` | current design unit |
| Narrative | `tcversions.summary`, `tcversions.preconditions` | the two narrative fields compared |
| Normalization | `html_entity_decode`, `strip_tags`, invalid UTF-8 scrub, whitespace collapse | strips HTML/markup noise before comparison |
| Word tokens | Unicode `[\p{L}\p{N}]+` over normalized lowercased text | language-neutral token set |
| Retention % | `\|latest_words ∩ older_union_words\| / \|older_union_words\| × 100` | share of earlier narrative vocabulary preserved |
| Suite path | recursive `nodes_hierarchy` CTE (2 = suite, 3 = case, depth cap 32) | suite hierarchy |

## Field statuses
| Status | Rule |
|---|---|
| `blank` | no narrative on the latest version |
| `single` | one version with narrative (no history, therefore no drift) |
| `lost` | older versions had narrative but the latest is blank |
| `changed` | both latest and older versions have narrative and at least one earlier word was dropped |
| `added` | ≥2 versions, latest has narrative and older versions had none |
| `stable` | ≥2 versions, all earlier words retained |

## Drift bands
| Band | Rule |
|---|---|
| `lost_all` | older versions had narrative but the latest has none in either field |
| `lost_some` | at least one field is `lost` |
| `changed` | no losses, but at least one field is `changed` |
| `added` | ≥2 versions, no lost or changed fields, at least one `added` field |
| `stable` | ≥2 versions, no lost/changed/added fields, at least one populated field |
| `single` | one version with narrative |
| `no narrative` | no narrative on any version |

## Project verdicts
| Verdict | Rule |
|---|---|
| `no_data` | no test cases in scope |
| `lost` | at least one case lost summary or preconditions |
| `drift` | no losses, but changed/added narrative present |
| `watch` | only single-version or blank-narrative cases |
| `stable` | all cases have stable narrative |

## Screen
- Teal Dashio header, dark toolbar and TLi18n locale switcher.
- Toolbar filters: Suite, Band, Field (`summary`/`preconditions`), Search (deep-linkable), Apply, Export CSV, Refresh.
- Report context panel, 11 KPI cards, verdict banner and 13-column searchable / sortable DataTable.
- Accessible per-case per-version narrative-history modal (`inert` background, focus trap, Escape, focus restore): drift breakdown plus version-by-version summary and preconditions with escaped text.
- Guarded UTF-8 CSV export (BOM, `;` separator, formula-injection guard).
- Localized 400 / 401 / 403 / 404 / 405 state cards.

## BFF contract
`api/tctextdrift/index.php` — `GET|HEAD` only:

| Action | Parameters | Response |
|---|---|---|
| `init` | `tproject_id=P` | context, suite/band/field/verdict catalogues, current filter |
| `report` | `tproject_id=P[&suite_id=S][&band=B][&field=F][&q=TEXT]` | context, filters, summary (11 KPIs), rows |
| `detail` | `tproject_id=P&tcase_id=C[&suite_id=S]` | full case with per-version narrative history |
| `csv` | `tproject_id=P[&suite_id=S][&band=B][&field=F][&q=TEXT]` | `text/csv; charset=utf-8` attachment |

Security: `bffSameOriginGuard()` + `bffEnforceSession()`; `mgt_view_tc` checked on the **addressed** project before project resolution (no existence oracle); denials logged as `AUDIT`; machine codes `no_right`, `tproject_not_found`, `tcase_not_found`, `invalid_request`, `invalid_parameter`, `method_not_allowed`, `not_authenticated`, `session_expired`.

## Wiring and i18n
- ASIDE `Test Design` entry via `$TLS_href_tc_text_drift` (19 server locales).
- `$actions->tcTextDrift` in `lib/functions/common.php`.
- `tctd.*` (99 keys incl. `footers.tcTextDrift`) in all 10 client locale bundles (`ai/verify_i18n_coverage.sh`: 9/9 PASS, 17808 keys, 0 missing).

## Verification
Fixture `tmp/fixtures_2206.php` (2 suites, 8 cases, 14 design versions covering all 7 bands plus a formula-guard case, 1 no-rights user). Suite `Issue #2206` 18/18 PASS; browser-verified EN/RO normal, filters, deep links, empty state, history modal, Escape, Refresh, CSV, 403 and negative API states; console clean; Event Viewer AUDIT only, 0 new Error/Warning. Screenshots: normal, detail, filtered, no-right, RO.

**Refs #2206**
