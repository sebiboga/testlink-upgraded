# Requirement Revision Churn — Modernized

**Issue:** #2222
**Screen:** `gui/templates/requirements/reqRevisionChurn.html` (Dashio, standalone)
**BFF:** `api/reqrevisionchurn/index.php` (`init`/`report`/`detail`/`csv`, `GET|HEAD`)
**ASIDE:** Requirements Design → Requirement Revision Churn (`reqRevisionChurn`)
**Code:** `lib/functions/common.php` `$actions->reqRevisionChurn`, `api/aside/index.php`, `locale/*/strings.txt` `$TLS_href_req_revision_churn`

## Purpose
Net-new read-only project report profiling design-version and archived-revision churn across every requirement of the addressed project. It answers which requirements are being reworked heavily, how many design versions and archived revision snapshots exist, how recently changes happened, how many distinct authors left log entries, and which items have gone stale (>365 days since last change). TestLink 1.9.20 had no equivalent report.

## Algorithm
- Requirement identity = `requirements.id`; latest version = highest `req_versions.version` / `id`.
- Requirement spec tree is resolved recursively from `nodes_hierarchy.parent_id` (because `req_specs` has no `parent_id` and `nodes_hierarchy.name` holds the spec title); `spec_path` shows the full ancestor chain.
- Design versions = `req_versions` rows joined via `nodes_hierarchy` (`node_type_id = 8`); `rework = max(0, latest.version - 1)`; version log messages and authors are counted.
- Archived revision snapshots = `req_revisions` rows with `parent_id = req_versions.id`, keyed by the `req_version_id` SQL alias; counts, recent revisions (within trailing window), distinct authors, log messages and creation/modification timestamps are aggregated.
- `days_since` = days from the newest version/revision timestamp to now; `stale = days_since > 365`.

## Bands / verdicts
- **Bands (4, precedence order):** `volatile` (`recent_revisions>=4 || rework>=6 || revisionTotal>=8`), `churning` (`>=2 || >=3 || >=4`), `watch` (`>=1 || >=1 || >=1`), `stable`.
- **Verdicts (5):** `no_data` (0 requirements in scope), `volatile`, `churning`, `watch`, `stable` (based on highest band present).

## KPIs (16)
Requirements in scope, matching filters, specs (incl. children), design versions, archived revisions, rework events, in-window revisions, avg. revisions, max. revisions, churn rate %, volatile, churning, watch, stable, stale (>365d), window (days).

## Filters / UI
- Project context via GET deep-link `?tproject_id=`; recursive spec scope (`spec_id`, subtree-inclusive), band, requirement status (`status`), trailing window (`window`, default 90 days), free-text search (`q`); all deep-linkable and reflected in the URL.
- DataTable with external ID, title, spec path, status, version, rework, revisions, in-window count, authors, log entries, days since change, band badge and History button.
- Accessible per-requirement `Revision history` modal listing metrics and the full version/revision timeline (kind, version, revision, status, author ID, created, log message), with Escape/Close and focus restore.
- Guarded UTF-8 CSV (BOM + `;` + formula guard, fetched via XHR blob so expired sessions redirect to the login page), Refresh, reset, localized 400/401/403/404/405 state cards and locale switcher (TLi18n).

## Security / contract
- `bffSameOriginGuard()` + `bffEnforceSession()`; `mgt_view_req` checked on the ADDRESSED project **before** resolution (#1697 no-oracle), denials AUDIT-logged.
- `init`/`report`/`detail`/`csv` GET|HEAD only; 401 `not_authenticated`, 403 `no_right`, 404 `tproject_not_found` / `req_not_found`, 405 `method_not_allowed`, 400 `invalid_request` / `invalid_parameter`.

## i18n
`rrc.*` (111 keys) + `footers.reqRevisionChurn` in all 10 client bundles (gate 9/9, 18567 keys, 0 missing; Romanian fully translated) + `$TLS_href_req_revision_churn` in 19 server locales.

## Verification
- Browser: EN/RO render, 6-requirement/2-spec fixture `tmp/fixtures_2222.php` covering all 4 bands + stale, interactive band+search filters, Reset, CSV download, Refresh, History/detail modal, empty-project `no_data` state, no-right 403 card, console clean (only unrelated `Permissions policy violation: unload` warning).
- BFF: 200 init/report/detail/csv/HEAD, 401 unauth, 403 no-right, 404 unknown project and unknown req, 405 POST, 400 bad parameters.
- Event Viewer: AUDIT only (no new application Error/Warning after the `req_version_id` aggregation fix).
- Suite: `Issue #2222` 24/24 PASS (`tmp/TLU_Test_Cases.md`).

## Screenshots
