# Test Plan Design Version Drift (versionDrift)

Refs #2177.

## What it does
Read-only Test Plan report that compares each assigned `(tcversion, platform)` link with the latest design version of the same test case. It flags drift when the plan is pinned behind the latest design version and shows execution evidence (runs on the pinned vs latest version).

## UI
- Dashio screen: `gui/templates/results/versionDrift.html`
- Context: test project / test plan / build / platform / verdict filter
- KPIs: assignments, test cases, drifting links, drift %, drift never retested, drift retested on latest, up to date, never run, pinned-version runs, latest-version runs, pass rate
- Verdict banner: `no_data` / `clean` / `watch` / `at_risk`
- Filters: build, platform, verdict (`all`, `drift_untested`, `drift_tested`, `current`, `never_run`)
- DataTable: test case, external ID, suite, pinned, latest, behind, pinned runs, latest runs, verdict, pass rate, last result, last execution, details
- Detail modal: pinned/latest versions, version list, execution evidence history
- CSV export (BOM, `;`, formula guard, localized headers)
- State cards: 400/401/403/404/405

## BFF
- `api/versiondrift/index.php`
- Actions: `init`, `report`, `detail`, `csv` (`GET|HEAD`)
- Security: session auth + `bffSameOriginGuard()` + `bffEnforceSession()`; resolves plan then checks `testplan_metrics` on the owning project before trusting client `tproject_id`; project mismatch returns opaque 404; denials audited.

## Wiring
- `cfg/reports.cfg.php` -> `version_drift`
- `api/aside/index.php` Reports entry `link_report_version_drift`
- `api/resultsnav/index.php` `version_drift`
- `$actions->versionDrift` in `lib/functions/common.php`

## i18n
- `vdf.*` + `footers.versionDrift` in all 10 `gui/templates/i18n/*.json` bundles
- `$TLS_link_report_version_drift` in all 19 `locale/*/strings.txt`

## Verification
- BFF contract smoke: init/report/detail/csv 200; 400/401/403/404/405 negative paths.
- Browser: normal report, detail modal, verdict filter, Romanian locale, no console errors.
- `bash ai/verify_i18n_coverage.sh` PASS (9/9 bundles).
- Suite: `tmp/TLU_Test_Cases.md` "Issue #2177" 10/10 PASS.

## Screenshots
- `docs/screenshots/issue-2177-versiondrift-normal.png`
- `docs/screenshots/issue-2177-versiondrift-modal.png`
- `docs/screenshots/issue-2177-versiondrift-filter.png`
- `docs/screenshots/issue-2177-versiondrift-ro.png`
