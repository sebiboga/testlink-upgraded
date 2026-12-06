# Test Plan Execution Duration Distribution (durationDistribution)

Modernized screen for issue [#2160](https://github.com/sebiboga/testlink-upgraded/issues/2160) in TestLink 2.0.1.

- Screen: `gui/templates/results/durationDistribution.html`
- BFF: `api/durationdistribution/index.php`
- Rights: `testplan_metrics` on the owning test project (read-only)
- API: `GET|HEAD ?action=init&tplan_id=N[&tproject_id=P]`,
  `GET|HEAD ?action=report&tplan_id=N[&tproject_id=P][&build_id=B][&platform_id=PL][&status=all|p|f|b]`,
  `GET|HEAD ?action=detail&tplan_id=N&bucket=K[&tproject_id=P][&build_id=B][&platform_id=PL][&status=S]`,
  `GET|HEAD ?action=csv&tplan_id=N[&tproject_id=P][&build_id=B][&platform_id=PL][&status=S][&locale=LL]`
- Fixture: `tmp/fixtures_2160.php`
- Test suite: `Issue #2160` in `tmp/TLU_Test_Cases.md`

## Why a new report

TestLink 1.9.20 recorded an execution duration, but only exposed it one execution popup at a time. It could not answer how long a plan's executions actually take, how many executions carry no duration at all, or which interval holds the bulk of the work. This 2.0.1 report reads the plan's recorded `executions.execution_duration` minutes and builds a duration distribution plus a per-tester breakdown.

## Screen

- Toolbar: Build, Platform and Result pickers, Refresh, Export CSV, Close.
- Report context panel: test project, test plan, selected build/platform/result.
- Plan verdict banner (`no_data` / `untimed` / `fast` / `normal` / `slow` / `extreme`).
- 12 KPI cards: executions, timed, untimed, total, average, median, p90, p95, maximum, testers, test cases, builds.
- Duration buckets table (`untimed` / `<1 min` / `1–5` / `5–15` / `15–30` / `30–60` / `over 60 min`) with execution count, share and observed min–max range; each row opens a detail modal.
- Searchable/sortable per-tester DataTable (tester, login, executions, timed, total minutes, average, maximum).
- A per-bucket detail modal with test case, build, platform, tester, result, duration, executed-on and notes evidence.
- CSV export with UTF-8 BOM, `;` separator, localized headers and formula-injection guard.
- Localized 400/401/403/404/405 state cards and an EN/RO-aware `TLi18n` locale switcher.

## Semantics

- The unit is an execution of the addressed test plan. An execution is in scope only when its `tcversion_id` is linked to the plan through `testplan_tcversions`; a `platform_id=0` link covers every platform, a named-platform link covers only that platform.
- Build and platform filters narrow the executions before the summary is computed, so KPI cards, buckets and the tester table always describe the same scope.
- Buckets by recorded minutes: `untimed` (NULL), `lt1` (<1), `m1_5` (1–5), `m5_15` (5–15), `m15_30` (15–30), `m30_60` (30–60), `gt60` (≥60).
- Statistics are computed over timed executions only: total, average, median, p90, p95, maximum. Untimed executions are counted separately so duration coverage is explicit.
- Plan verdict: `no_data` with no executions, `untimed` when executions exist but none is timed, `fast`/`normal`/`slow`/`extreme` by p90 (<5 / <15 / <60 / ≥60 minutes).
- `tproject_id` is asserted against the plan's owning project only after the plan is resolved and `testplan_metrics` is checked on that owner, so foreign-project probes cannot enumerate plans. Denials are written to AUDIT.

## API contract

| Case | HTTP | Code |
| --- | --- | --- |
| `GET\|HEAD` success | 200 | `ok` |
| Unknown action, invalid plan/build/platform/status/bucket | 400 | `invalid_request` |
| Anonymous / expired session | 401 | `not_authenticated` / `session_expired` |
| Missing `testplan_metrics` right | 403 | `no_right` (AUDIT) |
| Unknown plan, wrong project, empty scope | 404 | `tplan_not_found` / `project_mismatch` / `no_data` |
| Non GET/HEAD | 405 | `method_not_allowed` (`Allow: GET, HEAD`) |
| Cross-origin write attempt | 403 | same-origin guard denial |

Security: `bffSameOriginGuard()` + `bffEnforceSession()`; denials are logged at AUDIT; responses carry `nosniff` and `Cache-Control: no-store`. CSV cells starting with `=`, `+`, `-` or `@` are prefixed with an apostrophe.

## Wiring

- `cfg/reports.cfg.php` — `duration_distribution`
- `api/aside/index.php` — Reports entry for `durationDistribution.html`
- `api/resultsnav/index.php` — `duration_distribution` map row
- `lib/functions/common.php` — `$actions->durationDistribution`
- `gui/templates/i18n/*.json` — `dud.*` + `footers.durationDistribution` in all 10 bundles (`ai/verify_i18n_coverage.sh`: 9/9 PASS)
- `locale/*/strings.txt` — `$TLS_link_report_duration_distribution` (19 locales)

## Verification

- Browser: default report (23 executions / 18 timed / 5 untimed / 516.6 total min / 28.7 avg / 14 median / p90 90 / p95 130 / max 130 / 2 testers / 6 cases / 2 builds), `extreme` verdict, all seven bucket rows, per-bucket detail modal (3 executions), build+platform+result filters (`2` executions, `normal` verdict), per-tester DataTable, CSV download, Romanian locale switch and the footer locale switcher.
- Machine: full 200/400/401/403/404/405 contract, anonymous/same-origin/method proofs, `TLU_REQUIRE_SUITE="Issue #2160"` gate PASS, i18n gate 9/9, PHP/JSON syntax, Event Viewer with only AUDIT rows (no new Error/Warning).
- Fix during testing: the tester table header rendered the raw `dud.colExecutions` key; the key was added to all 10 bundles.

## Files

- `gui/templates/results/durationDistribution.html`
- `api/durationdistribution/index.php`
- `cfg/reports.cfg.php`, `api/aside/index.php`, `api/resultsnav/index.php`, `lib/functions/common.php`
- `gui/templates/i18n/*.json`, `locale/*/strings.txt`
- `tmp/fixtures_2160.php`, `tmp/TLU_Test_Cases.md`

## Screenshots

- `docs/screenshots/durationDistribution-normal.png`
- `docs/screenshots/durationDistribution-detail.png`
- `docs/screenshots/durationDistribution-locale-ro.png`
