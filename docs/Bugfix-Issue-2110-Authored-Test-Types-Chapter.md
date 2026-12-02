# Bugfix — Issue #2110: authored Test Types chapter text

## Symptom

Chapter 6 (*Test Types*) was a read-only reference page. Opening
`gui/templates/strategy/testTypes.html?tproject_id=1` returned HTTP 200, but the
DOM had no `<textarea>` and no Save action, and the network panel showed no BFF
call (`grep -c '<textarea>'` = 0). A team could not record the functional and
non-functional test types agreed for its project, so the generated Test Strategy
report had nothing to aggregate for this chapter.

## Root cause

- `gui/templates/strategy/testTypes.html` rendered only the two static
  translated columns (Functional types / Non-functional types) plus the i18n
  bootstrap; it never called the chapter-notes BFF.
- The persistence path used by the other authored chapters is gated by
  `schapterCodes()` in `api/strategychapter/index.php:83`. That allowlist had no
  `testTypes` entry, so both `GET init` and `POST save` answered HTTP 400
  `bad_chapter`, although `api/strategy/index.php:63` already exposed chapter 6.
- `api/strategyreport/index.php` already aggregates every row of
  `testproject_strategy_chapters`, so no report-BFF change was needed. But the
  title map `chapterTitle()` in `gui/templates/results/strategyReport.html:314`
  knew the other chapter codes and not `testTypes`, so any saved row would have
  been displayed under the raw code instead of the localized `ts.chapterTypes`.
- The four `ts.typesNotes*` keys did not exist in any of the ten client bundles,
  though `ts.chapterTypes` already existed for the chapter list.

## Approach chosen

1. **Extend the existing allowlist, not the schema.** A single `testTypes`
   entry in `schapterCodes()` joins the sibling chapter codes. The existing
   `testproject_strategy_chapters` table is keyed by
   `(testproject_id, chapter_code)`, so its atomic upsert, project scope, rights
   checks, 20 000-character cap and `STRATEGY_CHAPTER_SAVE` AUDIT event work
   unchanged. A separate table/API would duplicate that infrastructure without
   providing extra isolation.
2. **Mirror the sibling Dashio editors in the existing page.** The page now has
   a labeled `#typesText` textarea, `#btnSave`, author/update metadata and a
   translated status region.
   `GET /api/strategychapter/index.php?action=init&chapter=testTypes&tproject_id=N`
   populates the text and disables controls for users without write rights;
   `POST ?action=save` persists and refreshes. The project id comes from
   `?tproject_id=` / `?tprojectId=` with the BFF session context as fallback;
   401 redirects to login, while 403/400/other failures get localized messages.
3. **Add only the missing report title mapping.** `chapterTitle()` maps
   `testTypes` to the pre-existing `ts.chapterTypes` key. That map drives panel
   11, while PDF/print (`window.print()`) renders the live report DOM directly,
   so both surfaces show the translated chapter name.

### Alternatives rejected

- Storing the text as a pseudo-document in `testproject_strategy_docs` would
  pollute the nine-section authored document payload and hide the chapter-code
  dimension.
- A Test-Types-only BFF/table would duplicate the rights, audit and upsert logic
  already provided by `api/strategychapter`.
- A generic loop that adds an editor to every chapter page is an
  architecture-sized change; this issue is scoped to chapter 6, and the
  allowlist design leaves the other chapters ready for the same one-line fix.

## Files changed

- `api/strategychapter/index.php` — `testTypes` added to `schapterCodes()` and
  the documented route contract.
- `gui/templates/strategy/testTypes.html` — chapter editor markup + load/save
  wiring.
- `gui/templates/results/strategyReport.html` — `testTypes` chapter title
  mapping.
- `gui/templates/i18n/{de,en,es,fr,it,ja,pt,ro,ru,zh}.json` — four
  `ts.typesNotes*` keys in every locale.
- `tmp/TLU_Test_Cases.md` — suite `Regression — Issue #2110`.
- `CHANGELOG` — `[KEY BUGFIX] - #2110` entry.

## Verification

- Pre-fix: 0 textareas, no Save, zero BFF requests; `schapterCodes()` had no
  `testTypes`, and both GET/POST probes returned 400 `bad_chapter` (while
  `chapter=testLevels` returned 200 ok as a control).
- Post-fix: `GET init` 200, `POST save` 200, reload restored a three-line note;
  DB row `(testproject_id=1, chapter_code=testTypes, author_id=1,
  update_ts=2026-12-02 06:07:44)` with newlines preserved; a second save kept
  `COUNT(*)=1` (unique key).
- Report panel 11 showed the note under the localized `Test Types` title;
  PDF/print reuse the same DOM.
- Project read-only user `viewer2110` (`tester` role: `mgt_view_tc`, no
  `mgt_modify_tc`) saw `can_modify=false` from `init` and disabled controls; a
  direct POST returned 403 `no_right` with the row unchanged. Unknown chapter →
  400 `bad_chapter`; unknown project → 404 `tproject_not_found`; sibling
  `testLevels` → 200 `ok`.
- Gates: `php -l` clean, extracted-JS `node --check` clean,
  `python3 -m json.tool` clean on all ten bundles, i18n coverage gate 9/9 PASS,
  suite gate G1805 34 PASS / 0 FAIL.
- Event Viewer: only `log_level=16` AUDIT rows (`LOGIN`, `STRATEGY_CHAPTER_SAVE`),
  0 Error/Warning entries. Browser console clean on a normal admin load.
- Code review: APPROVE, no blocking or non-blocking findings.

## Result

PASS — Fixes #2110. Refs #2101, #2109.
