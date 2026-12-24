# Test Case Custom Field Completeness (tcCustomFieldCoverage) — Modernized

**Issue:** #2198 · **Area:** Test Specification · **Kind:** net-new read-only project report

## What it answers

TestLink 1.9.20 stores custom field design values against a specific test case
version, but offers no project-wide view of how completely the active design
custom fields are filled in. A test manager needs to know **which test cases
are missing required or optional design custom fields on their latest version,
and which older versions still hold stale values** before starting an execution
cycle.

`tcCustomFieldCoverage` evaluates the **latest design version** of every test
case in the addressed project against the **active design custom fields**
assigned to the project (`cfield_testprojects.active = 1`,
`custom_fields.show_on_design = 1`, `custom_fields.enable_on_design = 1`,
`cfield_node_types.node_type_id = 3`). A field is filled when
`cfield_design_values` holds a non-blank value for that exact `tcversion_id`.
Values stored on older versions are counted separately as **older-version
values** and never credited to the latest version.

## Evaluated fields

| Field | Source | Meaning |
|---|---|---|
| Latest version | highest `tcversions.version`, then highest `tcversion_id` | one design unit per test case |
| Active design fields | `cfield_testprojects` + `custom_fields` (design flags) | fields expected on every latest version |
| Required on design | `cfield_testprojects.required_on_design = 1` | missing value is a required gap |
| Filled value | non-blank `cfield_design_values.value` keyed by `tcversion_id` | field is populated on the latest version |
| Older-version value | non-blank value keyed by an older `tcversion_id` of the same case | stale value, surfaced but not counted as filled |
| Suite | recursive `nodes_hierarchy` tree | suite path, node types 2 = suite / 3 = case / 4 = version |

## Completeness bands

Each test case is assigned to exactly one band (worst first):

| Band | Rule |
|---|---|
| `no_fields` | 0 active design custom fields assigned |
| `empty` | no active design field has a value on the latest version |
| `partial` | some field is filled, some are missing |
| `complete` | every active design field is filled |

## Project verdict

Computed over the whole selected scope (project or suite subtree):

| Verdict | Rule |
|---|---|
| `no_data` | 0 test cases in scope |
| `no_fields` | 0 active design fields assigned |
| `at_risk` | any required value missing, or completeness rate < 50 % |
| `watch` | not every case is complete, or any older-version value exists |
| `healthy` | otherwise |

## Project KPIs

15 cards: test cases, active design fields, required fields, complete cases,
partial cases, empty cases, no-fields-assigned cases, filled values, missing
values, completeness rate, required slots, required missing, cases with
required gap, required coverage and older-version values.

## Filters

- **Suite** narrows the whole scope — KPIs, verdict, suite catalogue **and** the table.
- **Custom field** keeps only cases where the selected field has a filled value
  on the latest version; **completeness band** and **search** (case name or
  external id) further narrow **only** the main table, so the KPI tiles and
  verdict keep describing the selected scope.

## Detail drill-down

The per-case accessible modal shows the case header (id, name, suite, version,
band, filled %, required missing, older values), summary, the active design
custom fields of the latest version (field name, required flag, status, value)
and the design version history.

## Access control

The BFF enforces session auth, the shared same-origin guard and `mgt_view_tc`
on the **addressed** project *before* resolving it, so a user without the right
gets `403 no_right` with no existence oracle; denials are logged at AUDIT. Error
states (`400`, `401`, `403`, `404`, `405`) are localized cards with Export CSV
disabled. Exports are guarded UTF-8 CSV (BOM, `;` separator, formula guard).

## Files

- `gui/templates/testcases/tcCustomFieldCoverage.html` — Dashio screen, DataTables,
  accessible per-case detail modal, guarded CSV blob download, `TLi18n`.
- `api/tccustomfieldcoverage/index.php` — REST BFF (`init`, `report`, `detail`, `csv`;
  `GET|HEAD` only).
- `gui/templates/i18n/*.json` — `tcfc.*` (108 keys) + `footers.tcCustomFieldCoverage`
  in all 10 bundles (`bash ai/verify_i18n_coverage.sh` PASS 9/9, 17099 keys).
- `locale/*/strings.txt` — `$TLS_href_tc_custom_field_coverage` × 19 server locales.
- Wired through `api/aside/index.php` and
  `$actions->tcCustomFieldCoverage` in `lib/functions/common.php`.

## Verification

Suite `Issue #2198` = 19/19 PASS (browser EN/RO, suite/field/band/search filters,
detail modal, Refresh, Close, CSV, 400/401/403/404/405 BFF contract, role-3
denial, Event Viewer clean). Screenshots: normal EN, detail modal and filtered EN.
