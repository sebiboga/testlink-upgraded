# Test Plan Suite x Tester Execution Matrix (`suiteTesterMatrix`) — Modernized

Refs: **#2149**.

`suiteTesterMatrix` is a net-new 2.0.1 read-only test-plan report. 1.9.20 can
show "who is assigned what" (`testerWorkload`) or cross testers with one
build/platform (`testerBuildMatrix`, `testerPlatformMatrix`), but it never cross
every **test suite** against every **tester** at a glance. This report closes
the last gap of the matrix family (build, platform, tester × build, tester ×
platform, suite × build and suite × platform already existed).

## What it does

- **Rows**: the DIRECT PARENT test suite of each test case of the plan.
- **Columns**: every tester with an ACTIVE test-case execution assignment
  (`user_assignments.type = 1`, status not in `(2,3)`, `user_id > 0`) plus an
  explicit **Unassigned** bucket for links no active tester owns.
- **Unit**: a plan test-case link (`testplan_tcversions` row). A link assigned
  with `platform_id = 0` applies to every platform.
- **Current status**: the latest execution (`MAX(executions.id)`) for the
  `(platform, test-case version)` pair across all plan builds, optionally
  narrowed to one build and/or platform.
- **Cell**: assignment/execution/pass/fail/blocked/not-run counts, coverage
  percentage and intensity; clickable to open the test cases behind it.
- **Row totals**: computed over the UNION of the suite's links so a link shared
  by several testers is never double counted.
- **KPIs**: suites, testers, assignments, distinct cases, executed, passed,
  failed, blocked, not run, coverage, pass rate, unassigned.
- **Plan verdict**: `no_data`, `not_started`, `in_progress`, `complete`.
- **CSV**: localized headers, UTF-8 BOM, `;` separator and formula-injection
  guard, with summary / per-suite / per-tester / matrix sections.
- **State cards**: localized 400 / 401 / 403 / 404 / 405 responses.

## Files

- **Modern UI**: `gui/templates/results/suiteTesterMatrix.html` — standalone
  Dashio page (teal header + locale switcher, dark toolbar with project, plan,
  build and platform selects, 12 KPI cards, verdict banner, sticky suite ×
  tester matrix, cell detail modal, per-suite and per-tester DataTables, CSV).
- **BFF**: `api/suitetestermatrix/index.php` — `GET|HEAD ?action=projects|init|report|detail`
  (`tproject_id`, `tplan_id`, optional `build_id`, `platform_id`, `suite_id`,
  `user_id`). Session auth, `bffSameOriginGuard`, `bffEnforceSession`,
  `Cache-Control: no-store`.
- **Security**: the plan is resolved first and `testplan_metrics` is checked on
  the **owning** project before the client `tproject_id` assertion; denials are
  written to the audit log. Machine error codes: `invalid_request`,
  `unknown_action`, `not_authenticated`, `no_right`, `tplan_not_found`,
  `project_mismatch`, `suite_not_found`, `method_not_allowed`.
- **Entry point**: Reports launcher and ASIDE *Test Plan → Suite x Tester
  Matrix*, also reachable with `?tproject_id=P&tplan_id=T[&locale=ro]`.
- **Wiring**: `cfg/reports.cfg.php` (`suite_tester_matrix`),
  `api/aside/index.php`, `api/resultsnav/index.php`,
  `$actions->suiteTesterMatrix`.

## i18n

`stm.*` (100 keys) + `footers.suiteTesterMatrix` in all **10** client bundles;
`$TLS_link_report_suite_tester_matrix` in all **19** server locales.
`ai/verify_i18n_coverage.sh` → 9/9 bundles, 0 missing.

## Verification

Re-runnable fixture `tmp/fixtures_2149.php` creates project `STM2149`, plan
`STM Plan`, two suites, five cases, two platforms, two builds, testers
`stmtester1`/`stmtester2`, six active assignments, one unassigned link and
mixed latest executions (including a rerun that supersedes an earlier result).

- Browser-verified EN/RO: default matrix, per-cell coverage and fractions,
  Alpha/tester1 detail modal (rerun status wins), build + platform re-scoping,
  CSV export, and the 400/401/404/405 contract.
- Console clean apart from deliberate negative probes; Event Viewer 0 new
  Error/Warning.
- Suite recorded in `tmp/TLU_Test_Cases.md` as **Issue #2149**; clobber gate
  34 PASS / 0 FAIL.

## Defects found and fixed during the browser pass

- `builds` is keyed by `testproject_id` (not `testplan_id`) — the init/report
  queries and the build vocabulary were corrected.
- Test-case parent resolution must go through the `nodes_hierarchy` version row
  (`tcversions.id` → version node → `parent_id`) because `tcversions` has no
  `parent_id`.
- `stmFinish()` returns the finished totals; cell totals were not reassigned,
  so every matrix cell rendered `0.0%` coverage. Fixed by assigning the return
  value before appending the cell.
