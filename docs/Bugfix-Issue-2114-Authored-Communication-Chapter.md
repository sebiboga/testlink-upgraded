# Bugfix — Issue #2114: authored Communication & Status Reporting chapter text

## Symptom

Chapter 11 (*Communication & Status Reporting*) was a read-only reference page.
Opening `gui/templates/strategy/communication.html?tproject_id=1` returned
HTTP 200, but the DOM had no `<textarea>`, no Save action and no project-scoped
editor (`grep -c '<textarea'` = 0). A team could not record how progress,
status and results are communicated for the release, so the generated Test
Strategy report had nothing to aggregate for this chapter.

## Root cause

- `gui/templates/strategy/communication.html` rendered only the two static
  translated columns (Reporting / Cadence) plus the i18n bootstrap; it never
  called the chapter-notes BFF.
- The persistence path used by the other authored chapters is gated by
  `schapterCodes()` in `api/strategychapter/index.php:85`. That allowlist had no
  `communication` entry, so both `GET init` and `POST save` answered HTTP 400
  `bad_chapter`, although `api/strategy/index.php:68` already exposed chapter 11.
- `api/strategyreport/index.php:462-488` already aggregates every row of
  `testproject_strategy_chapters`, so no report-BFF change was needed. But the
  title map `chapterTitle()` in `gui/templates/results/strategyReport.html`
  knew the other chapter codes and not `communication`, so any saved row would
  have been displayed under the raw code instead of the localized
  `ts.chapterComm`.

## Approach chosen

1. **Extend the existing allowlist, not the schema.** A single `communication`
   entry in `schapterCodes()` joins the sibling chapter codes. The existing
   `testproject_strategy_chapters` table is keyed by
   `(testproject_id, chapter_code)`, so its atomic upsert, project scope, rights
   checks, 20 000-character cap and `STRATEGY_CHAPTER_SAVE` AUDIT event work
   unchanged. A separate table/API would duplicate that infrastructure without
   providing extra isolation.
2. **Mirror the sibling Dashio editors in the existing page.** The page now has
   a labeled `#commText` textarea, `#btnSave`, author/update metadata and a
   translated status region, while keeping both static reference columns.
   `GET /api/strategychapter/index.php?action=init&chapter=communication&tproject_id=N`
   populates the text and disables controls for users without write rights;
   `POST ?action=save` persists and refreshes. The project id comes from
   `?tproject_id=` / `?tprojectId=` with the BFF session context as fallback;
   401 redirects to login, while 403/400/other failures get localized messages.
3. **Add only the missing report title mapping.** `chapterTitle()` maps
   `communication` to the pre-existing `ts.chapterComm` key. That map drives
   panel 11, while PDF/print (`window.print()`) renders the live report DOM
   directly, so both surfaces show the translated chapter name.
4. **Reuse the existing generic editor messages.** Only the four
   chapter-specific keys (`ts.commNotesTitle/Hint/Label/Save`) were added to
   all ten bundles; meta/status messages reuse the established `ts.rel*` keys,
   matching the sibling chapters.

### Alternatives rejected

- Storing the text as a pseudo-document in `testproject_strategy_docs` would
  pollute the nine-section authored document payload and hide the chapter-code
  dimension.
- A Communication-only BFF/table would duplicate the rights, audit and upsert
  logic already provided by `api/strategychapter`.
- A generic loop that adds an editor to every chapter page is an
  architecture-sized change; this issue is scoped to chapter 11, and the
  allowlist design leaves the other chapters ready for the same one-line fix.

## Files changed

- `api/strategychapter/index.php` — `communication` added to
  `schapterCodes()` and the documented route/chapter contract.
- `gui/templates/strategy/communication.html` — chapter editor markup +
  load/save wiring; static reference columns preserved.
- `gui/templates/results/strategyReport.html` — `communication` chapter title
  mapping (`ts.chapterComm`).
- `gui/templates/i18n/{de,en,es,fr,it,ja,pt,ro,ru,zh}.json` — four
  `ts.commNotes*` keys in every locale.
- `tmp/TLU_Test_Cases.md` — suite `Regression — Issue #2114`.
- `CHANGELOG` — `[KEY BUGFIX] - #2114` entry.
- `docs/screenshots/issue-2114-*` — saved editor and report screenshots.

## Verification

- Pre-fix: 0 textareas, no Save, zero BFF requests; `schapterCodes()` had no
  `communication`, and the GET probe returned 400 `bad_chapter`.
- Post-fix: `GET init` 200 with `can_modify=true`, `POST save` 200; reload
  restored the note; DB row `(testproject_id=1, chapter_code=communication,
  author_id=1, update_ts=...)` present.
- Report API returned a `chapters[]` entry with `code:"communication"`; report
  panel 11 showed the note under the localized *Communication & Status
  Reporting* title plus author/updated.
- Read-only user (`readonly`, role `tester`, `mgt_view_tc` only):
  `can_modify=false`, textarea/Save disabled, POST save -> HTTP 403 `no_right`,
  stored text unchanged.
- Regression: `chapter=bogus` still 400 `bad_chapter`; the sibling `tools`
  chapter still 200; unauthenticated -> 401.
- Gates: `php -l` clean, `python3 -m json.tool` clean on all ten bundles, i18n
  coverage gate 9/9 PASS, suite gate PASS.
- Event Viewer: no new Error/Warning entries; saves logged as AUDIT
  `STRATEGY_CHAPTER_SAVE`.

## Result

PASS — Fixes #2114. Refs #2101.
