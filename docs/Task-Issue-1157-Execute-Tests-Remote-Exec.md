# Execute Tests — Remote/Automation Execution (`execute_cases`)

Feature implementation for GitHub issue [#1157](https://github.com/sebiboga/testlink-upgraded/issues/1157).

Legacy TestLink showed an **Execute and Save Results** button on the execution
screen when `$tlCfg->exec_cfg->enable_test_automation` was on
(`execSetResults.tpl:275-278`). It handed the selected test case version to a
remote automation server over XML-RPC (`lib/functions/remote_exec.php`
`executeTestCase()`), wrote the returned result as an automated execution and
rendered the remote feedback block (`execSetResultsRemoteExec.inc.tpl`).

The modern **Execute Tests** screen (`gui/templates/execute/execTest.html` +
`api/execute/index.php`) had no equivalent. This task ports the whole feature.

## What changed

### BFF — `api/execute/index.php`

- `GET ?action=init` now returns `test_automation_enabled` from
  `exec_cfg->enable_test_automation` (the same flag that gated the legacy
  button).
- New `POST ?action=remoteExec` (JSON or form payload), mirroring
  `api/execsetresults/index.php` `remote_exec`:
  - requires a POST and an authenticated session with `testplan_execute` on the
    owning project;
  - rejects the call when the automation flag is off (403);
  - validates an active + open build of the plan and a platform linked to the
    plan;
  - resolves the version, verifies it belongs to the test case and is linked to
    the plan;
  - **gates on `tcversions.execution_type = TESTCASE_EXECUTION_TYPE_AUTO` (2)**
    — manual versions are refused with a 400;
  - resolves the design-time automation endpoint through
    `cfield_mgr::getXMLRPCServerParams($tcversionId, $featureId)`
    (`RE-XMLRPC_url_*` custom fields);
  - runs the legacy `executeTestCase()` XML-RPC call;
  - on a `scheduled=now` answer writes an `executions` row with
    `execution_type = AUTO`, the correct `tcversion_number`, status and notes;
  - normalizes both code (`p`/`f`/`b`) and domain-word (`passed`/`failed`/
    `blocked`) answers; unknown answers fall back to Blocked;
  - returns the legacy feedback map: `status`, `status_verbose`, `notes`,
    `system` (`configProblems` / `connectionFailure`), `scheduled`, `timestamp`,
    `execution_id`.

### Screen — `gui/templates/execute/execTest.html`

- The form's action row shows **Execute and Save Results** only when the
  automation flag is on, the user has write access and the selected version is
  automated (`execution_type === 2`).
- The button calls `?action=remoteExec`, disables itself while the call is in
  flight and surfaces the feedback:
  - success → toast with the localized status + notes, then the form (prior
    execution and history) and the list badge are refreshed;
  - `configProblems` / `connectionFailure` → the localized server message;
  - future scheduling → scheduled toast with the server timestamp.
- Reuses the existing `esr.remoteExec`, `esr.remoteExecDone`,
  `esr.remoteExecErr`, `esr.remoteExecScheduled` and `esr.errRemoteClosedBuild`
  keys present in all 10 locale bundles — no new hardcoded strings.

## Rights, security and edge cases

- Anonymous → 401; no `testplan_execute` → 403.
- Automation flag off → 403 even if the version is automated.
- Closed/inactive build → 400.
- Platform not linked to the plan → 400.
- Version not linked to the plan / not belonging to the case → 404.
- Manual version → 400 "not marked as automated".
- Missing automation custom fields → `configProblems` feedback, no execution row.
- Automation server unreachable → `connectionFailure` feedback, no execution row.
- The shared BFF same-origin guard protects the POST (CSRF).

## Verification

- `php -l api/execute/index.php` clean; extracted inline JS `node --check`
  clean; `bash ai/verify_i18n_coverage.sh` 9/9 bundles PASS.
- Browser matrix (fixture `tmp/fixtures_1587.php` + plan-linked automated
  versions + XML-RPC mock on port 9999):
  - automation ON + automated version → button visible → click writes an AUTO
    execution and refreshes history;
  - manual version → no button, direct POST 400;
  - automation OFF → no button and direct POST 403;
  - no server CF → `configProblems`;
  - mock answers `passed` → stored as code `p`;
  - invalid platform/build → 400.
- `events` table: 0 new ERROR/WARNING rows.
- Test suite appended to `tmp/TLU_Test_Cases.md` and executed (PASS).

## Files

- `api/execute/index.php` — init flag + `remoteExec` action.
- `gui/templates/execute/execTest.html` — button, availability gate, feedback
  handler.
- `CHANGELOG` — one-line feature entry.
- `tmp/TLU_Test_Cases.md` — test suite.
