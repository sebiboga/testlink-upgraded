# Test Plan First Execution Latency (firstExecutionLatency)

Modernized screen for issue [#2163](https://github.com/sebiboga/testlink-upgraded/issues/2163) in TestLink 2.0.1.

- Screen: `gui/templates/results/firstExecutionLatency.html`
- BFF: `api/firstexecutionlatency/index.php`
- Rights: `testplan_metrics` on the owning test project (read-only)
- API: `GET|HEAD ?action=init&tplan_id=N[&tproject_id=P]`,
  `GET|HEAD ?action=report&tplan_id=N[&tproject_id=P][&build_id=B][&platform_id=PL]`
- Fixture: `tmp/fixtures_2163.php`
- Test suite: `Issue #2163` in `tmp/TLU_Test_Cases.md`

## Why a new report

TestLink 1.9.20 keeps the latest result of every test case but never answers how
long an assigned test waits before it is executed for the first time. A unit
that ran the same afternoon and one that has been sitting unexecuted for months
look the same in the usual reports. This 2.0.1 report measures, per assigned
`(test case version, platform)` link, the time between assignment and the first
execution and lists the units that have never run with their waiting age.

## Screen

- Toolbar: Build and Platform pickers, Refresh, Export CSV, Close.
- Report context panel: test project, test plan, selected build/platform.
- Plan verdict banner (`healthy` / `no_assignments` / `no_executions` / `watch` / `at_risk`).
- 12 KPI cards: assigned links, executed, never run (with share), same day,
  within a week, within a month, over a month, coverage %, average latency,
  maximum latency and the oldest waiting age.
- Searchable/sortable per-suite roll-up table (assigned, executed, never run,
  coverage %, average latency).
- Searchable/sortable main DataTable of one row per assigned unit (test case,
  external id, suite path, version, platform, assigned at, first execution,
  first tester, first build, first result, latency, bucket, waiting age, state).
- Localized 400/401/403/404/405 state cards and an EN/RO-aware `TLi18n` locale switcher.

## Semantics

- The unit is an assigned `(tcversion, platform)` link of the addressed test
  plan (`testplan_tcversions`). A `platform_id=0` link applies to any platform;
  a platform-scoped link only matches executions on that platform.
- Assignment time is `testplan_tcversions.creation_ts`. The first execution is
  the earliest `executions.execution_ts` of that tcversion whose platform
  matches the link (a `platform_id=0` link matches any execution platform).
- Executed units have latency `floor((first - assigned) / 86400)` days, clamped
  to `>= 0`, and are bucketed `same_day` (<= 1), `within_week` (2–7),
  `within_month` (8–30) and `over_month` (> 30).
- Units without a matching execution are `never`, carry a waiting age from the
  assignment to the DB `NOW()`, and are listed first.
- Plan verdict: `no_assignments` when nothing is assigned, `no_executions` when
  nothing ran, `at_risk` when there are never-run units or over-a-month units,
  `watch` when some units are still not executed, otherwise `healthy`.
- Build and platform filters narrow both the summary and the rows; the pickers
  only offer values of the owning project.
- `tproject_id` is asserted against the plan's owning project only after the
  plan is resolved and `testplan_metrics` is checked on that owner, so
  foreign-project probes cannot enumerate plans. Denials are written to AUDIT.

## API contract

| Case | HTTP | Code |
| --- | --- | --- |
| `GET\|HEAD` success | 200 | `ok` |
| Unknown action, missing/invalid plan/build/platform | 400 | `invalid_request` |
| Anonymous / expired session | 401 | `not_authenticated` / `session_expired` |
| Missing `testplan_metrics` right | 403 | `no_right` (AUDIT) |
| Unknown plan, wrong project | 404 | `tplan_not_found` / `project_mismatch` |
| Non GET/HEAD | 405 | `method_not_allowed` (`Allow: GET, HEAD`) |
| Cross-origin write attempt | 403 | same-origin guard denial |

Security: `bffSameOriginGuard()` + `bffEnforceSession()`; denials are logged at
AUDIT; responses carry `nosniff` and `Cache-Control: no-store`. CSV cells
starting with `=`, `+`, `-` or `@` are prefixed with an apostrophe.

## Wiring

- `cfg/reports.cfg.php` — `first_execution_latency`
- `api/aside/index.php` — Reports entry for `firstExecutionLatency.html`
- `api/resultsnav/index.php` — `first_execution_latency` map row
- `lib/functions/common.php` — `$actions->firstExecutionLatency`
- `gui/templates/i18n/*.json` — `fel.*` (81) + `footers.firstExecutionLatency`
  in all 10 bundles (`ai/verify_i18n_coverage.sh`: 9/9 PASS)
- `locale/*/strings.txt` — `$TLS_link_report_first_execution_latency` (19 locales)

## Verification

- Browser: default report (8 assigned / 5 executed / 3 never / 1 same day /
  2 within week / 1 within month / 1 over month / 62.5% / avg 11.4d / max 35d /
  oldest 90d / `at_risk`, 8 rows), platform filter `FEL-Firefox`
  (7 / 0 / 7, `no_executions`), platform filter `FEL-Chrome` (7 / 5 / 2,
  71.4%), CSV download (EN, BOM + `;` + formula guard, 14 headers + 8 rows),
  Romanian locale switch, empty plan (`no_assignments`), invalid plan error
  card, no-rights Access denied card, `Close` back to the dashboard.
- Machine: full 200/400/401/403/404/405 contract, `TLU_REQUIRE_SUITE="Issue #2163"`
  gate PASS, i18n gate 9/9, PHP/JSON syntax, Event Viewer with only AUDIT rows
  (no new Error/Warning).

## Files

- `gui/templates/results/firstExecutionLatency.html`
- `api/firstexecutionlatency/index.php`
- `cfg/reports.cfg.php`, `api/aside/index.php`, `api/resultsnav/index.php`, `lib/functions/common.php`
- `gui/templates/i18n/*.json`, `locale/*/strings.txt`
- `tmp/fixtures_2163.php`, `tmp/TLU_Test_Cases.md`
