# Test Plan Cross-Tester Result Consistency (`testerConsistency`) — Modernized

Refs: **#2152**.

`testerConsistency` is a net-new 2.0.1 read-only test-plan report. 1.9.20 can
show the latest result of a test case, and the matrix reports show who executed
what, but none of them answers the review question "do two testers get the same
result for the same test case?". This report compares each tester's LATEST
result per assigned `(test case version, platform)` row and classifies the
disagreement.

## What it does

- **Rows**: every `testplan_tcversions` assignment of the plan, scoped by
  platform. A link assigned with `platform_id = 0` is a plan-wide assignment.
- **Unit of comparison**: an assigned test-case version on one platform.
- **Evidence**: for each tester who executed that row, only the LATEST
  execution (highest execution id/time) is used; older runs stay in the detail
  modal history.
- **Verdicts**:
  - `consistent_pass` — 2+ testers, every latest result is passed;
  - `consistent_fail` — 2+ testers, every latest result is failed;
  - `consistent_blocked` — 2+ testers, every latest result is blocked;
  - `divergent` — 2+ testers with at least two different latest results;
  - `single_tester` — exactly one tester has a result;
  - `never_run` — assigned but no execution in scope.
- **Plan verdict**: `no_data`, `divergent`, `single_tester`, `consistent`.
- **KPIs**: assigned rows, executed rows, rows with 2+ testers, divergent rows,
  consistent rows, single-tester rows, distinct testers, executions in scope,
  passed executions, divergence rate, agreement rate, never-run rows.
- **Filters**: build, platform and verdict. The KPI strip always describes the
  whole plan; the table narrows to the selected verdict.
- **Detail modal**: per-tester latest result plus a capped (200) execution
  history with tester names, build, platform, timestamp and notes.
- **CSV**: localized headers, UTF-8 BOM, `;` separator and a
  formula-injection guard.
- **State cards**: localized 400 / 401 / 403 / 404 / 405 responses, including
  the no-data and no-right cases.

## Files

- **Modern UI**: `gui/templates/results/testerConsistency.html` — standalone
  Dashio page (teal header + locale switcher, dark toolbar with plan/build/
  platform/verdict filters, 12 KPI cards, verdict banner, sortable/filterable
  DataTable, detail modal, CSV export).
- **BFF**: `api/testerconsistency/index.php` — `GET|HEAD ?action=init|report|detail|csv`
  (`tplan_id`, optional `tproject_id`, `build_id`, `platform_id`, `verdict`,
  `tcversion_id`/`platform_id` for detail, `locale`). Session auth,
  `bffSameOriginGuard`, `bffEnforceSession`, `Cache-Control: no-store`.
- **Security**: the plan is resolved first and `testplan_metrics` is checked on
  the **owning** project before the client `tproject_id` assertion; denials are
  written at AUDIT. Machine error codes: `invalid_request`, `unknown_action`,
  `not_authenticated`, `no_right`, `tplan_not_found`, `project_mismatch`,
  `test_case_not_found`, `method_not_allowed`.
- **Entry point**: Reports launcher and ASIDE *Test Plan → Tester Result
  Consistency*, also reachable with
  `?tproject_id=P&tplan_id=T[&locale=ro]`.
- **Wiring**: `cfg/reports.cfg.php` (`tester_consistency`),
  `api/aside/index.php`, `api/resultsnav/index.php`,
  `$actions->testerConsistency`.

## i18n

`tsc.*` (90 keys) + `footers.testerConsistency` in all **10** client bundles;
`$TLS_link_report_tester_consistency` in all **19** server locales.
`ai/verify_i18n_coverage.sh` → 9/9 bundles, 0 missing.

## Verification

Re-runnable fixture `tmp/fixtures_2152.php` creates project `TSC2152`, plan
`TSC Plan`, one suite, six cases, two platforms (`TSC Platform A/B`), two
builds, testers `tsc_tester_a`/`tsc_tester_b`, and 13 executions producing one
divergent row, two consistent-pass rows, one consistent-fail row, one
consistent-blocked row, one single-tester row and no never-run rows.

- Browser-verified EN/RO: default table, verdict filter, platform filter,
  detail modal (latest per tester + full history with tester names), CSV,
  refresh, close, and the 400/401/403/404/405 contract.
- Console clean apart from deliberate negative probes; Event Viewer 0 new
  Error/Warning.
- Suite recorded in `tmp/TLU_Test_Cases.md` as **Issue #2152**; clobber gate
  enforced with `ai/verify_test_suites.sh`.

## Defects found and fixed during the browser pass

- The execution-history table rendered raw tester ids (`#1`). The BFF now
  attaches `tester_name` to every evidence row and the modal renders the name,
  falling back to the id only when the user row is missing.
