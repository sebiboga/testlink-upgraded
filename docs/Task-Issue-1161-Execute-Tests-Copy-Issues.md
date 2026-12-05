# Execute Tests — Copy Issues from Latest Execution (Task #1161)

Ports the legacy **"Copy bugs/issues from latest execution on this build/platform"**
checkbox (`exec_cfg->copyLatestExecIssues`, TestLink 1.9.20) into the modern
Execute Tests screen. GitHub issue
[#1161](https://github.com/sebiboga/testlink-upgraded/issues/1161).

**Path:** Execute → Execute Tests
**URL:** `gui/templates/execute/execTest.html?tproject_id=<id>&tplan_id=<id>`
**BFF API:** `api/execute/index.php`
**Right:** `testplan_execute` (write) enforced server-side; the copy flag is
additionally gated on the server-side config.

---
## 1. Legacy behaviour (the spec)

- The checkbox is rendered only when `$tlCfg->exec_cfg->copyLatestExecIssues->enabled`
  is TRUE and is pre-checked when `->default` is TRUE:
  - `gui/templates/dashio/execute/include/exec_controls.inc.tpl:74-79`
  - `gui/templates/dashio/execute/include/exec_img_controls.inc.tpl:91-97`
- Config: `config.inc.php:1197-1208` (both default FALSE).
- On save, the bug ids linked to the **system-wide latest execution** of the same
  `tcversion_id` are re-linked onto the new execution:
  - `lib/functions/exec.inc.php:766` `copyIssues($db, $source, $dest)`
  - source id from `testcase::getSystemWideLastestExecutionID()` —
    `SELECT MAX(id) FROM executions WHERE tcversion_id = ?`
    (`lib/functions/testcase.class.php:8433`).

## 2. Modern implementation

| Layer | Change |
|---|---|
| BFF `?action=init` | exposes `copy_latest_exec_issues_enabled` and `copy_latest_exec_issues_default`, read defensively from `exec_cfg->copyLatestExecIssues`. |
| BFF `?action=save` | parses `copy_issues`, **re-checks `enabled` server-side** so a forged payload cannot bypass config, captures `MAX(executions.id)` for the `tcversion_id` **before** `write_execution()` (otherwise the fresh row becomes the source), then calls legacy `copyIssues()`. Returns `copy_issues: {requested, status_ok, copied}` and writes an AUDIT event. Best-effort: a copy failure never fails the execution save. |
| UI `execTest.html` | `renderCopyIssuesBlock()` renders the checkbox after the Linked Bugs card only when enabled, pre-checked from `->default`, disabled in read-only mode. `saveExecution()` posts `copy_issues=1`. A success toast uses `exe.copyIssuesDone`. |

## 3. i18n keys

Added to all 10 bundles (`en, de, es, fr, it, ja, pt, ro, ru, zh`):

- `exe.copyLatestIssues` — checkbox label
- `exe.copyIssuesDone` — success toast

`bash ai/verify_i18n_coverage.sh` passes (9 bundles compared, 0 missing).

## 4. Security

- Write right `testplan_execute` is required (pre-existing check).
- The feature is **re-gated on the config flag server-side**, not only in the UI.
- The copy source and destination ids are `intval`-coerced; `copyIssues()` is the
  same audited legacy helper used by the Set Results screen.

## 5. Testing

Fixture `tmp/fixtures_1161.php` creates project `CopyIssues1161` / plan / open build /
one test case with an **older** execution (`CI-OLD-1`) and a **latest** execution
(`CI-LATEST-1`, `CI-LATEST-2`).

- Before the change the Execute Tests form had no copy-issues control and the BFF
  silently ignored `copy_issues`.
- After: with `enabled`+`default` TRUE the checkbox renders pre-checked; saving a new
  execution re-links `CI-LATEST-1`/`CI-LATEST-2` (never `CI-OLD-1`) and the toast
  appears; with `enabled` FALSE the checkbox is not rendered and a forged
  `copy_issues=1` POST returns `requested:0` with no bugs copied.
- `php -l api/execute/index.php` PASS; i18n gate 9/9 PASS; Event Viewer clean.
