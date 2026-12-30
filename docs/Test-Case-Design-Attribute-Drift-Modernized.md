# Test Case Design Attribute Drift — Modernized

**Issue:** #2208  
**Screen:** `gui/templates/testcases/tcAttributeDrift.html` (Dashio, standalone)  
**BFF:** `api/tcattributedrift/index.php` (`init`/`report`/`detail`/`csv`, `GET|HEAD`)  
**ASIDE:** Test Case Design → Design Attribute Drift (`tcAttributeDrift`)  
**Code:** `lib/functions/common.php` `$actions->tcAttributeDrift`, `api/aside/index.php`

## Purpose
Net-new read-only project report comparing the latest design importance, urgency and execution type of every test case against the union of values seen in earlier design versions, surfacing priority downgrades/upgrades and execution-type changes.

TestLink 1.9.20 stores `importance` and `execution_type` on `tcversions` but has no `tcversions.urgency` column: urgency is assigned per version on `testplan_tcversions`. The BFF reconstructs urgency per tcversion as `MAX(testplan_tcversions.urgency)` across the addressed project's plans (0 when unassigned), matching planUrgency's max rule.

## Bands / verdicts
- **Bands (5):** `downgraded` (importance or urgency lowered), `upgraded` (importance or urgency raised), `type_changed` (execution type changed without priority change), `stable`, `single` (no earlier design version → zero drift).
- **Verdicts (4):** `no_data`, `at_risk` (downgrades present), `improving` (upgrades/type changes present), `stable`.

## KPIs (16)
Cases, versions, multi-version cases, single version, drift cases, drift rate, downgraded, type changed, upgraded, stable, importance changed, urgency changed, execution type changed, automated, automation rate, high importance.

## Filters / UI
- Project selector (GET deep-link `?tproject_id=`), suite path, band, attribute (`importance`/`urgency`/`execution_type`), search (name/id/summary); all deep-linkable via URL.
- 11-column DataTable with per-version change summary and band badge.
- Accessible per-version history modal (version number, latest marker, importance, urgency, execution type) with Escape/Close and focus restore.
- Guarded UTF-8 CSV (BOM + `;` + formula guard), Refresh, locale switcher (TLi18n).

## Security / contract
- `bffSameOriginGuard()` + `bffEnforceSession()`; `mgt_view_tc` checked on the ADDRESSED project **before** resolution (#1697 no-oracle), denials AUDIT.
- Localized 400/401/403/404/405 state cards; `init`/`report`/`detail`/`csv` GET|HEAD only.

## i18n
`tcad.*` + `footers.tcAttributeDrift` in all 10 client bundles (gate 9/9, 18108 keys, 0 missing) + `$TLS_href_tc_attribute_drift` in 19 server locales.

## Verification
- Browser: EN/RO render, 6-row fixture covering all 5 bands, filters/deep links, history modal, empty state, Refresh, CSV export, console clean.
- BFF: 200 init/report/detail/csv, 401 unauth, 403 no-right, 404 unknown project/case, 405 POST, 400 bad parameters.
- Event Viewer: AUDIT only (no new Error/Warning).
- Suite: `Issue #2208` 16/16 PASS (`tmp/TLU_Test_Cases.md`).
- Fixed defects: #2211 (`tcversions.urgency` column missing → 500) and #2212 (`max()` on empty older-values set → 500), both in `f6de5cf38`.

## Screenshots
![Main report](screenshots/issue-2208-tcattributedrift-normal.png)
![History modal](screenshots/issue-2208-tcattributedrift-modal.png)
![Filtered report](screenshots/issue-2208-tcattributedrift-filtered.png)
![Romanian locale](screenshots/issue-2208-tcattributedrift-ro.png)
![No right state](screenshots/issue-2208-tcattributedrift-noright.png)
