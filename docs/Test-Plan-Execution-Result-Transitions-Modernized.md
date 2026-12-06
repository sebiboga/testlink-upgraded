# Test Plan Execution Result Transitions (resultTransitions)

Modernized screen for issue [#2159](https://github.com/sebiboga/testlink-upgraded/issues/2159) in TestLink 2.0.1.

- Screen: `gui/templates/results/resultTransitions.html`
- BFF: `api/resulttransitions/index.php`
- Rights: `testplan_metrics` on the owning test project (read-only)
- API: `GET|HEAD ?action=init&tplan_id=N[&tproject_id=P]`,
  `GET|HEAD ?action=report&tplan_id=N[&tproject_id=P][&build_id=B][&platform_id=PL][&verdict=V]`,
  `GET|HEAD ?action=detail&tplan_id=N&tcversion_id=V[&tproject_id=P][&build_id=B][&platform_id=PL]`,
  `GET|HEAD ?action=csv&tplan_id=N[&tproject_id=P][&build_id=B][&platform_id=PL][&verdict=V]`
- Fixture: `tmp/fixtures_2159.php`
- Test suite: `Issue #2159` in `tmp/TLU_Test_Cases.md`

## Why a new report

TestLink 1.9.20 exposed only the latest status of a test case. It could not answer which result leads to which next result: how often a pass is followed by a fail, whether a failing case recovers, or whether a plan is churning between results between consecutive runs. This 2.0.1 report reads the execution history of a test plan and builds a 4×4 result transition matrix plus per-test-case transition patterns.

## Screen

- Toolbar: test plan / project context, Build, Platform and Verdict pickers, Refresh, Export CSV, Close.
- 12 KPI cards covering assignment, analyzed cases, executions, transitions, flips, stable transitions, regressions, recoveries and the churning/regressed/recovering/watch/stable/no-data case counts plus the plan flip rate.
- Plan verdict banner (`no_data` / `stable` / `watch` / `at_risk`).
- Result transition matrix (`passed` / `failed` / `blocked` / `not_run`) with row totals, column totals and a grand total.
- Searchable/sortable DataTable with test case, suite path, runs, transitions, flips, flip rate, stable transitions, regressed, recovered, last result, verdict and last execution.
- A per-version detail modal with the chronological transition list (from → to result, build, platform, timestamp) and the underlying execution evidence.
- CSV export with UTF-8 BOM, `;` separator, RFC-style quoting, localized headers and formula-injection guard.
- Localized 400/401/403/404/405 state cards and an EN/RO-aware `TLi18n` locale switcher.

## Semantics

- The unit is one assigned `(tcversion_id, platform_id)` link. Executions are read inside the selected plan and optionally narrowed by build and/or platform; `platform_id=0` assignments are included in a named-platform scope.
- Statuses are normalized as `p` → passed, `f` → failed, `b` → blocked and anything else → not run. Executions are processed in `execution_ts, id` order, the same order used by the detail modal.
- A transition is a pair of consecutive normalized statuses for one `(tcversion_id, platform_id)` unit. Each transition increments the matching cell of the 4×4 matrix.
- A flip is a change between passed and failed. A regression is passed → failed, a recovery is failed → passed. Stable transitions are consecutive identical statuses. Blocked and not-run executions count as runs and can produce a transition, but never create a regression/recovery pair.
- Per-case verdicts: `no_data` (0 transitions), `stable` (0 flips), `churning` (at least 2 regressions, or a regression and a recovery with at least 3 flips), `regressed` (regressions and no recoveries), `recovering` (at least one recovery), otherwise `watch`.
- Plan verdict is `no_data` with no transitions, `at_risk` when any case is churning, `watch` when any case is watch or regressed, otherwise `stable`.
- The verdict filter narrows rows before the summary, matrix and plan verdict are computed, so KPI cards and the matrix always describe the same scope. As a consequence, a `detail` request for a case that is not part of the filtered report returns `test_case_not_found`.
- `tproject_id` is asserted against the plan's owning project only after the plan is resolved and `testplan_metrics` is checked on that owner, so foreign-project probes cannot enumerate plans. Denials are written to AUDIT.

## API contract

| Case | HTTP | Code |
| --- | --- | --- |
| `GET\|HEAD` success | 200 | `ok` |
| Unknown action, invalid plan/build/platform/verdict or missing detail id | 400 | `invalid_request` |
| Anonymous / expired session | 401 | `not_authenticated` / `session_expired` |
| Missing `testplan_metrics` right | 403 | `no_right` (AUDIT) |
| Unknown plan, wrong project, detail case outside report | 404 | `tplan_not_found` / `project_mismatch` / `test_case_not_found` |
| Non GET/HEAD | 405 | `method_not_allowed` (`Allow: GET, HEAD`) |
| POST without `Origin`/`Referer` | 403 | same-origin guard denial |

Security: `bffSameOriginGuard()` + `bffEnforceSession()`; denials are logged at AUDIT; responses carry `nosniff` and `Cache-Control: no-store`. CSV cells starting with `=`, `+`, `-` or `@` are prefixed with an apostrophe.

## Wiring

- `cfg/reports.cfg.php` — `result_transitions`
- `api/aside/index.php` — Reports entry for `resultTransitions.html`
- `api/resultsnav/index.php` — `result_transitions` map row
- `lib/functions/common.php` — `$actions->resultTransitions`
- `gui/templates/i18n/*.json` — `rtx.*` + footer keys in all 10 bundles (`ai/verify_i18n_coverage.sh`: 9/9 PASS, 15164 keys)
- `locale/*/strings.txt` — `$TLS_link_report_result_transitions` (19 locales)

## Verification

- Browser: default report (7 assigned / 6 analyzed / 25 executions / 18 transitions / 10 flips / 8 stable transitions / 6 regressions / 3 recoveries / 55.6% flip rate, matrix `passed>passed 8`, `passed>failed 6`, `failed>passed 3`, `blocked>passed 1`), plan verdict `at_risk`, chronological detail modal, build/platform/verdict filters, DataTables search/sort, Refresh, CSV download, invalid/empty plan cards, no-right card, anonymous redirect, Romanian locale switch and the ASIDE launcher.
- Machine: full 200/400/401/403/404/405 contract, anonymous/same-origin/method proofs, `TLU_REQUIRE_SUITE="Issue #2159"` gate PASS (1077 → 1078 suites, no suite lost), i18n gate 9/9, PHP/JS/JSON syntax, `git diff --check`, Event Viewer with only AUDIT rows (no new Error/Warning after the fixes).
- Fixes during testing: `churning` verdict rule corrected (pass→fail→pass was misclassified), `last_status`/`last_ts` tracking added, transition/evidence ordering normalized to `execution_ts, id`, per-case badge helpers split so verdicts and statuses render the right labels, verdict filter moved before summary/matrix so KPIs are scope-consistent.

## Files

- `api/resulttransitions/index.php`
- `gui/templates/results/resultTransitions.html`
- `gui/templates/i18n/*.json`, `locale/*/strings.txt`
- `cfg/reports.cfg.php`, `api/aside/index.php`, `api/resultsnav/index.php`, `lib/functions/common.php`
- `tmp/fixtures_2159.php`, `tmp/TLU_Test_Cases.md`, `CHANGELOG`
