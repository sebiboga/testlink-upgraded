# Test Specification Integrity Audit (specIntegrity) — Modernized

**Issue:** #2166 · **Area:** Test Specification · **Kind:** net-new read-only project report

## What it answers

TestLink 1.9.20 shows a test case's external ID, name, summary and steps one
case at a time. Nothing answers the governance question a test lead asks before
a release: **is the specification itself consistent?**

`specIntegrity` audits the latest design of every test case in the addressed
project and flags the rows that break the project's own conventions:

- **duplicate external ID** — another case in the project shares the same non-zero `tcversions.tc_external_id`;
- **duplicate name** — another sibling case in the same suite has the same name (case-insensitive — copying a case is supported, leaving two identical siblings is a finding);
- **missing external ID** — `tc_external_id = 0`;
- **empty case** — blank summary **and** zero steps;
- **no steps** — zero authored steps (a summary-only case is still a finding).

For each case the report shows the external ID rendered with the project prefix
(`SPI-101`), suite path, version, step count, summary length and the issue codes.

## Issue codes and severity

| Code | Severity | Rule |
|---|---|---|
| `dup_external` | high | a non-zero external ID shared by 2+ cases in the project |
| `duplicate_name` | high | 2+ sibling cases in the same suite with the same name |
| `missing_external` | medium | `tc_external_id = 0` (external ID disabled) |
| `empty_case` | medium | blank summary and zero steps |
| `no_steps` | low | zero steps (also set on an empty case) |

A row's severity is the highest of its issues: `high` > `medium` > `low` > `ok`.

## Project verdict

Computed over the whole selected scope (project or suite subtree):

| Verdict | Rule |
|---|---|
| `no_data` | 0 test cases in scope |
| `clean` | 0 flagged cases |
| `watch` | issue rate ≤ 10 % |
| `at_risk` | issue rate > 10 % |

## Project KPIs

| KPI | Meaning |
|---|---|
| Test cases | cases in scope |
| Flagged cases | cases with at least one issue |
| Clean cases | cases with no issue |
| Issue rate | flagged ÷ cases, % |
| High / Medium / Low | flagged cases per severity |
| Duplicate ID groups / cases | distinct shared external IDs / cases in them |
| Duplicate name groups | distinct duplicated sibling names in scope |
| Missing external ID | cases with `tc_external_id = 0` |
| Empty cases | blank-summary + zero-step cases |
| Without steps | cases with zero steps |

A **suite roll-up** table aggregates cases, flagged cases and one column per
issue per test suite.

## Screen

`gui/templates/testcases/specIntegrity.html` — Dashio shell:

- teal header + dark toolbar (Refresh, Export CSV, suite, issue, Apply, Close);
- report-context panel (project, scope, issue filter);
- 13 KPI cards and a colour-coded verdict banner;
- main DataTable (case, external ID, suite, version, steps, summary chars,
  issues, severity, Details) sorted high → medium → low → ok;
- per-case **integrity details modal** (accessible dialog, focus trap, Escape
  close, background inert) listing the issues plus the conflicting cases that
  share the external ID and the sibling cases with the same name, and the case
  summary/preconditions;
- suite roll-up DataTable;
- guarded CSV export (UTF-8 BOM, `;` separator, localized headers,
  formula-injection guard);
- localized state cards for 400/401/403/404/405, including an `OK` chip for
  clean rows.

Filter semantics: the **suite** filter narrows the whole scope (KPIs, verdict,
roll-up and table); the **issue** filter narrows only the main table so the
overview stays stable while drilling into one issue.

## BFF

`api/specintegrity/index.php`

- `GET|HEAD ?action=init|report|case&tproject_id=N[&suite_id=N][&issue=…][&tcase_id=N]`
- recursive CTE over `nodes_hierarchy` (`parent_id`; node types 1 = project,
  2 = suite, 3 = test case; depth cap 32) to enumerate the project universe and
  its suites; the latest `tcversions` row (node type 4) supplies the external ID,
  summary and preconditions, and `tcsteps` (node type 9) the step count;
- project-wide duplicate detection on non-zero external IDs and on
  `suite|lower(name)`; a suite filter keeps collisions with cases outside the
  suite visible, while the duplicate-group counts are scoped;
- suite paths assembled by walking parents up to the project node;
- **security:** `bffSameOriginGuard()` + `bffEnforceSession()`; `mgt_view_tc`
  is checked on the **addressed** project *before* the project is resolved
  (the #1697 no-oracle ordering), and denials are AUDIT-logged;
- machine codes `invalid_request` (400), `not_authenticated` (401),
  `no_right` (403), `tproject_not_found`/`tcase_not_found` (404),
  `method_not_allowed` (405).

## Wiring

- `$actions->specIntegrity` in `lib/functions/common.php`
- Test Specification entry in `api/aside/index.php` (`href_spec_integrity`)
- `spi.*` (82 keys) + `footers.specIntegrity` in all 10 client bundles
- `$TLS_href_spec_integrity` in all 19 server locale `strings.txt`

## Verification

Browser-verified in English and Romanian: default report, issue filter, suite
filter (scoped KPIs and verdict), clean-row `OK` chip, integrity details modal,
guarded CSV, missing/unknown project (400/404 cards), no-right user (403 card),
anonymous (401), and the ASIDE entry. Two defects found while testing were fixed
in this screen: clean rows rendered the raw `ok` label, and suite filtering left
the KPIs/verdict project-wide instead of scoped. Console clean; Event Viewer
AUDIT only, no new Error/Warning. Test suite `Issue #2166` — 16/16 PASS; i18n
gate 9/9.
