# Test Case Lifecycle Status Drift — Modernized

**Issue:** #2213  
**Screen:** `gui/templates/testcases/tcStatusDrift.html` (Dashio, standalone)  
**BFF:** `api/tcstatusdrift/index.php` (`init`/`report`/`detail`/`csv`, `GET|HEAD`)  
**ASIDE:** Test Case Design → Lifecycle Status Drift (`tcStatusDrift`)  
**Code:** `lib/functions/common.php` `$actions->tcStatusDrift`, `api/aside/index.php`

## Purpose
Net-new read-only project report comparing the latest design version's lifecycle status (`tcversions.status`, 1 draft … 7 final) and `is_open` flag against the union of earlier design versions of every test case of the addressed project, surfacing promotions to Final, regressions to draft/rework/obsolete, closures, reopenings and other status churn that 1.9.20 could only inspect one version at a time.

A lifecycle state is `closed` when `is_open = 0`, otherwise the status key (`draft`, `ready_for_review`, `review_in_progress`, `rework`, `obsolete`, `future`, `final`, `unknown`).

## Bands / verdicts
- **Bands (8, in precedence order):** `closed` (latest closed after an earlier open), `reopened` (latest open after an earlier closed), `promoted` (latest `final` with no earlier `final`), `regressed` (latest in draft/rework/obsolete after an earlier mature status), `fluctuating` (>= 3 distinct states or > 1 state transition), `status_changed` (one earlier state, different from latest, exactly one transition), `stable`, `single` (one design version).
- **Verdicts (4):** `no_data`, `at_risk` (any regressed or reopened case), `watch` (any drift case), `stable`.

## KPIs (17)
Cases (suite scope), matching filters, design versions, status transitions, open latest, closed latest, final latest, drift cases, drift rate, promoted, regressed, closed, reopened, fluctuating, status changed, stable, single version.

## Filters / UI
- Project selector (GET deep-link `?tproject_id=`), suite path (recursive suite scope: narrows KPIs, verdict and table), band, latest status, search (external ID/name/suite/summary); all deep-linkable via URL (`suite_id`, `band`, `status`, `q`, `tcase_id`).
- 12-column DataTable (external ID, test case, suite path, latest version, versions, latest status, open?, lifecycle state, previous state, transitions, band, History button).
- Accessible per-case `Lifecycle history` modal listing every design version (version, latest marker, status, open?, lifecycle state, changed?, summary, modification timestamp) plus band/state/transition summary, with Escape/Close and focus restore.
- Guarded UTF-8 CSV (BOM + `;` + formula guard), Refresh, locale switcher (TLi18n).

## Security / contract
- `bffSameOriginGuard()` + `bffEnforceSession()`; `mgt_view_tc` checked on the ADDRESSED project **before** resolution (#1697 no-oracle), denials AUDIT.
- Localized 400/401/403/404/405 state cards; `init`/`report`/`detail`/`csv` GET|HEAD only.

## i18n
`tcsd.*` (115 keys) + `footers.tcStatusDrift` in all 10 client bundles (gate 9/9, 18224 keys, 0 missing) + `$TLS_href_tc_status_drift` in 19 server locales.

## Verification
- Browser: EN/RO render, 8-row fixture covering all 8 bands, deep-linked and interactive suite/band/status/search filters, lifecycle-history modal, empty state, Refresh, CSV export, no-right 403 card, console clean after the #2214 fix.
- BFF: 200 init/report/detail/csv/HEAD, 401 unauth, 403 no-right, 404 unknown project/case, 405 POST, 400 bad parameters.
- Event Viewer: AUDIT only (no new Error/Warning).
- Suite: `Issue #2213` 16/16 PASS (`tmp/TLU_Test_Cases.md`).
- Fixed defects: #2214 (404 on missing legacy `/third_party/font-awesome/css/font-awesome.min.css` → FA 6.5.1 CDN) and #2215 (inverted `status_changed` band condition → real open status changes were labelled `stable`).
