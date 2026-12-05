# Test Plan Tester Execution Throughput (`testerThroughput`) — Modernized

Refs: **#2158**.

`testerThroughput` is a net-new 2.0.1 read-only test-plan report. 1.9.20 can
show who is *assigned* to a plan (`testerWorkload`) and what the latest result
of a test case is, but it cannot answer "how much did each tester actually
execute, over time?". This report measures the execution output per tester:
first runs versus re-runs, the result split, active days and the average per
active day.

## What it does

- **Rows**: every tester that is assigned to the plan (active `user_assignments`
  of `type = 1`, excluding closed/completed rows) **or** executed something in
  scope. Unassigned "helper" testers are visible too, flagged with
  `assigned = 0`.
- **First run vs re-run**: executions in scope are ordered chronologically; the
  first execution of a `(tcversion_id, platform_id, build_id)` triple is a
  **first run**, every later execution of the same triple is a **re-run**. This
  keeps re-work visible independently of who did it.
- **Durations**: only executions carrying a positive `execution_duration` count
  toward the timed-duration statistics (the DB stores minutes).
- **Tester verdicts**:
  - `idle` — assigned but no execution in scope;
  - `low` — fewer than 5 executions or fewer than 2 executions per active day;
  - `steady` — at least 5 executions at 2–5 per active day;
  - `high` — at least 5 executions per active day.
- **Plan verdict**: `no_data` (no executions), `idle` (no active tester),
  `low` (< 2/day), `high` (≥ 5/day), otherwise `steady`.
- **KPIs (14 cards)**: testers, active testers, idle testers, executions, first
  runs, re-runs, re-run %, passed, failed, blocked, pass rate, active days,
  average per active day, peak day. The payload also carries `timed_pct`.
- **Filters**: build and platform; they re-scope both the executions and the
  assignments.
- **Table**: tester + login, assigned, executions, first runs, re-runs, re-run
  %, passed, failed, blocked, pass rate, active days, avg/day, peak day,
  average duration, last activity, verdict — sorted by executions.
- **Detail modal**: per-tester KPI strip plus a capped (200) execution history
  carrying resolved test case id/name, suite, version, build, platform, result,
  duration, first-run flag, timestamp and notes.
- **CSV**: localized headers, UTF-8 BOM, `;` separator and a
  formula-injection guard.
- **State cards**: localized 400 / 401 / 403 / 404 / 405 responses, including
  the no-right and not-found cases.

## Files

- **Modern UI**: `gui/templates/results/testerThroughput.html` — standalone
  Dashio page (teal header + locale switcher, dark toolbar with build/platform
  filters, Refresh/Export CSV/Apply/Close, 14 KPI cards, verdict banner,
  sortable/filterable DataTable, detail modal, CSV export).
- **BFF**: `api/testerthroughput/index.php` — `GET|HEAD ?action=init|report|detail|csv`
  (`tplan_id`, optional `tproject_id`, `build_id`, `platform_id`, `tester_id`
  for detail, `locale`). Session auth, `bffSameOriginGuard`,
  `bffEnforceSession`, `Cache-Control: no-store`.
- **Security**: the plan is resolved first and `testplan_metrics` is checked on
  the **owning** project before the client `tproject_id` assertion; denials are
  written at AUDIT. Machine error codes: `invalid_request`, `not_authenticated`,
  `no_right`, `tplan_not_found`, `project_mismatch`, `tester_not_found`,
  `method_not_allowed`.
- **Entry point**: Reports launcher and ASIDE *Test Plan → Tester Execution
  Throughput*, also reachable with `?tproject_id=P&tplan_id=T[&locale=ro]`.
- **Wiring**: `cfg/reports.cfg.php` (`tester_throughput`),
  `api/aside/index.php`, `api/resultsnav/index.php`, `$actions->testerThroughput`.

## i18n

`ttp.*` (106 keys) + `footers.testerThroughput` in all **10** client bundles;
`$TLS_link_report_tester_throughput` in all **19** server locales.
`ai/verify_i18n_coverage.sh` → 9/9 bundles, 0 missing.

## Verification

Re-runnable fixture `tmp/fixtures_2158.php` creates project `TTP2158`, plan
`TTP Plan`, one suite, seven cases, platforms `Chrome`/`Firefox`, builds
`TTP-Build-1`/`TTP-Build-2`, testers `ttphigh`/`ttpsteady`/`ttplow`/`ttpidle`,
viewer `ttpviewer`, 23 executions and 16 active assignments.

Report result: `verdict = steady`, summary `testers=5`, `active_testers=4`,
`idle_testers=1`, `executions=23`, `first_runs=11`, `re_runs=12`,
`rerun_pct=52.2`, `passed=15`, `failed=6`, `blocked=2`, `pass_rate=65.2`,
`active_days=5`, `avg_per_day=4.6`, `peak_count=6`, `timed_pct=100`. Per-tester
verdicts: `ttphigh` high (12 exec / 6 per day), `ttpsteady` steady (6 / 2),
`ttplow` low (3), `ttpidle` idle (0 exec, 3 assignments); `admin` is an
executor-only row with `assigned = 0`.

- Browser-verified EN/RO: default table, KPI strip, verdict banner,
  build + platform filter (7 executions, verdict `low`), detail modal (12 rows),
  CSV, language switch, and the 400/401/403/404 contract (anonymous 401,
  no-right 403, unknown plan 404, project mismatch 404, unknown tester 404).
- Console clean; Event Viewer 0 new Error/Warning.
- Suite recorded in `tmp/TLU_Test_Cases.md` as **Issue #2158** (2158.1–2158.11
  PASS); clobber gate enforced with `ai/verify_test_suites.sh`.
