# Bugfix Issue #2153 — `by_status` 500: `get_bugs_for_exec()` undefined (ITS-enabled plan)

Class of defect: the `by_status` report action called `get_bugs_for_exec()` but
never loaded the file that defines it, so the first assigned executed row on a
project with an issue tracker crashed with a PHP fatal (HTTP 500).

## Symptom

`GET /api/reports/index.php?action=by_status&tproject_id=<p>&tplan_id=<t>`
returned HTTP 500 (empty body) for the common case: project with no execution
custom fields, at least one failed/blocked execution with a tester assignment,
and issue-tracker integration enabled on the project.

Server log:

```
[500]: GET /api/reports/index.php?action=by_status&...
Uncaught Error: Call to undefined function get_bugs_for_exec()
  in api/reports/index.php:2406
```

The same request returned HTTP 200 when the metrics set was empty (no assignment
rows), so the crash only fired once the metrics loop was entered.

## Root cause chain

1. `api/reports/index.php` `by_status` builds per-row bug links when
   `$bugInterfaceOn && $its` is true and the row is not `not_run`
   (`:2404-2419` post-fix / `:2406` pre-fix): it calls
   `get_bugs_for_exec($db, $its, $exec['executions_id'], ['id','summary'])`.
2. `get_bugs_for_exec()` is defined in `lib/functions/exec.inc.php:420`.
3. `exec.inc.php` was `require_once`'d only at `api/reports/index.php:4087`,
   inside the unrelated `issues_by_target_for_tproject_for_tester` action.
   `by_status` reaches the call first -> undefined function fatal under PHP 8.3.
4. The originally reported `count(null)` on
   `get_linked_cfields_at_execution()` at `:2332` for projects with no linked
   execution custom fields was already guarded on HEAD (`is_array($cfSet)`),
   commit `1a349068a`; the undefined-function fatal was the next bomb on the
   same path.

## Fix and why this method

```php
require_once(__DIR__ . '/../../lib/functions/exec.inc.php');
```

Added in the `by_status` action setup (after `$tcaseMgr` init, before the loop),
next to the existing manager setup. `require_once` makes the later include at
`:4087` (other action) idempotent. Action-scoped, no behaviour change, matches
the existing pattern used by `issues_by_target_for_tproject_for_tester`.

Rejected alternatives: a global/top-of-file require would work but widens scope
unnecessarily; a `function_exists` guard would be redundant and inconsistent
with the existing action-local require at `:4087`.

## Verification

- Repro (fixture `tmp/fixtures_1560.php`, tproject 1 / tplan 2 / tcase 4 exec=f,
  tester assignment row, ITS enabled): before fix HTTP 500 + log fatal above;
  after fix HTTP 200 JSON `status=ok`, `hasData=true`, failed row rendered with
  `bugs:[]`, `cf_columns:[]`, `without_bugs_counter=1`.
- Regression: `status=blocked` -> HTTP 200 `hasData=false`; `status=not_run` ->
  HTTP 200 `hasData=false`. Empty-metrics (no assignment) path unchanged (HTTP
  200). `php -l api/reports/index.php` clean.
- Event Viewer: no new Error/Warning attributable to the fix (id=3 WARNING
  "string 'no_notrun_with_tester' is not localized..." is a pre-existing missing
  locale key surfaced by the not_run probe, not caused by this diff).

## Files

- `api/reports/index.php` — require `lib/functions/exec.inc.php` in `by_status`.
- `tmp/TLU_Test_Cases.md` — regression suite "Issue #2153".
- `CHANGELOG` — key bugfix entry.
