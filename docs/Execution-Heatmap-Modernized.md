# Test Plan Execution Heatmap (`executionHeatmap`) — Modernized

Refs: **#2144**.

`executionHeatmap` is a net-new 2.0.1 read-only test-plan report. TestLink 1.9.20
only offered a flat execution list, so the manager question "when is this plan
actually being executed?" had no answer. The report buckets every execution of
one test plan into a **weekday × hour** matrix over a trailing window and lets
the user drill into any bucket.

## What it does

- **Window**: last 7 / 14 / 30 / 90 / 180 / 365 days (default 30).
- **Scope filters**: build and platform (platform `0` executions apply to all
  platforms).
- **Heatmap**: 7 weekday rows × 24 hour columns, intensity levels 0–4 relative
  to the peak cell; every cell is clickable and opens a bucket detail modal.
- **Weekday totals**: executions / passed / failed / blocked per weekday.
- **KPIs**: executions, passed, failed, blocked, pass rate, active days, active
  testers, average per day, peak cell, busiest weekday, busiest hour.
- **Plan verdict**: `no_data`, `spiky`, `heavy`, `balanced`, `quiet`.
- **CSV**: localized headers, BOM, `;` separator and formula-injection guard.
- **State cards**: localized 400 / 401 / 403 / 404 / 405 responses.

## Files

- **Modern UI**: `gui/templates/results/executionHeatmap.html` — standalone
  Dashio page (teal header + locale switcher, dark toolbar, KPI strip, verdict
  banner, clickable 7×24 heatmap, weekday totals, bucket modal, CSV export).
- **BFF**: `api/executionheatmap/index.php` — `GET|HEAD ?action=init|report|detail|csv`
  (`tplan_id`, optional `tproject_id`, `build_id`, `platform_id`, `window`,
  `bucket=D:H`, `locale`). Session auth, `bffSameOriginGuard`,
  `bffEnforceSession`, `Cache-Control: no-store`.
- **Security**: the plan is resolved first and `testplan_metrics` is checked on
  the **owning** project before the client `tproject_id` assertion; denials are
  written to the audit log. Machine error codes: `invalid_request`,
  `not_authenticated`, `no_right`, `tplan_not_found`, `project_mismatch`,
  `method_not_allowed`.
- **Entry point**: Reports launcher and ASIDE *Test Plan → Execution Heatmap*,
  also reachable with `?tproject_id=P&tplan_id=T[&locale=ro]`.
- **Wiring**: `cfg/reports.cfg.php` (`execution_heatmap`), `api/aside/index.php`,
  `api/resultsnav/index.php`, `$actions->executionHeatmap`.

## i18n

`ehm.*` (71 keys) + `footers.executionHeatmap` in all **10** client bundles;
`$TLS_link_report_execution_heatmap` in all **19** server locales.
`ai/verify_i18n_coverage.sh` → 9/9 bundles, 0 missing.

## Verification

Re-runnable fixture `tmp/fixtures_2144.php` creates project `EHM2144`, plan
`EHM Plan`, one suite, four cases, two builds and 30 executions across the last
30 days (plus a `ehmnorights` role-3 user).

- Browser-verified EN/RO: default heatmap, weekday totals, bucket modal, build
  filter (30 → 19 executions), window filter (30 days → 10 executions), CSV,
  no-right 403 card, and the 400/404/405 contract.
- Console clean apart from deliberate negative probes; Event Viewer 0 new
  Error/Warning.
- Suite recorded in `tmp/TLU_Test_Cases.md` as **Issue #2144**; clobber gate
  34 PASS / 0 FAIL.

## Screenshots

![Execution Heatmap normal state](screenshots/issue-2144-executionheatmap-normal.png)

![Bucket detail modal](screenshots/issue-2144-executionheatmap-detail.png)

![Romanian locale](screenshots/issue-2144-executionheatmap-ro.png)

![No-permission state card (403)](screenshots/issue-2144-executionheatmap-norights.png)
