# Modernize: Test Plan Build Freshness (Issue #2182)

**Screen:** `gui/templates/results/buildFreshness.html`
**BFF:** `api/buildfreshness/index.php`
**Status:** DONE — one new standalone Dashio report, no Smarty, no legacy controller.

## Why this screen

Neither TestLink 1.9.20 nor 2.0.1 shipped a report that answered the operational
question *how long has each build of a plan been idle since its last execution,
and is its execution evidence still fresh?* Existing reports showed the current
status of a build (`resultsByBuild`) or a quality trend (`buildTrend`), but none
turned build age and last-execution evidence into an explicit freshness verdict.
This net-new read-only report closes that gap for one test plan at a time.

## Screen

- Toolbar: Refresh, Export CSV, Build / Freshness / Status filters, free-text
  build search, Apply and Close.
- Context panel: test project, test plan and the echo of each active filter.
- 14 KPI tiles: builds, active, closed, never run, fresh, watch, stale, dormant,
  executions, pass rate, average idle days, max idle days, assigned cases and
  assignment links.
- Verdict banner over the whole plan: `dormant` / `stale` / `watch` / `fresh` /
  `never_run` / `no_data`.
- 11-column DataTable: build, status, freshness, executions, last execution,
  idle days, age days, pass rate, testers, executed cases and a Details button.
- Accessible Detail modal with a capped recent-execution history (executed on,
  case, result, tester, platform), build notes and created/closed dates.
- UTF-8 CSV export with BOM, `;`, quoted fields and the `=+-@` formula guard.
  The download uses an XHR blob so an expired session redirects to login instead
  of showing a raw JSON error page.
- Localized 400/401/403/404/405 state cards; EN/RO checked in the browser with
  no raw `bfresh.*` keys. All `bfresh.*` and `footers.buildFreshness` keys exist
  in all 10 client bundles; `ai/verify_i18n_coverage.sh` reports 9/9 PASS.
  `$TLS_link_report_build_freshness` exists in all 19 server locales.

## BFF contract

| Route | Method | Right | Result |
|---|---|---|---|
| `?action=init&tplan_id=N[&tproject_id=P]` | GET/HEAD | `testplan_metrics` | context, filter options, current scope |
| `?action=report&tplan_id=N[&tproject_id=P][&build_id=B][&state=...][&active=...][&search=...][&locale=..]` | GET/HEAD | `testplan_metrics` | summary, KPIs, per-build rows, verdict |
| `?action=detail&tplan_id=N&build_id=B[...]` | GET/HEAD | `testplan_metrics` | one build + capped execution history |
| `?action=csv&tplan_id=N[&tproject_id=P][&state=...][&locale=..]` | GET/HEAD | `testplan_metrics` | UTF-8 CSV, BOM, `;` separator |

All routes call `bffSameOriginGuard()` and `bffEnforceSession()`. The plan is
resolved first; `testplan_metrics` is checked on the **owning** project before
the client's `tproject_id` assertion, so cross-project probes are opaque 404s.
Denials are written to the Event Viewer as AUDIT rows. Validation returns
machine codes `invalid_request`, `invalid_parameter`, `not_authenticated`,
`no_right`, `tplan_not_found`, `project_mismatch` and `method_not_allowed`.

Freshness is derived from the last execution per build inside the plan:
`never_run` (no executions), `fresh` (idle <= 7d), `watch` (<= 30d),
`stale` (<= 90d) and `dormant` (> 90d). Age comes from the build creation or
release date. Builds are always scoped to the plan's owning project.

## Link switch

`cfg/reports.cfg.php` gained `build_freshness` with title
`link_report_build_freshness`; `api/aside/index.php` maps the Reports entry to
the new screen with `tproject_id` / `tplan_id`; `api/resultsnav/index.php`
gained the `build_freshness` screen map; `lib/functions/common.php` gained
`$actions->buildFreshness`. No legacy controller was reused.

## Issues found while testing

- #2183 — repeated Apply calls duplicated DataTables sort `aria-label` strings.
  Fixed by clearing aria-label/aria-sort before re-initialising the table.
- #2184 — banner and error messages were untranslated in non-English bundles.
  Fixed by adding the `bfresh.*` banner/error keys to all 10 client bundles.
- #2186 — CSV export used a top-level navigation: on an expired session the
  user saw a raw JSON error page. Fixed with an XHR blob download that detects
  `application/json` / HTTP 401 and redirects to login.

## Fixture, suite and screenshots

Fixture: `tmp/fixtures_2182.php` (project BF2182, one plan, five builds covering
all five freshness verdicts, eight executions, one role-3 no-right user). Suite
`Issue #2182` is appended to `tmp/TLU_Test_Cases.md` and executed (16/16 PASS).
Screenshots: `docs/screenshots/issue-2182-buildfreshness-normal.png`,
`...-detail.png` and `...-ro.png`. Event Viewer stayed clean (AUDIT-only rows,
0 new Error/Warning entries).
