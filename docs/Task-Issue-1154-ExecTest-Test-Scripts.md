# Task #1154 — ExecTest test scripts (CTS) section restored

## Gap

Legacy `lib/execute/execSetResults.php` renders a read-only "test scripts"
block when the test project has a code tracker: `$gui->scripts[$tcversion_id]`
from `testcase::getScriptsForTestCaseVersion()` is passed to
`gui/templates/dashio/execute/include/exec_test_spec.inc.tpl:145-152`, which
includes `showScriptsTable.inc.tpl` with `can_delete=false`. The modern
`gui/templates/execute/execTest.html` had no such block and
`api/execute/index.php?action=tcDetails` returned no CTS data, so testers
could not see which source scripts implement the version being executed.

## Implementation

- `api/execute/index.php` adds `execTestCodeTracker()` and
  `execTestScripts()`. The first mirrors `api/testcases/index.php::
  tcViewCodeTracker()`: it requires `testproject.code_tracker_enabled=1`,
  resolves the tracker linked to the project through `tlCodeTracker`, and
  instantiates the configured `codeTrackerInterface` implementation; an
  unknown/broken tracker degrades to "no scripts" instead of failing the
  execution form. The second mirrors `tcViewScripts()`: it reads
  `testcase_script_links` for the requested version, keeps the composite
  `project_key && repository_name && code_path` script id and builds the
  view URL with `buildViewCodeURL()`.
- `tcDetails` now returns `codeTrackerEnabled` and `scripts` next to the
  existing `keywords`/`relations`/`requirements` payload.
- `renderScriptsHtml()` in `execTest.html` renders the table after
  attachments and before steps, exactly where the legacy include sits. It is
  read-only: the view URL is a link, but there are no link/edit/delete
  controls (legacy `can_delete=false`). All values are escaped with `esc()`.
- No new i18n keys: the four column labels and the section title reuse the
  existing `tcview.ctsScriptsTitle`, `tcview.ctsProjectKey`,
  `tcview.ctsRepoName`, `tcview.ctsBranchName` and `tcview.ctsCodeMgmt`
  entries, which are already present in all ten bundles (#1039).

## Verification

Probe data: test plan 9001 + build 9001 with linked tcversion 801, GitHub CTS
9001 linked to project 1, and one script link `TLU / testlink-upgraded /
src/probe.py @ master`.

- Pre-fix: BFF `tcDetails` → 200 / 1242 bytes with no scripts keys; browser
  form had no scripts block.
- Post-fix: BFF → 200 with `codeTrackerEnabled=true` and the full script row;
  browser shows `CODE MANAGEMENT / RELEVANT TEST SCRIPTS / PROJECT KEY /
  REPOSITORY NAME / BRANCH NAME` with one link `src/probe.py` and no trash
  icon. Romanian UI shows `MANAGEMENT COD / SCRIPTURI DE TEST RELEVANTE /
  CHEIE PROIECT / NUME REPOSITORY / NUME BRANCH`.
- Negative cases: `code_tracker_enabled=0` → `enabled=false, scripts=[]`;
  enabled tracker with no linked row → `enabled=true, scripts=[]`.
- `php -l` OK, i18n coverage gate 9/9 PASS, `git diff --check` clean,
  suite `Task — Issue #1154` recorded PASS. Browser console has only the two
  pre-existing generic form-label issues; `events` has 0 rows with
  `log_level<16`.

## Review hardening

Code review requested two fixes, both applied and verified. Legacy ordering
is now `ORDER BY code_path` (two scripts in `zzz-repo/a.py` and `aaa-repo/b.py`
render as `a.py`, `b.py`). All tracker/URL failures are caught with
`\Throwable`, the project gate is inside that guard, and the unguarded
`tlCodeTracker::getLinkedTo()` lookup is replaced by a direct
`testproject_codetracker` query: a garbage `type=999` tracker yields
`codeTrackerEnabled=true, scripts=[]` with no PHP warnings. `view_url` is
accepted only for `http(s)` schemes (a stored `javascript:` URL degrades to
plain text), null/empty script rows are skipped, and links carry
`rel="noopener noreferrer"`. A read-only plan user sees the same table with no
controls, and version scoping was checked with a temporary v2 link
(`v801 → src/probe.py`, `v802 → only-v2.py`).

Refs #1154, #1039.
