# Test Case Reuse Inventory (tcReuseAudit) — Modernized

**Issue:** #2167 · **Area:** Test Specification · **Kind:** net-new read-only project report

## What it answers

TestLink 1.9.20 shows test cases and test plans separately. Nothing answers the
portfolio question a test lead asks before re-organising a project: **which test
cases are actually reused across plans, and which are dead design?**

`tcReuseAudit` walks the **latest design** of every test case in the addressed
project and, for each one, counts the distinct test plans that pin it, the
assignment links, and the executions those project plans produced:

- **unused** — not assigned to any project plan (dead design);
- **single-plan** — used by exactly one plan;
- **reused** — used by two or more plans.

For each case the report shows the external ID rendered with the project prefix
(`TCR-1`), suite path, latest version, total design versions, plans, assignments,
executions and the last execution timestamp.

## Reuse bands

| Band | Rule |
|---|---|
| `unused` | 0 distinct plans |
| `single` | exactly 1 distinct plan |
| `reused` | 2+ distinct plans |

Only the addressed project's plans are counted (`testplans.testproject_id`), so
cross-project links do not inflate reuse.

## Project verdict

Computed over the whole selected scope (project or suite subtree):

| Verdict | Rule |
|---|---|
| `no_data` | 0 test cases in scope |
| `dead_design` | 0 cases linked to any plan |
| `at_risk` | unused rate > 25 % |
| `watch` | at least one unused or single-plan case |
| `healthy` | every case reused |

## Project KPIs

| KPI | Meaning |
|---|---|
| Test cases | latest-design cases in scope |
| Design versions | total versions across those cases |
| Test plans | distinct project plans pinning at least one case |
| Linked cases | cases with at least one plan |
| Unused cases | cases with 0 plans |
| Single-plan cases | cases used by exactly one plan |
| Reused cases | cases used by 2+ plans |
| Reuse rate | reused ÷ cases, % |
| Unused rate | unused ÷ cases, % |
| Assignments | `testplan_tcversions` links |
| Executions | executions in the project plans |
| Executed cases | cases with at least one execution |
| Linked, never run | cases linked but not executed |

A **suite roll-up** table aggregates cases, unused, single-plan, reused,
assignments and executions per test suite.

## Screen

`gui/templates/testcases/tcReuseAudit.html` — Dashio shell:

- teal header + dark toolbar (Refresh, Export CSV, suite, reuse, Apply, Close);
- report-context panel (project, scope, reuse filter);
- 13 KPI cards and a colour-coded verdict banner;
- main DataTable (case, external ID, suite, latest version, versions, plans,
  assignments, executions, last execution, reuse, Details) sorted
  unused → single → reused;
- per-case **plans modal** (accessible dialog, focus trap, Escape close,
  background inert) listing every plan using the case with its state,
  assignments, executions and last execution, linking to `planView.html`;
- suite roll-up DataTable;
- guarded CSV export (UTF-8 BOM, `;` separator, localized headers,
  formula-injection guard);
- localized state cards for 400/401/403/404/405.

Filter semantics: the **suite** filter narrows the whole scope (KPIs, verdict,
roll-up and table); the **band** filter narrows only the main table so the
overview stays stable while drilling into one reuse state.

## BFF

`api/tcreuseaudit/index.php`

- `GET|HEAD ?action=init|report|detail&tproject_id=N[&suite_id=N][&band=…][&tcase_id=N]`
- recursive CTE over `nodes_hierarchy` (`parent_id`; node types 2 = suite,
  3 = test case; depth cap 32) to enumerate the project universe, its suites and
  the latest `tcversions` row per case;
- chunked `IN()` lookups (500/400 ids) resolve version counts, external IDs,
  `testplan_tcversions` links joined to the project's `testplans`, and the
  matching executions, so a wide project never materialises the full link set;
- per-case detail lists the plans with their assignments/executions and the last
  execution;
- **security:** `bffSameOriginGuard()` + `bffEnforceSession()`; `mgt_view_tc`
  is checked on the **addressed** project *before* the project is resolved
  (the #1697 no-oracle ordering), and denials are AUDIT-logged;
- machine codes `invalid_request` (400), `not_authenticated` (401),
  `no_right` (403), `tproject_not_found`/`tcase_not_found` (404),
  `method_not_allowed` (405).

## Wiring

- `$actions->tcReuseAudit` in `lib/functions/common.php`
- Test Specification entry in `api/aside/index.php` (`href_tc_reuse_audit`)
- `tcr.*` (81 keys) + `footers.tcReuseAudit` in all 10 client bundles
- `$TLS_href_tc_reuse_audit` in all 19 server locale `strings.txt`

## Verification

Browser-verified in English and Romanian: default report, reuse filter (table
only), suite filter (scoped KPIs), plans modal plus Escape close/refocus,
guarded CSV, missing/unknown project (400/404 cards), no-right user (403 card),
anonymous (401), and the ASIDE entry. Defects found while testing were fixed in
this screen: plan names were read from the non-existent `testplans.name` column
(names live in `nodes_hierarchy`), the suite roll-up summed plan-case
memberships under a misleading "Plans" header (now "Assignments"), and a missing
`tcase_id` returned 404 instead of 400. Console clean; Event Viewer AUDIT only,
no new Error/Warning after the fixes. Test suite `Issue #2167` — 14/14 PASS; i18n
gate 9/9.
