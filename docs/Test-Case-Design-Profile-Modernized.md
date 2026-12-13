# Test Case Design Profile (tcDesignProfile) — Modernized

**Issue:** #2169 · **Area:** Test Specification · **Kind:** net-new read-only project report

## What it answers

TestLink 1.9.20 can show the priority, execution type and estimate of **one**
test case at a time, but nothing answers the design-governance question a test
manager asks before planning: **what does the design of this specification
actually look like — how much is high priority, how much is automated, how many
cases carry an execution-time estimate, and where is that concentrated across
suites?**

`tcDesignProfile` profiles the **latest design version** of every test case in
the addressed project and rolls the result up by suite.

## Profiled fields

| Field | Source | Values |
|---|---|---|
| Priority | `tcversions.importance` | high (3) / medium (2) / low (1) / unknown |
| Execution type | `tcversions.execution_type` | manual (1) / automated (2) / unknown |
| Estimate | `tcversions.estimated_exec_duration` | minutes; `NULL` or `<= 0` = no estimate |
| Steps | `nodes_hierarchy` node type 9 joined to active `tcsteps` rows | active step count |
| State | `tcversions.active` / `is_open` / `status` | active / inactive |
| Suite | recursive `nodes_hierarchy` tree | suite path, node types 2 = suite / 3 = case |

Only the **latest** version of each case (highest `version`, then highest id) is
profiled, so a case reworked from manual to automated is counted once.

## Project verdict

Computed over the whole selected scope (project or suite subtree):

| Verdict | Rule |
|---|---|
| `no_data` | 0 test cases in scope |
| `manual_only` | automated = 0 |
| `manual_heavy` | automation rate < 25 % |
| `automated_heavy` | automation rate ≥ 75 % |
| `mixed` | 25 % – 75 % automated |

## Project KPIs

14 cards: test cases, high / medium / low priority, manual, automated,
automation rate, with / without estimate, average estimate (min), total estimate
(min), inactive cases, cases with steps and average steps.

## Per-suite roll-up

Cases, high priority, manual, automated, with estimate and average estimate for
each suite in scope.

## Filters

- **Suite** narrows the whole scope — KPIs, verdict, roll-up **and** the table.
- **Priority**, **Execution type** and **Estimate** narrow **only** the main
  table, so the KPI tiles keep describing the selected scope (same pattern as the
  other design reports).

## Detail modal

Each row opens an accessible modal (focus trap, `Escape`, background `inert`)
with the latest profile of the case (priority, execution type, estimate, steps,
active state, summary) plus its full **version history** so growth/regressions
are visible.

## BFF API

`GET|HEAD /api/tcdesignprofile/index.php?tproject_id=P`

| Action | Parameters | Returns |
|---|---|---|
| `init` | `tproject_id` | context, suites, filter catalogues |
| `report` | `tproject_id` + optional `suite_id`, `priority`, `exec_type`, `estimate` | `summary`, `rows`, `suites` |
| `detail` | `tproject_id`, `tcase_id` | latest profile + all versions |

## Security

`bffSameOriginGuard()` + `bffEnforceSession()`; `mgt_view_tc` is checked on the
**addressed** project **before** it is resolved (#1697 no-existence-oracle), so a
real and a bogus id answer the same `403`. Denials are written to the audit log.
Localized `400 / 401 / 403 / 404 / 405` state cards.

## CSV

Guarded UTF-8 CSV export with BOM, `;` separator, quoted fields and a
spreadsheet-formula guard; localized headers.

## Wiring & i18n

- ASIDE **Test Specification** entry (`href_tc_design_profile` → `tcDesignProfile`).
- `$actions->tcDesignProfile` in `lib/functions/common.php`.
- `tdp.*` (102 keys) + `footers.tcDesignProfile` in all 10 client locale bundles
  (coverage gate 9/9, 16029 keys).
- `$TLS_href_tc_design_profile` in all 19 server locale `strings.txt` files.

## Verification

Fixture project `TDP Project` (id 2169): 8 cases / high 4 / medium 2 / low 2 /
manual 4 / automated 4 (50 % → `mixed`) / with-estimate 6 / inactive 1 / steps
7 of 15. Browser-verified EN and RO: KPI strip, per-suite roll-up, suite scope
vs table-only filters, empty-filter state, two-version detail modal, CSV export,
bogus-project `404`, anonymous `401`, no-right `403`. Console clean, Event Viewer
AUDIT only (no new Error/Warning). Test suite `Issue #2169` (14/14).

## Screenshots

- `docs/screenshots/2169-tcdesignprofile-normal.png`
- `docs/screenshots/2169-tcdesignprofile-filtered.png`
- `docs/screenshots/2169-tcdesignprofile-detail.png`
- `docs/screenshots/2169-tcdesignprofile-ro.png`

**Refs #2169**, 2026-12-13.
