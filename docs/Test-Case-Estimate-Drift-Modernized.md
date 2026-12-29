# Test Case Execution Estimate Drift — Modernized

**Issue:** #2209  
**Screen:** `gui/templates/testcases/tcEstimateDrift.html` (Dashio, standalone)  
**BFF:** `api/tcestimatedrift/index.php` (`init`/`report`/`detail`/`csv`, `GET|HEAD`)  
**ASIDE:** Test Case Design → Execution Estimate Drift (`$TLS_href_tc_estimate_drift`)  
**Code:** `lib/functions/common.php` `$actions->tcEstimateDrift`, `api/aside/index.php`

## Purpose
Net-new read-only project report that compares the latest design execution estimate (`tcversions.estimated_exec_duration`) across design versions of every test case, to surface where estimates grew, shrank, fluctuated, were removed, were never set, or only appeared on the latest version.

## Bands / verdicts
- **Bands (7):** `increased`, `decreased`, `fluctuating`, `stable`, `no_estimate` (removed), `no_baseline` (newly estimated), `single` (single/no-history), plus never-estimated rows.
- **Verdicts (4):** `no_data`, `drift` (increased/fluctuating present), `watch` (decreased/removed/newly-estimated present), `stable`.

## KPIs (17)
Cases, latest estimate (sum), previous-estimate sum, delta sum, increased, decreased, fluctuating, stable, estimates removed, newly estimated, single version, never estimated, with estimate, increased sum, decreased sum, max increase, max decrease.

## Filters / UI
- Project selector (GET deep-link `?tproject_id=`), suite, band, direction (`up`/`down`/`flat`/`none`), search (name/id/summary).
- 12-column DataTable (case, suite, versions, latest/prev/delta/first/peak, band, direction, last change, detail).
- Accessible version-history modal (per-version estimate, delta, author, note) + CSV export.
- Refresh, locale switcher (TLi18n), CSRF same-origin, session guard.

## Security / contract
- `bffSameOriginGuard()` + `bffEnforceSession()`; `mgt_view_tc` checked on the ADDRESSED project **before** resolution (#1697 no-oracle), denials AUDIT.
- Localized 400/401/403/404/405 state cards; `init`/`report`/`detail`/`csv` GET|HEAD only.
- Guarded UTF-8 CSV (BOM + `;` + formula guard + UTF-8 scrub).

## i18n
`ted.*` + `footers.tcEstimateDrift` in all 10 client bundles (gate 9/9, 18108 keys) + `$TLS_href_tc_estimate_drift` in 19 server locales.

## Verification
- Browser: EN/RO render, 10-row fixture (all bands), history modal, CSV export, console clean.
- BFF: 200 init/report/csv, 200 view-only user, 401 unauth, 403 no-right, 404 unknown project, 405 POST, 400 bad tproject_id.
- Event Viewer: AUDIT only (no new Error/Warning).
- Suite: `Issue #2209` 13/13 PASS (`tmp/TLU_Test_Cases.md`).

## Screenshots
![Main report](screenshots/issue-2209-tcestimatedrift-main.png)
![History modal](screenshots/issue-2209-tcestimatedrift-modal.png)
![Romanian locale](screenshots/issue-2209-tcestimatedrift-ro.png)
