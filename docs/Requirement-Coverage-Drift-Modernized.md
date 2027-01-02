# Requirement Coverage Drift — Modernized

**Issue:** #2216 (pattern), #2221  
**Screen:** `gui/templates/requirements/reqCoverageDrift.html` (Dashio, standalone)  
**BFF:** `api/reqcoveragedrift/index.php` (`init`/`report`/`detail`/`csv`, `GET|HEAD`)  
**ASIDE:** Requirements Design → Requirement Coverage Drift (`reqCoverageDrift`)  
**Code:** `lib/functions/common.php` `$actions->reqCoverageDrift`, `api/aside/index.php`, `locale/*/strings.txt` `$TLS_href_req_coverage_drift`

## Purpose
Net-new read-only project report answering whether requirement–test-case links survived requirement and test-case revisions. For every requirement of the addressed project it compares the active links of the LATEST requirement version against archived requirement snapshots (`req_revisions`) and archived/lost test-case versions, exposing lost links, stale links (test case reversioned after linking), under-covered requirements (below `expected_coverage`), newly added links, stable links and single-link requirements. TestLink 1.9.20 had no equivalent report.

## Algorithm
- Requirement identity = `requirements.id`; latest version = highest `req_versions.version` / `id` (including `status`; drafts included).
- Requirement spec tree is resolved recursively from `nodes_hierarchy.parent_id` (because `req_specs` has no `parent_id` and `nodes_hierarchy.name` holds the spec title); `spec_path` shows the full ancestor chain.
- Active links = `req_coverage` rows joined to latest active `tcversions` (`is_active=1`, `version=latest`), status `open` (`1`) or `closed_by_exec` (`2`, still valid).
- Lost links = `req_coverage` rows whose `tcversion_id` belongs to an older (`status != latest`) or inactive test-case version, or whose status is `closed_by_new_tcversion` (`3`) / `closed_by_new_reqversion` (`4`).
- Stale links = active links whose `tcversion` is lower than the latest active `tcversion` of the linked test case (`is_stale=1`).
- `expected_coverage` comes from the latest `req_versions.expected_coverage` (fallback `req_revisions`); `effective_expected = max(1, expected_coverage)`; `coverage_pct = min(100, 100 * active_links / effective_expected)`.
- Archived requirement revisions = `req_revisions(parent_id = latest req_versions.id)` ordered by `revision`; `revisions` counts them.

## Bands / verdicts
- **Bands (7, precedence order):** `lost_all` (all historical links lost, 0 active), `lost_some` (active + lost), `stale` (stale active link), `uncovered` (0 active links), `added` (active link added since an archived revision), `single` (exactly 1 active link, no prior issues), `stable` (2+ active links, no drift).
- **Verdicts (4):** `no_data` (0 requirements), `lost` (any `lost_all` or `lost_some`), `watch` (any `stale`/`uncovered`/`added`), `stable`.

## KPIs (20)
Requirements in scope, filtered rows, specs (incl. children), active links, lost links, stale links, expected coverage, requirement revisions, under-covered, met coverage, coverage rate %, drift requirements, drift rate %, uncovered, lost all, lost some, stale, added, stable, single link.

## Filters / UI
- Project context via GET deep-link `?tproject_id=`; recursive spec scope (`spec_id`), band, requirement status (`status`), free-text search (`q`); all deep-linkable and reflected in the URL.
- DataTable with external ID, title, spec path, status, expected/active/lost/stale coverage, coverage %, revisions, band badge, modified timestamp and History button.
- Accessible per-requirement `Requirement link history` modal listing active/stale/lost link rows (`tcversion` vs `latest_tcversion`, link status), archived revision snapshots and band explanation, with Escape/Close and focus restore.
- Guarded UTF-8 CSV (BOM + `;` + formula guard), Refresh, reset, localized 400/401/403/404/405 state cards and locale switcher (TLi18n).

## Security / contract
- `bffSameOriginGuard()` + `bffEnforceSession()`; `mgt_view_req` checked on the ADDRESSED project **before** resolution (#1697 no-oracle), denials AUDIT-logged.
- `init`/`report`/`detail`/`csv` GET|HEAD only; 401 `not_authenticated`, 403 `no_right`, 404 `tproject_not_found` / `req_not_found`, 405 `method_not_allowed`, 400 `invalid_request` / `invalid_parameter`.

## i18n
`rcd.*` (121 keys) + `footers.reqCoverageDrift` in all 10 client bundles (gate 9/9, 18456 keys, 0 missing; Romanian fully translated) + `$TLS_href_req_coverage_drift` in 19 server locales.

## Verification
- Browser: EN/RO render, 8-requirement/3-spec fixture `tmp/fixtures_2221.php` covering all 7 bands (plus `=SUM(A1)` formula-guard requirement), interactive band+search filters, Reset, csv download, Refresh, History/detail modal, empty-project `no_data` state, no-right 403 card, console clean (only unrelated `Permissions policy violation: unload` warning).
- BFF: 200 init/report/detail/csv/HEAD, 401 unauth, 403 no-right, 404 unknown/deleted project and unknown req, 405 POST, 400 bad parameters.
- Event Viewer: AUDIT only (no new application Error/Warning).
- Suite: `Issue #2221` 24/24 PASS (`tmp/TLU_Test_Cases.md`).
