# Test Plan Failure Retest Lag (retestLag)

Modernized screen for issue [#2162](https://github.com/sebiboga/testlink-upgraded/issues/2162) in TestLink 2.0.1.

- Screen: `gui/templates/results/retestLag.html`
- BFF: `api/retestlag/index.php`
- Rights: `testplan_metrics` on the owning test project (read-only)
- API: `GET|HEAD ?action=init&tplan_id=N[&tproject_id=P]`,
  `GET|HEAD ?action=report&tplan_id=N[&tproject_id=P][&build_id=B][&platform_id=PL]`
- Fixture: `tmp/fixtures_2162.php`
- Test suite: `Issue #2162` in `tmp/TLU_Test_Cases.md`

## Why a new report

TestLink 1.9.20 records every execution but never answers how long a failed
test case sits waiting for a passing retest. Teams only see individual
execution histories, so a failure that is "fixed at the next build" and one
that has been open for a month look the same. This 2.0.1 report measures, per
assigned `(test case version, platform)` unit, the time between a failure and
the first passing retest, and the age of failures that are still open.

## Screen

- Toolbar: Build and Platform pickers, Refresh, Export CSV, Close.
- Report context panel: test project, test plan, selected build/platform.
- Plan verdict banner (`clear` / `no_failures` / `watch` / `at_risk`).
- 10 KPI cards: failed links, retested, awaiting retest, overdue (> 30d),
  failed runs, retest rate, average retest lag, average open age, oldest open
  age, testers involved.
- Searchable/sortable per-suite roll-up table (failed links, retested, awaiting,
  overdue, retest %, average retest and open age).
- Searchable/sortable main DataTable of one row per failed unit (test case,
  external id, suite path, version, platform, failed/passed runs, latest status,
  last failure time and tester, retested at, retest lag, open age, state).
- Localized 400/401/403/404/405 state cards and an EN/RO-aware `TLi18n` locale switcher.

## Semantics

- The unit is an assigned `(tcversion, platform)` pair of the addressed test
  plan that has at least one failed execution. A `platform_id=0` link applies to
  every platform. Units without a failure are not part of the report.
- Per unit the report counts failed / passed / blocked runs, takes the latest
  failure timestamp and tester, and computes:
  - `retested` — a passing run exists after the latest failure; lag = days from
    the latest failure to the first later pass.
  - `awaiting` — no pass after the latest failure; open age = days from the
    latest failure to `NOW()` of the DB clock.
- A newer failure resets the retest clock, so a fail → pass → fail → pass history
  reports the lag of the most recent cycle.
- Open-age buckets: `recent` ≤ 7 days, `watch` 8–30 days, `overdue` > 30 days.
- Plan verdict: `no_failures` when nothing failed, `at_risk` when at least one
  failure is overdue or half of the failed units still await a retest, `watch`
  when any failure is in the watch bucket, otherwise `clear`.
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

- `cfg/reports.cfg.php` — `retest_lag`
- `api/aside/index.php` — Reports entry for `retestLag.html`
- `api/resultsnav/index.php` — `retest_lag` map row
- `lib/functions/common.php` — `$actions->retestLag`
- `gui/templates/i18n/*.json` — `rtl.*` (71) + `footers.retestLag` in all 10
  bundles (`ai/verify_i18n_coverage.sh`: 9/9 PASS)
- `locale/*/strings.txt` — `$TLS_link_report_retest_lag` (19 locales)

## Verification

- Browser: default report (7 failed units / 3 retested / 4 awaiting / 1 overdue /
  42.9% / avg lag 22.3d / avg open 16.5d / `at_risk`, 7 rows), platform filter
  `RTL-Web` (5 / 2 / 3 / 1 / 40%), CSV download (EN and RO, localized, guarded),
  Romanian locale switch, empty plan (`no_failures`), invalid plan error card,
  no-rights Access denied card, `Close` back to the dashboard.
- Machine: full 200/400/401/403/404/405 contract, anonymous same-origin/method
  proofs, `TLU_REQUIRE_SUITE="Issue #2162"` gate PASS, i18n gate 9/9, PHP/JSON
  syntax, Event Viewer with only AUDIT rows (no new Error/Warning).

## Files

- `gui/templates/results/retestLag.html`
- `api/retestlag/index.php`
- `cfg/reports.cfg.php`, `api/aside/index.php`, `api/resultsnav/index.php`, `lib/functions/common.php`
- `gui/templates/i18n/*.json`, `locale/*/strings.txt`
- `tmp/fixtures_2162.php`, `tmp/TLU_Test_Cases.md`

## Screenshots

- `docs/screenshots/issue-2162-retestlag-main.png`
- `docs/screenshots/issue-2162-retestlag-platform-filter.png`
- `docs/screenshots/issue-2162-retestlag-ro.png`
- `docs/screenshots/issue-2162-retestlag-empty.png`
- `docs/screenshots/issue-2162-retestlag-noright.png`
