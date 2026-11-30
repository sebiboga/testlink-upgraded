# Bugfix — Issue #2123: authored Bug Lifecycle chapter text

## Symptom

Chapter 21 (*Bug Lifecycle*) was a read-only reference page. Opening
`gui/templates/strategy/bugLifecycle.html?tproject_id=1` returned HTTP 200, but
the live DOM had no `<textarea>` and no Save action, and the network panel
showed no BFF call (`grep -c '<textarea'` = 0). Teams could not author the
project's defect lifecycle, states or GitHub mapping, so the Test Strategy
report had nothing to aggregate for this chapter.

## Root cause

- `gui/templates/strategy/bugLifecycle.html` rendered only translated static
  content; its script called `TLi18n` and nothing else.
- The persistence path introduced for the other authored chapters is gated by
  `schapterCodes()` in `api/strategychapter/index.php:83`. That allowlist had no
  `bugLifecycle` entry, so both `GET init` and `POST save` rejected the chapter
  with HTTP 400 `bad_chapter` even though `api/strategy/index.php:78` already
  exposed it as chapter 21.
- `api/strategyreport/index.php` already aggregates every `chapter_code` row for
  the project, so no report-BFF change was needed. The title map in
  `gui/templates/results/strategyReport.html` knew the other chapter codes but
  not `bugLifecycle`, so a new chapter would have been shown as the raw code.
- The four `ts.bugLifecycleNotes*` keys did not exist in any of the ten client
  bundles.

## Approach chosen

1. **Extend the existing allowlist, not the schema.** One entry in
   `schapterCodes()` adds `bugLifecycle` beside the sibling chapter codes. The
   existing `testproject_strategy_chapters` table is keyed by
   `(testproject_id, chapter_code)`, so its atomic upsert, project scope, rights
   checks, 20 000-character cap and `STRATEGY_CHAPTER_SAVE` AUDIT event work
   unchanged. A new table or API would duplicate that infrastructure without
   adding isolation.
2. **Mirror the sibling editors in the existing Dashio page.** The page now has
   a labeled `#bugLifecycleText` textarea, `#btnSave`, author/update metadata
   and a translated status region.
   `GET /api/strategychapter/index.php?action=init&chapter=bugLifecycle&tproject_id=N`
   populates the text and disables controls for users without write rights;
   `POST ?action=save` persists and refreshes. Project id is taken from
   `?tproject_id=` / `?tprojectId=` and falls back to the BFF session context;
   401 redirects to login and 403/400/other states get localized messages.
3. **Add only the missing report title mapping.** `chapterTitle()` maps
   `bugLifecycle` to the pre-existing `ts.chapterBugLifecycle` key. That single
   map is shared by panel 11 and the Markdown/HTML export used by
   `window.print()` (PDF), so both surfaces show a translated chapter name.

### Alternatives rejected

- Extending `testproject_strategy_docs` with a pseudo-document would have
  polluted the authored-document payload and hidden the chapter-code dimension.
- A Bug-Lifecycle-only BFF/table would have duplicated rights, audit and upsert
  logic already provided by `api/strategychapter`.
- A generic loop over all chapter pages is an architecture-sized change. This
  issue is scoped to chapter 21, and the allowlist design leaves the remaining
  chapters ready for the same one-line treatment.

## Files changed

- `api/strategychapter/index.php` — `bugLifecycle` added to `schapterCodes()`
  and the documented route contract.
- `gui/templates/strategy/bugLifecycle.html` — chapter editor markup + load/save
  wiring.
- `gui/templates/results/strategyReport.html` — `bugLifecycle` chapter title
  mapping.
- `gui/templates/i18n/{de,en,es,fr,it,ja,pt,ro,ru,zh}.json` — four
  `ts.bugLifecycleNotes*` keys in every locale.
- `tmp/TLU_Test_Cases.md` — suite `Regression — Issue #2123`.
- `CHANGELOG` — `[KEY BUGFIX] - #2123` entry.

## Verification

- Pre-fix: 0 textareas, no Save, zero BFF requests; `schapterCodes()` had no
  `bugLifecycle`.
- Post-fix: `GET init` 200, `POST save` 200, reload restored the text; DB row
  `(1, bugLifecycle, …, author_id=1, 2026-11-30 23:53:57)`.
- Report panel 11 showed the note under the localized `Bug Lifecycle` title;
  PDF/print reuse the same DOM.
- Project read-only user (`tester` role: `mgt_view_tc`, no `mgt_modify_tc`) saw
  `can_modify=false` from `init`; a direct POST returned 403 `no_right` with the
  row unchanged. Anonymous `init` → 401 `session_expired`; `chapter=bogus` → 400
  `bad_chapter`.
- Gates: `php -l` clean, extracted-JS `node --check` clean, all ten JSON
  bundles valid, i18n coverage gate 9/9 PASS (14 474 keys/bundle, 0 missing),
  suite gate G1805 34 PASS / 0 FAIL.
- Event Viewer: only `log_level=16` AUDIT rows (`STRATEGY_CHAPTER_SAVE`,
  LOGIN), 0 Error/Warning entries. Browser console clean on the admin flow.
- Code review: no findings.

## Result

PASS — Fixes #2123. Refs #2101, #2104, #2108.
