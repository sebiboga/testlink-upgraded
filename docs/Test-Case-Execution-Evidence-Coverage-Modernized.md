# Test Case Execution Evidence Coverage (tcExecutionEvidence) — Modernized

**Issue:** #2199 · **Area:** Test Case Design · **Kind:** net-new read-only project report

## What it answers

TestLink 1.9.20 reports executions one test plan at a time. A test manager
cannot see, for the whole project, which test cases actually have accumulated
execution evidence across all plans, which were never run, which are stale, and
how much of the evidence sits on the latest design version.

`tcExecutionEvidence` profiles the **latest design version** of every test case
in the addressed project and aggregates **every execution of any design version
of that case across all test plans of the project**: total runs, latest-version
runs, distinct plans/builds/testers, passed/failed/blocked/not-run counts, pass
rate, latest result, first and last execution, age in days, staleness (>90 days
without a run) and an evidence band.

## Evaluated fields

| Field | Source | Meaning |
|---|---|---|
| Latest version | highest `tcversions.version`, then highest `tcversion_id` | one design unit per test case |
| Runs | `executions` joined through project `testplans` to any version of the case | all execution evidence in the project |
| Latest-version runs | runs whose `tcversion_id` equals the latest design version | evidence still valid for current design |
| Distinct plans / builds / testers | distinct `testplan_id`, `build_id`, `tester_id` across those runs | breadth of evidence |
| Result split | `executions.status` (`p`/`f`/`b`/`n`) | passed, failed, blocked, not run |
| First / last run | min / max `executions.execution_ts` | evidence window and age vs DB `NOW()` |
| Suite | recursive `nodes_hierarchy` tree | suite path, node types 2 = suite / 3 = case / 4 = version |

## Evidence bands

Each test case is assigned to exactly one band:

| Band | Rule |
|---|---|
| `never` | 0 executions |
| `single` | exactly 1 execution |
| `limited` | 2–4 runs, or ≥5 runs with only 1 plan and 1 tester |
| `established` | ≥5 runs with ≥2 plans or ≥2 testers (but not `broad`) |
| `broad` | ≥10 runs with ≥2 plans and ≥2 testers |

Rows are ranked worst-first (never → broad), then by run count and suite path.

## Project verdict

Computed over the whole selected scope (project or suite subtree):

| Verdict | Rule |
|---|---|
| `no_data` | 0 test cases in scope |
| `unexecuted` | no test case in scope has ever been executed |
| `at_risk` | never-executed rate ≥40 %, or pass rate <50 % |
| `watch` | any never, stale (>90 d), single-run or limited case |
| `healthy` | otherwise |

## Project KPIs

22 cards: cases, executed cases, never executed, never-executed %, total
executions, latest-version runs, avg runs/case, passed, failed, blocked, not run,
pass rate, project plans, plans with evidence, distinct builds, distinct testers,
stale/never cases and the five evidence band counts.

## Filters

- **Suite** narrows the whole scope — KPIs, verdict, suite catalogue **and** the table.
- **Evidence band**, **latest result** and **search** (case name, external id,
  suite path, summary) narrow **only** the returned rows, so KPI tiles and the
  verdict keep describing the selected scope.
- Initial `suite_id`, `band`, `status` and `q` URL parameters are honoured on
  deep links.

## Detail drill-down

The per-case accessible modal (`inert` background, Escape/Close, focus return)
shows the case header (id, name, suite, version, band, runs, pass %, latest
result), summary, the evidence breakdown (total/latest-version runs, distinct
plans/builds/testers, first/last execution, days since last run), the design
version history with per-version run counts and latest flag, and the 20 newest
executions (plan, build, platform, tester, status, timestamp).

## Access control

The BFF enforces session auth, the shared same-origin guard and `mgt_view_tc`
on the **addressed** project *before* resolving it, so a user without the right
gets `403 no_right` with no project existence oracle; denials are logged at
AUDIT. Error states (`400`, `401`, `403`, `404`, `405`) are localized cards with
Export CSV disabled. Exports are guarded UTF-8 CSV (BOM, `;` separator, formula
guard).

## Files

- `gui/templates/testcases/tcExecutionEvidence.html` — Dashio screen, 22 KPIs,
  DataTables, accessible per-case detail modal, guarded CSV blob download, `TLi18n`.
- `api/tcexecutionevidence/index.php` — REST BFF (`init`, `report`, `detail`,
  `csv`; `GET|HEAD` only); builds are scoped by `testproject_id`.
- `gui/templates/i18n/*.json` — `tcee.*` (135 keys) +
  `footers.tcExecutionEvidence` in all 10 bundles
  (`bash ai/verify_i18n_coverage.sh` PASS 9/9, 17235 keys).
- `locale/*/strings.txt` — `$TLS_href_tc_execution_evidence` × 19 server locales.
- Wired through `api/aside/index.php` and
  `$actions->tcExecutionEvidence` in `lib/functions/common.php`.

## Verification

Suite `Issue #2199` = 21/21 PASS (browser EN/RO, suite/band/status/search filters,
deep links, detail modal, Refresh, Close, CSV with BOM/formula guard,
400/401/403/404/405 BFF contract, role-3 denial, Event Viewer clean after bug
#2200 fix). Bug #2200 (nonexistent `b.testplan_id` column → HTTP 500) was filed
with `bug` label, fixed and auto-closed.
