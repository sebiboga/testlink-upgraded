# Test Specification Design Churn (specChurn) — Modernized

**Issue:** #2165 · **Area:** Test Specification · **Kind:** net-new read-only project report

## What it answers

TestLink 1.9.20 stores the full history of every test case in `tcversions`
(`version`, `creation_ts`, `modification_ts`) but only shows a version list one
case at a time. It never answered the governance question a test lead asks when
a specification matures: **which test cases are being reworked over and over?**

`specChurn` profiles the design history of every test case in the addressed
project. For each case it reports:

- **versions** — total versions ever created,
- **rework** — `versions − 1` (how many times it was reworked),
- **in window** — versions created inside the trailing window (default 90 days, 1–3650),
- **newest** — highest version number,
- **last change** — `max(creation_ts, modification_ts)` across the versions,
- **days since** — whole days from the last change to now,
- **plans** — number of distinct test plans pinning any version of the case,
- **stale** — last change older than 365 days.

## Churn bands

Each case falls into one band, evaluated with this precedence (highest first):

| Band | Rule |
|---|---|
| `volatile` | in-window ≥ 4 **or** rework ≥ 6 |
| `churning` | in-window ≥ 2 **or** rework ≥ 3 |
| `watch` | in-window ≥ 1 **or** rework ≥ 1 |
| `stable` | none of the above |

The project verdict follows the worst band present:
`no_data` > `volatile` > `churning` > `watch` > `stable`.

## Project KPIs

The summary is always computed over the **whole project scope** (or the selected
suite subtree), regardless of the band filter, which only narrows the table:

| KPI | Meaning |
|---|---|
| Test cases | cases in scope |
| Versions | total versions across the scope |
| Avg. versions | versions ÷ cases |
| Max versions | largest version count |
| Reworked cases | cases with `rework > 0` |
| Rework rate | reworked ÷ cases, % |
| Changed in window | cases with at least one version in the window |
| Versions in window | versions created in the window |
| Stale (> 1 year) | cases last changed more than 365 days ago |
| Stable / Watch / Churning / Volatile | cases per band |
| Verdict | worst band present |

A **suite roll-up** table aggregates cases, versions, reworked cases, changes in
the window and the number of churning+volatile cases per test suite.

## Screen

`gui/templates/testcases/specChurn.html` — Dashio shell:

- teal header + dark toolbar (Refresh, Export CSV, suite, churn band, window days, Apply, Close);
- report-context panel (project, scope, band, window);
- 13 KPI cards and a colour-coded verdict banner;
- main DataTable (case, external id, suite, versions, rework, in-window, newest,
  last change, days since, plans, band, History) sorted churn-first;
- per-case **version-history modal** (accessible dialog with focus trap and
  Escape close) listing every version with created/modified, importance, active
  flag and summary — honouring the selected window;
- suite roll-up DataTable;
- guarded CSV export (UTF-8 BOM, `;` separator, localized headers, formula-injection guard);
- localized state cards for 400/401/403/404/405.

The **suite** and **window** filters narrow the whole scope (KPIs, roll-up and
table); the **band** filter narrows only the main table, keeping the overview
stable while drilling into a band.

## BFF

`api/specchurn/index.php`

- `GET|HEAD ?action=init|report|detail&tproject_id=N[&suite_id=N][&band=…][&window_days=1..3650][&tcase_id=N]`
- recursive CTE over `nodes_hierarchy` (`parent_id`; node types 2 = suite,
  3 = test case; depth cap 32) to enumerate the project universe and its suites;
- version history read from `tcversions` (node type 4 children of each case),
  chunked `IN (...)` lookups; plan counts from distinct `testplan_tcversions`;
- suite paths assembled by walking parents up to the project node;
- **security:** `bffSameOriginGuard()` + `bffEnforceSession()`; `mgt_view_tc`
  is checked on the **addressed** project *before* the project is resolved
  (the #1697 no-oracle ordering), and denials are AUDIT-logged;
- machine codes `invalid_request` (400), `not_authenticated` (401),
  `no_right` (403), `tproject_not_found` (404), `method_not_allowed` (405).

## Wiring

- `$actions->specChurn` in `lib/functions/common.php`
- Test Specification entry in `api/aside/index.php` (`href_spec_churn`)
- `sch.*` (78 keys) + `footers.specChurn` in all 10 client bundles
- `$TLS_href_spec_churn` in all 19 server locale `strings.txt`

## Verification

Browser-verified in English and Romanian: default report, band filter,
suite filter, window change (detail honours the window), version-history modal
(Escape + focus trap + background inert), guarded CSV, missing/unknown project
(400/404 cards), no-right user (403 card), anonymous (401 redirect), and the
ASIDE entry. Console clean; Event Viewer AUDIT only, no new Error/Warning.
Test suite `Issue #2165` — 16/16 PASS; i18n gate 9/9.
