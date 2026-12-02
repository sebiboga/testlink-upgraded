# Bugfix — Issue #2143: chapter editors keep the "Notes saved." status after save

## Symptom

On every authored Test Strategy chapter editor (`intro`, `objectives`, `scope`,
`approach`, `testLevels`, `testTypes`, `bugLifecycle` and the seven `nfr*`
pages), clicking **Save notes** updated the database and the metadata line but
showed no success feedback. The localized status span (`Notes saved.`) appeared
for only ~9 ms and was then empty.

## Root cause

The save and the refresh are two separate requests:

- `saveNotes().done()` sets the localized saved message, then calls
  `loadNotes()` to refresh the author/updated metadata.
- `loadNotes()`'s success handler ended with an unconditional
  `<chapter>Message('', '')`, so the `init` response cleared the message that
  the save had just set.

Measured with a `MutationObserver` on `#bugLifecycleStatus` before the fix:

```
+15604.8 ms  text="Notes saved."  class="ok"
+15613.8 ms  text=""              class=""     (cleared by loadNotes success)
```

The `POST /api/strategychapter/index.php?action=save` route was never at fault:
it returned `200 {"status":"ok",...,"updated":"..."}`, upserted the row and
logged the AUDIT event. All 14 chapter pages had copied the same ordering.

## Approach chosen

Give `loadNotes()` an explicit `keepStatus` parameter. The success handler only
clears the status when `keepStatus` is falsy; `saveNotes().done()` now calls
`loadNotes(true)` after setting the saved message. The metadata still refreshes
from the `init` payload, and the initial page load keeps calling `loadNotes()`
with no argument, so it still starts with an empty status.

### Alternatives rejected

- **Drop the reload and update the metadata from the save response.** The save
  response carries `updated` but not the author login, so the “Updated … by …”
  line would have regressed.
- **Reapply the message after a timer.** Racy and would still flash empty
  between the two responses.
- **Remove the clear from `loadNotes()` entirely.** A later manual load could
  then leave a stale message or show a success colour with no text.
- A shared JS module for the 14 near-identical pages is an architecture-sized
  change; the minimal parameter keeps the duplicate structure intact.

## Files changed

- `gui/templates/strategy/approach.html`
- `gui/templates/strategy/bugLifecycle.html`
- `gui/templates/strategy/intro.html`
- `gui/templates/strategy/objectives.html`
- `gui/templates/strategy/scope.html`
- `gui/templates/strategy/testLevels.html`
- `gui/templates/strategy/testTypes.html`
- `gui/templates/strategy/nfrAccessibility.html`
- `gui/templates/strategy/nfrCompatibility.html`
- `gui/templates/strategy/nfrMaintainability.html`
- `gui/templates/strategy/nfrPerformance.html`
- `gui/templates/strategy/nfrReliability.html`
- `gui/templates/strategy/nfrSecurity.html`
- `gui/templates/strategy/nfrUsability.html`
- `tmp/TLU_Test_Cases.md` — suite `Regression — Issue #2143`.
- `CHANGELOG` — `[KEY BUGFIX] - #2143` entry.

Each HTML page changed 6 lines: the `loadNotes(keepStatus)` signature, the
guarded clear and the `loadNotes(true)` save call. No BFF or i18n change was
needed; `ts.relSaved` and `ts.maintSaved` already exist in all bundles.

## Verification

- Pre-fix observer: saved status visible for 9 ms, final text empty while the
  meta timestamp had already advanced.
- Post-fix observer: initial status empty; after save the status remains
  `Notes saved.` / class `ok` after a 2 s wait; meta shows the fresh timestamp.
- All 14 chapter pages exercised with one save each in a same-origin iframe:
  every one ends with a non-empty `ok` status, the metadata advances and the
  textarea stays enabled. `nfrMaintainability` shows its own `Notes saved`
  (`ts.maintSaved`) wording.
- Offline save: `Could not save the notes.` / class `err`, button re-enabled.
- Read-only `guest2143` (view right only): textarea and button disabled,
  `canModify=false`, no false success message.
- Gates: extracted inline JS `node --check` OK on all 14 files; suite gate
  `TLU_REQUIRE_SUITE="Issue #2143"` → 34 PASS / 0 FAIL.
- Event table: only `log_level=16` AUDIT `STRATEGY_CHAPTER_SAVE` and LOGIN
  rows; 0 Error/Warning entries. Console clean on the admin flow.
- Code review: APPROVE, no blocking findings.

## Result

PASS — Fixes #2143. Refs #2104, #2106-#2110, #2123-#2130.
