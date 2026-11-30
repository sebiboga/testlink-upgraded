# Test Plan Execution Result Streak (`resultStreak`) — Modernized

## Overview
`resultStreak` is a net-new 2.0.1 read-only test-plan report. 1.9.20 could show
the latest result or the execution history of one assigned test case, but it
could not answer "which assigned tests are on a consecutive pass/fail/blocked
streak right now?". The report ranks every active `(test-case version, platform)`
assignment of one plan by its current and longest consecutive same-result runs.

Refs: **#2139**. Bugs found and fixed while testing: **#2140** (streaks mixed
platform histories) and **#2141** (untranslated labels in the locale bundles).

## Architecture (2.0.1)
- **Modern UI**: `gui/templates/results/resultStreak.html` — standalone Dashio page (teal header, dark toolbar, context card, KPI strip, verdict banner, searchable DataTable, build/platform/verdict filters, evidence modal, CSV export and footer locale switcher).
- **BFF API**: `api/resultstreak/index.php` — `GET|HEAD ?action=init|report|detail|csv`; `detail` requires both `tcversion_id` and `streak_platform_id`.
- **Entry point**: ASIDE *Test Plan → Execution Result Streak* and the Reports launcher, also reachable with `?tproject_id=P&tplan_id=T[&locale=ro]`.
- **No Smarty**: the 1.9.20 tree has no equivalent screen; this is additive.

## Behavior / Features
- Scope: project → test plan → optional build → optional platform → optional verdict. Refresh repeats the last query; Export CSV downloads a BOM-prefixed, semicolon-separated, formula-guarded, localized file.
- Universe: active `testplan_tcversions` rows, keyed by `(tcversion_id, platform_id)`. Every linked platform produces its own row; `platform_id=0` assignments stay visible as the unassigned-platform row and their executions can evidence any selected platform.
- Streak: current and longest consecutive identical `status` values in the selected build/platform scope, plus result, last result, flip count, pass rate, run count, first/last execution and tester evidence.
- Verdicts: `hot_streak`, `failure_streak`, `blocked_streak`, `mixed`, `never_run`; plan verdicts are `no_data`, `at_risk`, `watch`, `mixed` and `stable`.
- The evidence modal is keyed by `(tcversion_id, streak_platform_id)` and shows every run in scope with build, platform, date and note.
- Localized 400, 401, 403, 404 and 405 state cards; a 401 bounces to `login.php?note=expired`.
- i18n: `rst.*` (100 keys) + `footers.resultStreak` × **10** bundles; `$TLS_link_report_result_streak` × **19** server locales (16 translated). Gate `ai/verify_i18n_coverage.sh`: 9 bundles compared, 14453 keys, 0 missing.

## Authorization / ownership
- The owning project is resolved from `tplan_id → testplans.testproject_id` before report data is returned; a mismatched `tproject_id` is `404 project_mismatch`, not a wrong-project read.
- `testplan_metrics` is enforced on the owning project with `hasRight(..., true)`; denials are written to the Event Viewer as `AUDIT`.
- `init` requires `testplan_metrics` on the owning project; platform options come from `testplan_platforms`.
- Session gate (`bffEnforceSession`), same-origin guard (`bffSameOriginGuard`), `nosniff` and `Cache-Control: no-store` on every answer; all interpolated values are integers or bounded enum strings.

## Bugs found and fixed
| Issue | Symptom | Fix |
|---|---|---|
| **#2140** | A four-pass streak on platform A was collapsed with a later platform B failure into one mixed row. | Group assignments and executions by `(tcversion_id, platform_id)`, preserve platform-specific never-run rows, scope the detail modal by both ids, add a Platform column to the report and CSV, and relabel KPIs as assigned/executed version-platform rows. Verified the platform-A streak survives; issue closed. |
| **#2141** | Many `rst.*` values stayed English, Portuguese Build labels were Russian, CSV headers were hardcoded English and the server Reports label was English in 16 non-English locales. | Reused existing translated strings where possible, translated the remaining keys in all nine non-English bundles, added 12 CSV header keys, localized headers from `?locale=...` and translated `$TLS_link_report_result_streak` in all 16 non-English server locales. Verified Romanian UI and CSV; issue closed. |

## Regression
Re-runnable fixture `tmp/fixtures_2139.php` creates project `RST2139`, one plan
with two linked platforms, two builds, six linked cases and 14 executions
covering hot/failure/blocked/mixed/never-run/single-pass streaks. Browser and API pass:

- Normal render: 7 assigned version-platform rows, 6 executed rows, 14 executions, 1 hot streak, 1 failure streak, 1 blocked streak, 3 mixed rows, 1 never-run row, longest current/ever streak 4, pass rate 50%.
- Filters: build, platform, verdict `Hot streak`; evidence modal scoped to one platform with four passing runs; CSV with localized headers; Refresh/Close.
- EN/RO locale, ASIDE and Reports launcher, role-5 read access, role-3 no-right 403, anonymous 401, bad action/verdict/platform/project/plan 400/404, POST 405, clean browser console and Event Viewer (21 AUDIT rows, 0 Error/Warning).
- Suite recorded append-only in `tmp/TLU_Test_Cases.md` as **Modernize — Issue #2139**; `TLU_REQUIRE_SUITE="Issue #2139" bash ai/verify_test_suites.sh` → all checks PASS (34 PASS / 0 FAIL on clobber baselines).
- `php -l`, extracted inline JS `node --check`, all 10 bundles `python3 -m json.tool`, i18n coverage gate and mandatory code review all PASS.

## Screenshots

— see also https://github.com/sebiboga/testlink-upgraded/issues/2139
