# Test Case Cross-Plan Result Divergence (tcPlanDivergence) — Modernized

**Issue:** #2201 · **Area:** Test Case Design · **Kind:** net-new read-only project report

## What it answers

TestLink 1.9.20 shows execution results one test plan at a time, so a test
manager cannot see where the same test case behaves differently from one plan
to another. `tcPlanDivergence` compares the **latest execution result inside
every plan that assigns the latest design version** of each test case of the
addressed project, and flags cases whose verdicts disagree across plans.

## Evaluated fields

| Field | Source | Meaning |
|---|---|---|
| Latest design version | highest `tcversions.version`, then highest `tcversion_id` | one design unit per test case; older versions' executions never affect the row's band |
| Plan assignment | `testplan_tcversions` filtered to the project's `testplans` and latest versions | the set of plans in which the current design is pinned |
| Result inside a plan | latest `executions` row for that `(tcversion_id, testplan_id)` by `execution_ts, id` (across platforms) | one current verdict per plan |
| Result split | `executions.status` (`p`/`f`/`b`/`n`) | passed, failed, blocked, not run |
| Distinct outcomes | number of distinct non-unknown statuses among executed plans | >1 signals divergence |
| Latest result / age | newest execution across the case's plans, age in days vs DB `NOW()` | most recent verdict and staleness |
| Suite | recursive `nodes_hierarchy` CTE (`parent_id`, node types 2 = suite / 3 = case, depth cap 32) | suite path |

Rows are ranked worst-first (divergent → consistent_fail → single_plan →
consistent_blocked → no_result → consistent_pass → never), then by outcome count
and suite path.

## Divergence bands

Each test case is assigned to exactly one band:

| Band | Rule |
|---|---|
| `never` | 0 executed plans |
| `divergent` | >1 distinct status among executed plans |
| `single_plan` | exactly 1 executed plan and ≤1 assigned plan |
| `consistent_pass` | all executed plans passed |
| `consistent_fail` | all executed plans failed |
| `consistent_blocked` | all executed plans blocked |
| `no_result` | all executed plans are not run |

## Project verdict

Computed over the whole selected scope:

| Verdict | Rule |
|---|---|
| `no_data` | 0 test cases in scope |
| `divergent` | any `divergent` band case |
| `fail_spread` | any `consistent_fail` band case and no divergence |
| `unexecuted` | every case is `never` |
| `watch` | any never-executed or single-plan case |
| `healthy` | otherwise |

## Project KPIs

20 cards: cases, project plans, plans with evidence, assigned cases, executed
cases, never executed, divergent cases, divergence %, consistent pass/fail/
blocked, single plan, no result, assigned plan units, executed plan units,
passed/failed/blocked/not-run plans, and plan pass rate (`passed / executed`).

## Filters

- **Suite** narrows the whole scope — KPIs, verdict, suite catalogue **and** the table.
- **Plan**, **divergence band**, **latest result** and **search** (case name,
  external id, suite path, summary) narrow **only** the returned rows, so the
  KPI tiles and the verdict keep describing the selected scope.
- Initial `suite_id`, `plan_id`, `band`, `status` and `q` URL parameters are
  honoured on deep links.

## Detail drill-down

The per-case accessible modal (`inert` background, Escape/Close, focus return)
shows the case header (id, name, suite, version, band, distinct outcomes, latest
result), design summary, cross-plan metrics, the **result per test plan** table
(plan, latest result, build, platform, tester, timestamp), and the 20 newest
executions across all design versions (so stale-version runs remain visible as
history without altering the current band).

## Access control

The BFF enforces session auth, `bffSameOriginGuard()` and `mgt_view_tc` on the
**addressed** project *before* resolving it, so a user without the right gets
`403 no_right` with no project existence oracle; denials are logged at AUDIT.
Error states (`400`, `401`, `403`, `404`, `405`) are localized cards with Export
CSV disabled. Exports are guarded UTF-8 CSV (BOM, `;` separator, formula guard).

## Files

- `gui/templates/testcases/tcPlanDivergence.html` — Dashio screen, 20 KPIs,
  DataTables, accessible per-case detail modal, guarded CSV blob download, `TLi18n`.
- `api/tcplandivergence/index.php` — REST BFF (`init`, `report`, `detail`, `csv`;
  `GET|HEAD` only); builds and platforms are scoped by `testproject_id`.
- `gui/templates/i18n/*.json` — `tcpd.*` (132 keys) +
  `footers.tcPlanDivergence` in all 10 bundles
  (`bash ai/verify_i18n_coverage.sh` PASS 9/9, 17368 keys).
- `locale/*/strings.txt` — `$TLS_href_tc_plan_divergence` × 19 server locales.
- Wired through `api/aside/index.php` and
  `$actions->tcPlanDivergence` in `lib/functions/common.php`.

## Verification

Suite `Issue #2201` = 19/19 PASS (browser EN/RO, suite/plan/band/status/search
filters, deep links, detail modal, Refresh, Close, CSV with BOM/formula guard,
400/401/403/404/405 BFF contract, role-3 denial, Event Viewer clean).
