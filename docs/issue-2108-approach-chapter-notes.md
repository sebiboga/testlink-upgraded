# Issue #2108 — Test Approach chapter authored notes

## Summary
Test Strategy chapter 4 **Test Approach** (`gui/templates/strategy/approach.html`) was a static guidance page with no project-specific text area. The fix adds the established authored-chapter editor pattern so teams can record project approach notes, persist them per project, and see them in the generated Test Strategy report.

## Symptom (pre-fix)
- `approach.html?tproject_id=1` rendered only static "Strategy" and "Techniques" cards.
- `grep -c '<textarea>' gui/templates/strategy/approach.html` returned `0`.
- `GET /api/strategychapter/index.php?action=init&tproject_id=1&chapter=approach` returned HTTP 400 `bad_chapter`.

## Root cause
1. `gui/templates/strategy/approach.html` had no editor UI or BFF wiring.
2. `api/strategychapter/index.php` `schapterCodes()` allowlist omitted `approach`.
3. `gui/templates/results/strategyReport.html` `chapterTitle()` lacked `approach -> ts.chapterApproach`, so report panel 11 would fall back to raw code.
4. `ts.approachNotesTitle/Hint/Label/Save` keys were missing from all 10 locale bundles.

## Fix
- **BFF allowlist:** added `approach` to `schapterCodes()` and updated API docblock/examples in `api/strategychapter/index.php`. Existing generic rights/project/verb/CSRF guards, lazy schema, 20k cap, atomic upsert, and `STRATEGY_CHAPTER_SAVE` AUDIT event remain unchanged.
- **UI editor:** `gui/templates/strategy/approach.html` keeps static cards and adds a project-scoped editor (textarea `#approachText`, Save notes, status/meta, load/save via `/api/strategychapter/index.php`, disabled when `!can_modify`, 401 redirect, 403/400/error status via shared `ts.rel*` keys).
- **Report title:** `gui/templates/results/strategyReport.html` maps `approach` to `ts.chapterApproach`. `api/strategyreport/index.php` aggregation was already generic and required no change.
- **i18n:** added `ts.approachNotesTitle/Hint/Label/Save` to all 10 locale bundles; validated with `python3 -m json.tool` and `bash ai/verify_i18n_coverage.sh`.

## Verification
- API: init chapter=approach 200 ok; save 200 with update_ts; reload returns persisted UTF-8/multiline text/author. Unauth 401; bad project 404; bogus chapter 400; read-only user POST save 403 `no_right` with DB unchanged.
- UI: approach page shows textarea prefilled, Save persists, meta updates, console clean.
- Report: strategy report init includes approach chapter; panel 11 renders "Test Approach" with saved text.
- Events: no new Error/Warning rows; `STRATEGY_CHAPTER_SAVE` AUDIT recorded.
- Gates: `php -l api/strategychapter/index.php`; `node --check` extracted JS; `python3 -m json.tool` on all locale bundles; `bash ai/verify_i18n_coverage.sh` (9 bundles, 0 failed); `TLU_REQUIRE_SUITE="Issue #2108" bash ai/verify_test_suites.sh`.

## Files changed
- `api/strategychapter/index.php`
- `gui/templates/strategy/approach.html`
- `gui/templates/results/strategyReport.html`
- `gui/templates/i18n/{de,en,es,fr,it,ja,pt,ro,ru,zh}.json`
- `docs/issue-2108-approach-chapter-notes.md`
- `docs/screenshots/issue-2108-approach-editor.png`
- `docs/screenshots/issue-2108-strategy-report-approach.png`
- `tmp/TLU_Test_Cases.md`
- `CHANGELOG`
