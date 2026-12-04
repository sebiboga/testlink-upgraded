# Bugfix — Issue #2113: authored Tools & Automation chapter text

## Symptom

Chapter 10 (*Testing Tools & Automation*) was a read-only reference page.
Opening `gui/templates/strategy/tools.html?tproject_id=1` returned HTTP 200, but
the DOM had no `<textarea>`, no Save action and no project-scoped editor
(`grep -c '<textarea'` = 0). A team could not record which tools and automation
approach the project actually applies, so the generated Test Strategy report had
nothing to aggregate for this chapter.

## Root cause

- `gui/templates/strategy/tools.html:40-59` rendered only the two static
  translated columns (Tooling / Automation) plus the i18n bootstrap; it never
  called the chapter-notes BFF.
- The persistence path used by the other authored chapters is gated by
  `schapterCodes()` in `api/strategychapter/index.php:84`. That allowlist had no
  `tools` entry, so both `GET init` and `POST save` answered HTTP 400
  `bad_chapter`, although `api/strategy/index.php:67` already exposed chapter 10.
- `api/strategyreport/index.php:462-488` already aggregates every row of
  `testproject_strategy_chapters`, so no report-BFF change was needed. But the
  title map `chapterTitle()` in `gui/templates/results/strategyReport.html:314`
  knew the other chapter codes and not `tools`, so any saved row would have been
  displayed under the raw code instead of the localized `ts.chapterTools`.

## Approach chosen

1. **Extend the existing allowlist, not the schema.** A single `tools` entry in
   `schapterCodes()` joins the sibling chapter codes. The existing
   `testproject_strategy_chapters` table is keyed by
   `(testproject_id, chapter_code)`, so its atomic upsert, project scope, rights
   checks, 20 000-character cap and `STRATEGY_CHAPTER_SAVE` AUDIT event work
   unchanged. A separate table/API would duplicate that infrastructure without
   providing extra isolation.
2. **Mirror the sibling Dashio editors in the existing page.** The page now has
   a labeled `#toolsText` textarea, `#btnSave`, author/update metadata and a
   translated status region, while keeping both static reference columns.
   `GET /api/strategychapter/index.php?action=init&chapter=tools&tproject_id=N`
   populates the text and disables controls for users without write rights;
   `POST ?action=save` persists and refreshes. The project id comes from
   `?tproject_id=` / `?tprojectId=` with the BFF session context as fallback;
   401 redirects to login, while 403/400/other failures get localized messages.
3. **Add only the missing report title mapping.** `chapterTitle()` maps `tools`
   to the pre-existing `ts.chapterTools` key. That map drives panel 11, while
   PDF/print (`window.print()`) renders the live report DOM directly, so both
   surfaces show the translated chapter name.
4. **Reuse the existing generic editor messages.** Only the four
   chapter-specific keys (`ts.toolsNotesTitle/Hint/Label/Save`) were added to
   all ten bundles; meta/status messages reuse the established `ts.rel*` keys,
   matching the sibling chapters.

### Alternatives rejected

- Storing the text as a pseudo-document in `testproject_strategy_docs` would
  pollute the nine-section authored document payload and hide the chapter-code
  dimension.
- A Tools-only BFF/table would duplicate the rights, audit and upsert logic
  already provided by `api/strategychapter`.
- A generic loop that adds an editor to every chapter page is an
  architecture-sized change; this issue is scoped to chapter 10, and the
  allowlist design leaves the other chapters ready for the same one-line fix.

## Files changed

- `api/strategychapter/index.php` — `tools` added to `schapterCodes()` and the
  documented route/chapter contract.
- `gui/templates/strategy/tools.html` — chapter editor markup + load/save
  wiring; static reference columns preserved.
- `gui/templates/results/strategyReport.html` — `tools` chapter title mapping
  (`ts.chapterTools`).
- `gui/templates/i18n/{de,en,es,fr,it,ja,pt,ro,ru,zh}.json` — four
  `ts.toolsNotes*` keys in every locale.
- `tmp/TLU_Test_Cases.md` — suite `Regression — Issue #2113`.
- `CHANGELOG` — `[KEY BUGFIX] - #2113` entry.
- `docs/screenshots/issue-2113-*` — saved editor, read-only and report
  screenshots.

## Verification

- Pre-fix: 0 textareas, no Save, zero BFF requests; `schapterCodes()` had no
  `tools`, and the GET probe returned 400 `bad_chapter`.
- Post-fix: `GET init` 200 with `can_modify=true`, `POST save` 200; reload
  restored the note; DB row `(testproject_id=1, chapter_code=tools,
  author_id=1, update_ts=...)` present.
- Report API returned a `chapters[]` entry with `code:"tools"`; report panel 11
  showed the note under the localized *Testing Tools & Automation* title plus
  author/updated.
- Read-only user (`viewer2113`, role `tester`, `mgt_view_tc` only):
  `can_modify=false`, textarea/Save disabled, POST save -> HTTP 403 `no_right`,
  stored text unchanged.
- Regression: `chapter=nope` still 400 `bad_chapter`; all 16 pre-existing
  chapter codes still 200; unauthenticated -> 401 `session_expired`;
  `tproject_id=999999` -> 404 `tproject_not_found`.
- Gates: `php -l` clean, `python3 -m json.tool` clean on all ten bundles, i18n
  coverage gate 9/9 PASS, suite gate PASS.
- Event Viewer: no new Error/Warning entries; saves logged as AUDIT
  `STRATEGY_CHAPTER_SAVE`.

## Result

PASS — Fixes #2113. Refs #2101.
