# Test Suite Structure Profile (suiteStructure) — Modernized

**Issue:** #2164 · **Area:** Test Specification · **Kind:** net-new read-only project report

## What it answers

TestLink 1.9.20 could show a specification *tree*, but it never answered the
structural question a test architect asks when a project grows: **how is this
specification organised?** How deep is it, which suites branch heavily, which
branches carry the cases, and where is dead structure (empty suites)?

`suiteStructure` profiles the project's suite tree from `nodes_hierarchy`
alone. For every test suite of the addressed project it reports:

- the **depth** (root suites are level 1),
- the number of **direct child suites**,
- the number of **direct test cases**,
- the number of **test cases in the whole subtree**,
- a **size band**: `empty` (0), `tiny` (1–5), `small` (6–20), `medium` (21–50), `large` (51+).

## Project KPIs and verdict

The summary is always computed over the **whole tree**, regardless of the
table filters:

| KPI | Meaning |
|---|---|
| Test suites | total suites under the project root |
| Test cases | total test-case nodes under the project root |
| Root suites | suites whose parent is the project node |
| Max depth | deepest nesting level |
| Empty suites | suites whose whole subtree holds 0 cases |
| Suites with cases | total − empty |
| Avg. cases / suite | cases ÷ suites |
| Empty share | empty ÷ suites, % |
| Largest suite cases | biggest subtree, with its path |
| Verdict | `no_data` / `empty` / `attention` / `watch` / `healthy` |

Verdict rules: `no_data` when there are no suites and no cases; `empty` when
there are suites but zero cases; `attention` when more than half the suites are
empty **or** the tree is 6+ levels deep; `watch` when at least one suite is
empty or the tree is 4+ levels deep; otherwise `healthy`.

A **depth histogram** shows how many suites live at each level, so a
top-heavy or overly deep tree is visible at a glance.

## Screen

`gui/templates/testcases/suiteStructure.html` — Dashio shell:

- teal header + dark toolbar (Refresh, Export CSV, size band, min cases, Apply, Close);
- report-context panel (project, active band, min cases, largest and deepest suite);
- 10 KPI cards with a colour-coded verdict card;
- depth histogram;
- 16-column-equivalent DataTable (suite, path, depth, child suites, direct cases,
  subtree cases, band) sorted by subtree size;
- guarded CSV export (UTF-8 BOM, `;` separator, localized headers, formula-injection guard);
- localized state cards for 400/401/403/404/405.

The **band** and **min cases** filters narrow only the DataTable; the KPI cards
and verdict always describe the full project, which keeps the overview stable
while you drill into a band.

## BFF

`api/suitestructure/index.php`

- `GET|HEAD ?action=init|report&tproject_id=N[&band=…][&min_cases=0..100000]`
- recursive CTE over `nodes_hierarchy` (`parent_id`; node types 2 = suite,
  3 = test case; depth cap 32); subtree case counts memoized per suite;
- the suite **path** is assembled by walking parents up to the project node;
- **security:** `bffSameOriginGuard()` + `bffEnforceSession()`; `mgt_view_tc`
  is checked on the **addressed** project *before* the project is resolved
  (the #1697 no-oracle ordering), and denials are AUDIT-logged;
- machine codes `invalid_request` (400), `not_authenticated` (401),
  `no_right` (403), `tproject_not_found` (404), `method_not_allowed` (405).

## Wiring

- `$actions->suiteStructure` in `lib/functions/common.php`
- Test Specification entry in `api/aside/index.php` (`href_suite_structure`)
- `sst.*` (67 keys) + `footers.suiteStructure` in all 10 client bundles
- `$TLS_href_suite_structure` in all 19 server locale `strings.txt`

## Verification

Browser-verified in English and Romanian: default report, `empty` band filter,
`min_cases=7` filter, CSV export, empty project (`no_data`), no-right user
(403 card), anonymous (401), unknown project (404), invalid band/min (400),
`POST` (405), and the ASIDE entry. Console clean; Event Viewer AUDIT only, no
new Error/Warning. Test suite `Issue #2164` — 15/15 PASS; i18n gate 9/9.
