# Test Case Requirement Coverage (tcReqCoverage) — Modernized

**Issue:** #2168 · **Area:** Test Specification · **Kind:** net-new read-only project report

## What it answers

TestLink 1.9.20 can link requirements to test cases, but nothing answers the
traceability question a test lead asks before an audit: **which test cases of the
latest design are actually traced to requirements, and which lost that
traceability when the design was reworked?**

`tcReqCoverage` walks the **latest design** of every test case in the addressed
project and, through `req_coverage`, groups its requirement links by design
version:

- **covered** — at least one active link on the case's latest version;
- **stale** — links exist, but only on older versions (the case was reworked and
  the traceability was not re-established);
- **uncovered** — no requirement links at all.

For each case the report shows the external ID rendered with the project prefix
(`TRQ-1`), suite path, latest version, total design versions, distinct
requirements and specifications, how many links sit on the latest version vs only
on older versions, and the traceability band.

## Traceability bands

| Band | Rule |
|---|---|
| `covered` | ≥1 active `req_coverage` row whose `tcversion_id` is the latest version |
| `stale` | links exist but none on the latest version (older versions only) |
| `uncovered` | no requirement links |

Only links of the addressed project's requirements are counted
(`req_specs.testproject_id`), so cross-project data cannot inflate coverage.

## Project verdict

Computed over the whole selected scope (project or suite subtree):

| Verdict | Rule |
|---|---|
| `no_data` | 0 test cases in scope |
| `no_requirements` | no case linked to any requirement |
| `at_risk` | uncovered rate ≥ 50 % |
| `watch` | at least one uncovered or stale case |
| `healthy` | every case traced on its latest version |

## Project KPIs

| KPI | Meaning |
|---|---|
| Test cases | latest-design cases in scope |
| Design versions | total versions across those cases |
| Covered cases | latest-version links present |
| Stale links | cases whose links survive only on older versions |
| Uncovered cases | cases with no requirement links |
| Coverage % | covered ÷ cases |
| Uncovered % | uncovered ÷ cases |
| Requirement links | distinct requirement links |
| On latest version | links pointing at the latest design version |
| Requirements | distinct requirements linked |
| Specifications | distinct requirement specifications linked |
| Multi-requirement | cases linked to 2+ requirements |
| Specs in project | requirement specifications of the project |

A **suite roll-up** table aggregates cases, covered, stale, uncovered and
requirement links per test suite.

## Screen

`gui/templates/testcases/tcReqCoverage.html` — Dashio shell:

- teal header + dark toolbar (Refresh, Export CSV, suite, traceability, Apply,
  Close);
- report-context panel (project, scope, traceability filter);
- 13 KPI cards and a colour-coded verdict banner;
- main DataTable (case, external ID, suite, latest version, versions,
  requirements, on latest, on older, specs, traceability, Details) sorted
  uncovered → stale → covered;
- per-case **requirements modal** (accessible dialog, focus trap, Escape close,
  background inert) listing every requirement tracing the case with its
  specification, `link_status`, latest/older flags and creation timestamp,
  linking to `reqView.html`;
- suite roll-up DataTable;
- guarded CSV export (UTF-8 BOM, `;` separator, localized headers,
  formula-injection guard);
- localized state cards for 400/401/403/404/405.

Filter semantics: the **suite** filter narrows the whole scope (KPIs, verdict,
roll-up and table); the **band** filter narrows only the main table so the
overview stays stable while drilling into one traceability state.

## BFF

`api/tcreqcoverage/index.php`

- `GET|HEAD ?action=init|report|detail&tproject_id=N[&suite_id=N][&band=…][&tcase_id=N]`
- recursive CTE over `nodes_hierarchy` (`parent_id`; node types 2 = suite,
  3 = test case; depth cap 32) to enumerate the project universe, its suites and
  the latest `tcversions` row per case (max `version`, tie max id);
- chunked `IN()` lookups (500/400 ids) resolve version counts, external IDs,
  `req_coverage` links joined to the project's `req_specs`/`requirements`, and
  split them into latest-version and older-version link counts;
- per-case detail lists the requirements, their specifications, link status,
  latest/older flags and creation timestamp;
- **security:** `bffSameOriginGuard()` + `bffEnforceSession()`; `mgt_view_tc`
  is checked on the **addressed** project *before* the project is resolved
  (the #1697 no-oracle ordering), and denials are AUDIT-logged;
- machine codes `invalid_request` (400), `not_authenticated` (401),
  `no_right` (403), `tproject_not_found`/`tcase_not_found` (404),
  `method_not_allowed` (405).

## Wiring

- `$actions->tcReqCoverage` in `lib/functions/common.php`
- Test Specification entry in `api/aside/index.php` (`href_tc_req_coverage`)
- `trq.*` (79 keys) + `footers.tcReqCoverage` in all 10 client bundles
- `$TLS_href_tc_req_coverage` in all 19 server locale `strings.txt`

## Verification

Browser-verified in English and Romanian: default report, band filter (table
only), suite filter (scoped KPIs), requirements modal plus Escape close/refocus,
uncovered empty state, guarded CSV, missing/unknown project (400/404 cards),
no-right user (403 card), anonymous (401) and the ASIDE entry. Console clean;
Event Viewer AUDIT only, no new Error/Warning. Fixture `tmp/fixtures_2168.php`;
test suite `Issue #2168` — 14/14 PASS; i18n gate 9/9.

## Screenshots



