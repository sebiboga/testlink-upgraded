# Test Plan Assignment Churn (assignmentChurn)

Modernized screen for issue [#2191](https://github.com/sebiboga/testlink-upgraded/issues/2191) in TestLink 2.0.1.

- Screen: `gui/templates/results/assignmentChurn.html`
- BFF: `api/assignmentchurn/index.php`
- Rights: `testplan_metrics` on the owning test project (read-only)
- API: `GET|HEAD ?action=init&tplan_id=N[&tproject_id=P]`,
  `GET|HEAD ?action=report&tplan_id=N[&tproject_id=P][&build_id=B][&platform_id=PL][&band=all|untouched|single|low|moderate|high][&q=TEXT]`,
  `GET|HEAD ?action=detail&tplan_id=N&unit_key=TCV:PL[&tproject_id=P][&build_id=B][&platform_id=PL][&band=S][&q=TEXT]`,
  `GET|HEAD ?action=csv&tplan_id=N[&tproject_id=P][&build_id=B][&platform_id=PL][&band=S][&q=TEXT]`
- Fixture: `tmp/fixtures_2191.php`
- Test suite: `Issue #2191` in `tmp/TLU_Test_Cases.md`

## Why a new report

TestLink 1.9.20 exposes the current tester on an execution, but never aggregates ownership movement across a plan's execution history. This net-new 2.0.1 report answers who has been executing each assigned unit, how often tester ownership changed, which cases drifted most, and whether the plan's assignments are stable enough for confident execution planning.

## Screen

- Toolbar: Build, Platform and Churn band pickers, free-text Search, Apply, Refresh, Export CSV and Close.
- Report context panel: test project, test plan, selected build/platform/band/search.
- Plan verdict banner (`no_data` / `no_match` / `healthy` / `watch` / `at_risk`).
- 16 KPI cards: units in scope, executed, untouched, single tester, low/moderate/high churn, switched units, switched rate, tester switches, distinct testers, average testers per executed unit, executions, test cases, suites and oldest switch age.
- Searchable/sortable DataTable with test case, external ID, version, suite, priority, platform, executions, testers, switches, first/last tester, churn band, latest result, executed-at, age, age since switch and a Details action.
- A chronological tester-timeline modal for each assigned unit, with build, platform, result, notes and a localized `Switched` marker.
- Guarded UTF-8 CSV export with BOM and formula-injection prefixing.
- Localized 400/401/403/404/405 state cards, an EN/RO-aware `TLi18n` locale switcher and footer locale selector.

## Semantics

- The unit is an assigned `(tcversion, platform)` pair of the addressed test plan. A `platform_id=0` link covers every platform appearing in that unit's executions, falling back to one untouched default-platform unit when there are no executions.
- Distinct testers and tester switches are computed over executions filtered by build/platform/search; a switch is recorded when the executor differs from the previous chronological executor.
- Bands by tester switches: `untouched` (no executions), `single` (one tester and zero switches), `low` (1 switch), `moderate` (2–3 switches), `high` (4+ switches).
- Switched units are the low, moderate and high bands; switched rate is their share of executed units. Verdict is `no_data`/`no_match` for empty scopes, `at_risk` with a high-churn unit or >40% switched, `watch` with a moderate unit or >20% switched, otherwise `healthy`.
- `tproject_id` is asserted against the plan's owning project only after the plan is resolved and `testplan_metrics` is checked on that owner, so foreign-project probes cannot enumerate plans. Rights denials are written to AUDIT.
- Tester display names are resolved from the `users` table (`first`/`last`, fallback `login`); hierarchy node names are never used as tester identities.

## API contract

| Case | HTTP | Code |
| --- | --- | --- |
| `GET\|HEAD` success | 200 | `ok` |
| Missing/unknown action, invalid band/build/search | 400 | `invalid_request` / `invalid_parameter` |
| Anonymous / expired session | 401 | `not_authenticated` / `session_expired` |
| Missing `testplan_metrics` right | 403 | `no_right` (AUDIT) |
| Wrong project / unknown plan | 404 | `project_mismatch` / `tplan_not_found` |
| Non GET/HEAD | 405 | `method_not_allowed` (`Allow: GET, HEAD`) |
| Cross-origin write attempt | 403 | same-origin guard denial |

Security: `bffSameOriginGuard()` + `bffEnforceSession()`; denials are logged at AUDIT; responses carry `nosniff` and `Cache-Control: no-store`. CSV cells starting with `=`, `+`, `-` or `@` are prefixed with an apostrophe.

## Wiring

- `cfg/reports.cfg.php` — `assignment_churn`
- `api/aside/index.php` — Reports entry for `assignmentChurn.html`
- `api/resultsnav/index.php` — `assignment_churn` map row
- `lib/functions/common.php` — `$actions->assignmentChurn`
- `gui/templates/i18n/*.json` — `ach.*` + `footers.assignmentChurn` in all 10 bundles (`ai/verify_i18n_coverage.sh`: 9/9 PASS, 16790 keys)
- `locale/*/strings.txt` — `$TLS_link_report_assignment_churn` (19 locales)

## Verification

- Browser: default fixture report with 5 units, 12 executions, 7 tester switches, 3 distinct testers, 1 unit in each churn band and an `at_risk` verdict; band/platform/build/search filters, 17-column DataTable, chronological detail modal, Refresh/Close, CSV download and EN/RO switching.
- Machine: full 200/400/401/403/404/405 contract, anonymous/same-origin/method proofs, `TLU_REQUIRE_SUITE="Issue #2191"` gate PASS, i18n gate 9/9, PHP/JSON syntax, Event Viewer with no new Error/Warning rows.
- Code review follow-up: test-case metadata is scoped to the plan's assigned tcversions, concrete platform filtering excludes default-platform units, `assignments_truncated` is exposed with a localized notice, the CSV request no longer sends an unused `locale` parameter, and server-menu labels are localized.
- Bugs found while testing and fixed before the final pass: #2192 (tester names read from `nodes_hierarchy`), #2193 (raw `ach.colSwitched` in the detail header) and #2194 (`[object Blob]` CSV download).

## Files

- `gui/templates/results/assignmentChurn.html`
- `api/assignmentchurn/index.php`
- `cfg/reports.cfg.php`, `api/aside/index.php`, `api/resultsnav/index.php`, `lib/functions/common.php`
- `gui/templates/i18n/*.json`, `locale/*/strings.txt`
- `tmp/fixtures_2191.php`, `tmp/TLU_Test_Cases.md`

## Screenshots

- `docs/screenshots/issue-2191-assignmentchurn-en.png`
- `docs/screenshots/issue-2191-assignmentchurn-detail.png`
- `docs/screenshots/issue-2191-assignmentchurn-ro.png`
- `docs/screenshots/issue-2191-assignmentchurn-norights.png`
