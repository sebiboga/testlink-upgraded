# Bugfix — Issue #2119: authored Change & Configuration Management chapter text

## Symptom

Chapter 16 (*Change & Configuration Management*) of the modern Test Strategy was a
read-only reference page. With fixture project 1 (`I2119`, prefix `I2119`), opening
`gui/templates/strategy/changeConfig.html?tproject_id=1` served HTTP 200 but had
**0 textareas and 0 Save buttons** — only the two static cards (`Change control`,
`Configuration`). An authenticated
`GET /api/strategychapter/index.php?action=init&tproject_id=1&chapter=changeConfig`
returned HTTP 400 `bad_chapter`, so no project-specific prose could be recorded,
stored or aggregated into the Test Strategy report/PDF.

## Root cause

- `gui/templates/strategy/changeConfig.html` rendered only the translated static
  cards; its script loaded jQuery + `TLi18n` but never called the chapter BFF. The
  authored-chapter series (#2101, #2104..#2130) never included chapter 16.
- `api/strategychapter/index.php` — `schapterCodes()` did not list `changeConfig`,
  so both read and write gates rejected it with HTTP 400 `bad_chapter`. The upsert
  and payload mapper are code-agnostic and `testproject_strategy_chapters` is keyed
  generically by `(testproject_id, chapter_code)`, so only the allowlist was missing.
- `api/strategyreport/index.php` already aggregates every
  `testproject_strategy_chapters` row, but `chapterTitle()` in
  `gui/templates/results/strategyReport.html` lacked a `changeConfig` entry for the
  existing `ts.chapterCfg` locale key.
- No `ts.changeConfigNotes*` labels existed; two keys were needed in each of the ten
  bundles plus `ai/required_i18n_keys.txt` (the #2131 reference-level guard). The
  editor title and Save button reuse the shared `ts.relAuthoredTitle` / `ts.relSave`
  keys used by the sibling authored chapters.

## Approach chosen

1. **Extend the existing allowlist, not the schema.** Adding `changeConfig` to
   `schapterCodes()` reuses the session/same-origin BFF, project-scoped rights
   (`mgt_view_tc` read, `mgt_modify_tc` write), the 20 000-character cap, lazy
   schema, atomic `UNIQUE (testproject_id, chapter_code)` upsert and the
   `STRATEGY_CHAPTER_SAVE` AUDIT event. No new table, endpoint or migration.
2. **Mirror the established Dashio editor on the chapter page.** Added the teal
   `.editor` card with a labeled `#changeConfigText` textarea (`maxlength=20000`),
   `#changeConfigMeta` author/update line, `#btnSave` and a localized
   `#changeConfigStatus` region. `GET init` fills the stored text, resolves the
   project from `?tproject_id=` / `?tprojectId=` and rewrites the back link;
   `context.can_modify=false` disables the textarea/button. `POST save` persists and
   reloads while keeping `Notes saved.` visible (the #2143 pattern). 401 redirects
   to login, 403 shows the shared read-only message, 400 the no-project message,
   anything else a localized load/save error. The static reference cards are kept.
3. **Add only the missing report title mapping.** `chapterTitle()` maps
   `changeConfig` to `ts.chapterCfg`. The same map feeds report panel 11 and the
   Markdown/HTML export + PDF print path; no strategy-report BFF change was needed.

### Alternatives rejected

- A tenth authored `strategyDoc` section would break the fixed nine-section #2101
  contract and lose the chapter-code dimension the report already understands.
- A chapter-only table/API would duplicate auth, rights, upsert, audit and report
  aggregation already provided by `api/strategychapter`.
- A client-only `localStorage` textarea would not be project-scoped, rights-guarded,
  audited or exported.

## Files changed

- `api/strategychapter/index.php` — `changeConfig` added to `schapterCodes()` and route docs.
- `gui/templates/strategy/changeConfig.html` — Dashio editor markup + load/save wiring.
- `gui/templates/results/strategyReport.html` — `changeConfig` chapter title mapping.
- `gui/templates/i18n/{de,en,es,fr,it,ja,pt,ro,ru,zh}.json` — two
  `ts.changeConfigNotes*` keys per locale (localized).
- `ai/required_i18n_keys.txt` — two new keys pinned against the #2131 clobber pattern.
- `CHANGELOG` — `[KEY BUGFIX] - #2119` entry.
- `tmp/TLU_Test_Cases.md` — suite `Regression — Issue #2119`.
- `docs/screenshots/issue-2119-change-config-editor.png`,
  `docs/screenshots/issue-2119-strategy-report-chapter-notes.png` — browser evidence.

## Verification

- Pre-fix: 0 textareas/0 Save buttons; `init&chapter=changeConfig` → 400
  `bad_chapter`; control `chapter=training` → 200.
- Post-fix: `init` → 200 with `can_modify:true`; `POST save` with
  `Schimbări controlate — build v2.0 ✓\nLinia 2` → 200, re-init returned the exact
  UTF-8 text, author `admin` and `update_ts`; DB row
  `testproject_id=1, chapter_code=changeConfig, author_id=1`.
- Report: `GET api/strategyreport/index.php?action=init&tproject_id=1` returned the
  `changeConfig` chapter row; panel 11 rendered the localized title
  **Change & Configuration Management** with the authored body, so Markdown/HTML
  export and PDF print carry it too.
- Rights/error matrix: `chapter=bogus` → 400 `bad_chapter`; read-only role-7 user
  `viewer` → init 200 `can_modify:false`, save 403 `no_right`; sibling `training`
  still 200.
- Browser (admin): editor preloads saved text, Save shows `Notes saved.`, reload
  keeps text + author/timestamp; no console errors.
- Gates: `php -l api/strategychapter/index.php` OK; `python3 -m json.tool` OK for all
  ten bundles; `bash ai/verify_i18n_coverage.sh` PASS (9/9, 0 missing);
  `TLU_REQUIRE_SUITE="Issue #2119" bash ai/verify_test_suites.sh` PASS (34/34, 0 FAIL).
- Event Viewer: `events` table stayed empty — 0 Error/Warning entries.

## Commits

- `99f5aecd5` — fix (#2119): allowlist + editor + report map + i18n + CHANGELOG.
- `8123b4781` — regression suite for the chapter editor.
- `ac318b798` — documentation + screenshots for the fix.
