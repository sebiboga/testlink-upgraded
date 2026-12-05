# Task #1163 — Execute Tests: notes panels per-user view memory

**Issue:** https://github.com/sebiboga/testlink-upgraded/issues/1163
**Screen:** `gui/templates/execute/execTest.html` (Execute Tests)
**BFF:** `api/execute/index.php` (payload already present; no change needed)

## Gap (legacy vs modern)

The collapsible Test Plan / Build / Platform notes panels and their BFF data
(`tplan.notes`, `builds[].notes`, `platforms[].notes`) were added by commits
`503e8e8d0` + `a54b45945`, but the toggle state was transient: `bindNotesToggle`
only called `$(this).next('.notes-body').toggle()` and the panels always opened
expanded.

Legacy (`lib/execute/execSetResults.php` pre-shim `manageCookies()`, template
`execSetResults.tpl:131-134`) persists each section's state per user in cookies
`<prefix>TL_execSetResults_<key>` for `tpn_view_status`, `bn_view_status`,
`platform_notes_view_status`, defaulting to `0 = collapsed` when the choice is
`LAST_USER_CHOICE` (`config.inc.php:1190-1192`). The modern screen lacked any
memory and ignored those keys.

## Implementation

- **UI** (`gui/templates/execute/execTest.html`):
  - Notes boxes carry `data-notes-key` = the legacy status names
    (`tpn_view_status`, `bn_view_status`, `platform_notes_view_status`) and the
    headers expose `role="button"` + `aria-expanded` for keyboard/a11y.
  - `notesReadViewState(key)` reads `localStorage` first, then falls back to a
    legacy-style cookie whose name ends with `TL_execSetResults_<key>` so the
    classic and modern screens share the same last choice.
  - `notesWriteViewState(key, expanded)` writes both `localStorage` and a
    `TL_execSetResults_<key>` cookie (30 days, path `/`, `SameSite=Lax`).
  - `applyNotesViewState(box)` restores each section independently on every
    `renderNotes()` (including after a build/platform change).
  - Default is collapsed (`LAST_USER_CHOICE` fallback `0`), matching legacy.
- **BFF:** unchanged — `api/execute/index.php` already exposes plan/build/
  platform notes and the notes panel re-renders on build/platform change.
- **i18n:** no new keys (reuses `exe.tplanNotes`, `exe.buildNotes`,
  `exe.platformNotes` from all 10 bundles).

## Verification

Fixture `tmp/fixtures_1163.php` (project `NTS1163`, plan `NTS1163 Plan`,
build/platform with notes). Suite `Task — Issue #1163` in
`tmp/TLU_Test_Cases.md`:

- 1163.1 initial: 3 sections, all collapsed (`display:none`, `aria-expanded=false`).
- 1163.2 click Test Plan Notes → expands, `localStorage.tpn_view_status=1`, cookie written.
- 1163.3 reload → Test Plan Notes stays expanded.
- 1163.4 expand Build+Platform, collapse Test Plan, reload → independent states persist.
- 1163.5 clear `localStorage`, reload → state restored from legacy cookie fallback.
- 1163.6 console clean (no errors/warnings); Event Viewer has no new Error/Warning.

Result: **PASS** (1163.1–1163.6). Screenshot:
`docs/screenshots/issue-1163-execTest-notes-view-memory.png`.
