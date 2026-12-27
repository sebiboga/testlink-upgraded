# Test Case Custom Field Value Drift (tcCustomFieldDrift)

**Issue:** #2205  
**Screen:** `gui/templates/testcases/tcCustomFieldDrift.html`  
**BFF:** `api/tccustomfielddrift/index.php`  
**Wiring:** `api/aside/index.php` (Test Design), `lib/functions/common.php` (`$actions->tcCustomFieldDrift`)

## Purpose
Net-new read-only project report that reconstructs the active **design custom-field values** of **every design version of every test case** of the addressed project and compares the latest design version against the union of all earlier versions. It surfaces silent value loss, value changes and newly introduced values after redesign — patterns invisible in 1.9.20's one-version-at-a-time screens.

Complements **Test Case Custom Field Completeness** (#2198), which profiles active design custom fields only on the latest design version.

## Evaluated data
| Field | Source | Meaning |
|---|---|---|
| Design versions | `nodes_hierarchy` (`node_type_id = 4`) joined to `tcversions`, ordered by `version, id` | every design revision, active and retired |
| Latest design | highest `tcversions.version`, then highest `tcversion_id` | current design unit |
| Active design custom fields | `custom_fields` joined to `cfield_testprojects` (`active = 1`, `enable_on_design = 1`, `show_on_design = 1`) | project fields available on the design step |
| Design field values | `cfield_design_values` keyed by `(field_id, node_id)` where `node_id` is the tcversion node id | field values per version |
| Lost fields | older values for a field absent from the latest version | values dropped after redesign |
| Changed fields | field present on both latest and older versions with a different value | value edited on redesign |
| Added fields | field valued on the latest version but not on any older version (only for ≥2 versions) | value introduced on the latest design |
| Suite path | recursive `nodes_hierarchy` CTE (2 = suite, 3 = case, depth cap 32) | suite hierarchy |

## Drift bands
| Band | Rule |
|---|---|
| `lost_all` | older versions had values but the latest version has none |
| `lost_some` | at least one older field value is missing from the latest |
| `changed` | no lost values, but at least one retained field changed value |
| `added` | ≥2 versions, no lost or changed values, at least one new field on the latest |
| `stable` | ≥2 versions, no lost/changed/added values, latest has values |
| `single` | one version with values (no history, therefore no drift) |
| `untagged` | no active design field values on any version |

## Project verdicts
| Verdict | Rule |
|---|---|
| `no_data` | no test cases in scope |
| `lost` | at least one case lost custom-field values |
| `drift` | no losses, but changed/added values present |
| `watch` | only single-version or untagged cases |
| `stable` | all cases have stable values |

## Screen
- Teal Dashio header, dark toolbar and TLi18n locale switcher.
- Toolbar filters: Suite, Band, Custom field, Search (deep-linkable), Apply, Export CSV, Refresh, Close.
- Report context panel, 12 KPI cards, verdict banner and 11-column searchable / sortable DataTable (reuses a single DataTables instance across renders).
- Accessible per-case per-version field-history modal (`inert` background, focus trap, Escape, focus restore): drift breakdown plus version-by-version custom-field values.
- Guarded UTF-8 CSV export (BOM, `;` separator, formula-injection guard); cases without `tc_external_id` render a blank External ID cell.
- Localized 400 / 401 / 403 / 404 / 405 state cards.

## BFF contract
`api/tccustomfielddrift/index.php` — `GET|HEAD` only:

| Action | Parameters | Response |
|---|---|---|
| `init` | `tproject_id=P` | context, suite/band/field/verdict catalogues, current filter |
| `report` | `tproject_id=P[&suite_id=S][&band=B][&field_id=F][&q=TEXT]` | context, filters, summary (23 KPIs), rows |
| `detail` | `tproject_id=P&tcase_id=C[&suite_id=S]` | full case with per-version field-value history |
| `csv` | `tproject_id=P[&suite_id=S][&band=B][&field_id=F][&q=TEXT]` | `text/csv; charset=utf-8` attachment |

Security: `bffSameOriginGuard()` + `bffEnforceSession()`; `mgt_view_tc` checked on the **addressed** project before project resolution (no existence oracle); denials logged as `AUDIT`; machine codes `no_right`, `tproject_not_found`, `tcase_not_found`, `invalid_request`, `invalid_parameter`, `method_not_allowed`, `not_authenticated`, `session_expired`.

## Wiring and i18n
- ASIDE `Test Design` entry via `$TLS_href_tc_custom_field_drift` (19 server locales).
- `$actions->tcCustomFieldDrift` in `lib/functions/common.php`.
- `tcfd.*` (87 keys) in all 10 client locale bundles (`ai/verify_i18n_coverage.sh`: 9/9 PASS, 17709 keys, 0 missing).

## Verification
Fixture `tmp/fixtures_2205.php` (2 suites, 3 active design fields, 8 cases, 14 design versions covering all 7 bands plus a CSV formula-guard value, 1 no-rights user). Suite `Issue #2205` 18/18 PASS; browser-verified EN/RO normal, filters, deep links, empty state, field-history modal, Escape, Refresh, CSV, 403 and negative API states; console clean after the DataTable-reuse and search-input id/name fixes; Event Viewer AUDIT only. Screenshots: normal, filtered, detail, RO.

**Refs #2205**
