# Classic Test Case Search Form (Modernized)

**Issue:** #2189 (enhancement)  
**Screen:** `gui/templates/testcases/tcSearchForm.html`  
**BFF:** `api/tcsearchform/index.php` (`GET ?action=init&tproject_id=N[&...criteria]`)  
**Legacy:** `lib/testcases/tcSearchForm.php` + `lib/search/searchForm.php` (now 302 shims preserving `tproject_id`)

## What changed
- Replaced the 1.9.20 Smarty criteria form with a Dashio standalone page that forwards every legacy criterion to the modern `searchView.html` results grid.
- Criteria: prefixed Test Case ID, version, title/created by/edited by/summary/preconditions/steps/expected results, creation/modification date from-to, status, importance (project-configured), keyword (when project has keywords), custom field + value (when project has test-case design custom fields), and requirement document id (when requirements enabled and specs exist).
- Deep links prefill criteria from the URL and the BFF echoes them in `criteria`; Find forwards all fields to `searchView.html` (including the four date fields). Reset restores the prefix and configured default importance. A "Back to search" button returns from search results to the form with the current project context.

## Security / behavior
- Session auth + `bffSameOriginGuard()` + `bffEnforceSession()`; project must exist and user must have `mgt_view_tc` on the addressed project.
- Opaque/localized state cards for 400/401/403/404/405 (including `session_expired` redirect path); no HTML/error leakage.
- Legacy controllers are GET/HEAD-only 302 shims to the modern screen, preserving a deep-linked `tproject_id`.

## i18n / wiring
- `tcsf.*` keys plus `search.classicForm`/`tcsf.backToSearch` in all 10 locale bundles (`ai/verify_i18n_coverage.sh` gate pass).
- `$actions->tcSearchForm` wired in `lib/functions/common.php`; menu entry uses the modern screen.

## Verification
- Browser: EN/RO render, all criteria groups, deep-link prefill, Find forwarding to `searchView.html`, Reset, no-right 403 (localized), unknown project 404, legacy shim redirect, negative API paths (400/401/405/CSRF guard), console clean.
- Event Viewer: only AUDIT login rows observed during verification (no new Error/Warning).
- Suite: `Issue #2189` (17 cases) appended to `tmp/TLU_Test_Cases.md`.

## Screenshots
- `docs/screenshots/issue-2189-tcsearchform-en.png`
- `docs/screenshots/issue-2189-tcsearchform-ro.png`
- `docs/screenshots/issue-2189-tcsearchform-norights.png`
- `docs/screenshots/issue-2189-tcsearchform-404.png`
