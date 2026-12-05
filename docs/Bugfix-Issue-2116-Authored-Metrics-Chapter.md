# Bugfix — Issue #2116: authored Metrics & Measurements chapter text

## Symptom

Chapter 13 (*Metrics & Measurements*) of the modern Test Strategy was a read-only
reference page. With a freshly imported 2.0.1 database and fixture project 1
(`Issue2116 Metrics`, prefix `I2116`), opening
`gui/templates/strategy/metrics.html?tproject_id=1` returned HTTP 200 but its a11y
snapshot had only the two static cards (`Progress metrics`, `Defect metrics`) and the
footer: the live DOM contained **0 textareas, 0 buttons**, and there was no Save action
for project-specific prose. An authenticated
`GET /api/strategychapter/index.php?action=init&tproject_id=1&chapter=metrics`
returned HTTP 400 `bad_chapter`. Evidence screenshots:
`docs/screenshots/issue-2116-metrics-editor.png`,
`docs/screenshots/issue-2116-strategy-report-metrics.png`.

## Root cause

- `gui/templates/strategy/metrics.html:1-72` rendered only two translated static cards;
  its original script loaded jQuery and `TLi18n` but never called the chapter BFF.
  Unlike the already-fixed siblings (`intro`, `objectives`, `scope`, `approach`,
  `compatibility`, `reliability`, `maintainability`, ...), it had no editor card, no
  textarea, no Save button and no `loadNotes()` / `saveNotes()` wiring.
- `api/strategychapter/index.php:85-86` — `schapterCodes()` did not list `metrics`.
  Both the read gate and the write gate rejected `metrics` with HTTP 400 `bad_chapter`
  (measured live before the fix), although the atomic upsert and payload mapper are
  code-agnostic and the `testproject_strategy_chapters` schema is keyed generically by
  `(testproject_id, chapter_code)`.
- `api/strategyreport/index.php:466-497` already aggregates every row of
  `testproject_strategy_chapters` for the addressed project behind the strategy-document
  read right, so the report BFF needed no change. The only missing reporting hop was
  `chapterTitle()` in `gui/templates/results/strategyReport.html:314-336`, which lacked
  a `metrics` entry even though `ts.chapterMetrics` already existed in every locale
  bundle.
- No `ts.metricsNotes*` labels existed: the editor needed four new keys in each of the
  ten bundles plus entries in `ai/required_i18n_keys.txt` (the #2131 reference-level
  guard against silent key removal).

This is not a regression from a recent commit: 1.9.20 shipped all strategy chapter pages
as static guidance, and the 2.0.1 authored-chapter series (#2130, #2129, #2104, #2106,
#2107, #2108, #2114, #2115, #2123, #2128) simply never included chapter 13.

## Approach chosen

1. **Extend the existing allowlist, not the schema.** Adding `metrics` to
   `schapterCodes()` reuses the session/same-origin BFF, project-scoped rights
   (`mgt_view_tc` to read, `mgt_modify_tc` to write), 20 000-character cap, lazy schema,
   atomic `UNIQUE (testproject_id, chapter_code)` upsert and `STRATEGY_CHAPTER_SAVE`
   AUDIT event. No new table, endpoint or migration was needed.
2. **Mirror the established Dashio editor in the existing chapter page.** The page now
   has a teal-topped `.editor` card with a labeled `#metricsText` textarea
   (`maxlength=20000`), `#metricsMeta` author/update line, `#btnSave` and a localized
   `#metricsStatus` region. `GET init` fills the stored text, resolves the project from
   `?tproject_id=` / `?tprojectId=` (falling back to the session project) and rewrites
   the back link accordingly, and disables the textarea/button when
   `context.can_modify` is false. `POST save` persists and reloads; 401 redirects to
   login, 403 shows the shared read-only message, 400 shows the no-project message, and
   other failures show a localized load/save error. Four new `ts.metricsNotes*` keys were
   added to all ten bundles; the status/meta labels reuse the shared `ts.rel*` keys and
   the four new keys are pinned in `ai/required_i18n_keys.txt`.
3. **Add only the missing report title mapping.** `chapterTitle()` maps `metrics` to the
   pre-existing `ts.chapterMetrics` key. That map is shared by report panel 11 and by
   `buildMarkdown()` used by the Markdown/HTML export; the rendered page printed via the
   existing `Export PDF` / `Print` path shows the same content. No strategy-report BFF
   change was required.

### Alternatives rejected

- Adding a tenth section to `testproject_strategy_docs` would break the fixed
  nine-section #2101 document contract and hide the chapter-code dimension the report
  already understands.
- A metrics-only table/API would duplicate auth, rights, upsert, audit and report
  aggregation already provided by `api/strategychapter`.
- A client-only textarea using `localStorage` would not be project-scoped,
  rights-guarded, audited or exported into the report/PDF.

## Files changed

- `api/strategychapter/index.php` — `metrics` added to `schapterCodes()` and route docs.
- `gui/templates/strategy/metrics.html` — Dashio editor markup + load/save wiring.
- `gui/templates/results/strategyReport.html` — `metrics` chapter title mapping.
- `gui/templates/i18n/{de,en,es,fr,it,ja,pt,ro,ru,zh}.json` — four
  `ts.metricsNotes*` keys per locale.
- `ai/required_i18n_keys.txt` — four new keys pinned against the #2131 clobber pattern.
- `CHANGELOG` — `[KEY BUGFIX] - #2116` entry.
- `tmp/TLU_Test_Cases.md` — suite `Regression — Issue #2116`.
- `docs/screenshots/issue-2116-{metrics-editor,strategy-report-metrics}.png` — browser
  evidence (wiki page only, no image lines in this mirror).

## Verification

- Pre-fix: 0 textareas, 0 Save buttons, no chapter-BFF request path; API returned
  400 `bad_chapter`; control `reliability` returned 200.
- Post-fix: `GET init` 200 (`can_modify:true`), UI `POST save` 200, reload restored the
  exact UTF-8 text (`Our KPIs: pass rate, defect density, coverage.` /
  `Added via UI on #2116 fix.`) with author `admin` and timestamp
  `2026-12-05 20:53:16`; DB row `testproject_id=1, chapter_code=metrics, author_id=1`
  held the verbatim text and one `STRATEGY_CHAPTER_SAVE` AUDIT event was logged.
- Report panel 11 showed `Metrics & Measurements · Last author: admin · Updated:
  2026-12-05 20:53:16` plus both text lines under the localized `ts.chapterMetrics`
  title, so Markdown/HTML export and the PDF print path carry it as well.
- Rights/error matrix: unauth `GET init` → 401 `session_expired`; `tproject_id=99999`
  → 404 `tproject_not_found`; `chapter=bogus` → 400 `bad_chapter`; role-3 no-rights user
  `ro2116` → BFF init/save 403 `no_right` and the DB text stayed unchanged; sibling
  chapters still returned 200.
- Gates: `php -l api/strategychapter/index.php` OK; inline JS compile for both changed
  pages OK; `python3 -m json.tool` OK for all ten bundles;
  `bash ai/verify_i18n_coverage.sh` PASS (9/9, 0 missing, 15063 keys, 40 pinned keys);
  `TLU_REQUIRE_SUITE="Issue #2116" bash ai/verify_test_suites.sh` PASS (34/0/0).
- Event Viewer: after the run the `events` table held only AUDIT rows (`log_level=16`:
  login + chapter save) — 0 Error/Warning entries.
