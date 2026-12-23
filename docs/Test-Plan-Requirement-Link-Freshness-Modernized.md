# Test Plan Requirement Link Freshness (reqLinkFreshness)

Modernized screen for issue [#2188](https://github.com/sebiboga/testlink-upgraded/issues/2188) in TestLink 2.0.1.

- Screen: `gui/templates/results/reqLinkFreshness.html`
- BFF: `api/reqlinkfreshness/index.php`
- Rights: `testplan_metrics` on the owning test project (read-only)
- API: `GET|HEAD ?action=init&tplan_id=N[&tproject_id=P]`,
  `GET|HEAD ?action=report&tplan_id=N[&tproject_id=P][&build_id=B][&platform_id=PL][&verdict=V][&q=TEXT]`,
  `GET|HEAD ?action=detail&tplan_id=N&link_key=REQ:TCVERSION[...]`,
  `GET|HEAD ?action=csv&tplan_id=N[&tproject_id=P][&build_id=B][&platform_id=PL][&verdict=V][&q=TEXT]`
- Fixture: `tmp/fixtures_2188.php`, `tmp/fixtures_2188_verdicts.sql`
- Test suite: `Issue #2188` in `tmp/TLU_Test_Cases.md`
- Bug fixed during verification: [#2190](https://github.com/sebiboga/testlink-upgraded/issues/2190) (build/platform filter used outer alias inside derived-table subquery)

## Why a new report

TestLink 1.9.20/2.0.1 exposes requirement coverage as a current-status snapshot. A `req_coverage` link can keep pointing at an old test-case design version or an old requirement version after either side is reworked, while still looking "covered". This net-new 2.0.1 report answers which plan-assigned requirement links are stale and which have no latest execution evidence.

## Screen

- Toolbar: Build, Platform and Verdict pickers, free-text Search, Apply, Refresh, Export CSV and Close.
- Report context panel: test project, test plan and active filter echo.
- 11 KPI cards: links in scope, requirements, test cases, stale design, stale requirement, no evidence, failed, blocked, fresh, high-risk and current-share percent.
- Verdict banner over the current scope: `no_data` / `no_match` / `healthy` / `watch` / `at_risk`.
- Searchable/sortable 13-column DataTable: requirement, requirement version/latest, test case, external ID, design version/latest, suite, build, platform, latest result, verdict, age and a Details action.
- Accessible evidence modal for the selected link with requirement/design version evidence and capped execution history.
- Guarded UTF-8 CSV export with BOM, `;` separator and `=+-@` formula guard.
- Localized 400/401/403/404/405 state cards, EN/RO-aware `TLi18n` locale switcher and footer locale selector.

## Semantics

- The unit is one active `req_coverage` link for a test-case version assigned to the addressed test plan.
- Verdicts classify the link as `stale_design`, `stale_req`, `no_evidence`, `failed`, `blocked` or `fresh`, based on latest requirement/design versions and the latest applicable execution.
- Build/platform/verdict/search filters narrow the report scope and are echoed back by the BFF. The detail request preserves the same scope.
- `tproject_id` is asserted against the plan's owning project only after the plan is resolved and `testplan_metrics` is checked on that owner, so foreign-project probes cannot enumerate plans. Denials are written to AUDIT.

## API contract

| Case | HTTP | Code |
| --- | --- | --- |
| `GET\|HEAD` success | 200 | `ok` |
| Unknown action / missing plan / invalid filter | 400 | `invalid_request` / `invalid_parameter` |
| Anonymous / expired session | 401 | `not_authenticated` / `session_expired` |
| Missing `testplan_metrics` right | 403 | `no_right` (AUDIT) |
| Unknown plan / wrong project / unknown link | 404 | `tplan_not_found` / `project_mismatch` / `link_not_found` |
| Non GET/HEAD | 405 | `method_not_allowed` (`Allow: GET, HEAD`) |

Security: `bffSameOriginGuard()` + `bffEnforceSession()`; responses carry `nosniff` and `Cache-Control: no-store`.

## Wiring

- `cfg/reports.cfg.php` — `req_link_freshness`
- `api/aside/index.php` — Reports entry for `reqLinkFreshness.html`
- `api/resultsnav/index.php` — `req_link_freshness` map row
- `lib/functions/common.php` — `$actions->reqLinkFreshness`
- `gui/templates/i18n/*.json` — `rlf.*` + `footers.reqLinkFreshness` in all 10 bundles (`ai/verify_i18n_coverage.sh`: 9/9 PASS)
- `locale/*/strings.txt` — `$TLS_link_report_req_link_freshness` (19 locales)

## Verification

- Browser: normal 6-row fixture with `at_risk` verdict and 16.7% current, stale-design filter, combined build+verdict+search filter, Refresh/reload filter persistence, detail modal with execution history and Close/Escape, Export CSV request, RO locale, Close navigation and role-3 no-right 403 card.
- Machine: 200/400/401/403/404/405 contract, anonymous/same-origin/method proofs, invalid/foreign filters, project mismatch, requirements-disabled zeroed response, CSV header-only when disabled.
- Event Viewer: only AUDIT rows after the #2190 fix (the four pre-fix DB errors were caused by the reproduced bug).
- Suite: `Issue #2188` 21/21 PASS in `tmp/TLU_Test_Cases.md`.

## Files

- `gui/templates/results/reqLinkFreshness.html`
- `api/reqlinkfreshness/index.php`
- `cfg/reports.cfg.php`, `api/aside/index.php`, `api/resultsnav/index.php`, `lib/functions/common.php`
- `gui/templates/i18n/*.json`, `locale/*/strings.txt`
- `tmp/fixtures_2188.php`, `tmp/fixtures_2188_verdicts.sql`, `tmp/TLU_Test_Cases.md`

## Screenshots

- `docs/screenshots/issue-2188-reqlinkfreshness-normal.png`
- `docs/screenshots/issue-2188-reqlinkfreshness-filtered.png`
- `docs/screenshots/issue-2188-reqlinkfreshness-detail.png`
- `docs/screenshots/issue-2188-reqlinkfreshness-ro.png`
- `docs/screenshots/issue-2188-reqlinkfreshness-noright.png`

![Normal report with verdict banner and KPI cards](issue-2188-reqlinkfreshness-normal.png)
![Filtered stale-requirement view](issue-2188-reqlinkfreshness-filtered.png)
![Evidence detail modal](issue-2188-reqlinkfreshness-detail.png)
![Romanian locale](issue-2188-reqlinkfreshness-ro.png)
![Access denied for missing testplan_metrics right](issue-2188-reqlinkfreshness-noright.png)
