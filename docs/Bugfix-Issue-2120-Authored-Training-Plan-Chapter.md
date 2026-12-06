# Bugfix — Issue #2120: authored Training Plan chapter text

## Symptom

Chapter 17 (*Training Plan*) of the modern Test Strategy was a read-only
reference page. With a freshly imported 2.0.1 database and fixture project 1
(`TRN2120`, prefix `TRN`), opening
`gui/templates/strategy/training.html?tproject_id=1` returned HTTP 200 but its
DOM had only the two static cards (`Tester training`, `User training`) and the
footer: **0 textareas, 0 Save buttons**, and no way to record project-specific
prose. An authenticated
`GET /api/strategychapter/index.php?action=init&tproject_id=1&chapter=training`
returned HTTP 400 `bad_chapter`. Evidence screenshots:
`docs/screenshots/issue-2120-training-editor.png`,
`docs/screenshots/issue-2120-strategy-report-training.png`.

## Root cause

- `gui/templates/strategy/training.html` rendered only two translated static
  cards; its original script loaded jQuery and `TLi18n` but never called the
  chapter BFF. Unlike the already-fixed siblings (`intro`, `risks`, `defects`, ...),
  it had no editor card, textarea, Save button, `loadNotes()` or `saveNotes()`.
- `api/strategychapter/index.php` — `schapterCodes()` did not list `training`
  (chapter 17). Both the read gate and the write gate rejected it with HTTP 400
  `bad_chapter` (measured live before the fix), although the upsert and payload
  mapper are code-agnostic and `testproject_strategy_chapters` is keyed generically
  by `(testproject_id, chapter_code)`.
- `api/strategyreport/index.php` already aggregates every row of
  `testproject_strategy_chapters` for the addressed project, so the report BFF
  needed no change. The only missing reporting hop was `chapterTitle()` in
  `gui/templates/results/strategyReport.html`, which lacked a `training` entry even
  though `ts.chapterTraining` already existed in every locale bundle.
- No `ts.trainingNotes*` labels existed: the editor needed two new keys in each of
  the ten bundles plus entries in `ai/required_i18n_keys.txt` (the #2131
  reference-level guard against silent key removal). The editor title and Save
  button reuse the existing shared `ts.relAuthoredTitle` / `ts.relSave` keys.

This is not a regression from a recent commit: 1.9.20 shipped all strategy
chapter pages as static guidance, and the 2.0.1 authored-chapter series simply
never included chapter 17 (same class as the closed #2118 and the open #2104).

## Approach chosen

1. **Extend the existing allowlist, not the schema.** Adding `training` to
   `schapterCodes()` reuses the session/same-origin BFF, project-scoped rights
   (`mgt_view_tc` to read, `mgt_modify_tc` to write), 20 000-character cap, lazy
   schema, atomic `UNIQUE (testproject_id, chapter_code)` upsert and
   `STRATEGY_CHAPTER_SAVE` AUDIT event. No new table, endpoint or migration was
   needed.
2. **Mirror the established Dashio editor in the existing chapter page.** The page
   now has a teal-topped `.editor` card with a labeled `#trainingText` textarea
   (`maxlength=20000`), `#trainingMeta` author/update line, `#btnSave` and a
   localized `#trainingStatus` region. `GET init` fills the stored text, resolves
   the project from `?tproject_id=` / `?tprojectId=` (falling back to the session
   project) and rewrites the back link accordingly, and disables the
   textarea/button when `context.can_modify` is false. `POST save` persists and
   reloads while preserving the success message; 401 redirects to login, 403 shows
   the shared read-only message, 400 shows the no-project message, and other
   failures show a localized load/save error. Two new `ts.trainingNotes*` keys
   were added to all ten bundles and pinned in `ai/required_i18n_keys.txt`.
3. **Add only the missing report title mapping.** `chapterTitle()` maps `training`
   to the pre-existing `ts.chapterTraining` key. That map is shared by report
   panel 11 and by `buildMarkdown()` used by the Markdown/HTML export; the rendered
   page printed via the existing `Export PDF` / `Print` path shows the same
   content. No strategy-report BFF change was required.

### Alternatives rejected

- Adding a tenth section to `testproject_strategy_docs` would break the fixed
  nine-section #2101 document contract and hide the chapter-code dimension the
  report already understands.
- A training-only table/API would duplicate auth, rights, upsert, audit and report
  aggregation already provided by `api/strategychapter`.
- A client-only textarea using `localStorage` would not be project-scoped,
  rights-guarded, audited or exported into the report/PDF.

## Files changed

- `api/strategychapter/index.php` — `training` added to `schapterCodes()` and route docs.
- `gui/templates/strategy/training.html` — Dashio editor markup + load/save wiring.
- `gui/templates/results/strategyReport.html` — `training` chapter title mapping.
- `gui/templates/i18n/{de,en,es,fr,it,ja,pt,ro,ru,zh}.json` — two
  `ts.trainingNotes*` keys per locale.
- `ai/required_i18n_keys.txt` — two new keys pinned against the #2131 clobber pattern.
- `CHANGELOG` — `[KEY BUGFIX] - #2120` entry.
- `tmp/TLU_Test_Cases.md` — suite `Regression — Issue #2120`.
- `docs/screenshots/issue-2120-training-editor.png`,
  `docs/screenshots/issue-2120-strategy-report-training.png` — browser evidence.

## Verification

- Pre-fix: 0 textareas, 0 Save buttons; API returned 400 `bad_chapter` for
  `chapter=training`; control `defects` returned 200.
- Post-fix: `GET init` 200 (`can_modify:true`), UI `POST save` showed
  `Notes saved.` with meta `Updated: 2026-12-06 14:19:12 by admin`; reload restored
  the exact text; a curl multiline UTF-8 save (`— Ünïcode ✓` + newline) round-tripped
  verbatim and the DB row `testproject_id=1, chapter_code=training, author_id=1`
  matched; one `STRATEGY_CHAPTER_SAVE` AUDIT event was logged.
- Report: `gui/templates/results/strategyReport.html?tproject_id=1` panel 11
  rendered **Training Plan · Last author: admin · Updated: 2026-12-06 14:19:12**
  with the authored body, so Markdown/HTML export and the PDF print path carry it.
- Rights/error matrix: `chapter=bogus` → 400 `bad_chapter`; unknown project →
  404 `tproject_not_found`; read-only role-7 user `viewer2120` → init 200 with
  `can_modify:false` and save 403 `no_right`; sibling `defects` still returned 200.
- Gates: `php -l api/strategychapter/index.php` OK; `python3 -m json.tool` OK for
  all ten bundles; `bash ai/verify_i18n_coverage.sh` PASS (9/9, 0 missing);
  `TLU_REQUIRE_SUITE="Issue #2120" bash ai/verify_test_suites.sh` PASS.
- Event Viewer: after the run the `events` table held only AUDIT rows
  (`log_level=16`: login + chapter save) — 0 Error/Warning entries.
