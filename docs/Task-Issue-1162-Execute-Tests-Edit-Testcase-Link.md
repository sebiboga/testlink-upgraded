# Task #1162 — Execute Tests: edit-testcase link on execution form

**Issue:** https://github.com/sebiboga/testlink-upgraded/issues/1162
**Screen:** `gui/templates/execute/execTest.html` (Execute Tests)
**BFF:** `api/execute/index.php`

## Gap (legacy vs modern)

Legacy (`lib/execute/execSetResults.php:1425-1426`) sets
`$gui->grants->edit_testcase = hasRight(mgt_modify_tc, tproject_id, tplan_id)`
and `gui/templates/tl-classic/execute/execTCaseHeader.inc.tpl:24-31` renders a
note_edit icon next to the test-case title that calls
`openTCaseWindow(tcase_id, tcversion_id, 'editOnExec&tplan_id=...')` to open the
spec in edit-on-execution mode.

Modern `execTest.html` rendered only the read-only version switcher and the BFF
(`init` / `tcDetails`) never exposed `edit_testcase`, so the edit-on-exec path
was unreachable from the Execute Tests screen (it already existed on the
Set Results popup).

## Implementation

- **BFF** (`api/execute/index.php`): compute `$canEditTestcase =
  $user->hasRight($db, 'mgt_modify_tc', $tprojectId, $tplanId)` in both
  `?action=init` and `?action=tcDetails`; return it as `grants.edit_testcase`
  (init adds the field to the existing grants object; tcDetails includes a
  `grants` object in the payload).
- **UI** (`gui/templates/execute/execTest.html`): when
  `current.grants.edit_testcase` is true, render a pencil icon next to the case
  title (`title` = `exe.showTcaseSpec`) that calls `openTcSpecWindow()`; the
  handler opens `gui/templates/testcases/tcView.html?tcase_id=&tcversion_id=
  &tproject_id=&editOnExec=1&tplan_id=...` in the named `TestCaseSpec` window
  (reusing the legacy window name). A `message` listener handles
  `tcedit-saved` and reloads the open case via `openCase()` + toast so
  summary/steps are not stale after an on-exec save.
- **i18n:** `exe.showTcaseSpec`, `exe.tcUpdated` added to all 10 locale bundles
  (`en,de,es,fr,it,ja,pt,ro,ru,zh`).

## Verification

- `php -l api/execute/index.php` — no syntax errors.
- `python3 -m json.tool` on all touched locale bundles — OK.
- `bash ai/verify_i18n_coverage.sh` — 9/9 bundles PASS, 0 missing.
- API (admin, fixture TP1/Plan1/TC One): `init` -> `grants.edit_testcase==1`;
  `tcDetails` -> `grants.edit_testcase==1` (see issue comment for curl evidence).
- Event Viewer: no new Error/Warning rows (`events` log_level 1/2 empty for the
  run window).

## Notes / limits

- Browser click-through (open popup, save, observe refresh) relies on the
  existing `tcView.html`/`tcEdit.html` `editOnExec` + `tcedit-saved` contract
  already used by `execSetResults.html`; API/permission contract verified live.
  Manual UI confirmation recommended on a deployed instance.
