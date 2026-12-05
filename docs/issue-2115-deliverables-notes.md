# Issue #2115 — Test Deliverables chapter authored notes

## Symptom
The "Test Deliverables" chapter of the Test Strategy (`gui/templates/strategy/deliverables.html`, chapter 12) was a static reference page with no input area. Users could not record project-specific deliverables text; the strategy report could not aggregate it.

## Root cause
- `gui/templates/strategy/deliverables.html` was a static 2-card page (no `<textarea>`, no Save, no JS load/save, no `tproject_id` propagation).
- `api/strategychapter/index.php::schapterCodes()` did not include `deliverables`, so `action=init/save` rejected the chapter with `400 bad_chapter`.
- `gui/templates/results/strategyReport.html::chapterTitle()` had no mapping for `deliverables`, so even a stored row would render under the raw code fallback.
- `gui/templates/i18n/*.json` lacked the 4 editor keys for this chapter.

`api/strategyreport/index.php` already aggregates `testproject_strategy_chapters` rows generically (no allow-list), so no report-BFF change was needed.

## Fix (minimal, follows intro/communication pattern, commit f863f12c4)
1. `api/strategychapter/index.php` — added `deliverables` to `schapterCodes()` and updated the doc comment (chapter 12, issue #2115). Additive; existing codes unchanged.
2. `gui/templates/strategy/deliverables.html` — added the Dashio editor block (textarea + Save + meta + status) and `loadNotes()/saveNotes()` wired to `/api/strategychapter/index.php` with `CHAPTER_CODE='deliverables'`, preserving static cards/header/footer and `tproject_id` propagation. Reuses existing `ts.rel*` status keys.
3. `gui/templates/results/strategyReport.html` — mapped `deliverables` -> `ts.chapterDeliverables` in `chapterTitle()`.
4. `gui/templates/i18n/{en,ro,de,es,fr,it,ja,pt,ru,zh}.json` — added `ts.deliverablesNotesTitle/Hint/Label/Save`.

## Verification (measured)
- Pre-fix: `grep -c '<textarea' deliverables.html` = 0; `GET ?action=init&...&chapter=deliverables` => `400 bad_chapter`.
- Post-fix: `php -l api/strategychapter/index.php` clean; `bash ai/verify_i18n_coverage.sh` 9/9 bundles passed (14861 keys).
- `GET init chapter=deliverables` => `status ok`, empty chapter payload.
- `POST save chapter=deliverables` (with same-origin headers) => `status ok`, updated timestamp.
- Re-init returns persisted text + author + timestamps; DB row present in `testproject_strategy_chapters`.
- Report API `action=init` includes the deliverables chapter with saved text.
- Regression: `GET init chapter=intro` still `status ok`.
- Events table: `STRATEGY_CHAPTER_SAVE` recorded for deliverables; no new Error/Warning rows.

## Alternatives considered
- Adding a new dedicated table/BFF for deliverables: rejected (duplicates the established `strategychapter` mechanism used by other chapters).
- Embedding deliverables into `strategyDoc` sections: rejected (chapter-specific page/URL and report chapter mapping already exist).

## Files
- `api/strategychapter/index.php`
- `gui/templates/strategy/deliverables.html`
- `gui/templates/results/strategyReport.html`
- `gui/templates/i18n/{de,en,es,fr,it,ja,pt,ro,ru,zh}.json`
- `CHANGELOG`
- `tmp/TLU_Test_Cases.md` (regression suite)
