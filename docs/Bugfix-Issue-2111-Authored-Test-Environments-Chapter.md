# Bugfix — Issue #2111: authored Test Environments chapter text

## Symptom

Chapter 8 (*Test Environments*) was a read-only reference page. Opening
`gui/templates/strategy/environments.html?tproject_id=1` returned HTTP 200, but
the DOM had no `<textarea>`, no Save action and no project-scoped editor
(`grep -c '<textarea>'` = 0). A team could not record the environments its
project actually uses, so the generated Test Strategy report had nothing to
aggregate for this chapter.

## Root cause

- `gui/templates/strategy/environments.html` rendered only the two static
  translated columns (Environment types / Environment requirements) plus the
  i18n bootstrap; it never called the chapter-notes BFF.
- The persistence path used by the other authored chapters is gated by
  `schapterCodes()` in `api/strategychapter/index.php:84`. That allowlist had no
  `environments` entry, so both `GET init` and `POST save` answered HTTP 400
  `bad_chapter`, although `api/strategy/index.php:65` already exposed chapter 8.
- `api/strategyreport/index.php` already aggregates every row of
  `testproject_strategy_chapters`, so no report-BFF change was needed. But the
  title map `chapterTitle()` in `gui/templates/results/strategyReport.html:314`
  knew the other chapter codes and not `environments`, so any saved row would
  have been displayed under the raw code instead of the localized
  `ts.chapterEnv`.

## Approach chosen

1. **Extend the existing allowlist, not the schema.** A single `environments`
   entry in `schapterCodes()` joins the sibling chapter codes. The existing
   `testproject_strategy_chapters` table is keyed by
   `(testproject_id, chapter_code)`, so its atomic upsert, project scope, rights
   checks, 20 000-character cap and `STRATEGY_CHAPTER_SAVE` AUDIT event work
   unchanged. A separate table/API would duplicate that infrastructure without
   providing extra isolation.
2. **Mirror the sibling Dashio editors in the existing page.** The page now has
   a labeled `#envText` textarea, `#btnSave`, author/update metadata and a
   translated status region, while keeping both static reference columns.
   `GET /api/strategychapter/index.php?action=init&chapter=environments&tproject_id=N`
   populates the text and disables controls for users without write rights;
   `POST ?action=save` persists and refreshes. The project id comes from
   `?tproject_id=` / `?tprojectId=` with the BFF session context as fallback;
   401 redirects to login, while 403/400/other failures get localized messages.
3. **Add only the missing report title mapping.** `chapterTitle()` maps
   `environments` to the pre-existing `ts.chapterEnv` key. That map drives panel
   11, while PDF/print (`window.print()`) renders the live report DOM directly,
   so both surfaces show the translated chapter name.
4. **Reuse the existing generic editor messages.** Only the two
   chapter-specific keys (`ts.envNotesHint`, `ts.envNotesLabel`) were added to
   all ten bundles; title/save/meta/status messages reuse the established
   `ts.rel*` keys, matching the sibling chapters.

### Alternatives rejected

- Storing the text as a pseudo-document in `testproject_strategy_docs` would
  pollute the nine-section authored document payload and hide the chapter-code
  dimension.
- A Test-Environments-only BFF/table would duplicate the rights, audit and
  upsert logic already provided by `api/strategychapter`.
- A generic loop that adds an editor to every chapter page is an
  architecture-sized change; this issue is scoped to chapter 8, and the
  allowlist design leaves the other chapters ready for the same one-line fix.

## Files changed

- `api/strategychapter/index.php` — `environments` added to `schapterCodes()`
  and the documented route contract.
- `gui/templates/strategy/environments.html` — chapter editor markup + load/save
  wiring; static reference columns preserved.
- `gui/templates/results/strategyReport.html` — `environments` chapter title
  mapping (`ts.chapterEnv`).
- `gui/templates/i18n/{de,en,es,fr,it,ja,pt,ro,ru,zh}.json` — two
  `ts.envNotes*` keys in every locale.
- `tmp/TLU_Test_Cases.md` — suite `Regression — Issue #2111`.
- `CHANGELOG` — `[KEY BUGFIX] - #2111` entry.
- `docs/screenshots/issue-2111-*` — before, saved and report screenshots.

## Verification

- Pre-fix: 0 textareas, no Save, zero BFF requests; `schapterCodes()` had no
  `environments`, and the GET probe returned 400 `bad_chapter`.
- Post-fix: `GET init` 200 with `can_modify=true`, `POST save` 200; reload
  restored the note; DB row
  `(testproject_id=1, chapter_code=environments, author_id=1,
  update_ts=2026-12-03 08:10:18)` present.
- Report API returned `chapters:["environments"]`; report panel 11 showed the
  note under the localized `Test Environments` title plus author/updated.
- Project read-only user `viewer2111` (guest role: `mgt_view_tc`, no
  `mgt_modify_tc`) saw `can_modify=false`, disabled controls and an empty
  status; a direct POST returned 403 `no_right`. Unauthenticated read → 401.
- Gates: `php -l` clean, `python3 -m json.tool` clean on all ten bundles, i18n
  coverage gate 9/9 PASS, suite gate PASS.
- Event Viewer: only `log_level=16` AUDIT rows (`LOGIN`,
  `STRATEGY_CHAPTER_SAVE`), 0 Error/Warning entries.

## Result

PASS — Fixes #2111. Refs #2101, #2104, #2110.
