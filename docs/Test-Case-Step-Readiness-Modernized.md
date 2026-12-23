# Test Case Step Readiness (tcStepReadiness) — Modernized

**Issue:** #2197 · **Area:** Test Specification · **Kind:** net-new read-only project report

## What it answers

TestLink 1.9.20 can display a single test case's steps, but nothing answers the
specification-quality question a test manager asks before an execution cycle:
**which test cases have step actions, expected results and sequential numbering
complete enough to execute, and exactly which step is missing what?**

`tcStepReadiness` profiles the **latest design version** of every test case in
the addressed project, then inspects every **active** step
(`nodes_hierarchy.node_type_id = 9` joined to `tcsteps.active = 1`) for a
non-blank `actions` text, a non-blank `expected_results` text, sequential
`step_number` starting at 1, upload flags and execution type. Case-level
`preconditions` and inactive steps are also surfaced.

## Profiled fields

| Field | Source | Meaning |
|---|---|---|
| Latest version | highest `tcversions.version`, then highest `tcversion_id` | one design unit per test case |
| Active steps | `tcsteps.active = 1` of the latest version | retired steps counted separately, never evaluated |
| Action | non-blank `tcsteps.actions` | step can be performed |
| Expected result | non-blank `tcsteps.expected_results` | step outcome is verifiable |
| Numbering | `step_number` sequence starting at 1 without gaps | `numbering_ok = false` flags a gap or wrong start |
| Mandatory upload | `upload_on_execution_mandatory = 1` | step requires an attachment at execution |
| Execution type | `tcsteps.execution_type` | manual / automated |
| Preconditions | non-blank `tcversions.preconditions` | execution prerequisites recorded |
| Suite | recursive `nodes_hierarchy` tree | suite path, node types 2 = suite / 3 = case |

## Readiness bands

Each test case is assigned to exactly one band (worst first):

| Band | Rule |
|---|---|
| `no_steps` | 0 active steps |
| `empty` | no step has a non-blank action |
| `partial` | some step lacks an action or expected result, or numbering is not sequential |
| `ready` | every active step has action + expected result and numbering is sequential |

## Project verdict

Computed over the whole selected scope (project or suite subtree):

| Verdict | Rule |
|---|---|
| `no_data` | 0 test cases in scope |
| `empty` | 0 ready cases |
| `at_risk` | ready rate < 50 % |
| `watch` | ready rate < 80 % or any numbering issue |
| `healthy` | otherwise |

## Project KPIs

16 cards: test cases, ready, partial, empty actions, no steps, ready rate,
active steps, steps with action, steps with expected result, complete steps,
action coverage, expected-result coverage, with preconditions, numbering issues,
mandatory uploads and inactive steps.

## Filters

- **Suite** narrows the whole scope — KPIs, verdict, suite catalogue **and** the table.
- **Readiness band** and **search** (case name or id) narrow **only** the main
  table, so the KPI tiles and verdict keep describing the selected scope.

## Detail drill-down

The per-case accessible modal shows the case summary, preconditions, active
steps of the latest version (`#`, actions, expected results, execution type,
upload flag) and the design version history. For a case with a numbering gap,
the step numbers appear exactly as stored so the gap is visible.

## Access control

The BFF enforces session auth, the shared same-origin guard and `mgt_view_tc`
on the **addressed** project *before* resolving it, so a user without the right
gets `403 no_right` with no existence oracle; denials are logged at AUDIT. Error
states (`400`, `401`, `403`, `404`, `405`) are localized cards with Export CSV
disabled. Exports are guarded UTF-8 CSV (BOM, `;` separator, formula guard).

## Files

- `gui/templates/testcases/tcStepReadiness.html` — Dashio screen, DataTables,
  accessible per-case detail modal, guarded CSV blob download, `TLi18n`.
- `api/tcstepreadiness/index.php` — REST BFF (`init`, `report`, `detail`, `csv`;
  `GET|HEAD` only).
- `gui/templates/i18n/*.json` — `tsr.*` (111 keys) + `footers.tcStepReadiness`
  in all 10 bundles (`bash ai/verify_i18n_coverage.sh` PASS 9/9, 16991 keys).
- `locale/*/strings.txt` — `$TLS_href_tc_step_readiness` × 19 server locales.
- Wired through `api/aside/index.php` and `$actions->tcStepReadiness` in
  `lib/functions/common.php`.

## Verification

Suite `Issue #2197` = 18/18 PASS (browser EN/RO, suite/band/search filters,
detail modal, CSV, 400/401/403/404/405 BFF contract, role-3 denial AUDIT trail,
Event Viewer clean). Screenshots: normal EN, detail modal and normal RO.
