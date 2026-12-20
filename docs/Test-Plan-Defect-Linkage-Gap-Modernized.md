# Test Plan Defect Linkage Gap (defectLinkageGap)

Modernized screen for issue [#2179](https://github.com/sebiboga/testlink-upgraded/issues/2179) in TestLink 2.0.1.

- Screen: `gui/templates/results/defectLinkageGap.html`
- BFF: `api/defectlinkagegap/index.php`
- Rights: `testplan_metrics` on the owning test project (read-only)
- API: `GET|HEAD ?action=init&tplan_id=N[&tproject_id=P]`,
  `GET|HEAD ?action=report&tplan_id=N[&tproject_id=P][&build_id=B][&platform_id=PL][&status=all|failed|blocked][&verdict=all|unlinked|linked][&q=TEXT]`,
  `GET|HEAD ?action=detail&tplan_id=N&execution_id=E[...]`,
  `GET|HEAD ?action=csv&tplan_id=N[&tproject_id=P][&locale=LL]`
- Fixture: `tmp/fixtures_2179.php`
- Test suites: `Issue #2179` and regression `Issue #2187` in `tmp/TLU_Test_Cases.md`
- Bug fixed during close-out: [#2187](https://github.com/sebiboga/testlink-upgraded/issues/2187) (platform names resolved from the owning project instead of only `testplan_platforms`)

## Why a new report

TestLink 1.9.20 records defect links on individual executions, but the usual
result reports show only the latest status of an execution. There is no
plan-level answer to the release question: which failed or blocked executions
still have no linked defect? This 2.0.1 report turns that gap into a scoped,
auditable list with KPIs, filters, execution history and a guarded export.

## Screen

- Toolbar: Build, Platform, Result and Linkage pickers, free-text Search,
  Refresh, Export CSV and Close.
- Report context panel: test project, test plan and the echo of every active
  filter.
- 10 KPI cards: runs in scope, failed, blocked, without defect, with defect,
  gap rate, affected cases, affected builds, testers and latest gap timestamp.
- Verdict banner over the current scope: `no_data` / `healthy` / `watch` /
  `at_risk`; the gap rate is unlinked failed-or-blocked runs divided by all
  failed-or-blocked runs in scope.
- Searchable/sortable 12-column DataTable: test case, external ID, suite,
  version, build, platform, tester, result, linkage, linked defects, executed
  at and a Details button.
- Accessible execution-details modal with the selected failed/blocked execution
  plus its capped chronological history (build, platform, tester, result,
  linkage, defect IDs and notes).
- UTF-8 CSV export with BOM, `;` separator, RFC-style quoting, `=+-@` formula
  guard and localized headers. Export is disabled when the scope is empty.
- Localized 400/401/403/404/405 state cards, including the no-right card; all
  labels come from `dlg.*` + footer keys in all client bundles.

## Semantics

- The unit is one execution of a test-case version assigned to the addressed
  test plan. A `platform_id=0` assignment applies to every execution platform.
- Only `f` (failed) and `b` (blocked) executions are in scope. A linked defect
  exists only when `execution_bugs.bug_id` is non-empty and not `0`; the literal
  `0` used by TestLink for "no bug" is treated as unlinked.
- Build, Platform, Result, Linkage and Search narrow both the KPI scope and the
  table rows. The search covers case name, suite path, external ID, defect IDs,
  build, platform, tester, execution time and notes.
- Platform options are the owning project's named platforms filtered to IDs
  evidenced by the plan through active `testplan_platforms`, positive
  `testplan_tcversions.platform_id` or positive `executions.platform_id`. If a
  legacy plan has no such rows, all project platforms are offered. This also
  fixes bug #2187, where raw IDs such as `#1` were shown instead of names.
- `tproject_id` is asserted against the plan's owning project only after the
  plan is resolved and `testplan_metrics` is checked on that owner, so
  foreign-project probes cannot enumerate plans. Denials are written to AUDIT.

## API contract

| Case | HTTP | Code |
| --- | --- | --- |
| `GET\|HEAD` success | 200 | `ok` |
| Unknown action | 400 | `invalid_request` |
| Missing/invalid plan, filter, search length or detail id | 400 | `invalid_parameter` |
| Anonymous / expired session | 401 | `not_authenticated` / `session_expired` |
| Missing `testplan_metrics` right | 403 | `no_right` (AUDIT) |
| Unknown plan / wrong project / execution outside filtered scope | 404 | `tplan_not_found` / `project_mismatch` / `execution_not_found` |
| Non GET/HEAD | 405 | `method_not_allowed` (`Allow: GET, HEAD`) |

Security: `bffSameOriginGuard()` + `bffEnforceSession()`; responses carry
`nosniff` and `Cache-Control: no-store`.

## Wiring

- `cfg/reports.cfg.php` — `defect_linkage_gap`
- `api/aside/index.php` — Reports entry for `defectLinkageGap.html`
- `api/resultsnav/index.php` — `defect_linkage_gap` map row
- `lib/functions/common.php` — `$actions->defectLinkageGap`
- `gui/templates/i18n/*.json` — `dlg.*` + footer keys in all 10 bundles
  (`ai/verify_i18n_coverage.sh`: 9/9 PASS, 16542 keys)
- `locale/*/strings.txt` — `$TLS_link_report_defect_linkage_gap` (19 locales)

## Verification

Fixture `tmp/fixtures_2179.php` creates project DLG2179, plan DLG Plan, two
builds, two named platforms, five cases, eight executions, three linked bugs,
four unlinked gaps and a role-3 user `dlgnorights`.

Suite `Issue #2179` has 16 executed checks covering the BFF contract, filters,
modal, CSV, RO locale, no-right state, Event Viewer and gate checks. Regression
suite `Issue #2187` adds 10 checks for the platform-name fix, negative contract
matrix and final Event Viewer pass. Browser screenshots cover the normal report,
filtered report, detail modal, Romanian locale and no-right denial. Console was
clean after the final admin navigation; the Event Viewer showed only AUDIT rows
(log level 16) in the last 30 minutes, with zero Error/Warning entries.

## Files

- `gui/templates/results/defectLinkageGap.html`
- `api/defectlinkagegap/index.php`
- `gui/templates/i18n/{de,en,es,fr,it,ja,pt,ro,ru,zh}.json`
- `locale/*/strings.txt`
- `cfg/reports.cfg.php`, `api/aside/index.php`, `api/resultsnav/index.php`, `lib/functions/common.php`
- `tmp/fixtures_2179.php`, `tmp/TLU_Test_Cases.md`
- `docs/screenshots/issue-2179-dlg-{normal,filtered,detail-modal,romanian,norights}.png`
