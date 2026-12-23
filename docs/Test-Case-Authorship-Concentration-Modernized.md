# Test Case Authorship Concentration (tcAuthorship) — Modernized

**Issue:** #2195 · **Area:** Test Specification · **Kind:** net-new read-only project report

## What it answers

TestLink 1.9.20 can show which user created a test case, but nothing answers the
knowledge-risk question a test manager asks before handover or planning:
**who authored this specification, how concentrated is that knowledge, how many
people would have to leave before half the design is at risk, and where did
ownership change hands?**

`tcAuthorship` profiles the **latest design version** of every test case in the
addressed project, groups it by `tcversions.author_id` (resolved from `users`),
and measures top-author share, 50 % bus factor, handovers and shared authorship.

## Profiled fields

| Field | Source | Meaning |
|---|---|---|
| Author | latest `tcversions.author_id` → `users` | multiple version ids collapse to one author key (`unknown` when 0) |
| Latest version | highest `version`, then highest `tcversion_id` | one design unit per test case |
| Priority | `tcversions.importance` | high (1) / medium (2) / low (3) / unknown |
| Automation | `tcversions.execution_type` | manual (1) / automated (2) |
| Steps | active `tcsteps` of latest version | cases with at least one step |
| Handover | `updater_id != author_id` on the latest version | last edited by a different user |
| Shared authorship | > 1 distinct real `author_id` across all versions | design was co-authored over time |
| Suite | recursive `nodes_hierarchy` tree | suite path, node types 2 = suite / 3 = case |

## Project verdict

Computed over the whole selected scope (project or suite subtree):

| Verdict | Rule |
|---|---|
| `no_data` | 0 test cases in scope |
| `concentrated` | top author share ≥ 70 % |
| `watch` | top author share ≥ 45 % and < 70 % |
| `balanced` | otherwise |

**Bus factor (50 %)** is the smallest number of top authors whose combined case
count covers at least half of the cases in scope (ties broken by prefix order,
so a 4/4/4 distribution has bus factor 2).

## Project KPIs

14 cards: test cases, distinct authors, top author share, bus factor (50 %),
top author, unattributed, high priority, automated, cases with steps, handovers,
shared authorship, design versions, average versions per case and last activity.

## Filters

- **Suite** narrows the whole scope — KPIs, verdict, author catalogue **and** the table.
- **Author** and **search** (author name or id) narrow **only** the main table,
  so the KPI tiles and verdict keep describing the selected scope.

## Access control

The BFF enforces session auth, same-origin proof and `mgt_view_tc` on the
**addressed** project *before* resolving it, so a user without the right gets
`403 no_right` with no existence oracle. Error states (`400`, `401`, `403`,
`404`, `405`) are localized cards with Export CSV disabled. Exports are guarded
UTF-8 CSV (BOM, `;` separator, formula guard).

## Files

- `gui/templates/testcases/tcAuthorship.html` — Dashio screen, DataTables,
  accessible per-author detail modal, guarded CSV blob download, `TLi18n`.
- `api/tcauthorship/index.php` — REST BFF (`init`, `report`, `detail`, `csv`;
  `GET|HEAD` only).
- `gui/templates/i18n/*.json` — `tca.*` (90 keys) + `footers.tcAuthorship` in
  all 10 bundles (`bash ai/verify_i18n_coverage.sh` PASS 9/9, 16880 keys).
- `locale/*/strings.txt` — `$TLS_href_tc_authorship` × 19 server locales.
- Wired through `api/aside/index.php` and `$actions->tcAuthorship` in
  `lib/functions/common.php`.

## Verification

Suite `Issue #2195` = 18/18 PASS (browser EN/RO, filters, detail modal, CSV,
404/403 denial cards and BFF contract, Event Viewer clean). Bug #2196
(duplicate DataTables `aria-label` on repeated Apply) was filed with the `bug`
label and fixed before the final pass.
