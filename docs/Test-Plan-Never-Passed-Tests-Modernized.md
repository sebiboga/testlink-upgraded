# Test Plan Never-Passed Tests (`neverPassed`) — Modernized

Refs: **#2156**.

`neverPassed` is a net-new 2.0.1 read-only test-plan report. 1.9.20 can show
the latest result of a test case and the matrices show who executed what, but
none of them answers the release question "which assigned tests have never
produced a passing execution?". This report lists every assigned test that has
never passed in the current scope and classifies why.

## What it does

- **Rows**: every `testplan_tcversions` assignment of the plan, scoped by
  platform. A link assigned with `platform_id = 0` is a plan-wide assignment;
  when the same version also has a real named-platform row, the synthetic
  plan-wide row is dropped so the case is not double-counted.
- **Unit of classification**: an assigned test-case version on one platform.
- **Evidence**: all executions of that row in scope. A row that passed at
  least once is counted in the KPIs but is **not** listed as never-passed.
- **Row verdicts**:
  - `never_run` — assigned but no execution in scope;
  - `failed_only` — executions exist, all failed;
  - `blocked_only` — executions exist, all blocked;
  - `mixed_no_pass` — executions exist with both failed and blocked runs and
    no pass;
  - (`passed` — excluded from the table; counted as "passed at least once").
- **Plan verdict**: `no_data` (no assignments), `healthy` (every assigned row
  passed at least once), `at_risk` (at least one `failed_only` or
  `mixed_no_pass` row), `watch` (only `blocked_only`/`never_run` rows).
- **KPIs (12)**: assigned rows, passed at least once, never passed, never run,
  failed only, blocked only, mixed no pass, executions in scope, failed runs,
  blocked runs, distinct testers, never-run share.
- **Filters**: build, platform and verdict. The KPI strip always describes the
  whole plan; the table narrows to the selected verdict. Build/platform filters
  also re-scope the executions used to classify each row.
- **Table**: test case (external id + name + platform), suite path, version,
  runs, passed, failed, blocked, last status, last run timestamp, testers
  (latest result per tester), builds, platforms, verdict — worst-first
  (`mixed_no_pass` → `failed_only` → `blocked_only` → `never_run`, then most
  runs).
- **Detail modal**: per-tester latest result plus a capped (200) execution
  history with tester names, build, platform, timestamp and notes.
- **CSV**: localized headers, UTF-8 BOM, `;` separator and a
  formula-injection guard.
- **State cards**: localized 400 / 401 / 403 / 404 / 405 responses, including
  the no-data and no-right cases.

## Files

- **Modern UI**: `gui/templates/results/neverPassed.html` — standalone Dashio
  page (teal header + locale switcher, dark toolbar with build/platform/verdict
  filters, 12 KPI cards, verdict banner, sortable/filterable DataTable, detail
  modal, CSV export).
- **BFF**: `api/neverpassed/index.php` — `GET|HEAD ?action=init|report|detail|csv`
  (`tplan_id`, optional `tproject_id`, `build_id`, `platform_id`, `verdict`,
  `tcversion_id` + `consistency_platform_id` for detail, `locale`). Session
  auth, `bffSameOriginGuard`, `bffEnforceSession`, `Cache-Control: no-store`.
- **Security**: the plan is resolved first and `testplan_metrics` is checked on
  the **owning** project before the client `tproject_id` assertion; denials are
  written at AUDIT. Machine error codes: `invalid_request`, `unknown_action`,
  `not_authenticated`, `no_right`, `tplan_not_found`, `project_mismatch`,
  `test_case_not_found`, `method_not_allowed`. A detail request for a row that
  has passed is refused with `test_case_not_found`.
- **Entry point**: Reports launcher and ASIDE *Test Plan → Never-Passed Tests*,
  also reachable with `?tproject_id=P&tplan_id=T[&locale=ro]`.
- **Wiring**: `cfg/reports.cfg.php` (`never_passed`), `api/aside/index.php`,
  `api/resultsnav/index.php`, `$actions->neverPassed`.

## i18n

`nvp.*` (90 keys) + `footers.neverPassed` in all **10** client bundles;
`$TLS_link_report_never_passed` in all **19** server locales.
`ai/verify_i18n_coverage.sh` → 9/9 bundles, 0 missing.

## Verification

Re-runnable fixture `tmp/fixtures_2156.php` creates project `NVP2156`, plan
`NVP Plan`, one suite, six cases, platform `NVP-Chrome`, build `NVP-Build-1`, and
9 executions producing one `never_run`, two `failed_only`, one `blocked_only`,
one `mixed_no_pass` and one `eventually passed` row (the last case is assigned
with `platform_id = 0`). A second empty plan (id 22) covers the `no_data`
state.

Report result: `verdict = at_risk`, summary `assigned=6`,
`passed_at_least_once=1`, `never_passed=5`, `never_run=1`, `failed_only=2`,
`blocked_only=1`, `mixed_no_pass=1`, `executions=9`, `failed_runs=5`,
`blocked_runs=3`, `testers=1`, `never_run_pct=16.7`. The eventually-passed case
is counted but not listed.

- Browser-verified EN/RO: default table, verdict filter, detail modal (latest
  per tester + full history with tester names), CSV, refresh, close, empty plan
  `no_data`, and the 400/401/403/404/405 contract (anonymous 401, no-right 403,
  unknown plan 404, POST rejected before the GET-only action).
- Console clean apart from deliberate negative probes; Event Viewer 0 new
  Error/Warning.
- Suite recorded in `tmp/TLU_Test_Cases.md` as **Issue #2156** (2156.1–2156.10
  PASS); clobber gate enforced with `ai/verify_test_suites.sh`.

## Defects found and fixed during the browser pass

- **#2157** — when two executions of a row share the same `execution_ts`, the
  "latest status" column could show the earlier run. The BFF now relies on the
  executions arriving ordered by timestamp **and id**, so the last processed
  execution wins on a tie; verified with a failed + blocked run at the same
  timestamp (mixed row reports `blocked`).
