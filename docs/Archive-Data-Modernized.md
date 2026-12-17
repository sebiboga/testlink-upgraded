# Archive Data (Modernized)

Refs #2172.

## Scope
Read-only project-scoped archive view for test-case design versions (`gui/templates/testcases/archiveData.html`) backed by `api/archivedata/index.php`.

## What it shows
- Project/suite/status/search filters.
- KPI cards: test cases, versions, active/retired, retired rate, cases with archive, steps, requirement links, high importance, automated.
- Version rows (test case, external id, suite path, version, status, importance, execution type, author, created/modified, steps, requirements).
- History modal with per-version detail/summary.
- Guarded CSV export (`action=csv`, BOM + `;`, formula guard).

## Security / contracts
- Session + same-origin guard (`bffSameOriginGuard`, `bffEnforceSession`).
- `mgt_view_tc` checked on addressed project before resolution.
- JSON errors: 400 invalid request/missing context, 401 not authenticated, 403 no_right, 404 tproject_not_found, 405 method_not_allowed.
- Legacy `lib/testcases/archiveData.php` testcase deep links redirect to the modern screen with `tcase_id`.

## i18n
Keys `adt.*` and `footers.archiveData` added to all 10 locale bundles; coverage gate passes.

## Verification
- Browser: normal render, search filter, history modal, no-rows state, RO locale, CSV export, no-right access card.
- API: projects/report/csv, 404 unknown project, 401 anonymous, 403 POST/same-origin, 403 no-right user.
- Event Viewer: only expected AUDIT no-right row; no new Error/Warning.
- Suite: `Issue #2172` in `tmp/TLU_Test_Cases.md` (15/15 PASS).
