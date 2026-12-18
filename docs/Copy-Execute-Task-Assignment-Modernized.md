# Copy & Execute Task Assignment — Legacy Entry Modernized

Refs: #2181

## Summary
`lib/plan/buildCopyExecTaskAssignment.php` (legacy Smarty renderer) was retired to a session-guarded, non-mutating 302 redirect shim. The modern flow is:

- Screen: `gui/templates/plans/execTaskCopy.html`
- BFF: `api/execassignmentcopy/index.php` (`?action=init&build_id=`, `POST ?action=copy`)

## Behavior
- Anonymous: `testlinkInitPage` guard redirects to login with preserved destination.
- Authenticated: redirects to `/gui/templates/plans/execTaskCopy.html?build_id=<id>&tproject_id=<id>&tplan_id=<id>`.
- No write-side effects in the legacy PHP endpoint.

## Wiring updated
- `gui/templates/dashio/include/inc_filter_panel_js.tpl` — `copy_tester_assignments_from_build()` now opens modern screen.
- `gui/templates/tl-classic/inc_filter_panel_js.tpl` — same.

## Verification
- php -l clean for shim and BFF.
- Authenticated redirect returns 302 to modern screen.
- BFF init returns JSON for a real build; invalid build returns JSON error.
- i18n coverage gate PASS (9/9 bundles).
- Test suite: `Issue #2181` in `tmp/TLU_Test_Cases.md`.
