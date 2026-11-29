# Bugfix — Issue #2131: authored Test Strategy i18n keys lost in all bundles

## Symptom

The 15 i18n keys introduced by #2130 for the project-specific Maintainability &
Portability chapter notes were absent from **all ten locale bundles**
(`de, en, es, fr, it, ja, pt, ro, ru, zh`). `gui/templates/strategy/nfrMaintainability.html`
painted the raw keys `ts.maintAuthoredTitle`, `ts.maintAuthoredHint`,
`ts.maintTextLabel` (label and textbox) and `ts.maintSave` (button) instead of
translated text; panel 11 of `gui/templates/results/strategyReport.html` showed
`strat.secChapterNotes` and `strat.chapterNotesEmpty` in the heading, empty
state and Markdown/HTML export. The behaviour comes from the established
fallback in `gui/templates/i18n/i18n.js:175`: `var str = _strings[key] || key;`
— no exception, no log line, no failed build.

## Root cause

Two commits edited the **last lines of the same JSON files**:

1. `f21665fb7` (#2130) appended 15 keys (`ts.maint*` × 13,
   `strat.secChapterNotes`, `strat.chapterNotesEmpty`) to every bundle.
2. `a021fc580` (#1151) rewrote that tail block to add four `exe.requirements*`
   keys for the linked-requirements section of `execTest.html`, replacing the
   #2130 lines. The #1151 change was correct for its own screen but clobbered
   the earlier addition in all ten bundles.

`ai/verify_i18n_coverage.sh` could not see it: it treats `en.json` as the
reference and checks that the nine translated bundles cover it. Because the
reference lost the same 15 keys, all counts stayed equal (14123 keys per
bundle) and the gate reported `9 bundle(s) passed, 0 failed`. This is a
different failure mode from #1844, where only translated bundles were short.

## Approach

- **Restore, do not regenerate.** For each bundle, the original value of each
  of the 15 keys was read from `git show f21665fb7:gui/templates/i18n/<locale>.json`
  and appended after the current `exe.*` tail. Existing lines are byte-for-byte
  unchanged, so concurrent agents' additions survive and the translations stay
  locale-specific (e.g. Romanian *Note specifice proiectului*, not English
  fallback text).
- **Pin the keys.** `ai/required_i18n_keys.txt` lists the 15 keys. A new check
  in `ai/verify_i18n_coverage.sh` fails when a pinned key is missing from
  `en.json` **or** from any locale bundle, which closes the reference-deletion
  blind spot without scanning every template for keys (that would fail on
  unrelated historical gaps such as `closure.item_` or `reqe.customFields`).
- **Fail-closed by design (code-review finding):** `SCRIPT_DIR` is resolved
  *before* the script `cd`s to the git root, so invoking it from a subdirectory
  (`cd gui/templates && bash ../../ai/verify_i18n_coverage.sh`) still finds the
  manifest. A missing, empty or unreadable manifest is a hard FAIL instead of
  silently reducing the gate to the old blind per-bundle comparison; the
  manifest is parsed with `utf-8-sig` (BOM-safe) and inline `#` comments are
  stripped. `--report` emits `WARN` for required gaps and still prints the
  regular report; reference failures are counted separately from bundle
  failures. Measured: all six scenarios exit as expected (0 / 1 / 0 / 0 / 1 /
  help).
- **Alternatives rejected:** copying the English values to all bundles (loses
  translations and violates ai/AGENTS.md rule 3); rewriting each JSON from a
  parsed dict (reformats thousands of lines and invites another clobber);
  making the gate scan all `data-i18n` usages (large pre-existing gap set would
  turn the gate red for unrelated debt).

## Files changed

- `gui/templates/i18n/*.json` — 15 keys restored per locale (10 files).
- `ai/required_i18n_keys.txt` — new manifest of must-not-disappear keys.
- `ai/verify_i18n_coverage.sh` — required-key check, reference-level failure,
  corrected pass counting when the reference itself fails; header documents
  #2131 alongside #1844.
- `tmp/TLU_Test_Cases.md` — `Regression — Issue #2131` suite.
- `CHANGELOG`, `docs/`, wiki page and screenshots — evidence and trail.

## Rebase note

The base moved twice while this fix was open (`56bc5550f` with #2129, then
`cd0b32d63` with #2104): both added authored chapter keys to the same JSON tail
and #2129 independently restored the two shared `strat.*` keys. Each conflict
was resolved by taking the union (`stage :2` + the 13 missing `ts.maint*` keys
from `stage :3`), so the final tree contains all 15 keys alongside the newer
chapter keys; this branch's diff shows the 13 that were still missing.

## Verification

- `python3 -m json.tool` OK on all 10 bundles; real gate `14155 keys, 9/9 PASS`,
  exit 0; `bash -n ai/verify_i18n_coverage.sh` and `git diff --check` clean.
- Negative test: with `ts.maintEmpty` removed from all ten bundles in a temp
  copy (simulating #2131), the gate exits 1 with `FAIL en.json` plus 9 FAILs.
- Browser (headless Chromium, admin session): editor shows
  *Project-specific notes / Record how your project applies standards… /
  Maintainability & portability notes / No notes have been saved… / Save notes*;
  report panel 11 shows *11. Authored chapter notes* and its localized empty
  state; console clean. BFF `strategychapter` (init/list) and `strategyreport`
  (init) → 200; `events` has 0 rows with `log_level < 16`.
- `TLU_REQUIRE_SUITE="Issue #2131" bash ai/verify_test_suites.sh`: both own
  checks PASS (`no line removed`, `own suite heading present`); the overall
  exit 1 comes from inherited historical clobber-commit failures in the shared
  suite file, documented in the suite addendum.
