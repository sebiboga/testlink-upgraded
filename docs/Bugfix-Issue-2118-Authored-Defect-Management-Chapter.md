# Bugfix — Issue #2118: authored Defect Management chapter text

## Symptom

Chapter 15 (*Defect Management*) of the modern Test Strategy was a read-only
reference page. With a freshly imported 2.0.1 database and fixture project 1
(`DEFECTS2118`, prefix `DEF`), opening
`gui/templates/strategy/defectManagement.html?tproject_id=1` returned HTTP 200 but
its DOM had only the two static cards (`Lifecycle`, `Priorities`) and the footer:
**0 textareas, 0 Save buttons**, and no way to record project-specific prose.
An authenticated
`GET /api/strategychapter/index.php?action=init&tproject_id=1&chapter=defects`
returned HTTP 400 `bad_chapter`. Evidence screenshots:
`docs/screenshots/issue-2118-defect-management-editor.png`,
`docs/screenshots/issue-2118-strategy-report-chapter-notes.png`.

## Root cause

- `gui/templates/strategy/defectManagement.html` rendered only two translated
  static cards; its original script loaded jQuery and `TLi18n` but never called the
  chapter BFF. Unlike the already-fixed siblings (`intro`, `risks`, `metrics`, ...),
  it had no editor card, no textarea, no Save button and no `loadNotes()` /
  `saveNotes()` wiring.
- `api/strategychapter/index.php` — `schapterCodes()` did not list `defects`.
  Both the read gate and the write gate rejected it with HTTP 400 `bad_chapter`
  (measured live before the fix), although the upsert and payload mapper are
  code-agnostic and the `testproject_strategy_chapters` schema is keyed generically
  by `(testproject_id, chapter_code)`.
- `api/strategyreport/index.php` already aggregates every row of
  `testproject_strategy_chapters` for the addressed project, so the report BFF
  needed no change. The only missing reporting hop was `chapterTitle()` in
  `gui/templates/results/strategyReport.html`, which lacked a `defects` entry even
  though `ts.chapterDefects` already existed in every locale bundle.
- No `ts.defectsNotes*` labels existed: the editor needed two new keys in each of
  the ten bundles plus entries in `ai/required_i18n_keys.txt` (the #2131
  reference-level guard against silent key removal). The editor title and Save
  button reuse the existing shared `ts.relAuthoredTitle` / `ts.relSave` keys,
  matching the majority of authored chapter pages (`risks.html`, ...).

This is not a regression from a recent commit: 1.9.20 shipped all strategy
chapter pages as static guidance, and the 2.0.1 authored-chapter series simply
never included chapter 15 (same class as the closed #2117 and the still-open
siblings #2119 / #2120).

## Approach chosen

1. **Extend the existing allowlist, not the schema.** Adding `defects` to
   `schapterCodes()` reuses the session/same-origin BFF, project-scoped rights
   (`mgt_view_tc` to read, `mgt_modify_tc` to write), 20 000-character cap, lazy
   schema, atomic `UNIQUE (testproject_id, chapter_code)` upsert and
   `STRATEGY_CHAPTER_SAVE` AUDIT event. No new table, endpoint or migration was
   needed.
2. **Mirror the established Dashio editor in the existing chapter page.** The page
   now has a teal-topped `.editor` card with a labeled `#defectsText` textarea
   (`maxlength=20000`), `#defectsMeta` author/update line, `#btnSave` and a localized
   `#defectsStatus` region. `GET init` fills the stored text, resolves the project
   from `?tproject_id=` / `?tprojectId=` (falling back to the session project) and
   rewrites the back link accordingly, and disables the textarea/button when
   `context.can_modify` is false. `POST save` persists and reloads while preserving
   the success message; 401 redirects to login, 403 shows the shared read-only
   message, 400 shows the no-project message, and other failures show a localized
   load/save error. Two new `ts.defectsNotes*` keys were added to all ten bundles
   and pinned in `ai/required_i18n_keys.txt`.
3. **Add only the missing report title mapping.** `chapterTitle()` maps `defects`
   to the pre-existing `ts.chapterDefects` key. That map is shared by report panel 11
   and by `buildMarkdown()` used by the Markdown/HTML export; the rendered page
   printed via the existing `Export PDF` / `Print` path shows the same content. No
   strategy-report BFF change was required.

### Alternatives rejected

- Adding a tenth section to `testproject_strategy_docs` would break the fixed
  nine-section #2101 document contract and hide the chapter-code dimension the
  report already understands.
- A defect-only table/API would duplicate auth, rights, upsert, audit and report
  aggregation already provided by `api/strategychapter`.
- A client-only textarea using `localStorage` would not be project-scoped,
  rights-guarded, audited or exported into the report/PDF.

## Files changed

- `api/strategychapter/index.php` — `defects` added to `schapterCodes()` and route docs.
- `gui/templates/strategy/defectManagement.html` — Dashio editor markup + load/save wiring.
- `gui/templates/results/strategyReport.html` — `defects` chapter title mapping.
- `gui/templates/i18n/{de,en,es,fr,it,ja,pt,ro,ru,zh}.json` — two
  `ts.defectsNotes*` keys per locale.
- `ai/required_i18n_keys.txt` — two new keys pinned against the #2131 clobber pattern.
- `CHANGELOG` — `[KEY BUGFIX] - #2118` entry.
- `tmp/TLU_Test_Cases.md` — suite `Regression — Issue #2118`.
- `docs/screenshots/issue-2118-defect-management-editor.png`,
  `docs/screenshots/issue-2118-strategy-report-chapter-notes.png` — browser evidence.

## Verification

- Pre-fix: 0 textareas, 0 Save buttons, no chapter-BFF request path; API returned
  400 `bad_chapter` for `chapter=defects`; control `intro` returned 200.
- Post-fix: `GET init` 200 (`can_modify:true`), UI `POST save` 200, reload restored
  the exact multiline text with author `admin` and timestamp `2026-12-06 13:56:55`;
  DB row `testproject_id=1, chapter_code=defects, author_id=1` held the verbatim
  text (`Added via UI on #2118 fix.`) and one `STRATEGY_CHAPTER_SAVE` AUDIT event was
  logged.
- Report: `GET api/strategyreport/index.php?action=init&tproject_id=1` returned the
  `defects` chapter row (text/author/updated) and panel 11 rendered the localized
  title **Defect Management** with the authored body, so Markdown/HTML export and
  the PDF print path carry it as well.
- Rights/error matrix: `chapter=bogus` → 400 `bad_chapter`; read-only role-7 user
  `viewer2118` → BFF init 200 with `can_modify:false` and save 403 `no_right`;
  sibling `intro` still returned 200.
- Gates: `php -l api/strategychapter/index.php` OK; `python3 -m json.tool` OK for
  all ten bundles; `bash ai/verify_i18n_coverage.sh` PASS (9/9, 0 missing);
  `TLU_REQUIRE_SUITE="Issue #2118" bash ai/verify_test_suites.sh` PASS.
- Event Viewer: after the run the `events` table held only AUDIT rows
  (`log_level=16`: login + chapter save) — 0 Error/Warning entries.
