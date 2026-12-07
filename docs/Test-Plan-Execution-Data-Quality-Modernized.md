# Test Plan Execution Data Quality (executionDataQuality)

Modernized screen for issue [#2161](https://github.com/sebiboga/testlink-upgraded/issues/2161) in TestLink 2.0.1.

- Screen: `gui/templates/results/executionDataQuality.html`
- BFF: `api/executiondataquality/index.php`
- Rights: `testplan_metrics` on the owning test project (read-only)
- API: `GET|HEAD ?action=init&tplan_id=N[&tproject_id=P]`,
  `GET|HEAD ?action=report&tplan_id=N[&tproject_id=P][&build_id=B][&platform_id=PL]`
- Fixture: `tmp/fixtures_2161.php`
- Test suite: `Issue #2161` in `tmp/TLU_Test_Cases.md`

## Why a new report

TestLink 1.9.20 can list executions and report on results, but it never answers whether the execution history of a plan is internally consistent. Failed migrations, deleted builds/platforms, unlinked versions and manual DB fixes leave executions that point at versions no longer assigned to the plan, at builds or platforms that no longer belong to the owning project, at testers that no longer exist, at unknown statuses, or at timestamps in the future. This 2.0.1 report audits every execution row of the plan and surfaces exactly those anomalies.

## Screen

- Toolbar: Build and Platform pickers, Refresh, Export CSV, Close.
- Report context panel: test project, test plan, selected build/platform.
- Plan verdict banner (`clean` / `watch` / `at_risk`).
- 12 KPI cards: scanned executions, clean, flagged, anomaly rate, high and medium severity, plus one counter per anomaly type (unassigned versions, orphan builds, orphan platforms, unknown testers, invalid status, future timestamps).
- Searchable/sortable DataTable of only the flagged executions (execution id, date, test case, external id, version, build, platform, tester, status, issues, severity).
- Localized 400/401/403/404/405 state cards and an EN/RO-aware `TLi18n` locale switcher.

## Semantics

- The unit is an execution row of the addressed test plan (`executions.testplan_id`).
- The build and platform filters narrow the scanned executions; the summary always describes the same scope. The pickers only offer values known to the owning project, so a foreign id cannot be selected to hide an orphan.
- Per execution the audit checks:
  - `unassigned_version` — no `testplan_tcversions` link for `(plan, tcversion_id)` that applies to the execution's platform (a `platform_id=0` link applies to every platform).
  - `orphan_build` — `build_id > 0` and no build row in the owning project.
  - `orphan_platform` — `platform_id > 0` and no platform row in the owning project.
  - `unknown_tester` — empty/zero tester id or no matching `users` row.
  - `invalid_status` — status is not one of `p`, `f`, `b`, `n`.
  - `future_timestamp` — `execution_ts` later than now + 5 minutes (also unparseable timestamps).
- Severity: high for the reference/status breaks (`unassigned_version`, `orphan_build`, `orphan_platform`, `invalid_status`), medium for `unknown_tester` and `future_timestamp`.
- Plan verdict: `clean` with no flagged executions, `watch` when at most 5% are flagged, `at_risk` above 5%.
- A scan is capped at 20000 executions and at most 2000 flagged rows are returned; the client shows a truncation notice when the cap is hit.
- `tproject_id` is asserted against the plan's owning project only after the plan is resolved and `testplan_metrics` is checked on that owner, so foreign-project probes cannot enumerate plans. Denials are written to AUDIT.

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

Security: `bffSameOriginGuard()` + `bffEnforceSession()`; denials are logged at AUDIT; responses carry `nosniff` and `Cache-Control: no-store`. CSV cells starting with `=`, `+`, `-` or `@` are prefixed with an apostrophe.

## Wiring

- `cfg/reports.cfg.php` — `execution_data_quality`
- `api/aside/index.php` — Reports entry for `executionDataQuality.html`
- `api/resultsnav/index.php` — `execution_data_quality` map row
- `lib/functions/common.php` — `$actions->executionDataQuality`
- `gui/templates/i18n/*.json` — `edq.*` (71) + `footers.executionDataQuality` in all 10 bundles (`ai/verify_i18n_coverage.sh`: 9/9 PASS)
- `locale/*/strings.txt` — `$TLS_link_report_execution_data_quality` (19 locales)

## Verification

- Browser: default report (9 scanned / 2 clean / 7 flagged / 77.8% / 5 high / 2 medium / `at_risk`, 7 flagged rows), build filter `EDQ-Build-1` (8 scanned / 6 flagged, orphan builds 0), build+platform filter (6 scanned / 2 clean / 4 flagged / 66.7%), CSV download (EN and RO, localized, guarded), Romanian locale switch, no-right Access denied card, anonymous/invalid/not-found API paths.
- Machine: full 200/400/401/403/404/405 contract, anonymous/same-origin/method proofs, `TLU_REQUIRE_SUITE="Issue #2161"` gate PASS, i18n gate 9/9, PHP/JSON syntax, Event Viewer with only AUDIT rows (no new Error/Warning).
- Fix during testing: the report must read `executions.tester_id` (the legacy column is `tester_id`, not `user_id`); the query aliases it to `user_id`.

## Files

- `gui/templates/results/executionDataQuality.html`
- `api/executiondataquality/index.php`
- `cfg/reports.cfg.php`, `api/aside/index.php`, `api/resultsnav/index.php`, `lib/functions/common.php`
- `gui/templates/i18n/*.json`, `locale/*/strings.txt`
- `tmp/fixtures_2161.php`, `tmp/TLU_Test_Cases.md`

## Screenshots

- `docs/screenshots/executionDataQuality-normal.png`
- `docs/screenshots/executionDataQuality-filtered.png`
- `docs/screenshots/executionDataQuality-noright.png`
- `docs/screenshots/executionDataQuality-locale-ro.png`
