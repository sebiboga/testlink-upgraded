# Test Plan Tester Diversity (Modernized)

Refs #2174.

## Scope

Read-only, plan-scoped report answering how many distinct testers executed each assigned test-case version/platform. Screen: `gui/templates/results/testerDiversity.html`; BFF: `api/testerdiversity/index.php`.

## What it shows

- Report context: test project, test plan, active build and platform filters.
- 11 KPI tiles: assignments, cases, executions, distinct testers, never run, single tester, two testers, diverse (3+), diversity %, pass rate and executions/tester.
- Verdict banner: `no_data`, `isolated`, `at_risk`, `watch` or `healthy`.
- 12-column DataTable: case, external id, suite path, version, platform, executions, testers, verdict, passed/failed/blocked, pass rate, last result, last run and a details action.
- Details modal: distinct testers with execution counts plus the execution history (newest 200) with tester, status, timestamp, build, platform and notes.
- Guarded localized UTF-8 CSV (`action=csv`, BOM, `;` separator, formula guard).

## Counting rules

- Assignments come from `testplan_tcversions`; executions come from `executions` for the resolved test plan.
- A platform filter keeps assignments and executions whose `platform_id` is `0` (all platforms) or the selected platform.
- A build filter applies to executions only; it never changes the assignment set.
- Per assignment, a tester is counted once when they produced at least one execution. Verdicts: `never_run` (0 executions), `single` (1 tester), `limited` (2 testers), `diverse` (3+ testers).
- Executions from inactive builds remain outside the build selector and are not silently counted as active-build evidence.

## Security / contracts

- Session auth (`bffEnforceSession`) and same-origin guard; GET/HEAD only, 405 for other verbs.
- `testplan_metrics` is checked on the **owning** project of the plan before the client-supplied `tproject_id` is honored; denials are written to the AUDIT event log.
- JSON errors: 400 `invalid_request`/`invalid_parameter`, 401 `not_authenticated`/`session_expired`, 403 `no_right`, 404 `tplan_not_found`/`project_mismatch`/`assignment_not_found`, 405 `method_not_allowed`.
- The screen redirects expired sessions to `login.php?note=expired&destination=...`.

## i18n

`tdv.*` (78 keys) and `footers.testerDiversity` are present in all 10 client bundles; `$TLS_link_report_tester_diversity` is present in all 19 server locales. Coverage gate passes 9/9. EN and RO browser runs verified with no raw keys.

## Verification

- Browser: normal render, details modal, build filter, platform filter, refresh, CSV, RO switch, no-right card, expired-session redirect, 404 state.
- API: init/report/detail/csv; 400/401/403/404/405 contracts; AUDIT-only Event Viewer result.
- Bugs found and fixed during testing: #2175 (raw i18n keys; `TLi18n.load()` missing) and #2176 (CSV remained disabled after details modal).
- Suite `Issue #2174` in `tmp/TLU_Test_Cases.md`: 16/16 PASS.
