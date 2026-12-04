# Bugfix Issue #2150 — `execTest` Linked Bugs: 500 on trackers without `getIssue()` and a permanent "Loading linked issues…" card

Class of defect: a modern BFF assumed every issue-tracker adapter implements the
GitHub-specific `getIssue()` method, and the frontend used a jQuery API removed in
3.0 plus a strict type guard. A valid type-24 `mantisrestInterface` tracker (the
#1560 test double) therefore died server-side with a fatal `Error` (not
`Exception`), and even after the 500 was gone the card never repainted.

## Symptom

On the Execute Tests screen with the type-24 `mantisrestInterface` double:

- after creating/linking a bug, `GET api/execute/index.php?action=tcLinkedBugs…`
  answered **HTTP 500 with an empty body**;
- the **Linked bugs** card stayed on `Loading linked issues...` forever;
- browser console showed `Uncaught TypeError: $.get(...).timeout is not a function`.

The create/link write path itself already succeeded (the `execution_bugs` row existed),
so only read enrichment was broken.

## Root cause chain

1. `api/execute/index.php:529` (pre-fix) — `execTestEnrichLinkedBugs()`
   unconditionally called `$enrichWith->getIssue($lb['id'])`.
2. The base `issueTrackerInterface` declares **no** `getIssue()` (only callers at
   `issueTrackerInterface.class.php:359,500,515,529,678,691`); it is an
   implementation-specific method supplied by the GitHub/Jira/GitLab/Mantis-SOAP
   adapters. `lib/issuetrackerintegration/mantisrestInterface.class.php` (type 24)
   legitimately implements `getIssueSummary()` / `getIssueStatusVerbose()` /
   `getIssueStatusCode()` instead — the same getters the legacy screens use.
3. PHP 8 raises `Error('Call to undefined method …')`, which is **not** an
   `Exception`; the `catch (Exception $e)` at `index.php:549` was bypassed → fatal →
   HTTP 500.
4. Related: the `tcDetails?enrich=1` call at `index.php:1511` passed the boolean
   `$useITS` instead of the `$its` interface object, the same fatal class.
5. Frontend: `gui/templates/execute/execTest.html` called `.timeout(30000)` on the
   `jqXHR` returned by `$.get(...)`. `.timeout()` was removed in jQuery 3, so the
   chain threw and `.done()` never ran.
6. Frontend: even after the timeout fix, the `.done()` guard compared numeric
   `current.tcase.id` (server JSON `4`) with the navigator's **string** `tcaseId`
   (`"4"`) using `!==`, so it returned early and the placeholder card was never
   replaced.

## Blast radius

- `execTestEnrichLinkedBugs()` is called at `index.php:1036`
  (`?action=tcLinkedBugs` and `tcDetails?enrich=1`) and `index.php:1483`
  (`history?enrich=1`) → all three 500 for any tracker lacking `getIssue()`;
  `bugzilladbInterface` is another such adapter.
- The modern Execute Tests screen always uses `tcLinkedBugs` for the card, so the
  user-visible symptom hits every project whose tracker lacks `getIssue()`.
- The write/link path is unaffected.

## Fix and why this method

BFF (`api/execute/index.php`):

```php
if (method_exists($enrichWith, 'getIssue')) {
    $issue = $enrichWith->getIssue($lb['id']);
} else {
    $summary = $enrichWith->getIssueSummary($lb['id']);
    if ($summary !== null && $summary !== false && $summary !== '') {
        $status = $enrichWith->getIssueStatusVerbose($lb['id']);
        $issue = (object) array(
            'title' => (string)$summary,
            'summary' => (string)$summary,
            'state' => ($status === false || $status === null) ? '' : (string)$status,
        );
        if (empty($lb['url']) && method_exists($enrichWith, 'buildViewBugLink')) {
            $lnk = $enrichWith->buildViewBugLink($lb['id']);
            if (is_string($lnk) && preg_match('#^https?://#i', $lnk)) {
                $lb['url'] = $lnk;
            }
        }
    }
}
...
} catch (\Throwable $e) {
    $lb['unavailable'] = true;
}
```

- **Use the generic contract**: `getIssueSummary()` / `getIssueStatusVerbose()` are
  part of the base interface, and legacy-style adapters that do not expose
  `getIssue()` (e.g. `mantisrestInterface`) override them with real values, so the
  card keeps showing title/status. GitHub/Jira adapters keep the richer `getIssue()`
  path (labels/label colors) unchanged; an adapter that neither has `getIssue()`
  nor overrides the generic getters (e.g. `bugzilladbInterface`) still degrades to
  id/url-only via the `\Throwable` catch.
- **Catch `\Throwable`** so a getter that delegates to a missing `getIssue()`
  (e.g. `bugzilladbInterface`) degrades to id/url-only instead of killing the
  request — exactly the "degrade gracefully" behaviour the issue asks for.
- **Pass the object**: `tcDetails?enrich=1` now receives `$its`, not `$useITS`.
- **Rejected alternative A** — add `getIssue()` to the test double: fixes only the
  fixture, not the generic BFF assumption, and leaves `bugzilladbInterface` broken.
- **Rejected alternative B** — only `catch (\Throwable)` without a getter fallback:
  stops the 500 but leaves every non-`getIssue()` tracker's card empty/unavailable.

Frontend (`gui/templates/execute/execTest.html`):

```js
$.ajax({
  url: API + '?action=tcLinkedBugs…',
  timeout: 30000
})
```

and the guard now compares `String(current.tcase.id) !== String(tcaseId)`.

## Files changed

- `api/execute/index.php` — guarded `getIssue()` + generic-getter fallback +
  `\Throwable`; `tcDetails?enrich=1` passes `$its`.
- `gui/templates/execute/execTest.html` — `$.ajax({timeout})` instead of the removed
  `.timeout()`; string-normalized `tcaseId` guard.
- `tmp/TLU_Test_Cases.md` — suite `Regression — Issue #2150` (gate 34 PASS).
- `CHANGELOG` — 2.0.1 KEY BUGFIX entry.
- `docs/screenshots/issue-2150-exectest-linkedbug-enriched.png`.

## Verification

Fixture `php tmp/fixtures_1560.php` (tproject 1, tracker 1 type 24, plan 2, build 1,
tcase 4/tcversion 5, executions 1+2), admin/admin, 2026-12-04:

| # | Case | Result |
|---|---|---|
| 1 | Pre-fix `?action=tcLinkedBugs` with linked bug `156001001` | FAIL (repro) — HTTP 500, `undefined method mantisrestInterface::getIssue() in api/execute/index.php:529` |
| 2 | `POST ?action=createBug` then `?action=tcLinkedBugs` | PASS — `createBug` 200 `bug_id=156001001`; `tcLinkedBugs` 200 with `title`, `status=new`, `url=https://issuetracker.example.org/view.php?id=156001001`, `unavailable=false` |
| 3 | `tcDetails?enrich=1` | PASS — 200, enriched row (boolean-`$useITS` fix) |
| 4 | `history?enrich=1` | PASS — 200 (pre-existing legacy warnings tracked in #2151) |
| 5 | Synthetic `execTestEnrichLinkedBugs()` harness | PASS — GitHub-style `getIssue` keeps title/labels/status; legacy getters enrich; getter raising `Error` → `unavailable=true`; `null` untouched |
| 6 | Browser `execTest.html` → `BAD1560-1` | PASS — card renders `#156001001`, title `Issue 156001001`, status `new`; no console TypeError |
| 7 | Event Viewer / `events` on the reported flow | PASS — only `log_level=16` audit rows |
| 8 | `TLU_REQUIRE_SUITE="Issue #2150" bash ai/verify_test_suites.sh` | PASS (34 PASS / 0 FAIL) |

Resume: `php tmp/fixtures_1560.php`, log in admin/admin, open
`/gui/templates/execute/execTest.html?tproject_id=1&tplan_id=2`, click `BAD1560-1`.
Linked-bug bug `156001001` is auto-created/linked by `POST ?action=createBug` if the
`execution_bugs` row is missing.
