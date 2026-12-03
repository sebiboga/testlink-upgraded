# Issue #2142 — Test Approach `approachNotes*` i18n keys missing from all locale bundles

## Summary

The Test Approach chapter editor (`gui/templates/strategy/approach.html`) renders its
title, hint, label and Save button through four i18n keys —
`ts.approachNotesTitle`, `ts.approachNotesHint`, `ts.approachNotesLabel`,
`ts.approachNotesSave`. None of the ten locale bundles defined them, so `TLi18n`
fell back to the raw key text.

## Symptom (pre-fix)

- `grep -c 'approachNotes' gui/templates/i18n/*.json` → `0` in `de,en,es,fr,it,ja,pt,ro,ru,zh`.
- The editor's "Project-specific notes" block showed `ts.approachNotesTitle`, etc.
- `bash ai/verify_i18n_coverage.sh` still passed: it compares every bundle against
  `en.json`, and `en.json` had lost the same keys, so all bundles "agreed".

## Root cause

Commit `611382459` ("feat(opencode): leftover changes from task-implementation run")
rewrote the tail of every locale bundle to add execute keys and, in the same edit,
dropped the four `ts.approachNotes*` keys that the Issue #2108 approach-chapter
feature had added. `git show 611382459 -- gui/templates/i18n/en.json` shows the four
`-` lines. This is pure locale data loss, not a logic bug.

Blast radius: `grep -rln approachNotes` (excluding JSON) matches only
`gui/templates/strategy/approach.html`; no JS/PHP/API consumes the keys.

## Approach (why this fix)

1. **Restore, do not retranslate blindly.** The exact translations still exist in
   `611382459^` for all ten bundles. Each was recovered and re-inserted in
   alphabetical position (after `ts.approachHeaderSub`, before `ts.backToStrategy`)
   to keep the bundle ordering stable and avoid touching unrelated lines.
2. **Pin the keys.** `ai/required_i18n_keys.txt` exists precisely for this class of
   regression (issue #2131): a reference-level deletion of `en.json` keys is
   invisible to the coverage gate. Appending the four keys makes a future silent
   deletion fail `ai/verify_i18n_coverage.sh`.
3. Rejected: rewriting the bundles with `json.dump` (would reformat the whole file
   and race with concurrent agents appending keys) and adding a one-off script
   (the manifest is the established guardrail).

## Files changed

- `gui/templates/i18n/{de,en,es,fr,it,ja,pt,ro,ru,zh}.json`: restored the four
  `ts.approachNotes*` keys with their pre-regression translations.
- `ai/required_i18n_keys.txt`: pinned the four keys so the i18n gate catches a
  reference-level deletion.

## Verification

- `python3 -m json.tool` on all ten bundles: OK.
- `bash ai/verify_i18n_coverage.sh`: `9 bundle(s) passed, 0 failed`, 14649 keys each.
- Browser (en): title `Project-specific notes`, hint `Record the test approach,
  techniques and priorities agreed for your project.`, label `Test approach notes`,
  button `Save notes`; zero raw `ts.*` keys.
- Browser (ro): `Note specifice proiectului`, `Înregistrați abordarea de testare,
  tehnicile și prioritățile agreate pentru proiectul dvs.`,
  `Note despre abordarea de testare`, `Salvează notele`; zero raw keys.
- Save → `Notes saved.`, meta `Updated: … by admin`; reload returns the saved text.
- `events` table: only `log_level=16` AUDIT rows, no Error/Warning.
- `TLU_REQUIRE_SUITE="Issue #2142" bash ai/verify_test_suites.sh`: PASS.

## Commit

`fix/issue-2142` — restore commit + regression suite commit (see issue close comment).
