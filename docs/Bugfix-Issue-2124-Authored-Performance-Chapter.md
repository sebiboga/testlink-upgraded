# Bugfix — Issue #2124: authored Performance Testing chapter text

## Symptom

Chapter 22 (*Non-Functional: Performance Testing*) was a read-only reference
page. Opening `gui/templates/strategy/nfrPerformance.html?tproject_id=1`
returned HTTP 200, but the live DOM had **0 textareas and 0 buttons** and the
network panel showed no BFF call. Teams could not author project-specific load,
stress and soak-test goals, so the Test Strategy report had nothing to
aggregate for this chapter.

## Root cause

- `gui/templates/strategy/nfrPerformance.html` rendered only translated static
  content; its script called `TLi18n` and nothing else.
- The persistence path introduced for the other authored chapters is gated by
  `schapterCodes()` in `api/strategychapter/index.php`. That allowlist had no
  `performance` entry, so both `GET init` and `POST save` rejected the chapter
  with HTTP 400 `bad_chapter` even though `api/strategy/index.php` already
  exposed the chapter.
- `api/strategyreport/index.php` already aggregates every `chapter_code` row
  for the project, so no report-BFF change was needed. The title map in
  `gui/templates/results/strategyReport.html` knew the other chapter codes but
  not `performance`, so a new chapter would have been shown as the raw code.
- The four `ts.perfNotes*` keys did not exist in any of the ten client bundles.

## Approach chosen

1. **Extend the existing allowlist, not the schema.** One entry in
   `schapterCodes()` adds `performance` beside the sibling chapter codes. The
   existing `testproject_strategy_chapters` table is keyed by
   `(testproject_id, chapter_code)`, so its atomic upsert, project scope, rights
   checks, 20 000-character cap and `STRATEGY_CHAPTER_SAVE` AUDIT event work
   unchanged. A new table or API would duplicate that infrastructure without
   adding isolation.
2. **Mirror the sibling editors in the existing Dashio page.** The page now has
   a labeled `#perfText` textarea, `#btnSave`, author/update metadata and a
   translated status region. `GET
   /api/strategychapter/index.php?action=init&chapter=performance&tproject_id=N`
   populates the text and disables controls for users without write rights;
   `POST ?action=save` persists and refreshes. Project id is taken from
   `?tproject_id=` / `?tprojectId=` and falls back to the BFF session context;
   401 redirects to login and 403/400/other states get localized messages.
3. **Add only the missing report title mapping.** `chapterTitle()` maps
   `performance` to the pre-existing `ts.chapterPerformance` key. That single
   map is shared by panel 11 and the Markdown export used by `window.print()`
   (PDF), so both surfaces show a translated chapter name.

### Alternatives rejected

- Extending `testproject_strategy_docs` with a pseudo-document would have
  polluted the authored-document payload and hidden the chapter-code dimension.
- A performance-only BFF/table would have duplicated rights, audit and upsert
  logic already provided by `api/strategychapter`.
- A generic loop over all chapter pages is an architecture-sized change. This
  issue is scoped to chapter 22, and the allowlist design leaves the other
  chapters ready for the same one-line treatment.

## Files changed

- `api/strategychapter/index.php` — `performance` added to `schapterCodes()`
  and the documented route contract.
- `gui/templates/strategy/nfrPerformance.html` — chapter editor markup + load/save
  wiring.
- `gui/templates/results/strategyReport.html` — `performance` chapter title mapping.
- `gui/templates/i18n/{de,en,es,fr,it,ja,pt,ro,ru,zh}.json` — four
  `ts.perfNotes*` keys in every locale.
- `tmp/TLU_Test_Cases.md` — suite `Regression — Issue #2124`.
- `CHANGELOG` — `[BUGFIX] - #2124` entry.

## Verification

- Pre-fix: 0 textareas, 0 buttons, zero BFF requests; authenticated init returned
  400 `bad_chapter` for `performance` while the sibling `accessibility` code
  returned 200.
- Post-fix: `GET init` 200, `POST save` 200, reload restored the verbatim
  two-line text; DB row
  `(1, performance, Load test: 500 VUs, p95 < 2s.\nStress + soak run before each release., author_id=1, 2026-11-30 10:56:52)`.
- Report panel 11 showed the note under the localized `Performance Testing`
  title; `buildMarkdown()` contained the same heading and text.
- No-project context showed the localized `Select a test project first.` state
  with disabled controls; a project read-only user saw the text with
  textarea/Save disabled and a direct POST returned 403 `no_right`.
- Gates: `php -l` ×2, extracted-JS `node --check`, all ten JSON bundles,
  i18n coverage gate 9/9 PASS (14 457 keys/bundle), suite gate
  34 PASS / 0 FAIL.
- Event Viewer: 5 rows, all `log_level=16` AUDIT including
  `STRATEGY_CHAPTER_SAVE`, 0 Error/Warning entries.
- Code review: no findings.

## Result

PASS — Fixes #2124. Refs #2101, #2125, #2126, #2127, #2128, #2129, #2130.
