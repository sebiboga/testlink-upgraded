# Test Strategy Report — Modernized Screen

A net-new, project-scoped **Test Strategy Report**: a generated strategy document
assembled from the project's existing artifacts (scope, test types & levels,
environments, tooling, team, related plans, computed readiness and project-authored
strategy sections), rendered in the Dashio look & feel and exportable to Markdown,
HTML, PDF (browser print) or paper.

1.9.20 shipped only a *static* Test Strategy reference hub (the `strategy/*.html`
chapters) — it never generated a project-specific strategy document. This screen is
the requested enhancement (`#1061`), implemented as a standalone HTML+JS page backed
by a plain-PHP REST BFF.

**Path:** ASIDE menu → Reports → *Test Strategy Report*
**URL:** `gui/templates/results/strategyReport.html?tproject_id=<id>[&tplan_id=<id>]`
**BFF API:** `api/strategyreport/index.php?action=init&tproject_id=<id>`
**Rights:** `testplan_metrics` on the **owning** project (opaque 404 for a missing
project, before the right probe). Authored sections additionally require the
strategy-document read right (`mgt_view_tc` OR `mgt_modify_tc`).
**Tracking issue:** [#1925](https://github.com/sebiboga/testlink-upgraded/issues/1925)
(enhancement [#1061](https://github.com/sebiboga/testlink-upgraded/issues/1061)).
Authored-section aggregation and PDF export: [#2101](https://github.com/sebiboga/testlink-upgraded/issues/2101).
Chapter-note authoring/aggregation for Maintainability & Portability: [#2130](https://github.com/sebiboga/testlink-upgraded/issues/2130).

---

## Overview

The screen is a single report document with a context header (project name + prefix +
generation timestamp) and eleven numbered panels:

| # | Panel | Content |
|---|---|---|
| — | **Project context** | status, visibility, notes, enabled features (requirements / priority / automation / issue tracker / code tracker) |
| 1 | **Quality objectives & scope** | test cases, suites, top-level suites, requirements, requirement specs, test plans, builds, platforms, keywords, custom fields + a generated scope sentence |
| 2 | **Test types & approaches** | manual vs automated cases, automation coverage %, high/medium/low priority counts; the automation paragraph only renders when automation is enabled |
| 3 | **Test levels & planned activities** | DataTable: top-level suite → linked test-case count |
| 4 | **Entry, exit & completion criteria** | generated entry / exit / completion sentences derived from the live scope and automation target |
| 5 | **Test environments & data** | DataTable: platform → enabled state |
| 6 | **Tooling & integrations** | configured issue tracker / code tracker, or *None configured* when empty |
| 7 | **Team & responsibilities** | DataTable: login, name, project-role, derived from `user_testproject_roles` |
| 8 | **Related test plans & artifacts** | DataTable: plan id, name, active state |
| 9 | **Assumptions, constraints & dependencies** | static, project-generic assumptions list |
| 10 | **Authored Test Strategy sections** | documents authored in the strategy-document editor, with name/version/author/updated and the nine section texts copied verbatim from `testproject_strategy_docs` |
| 11 | **Authored chapter notes** | text authored in the Maintainability & Portability chapter editor, with author and updated timestamp from `testproject_strategy_chapters` |

## Actions

* **Refresh** — reloads the report from the BFF.
* **Export Markdown** — downloads `test-strategy-<project_id>.md`.
* **Export HTML** — downloads a standalone `test-strategy-<project_id>.html`.
* **Export PDF** — opens the browser print dialog; choose *Save as PDF*. Print CSS
  hides the toolbar/header/footer and gives each panel a printed border.
* **Print** — opens the same browser print dialog over the report.
* **Close** — returns to the previous page.
* **Locale switcher** — header language selector (i18n via `TLi18n`, persisted per
  `?locale=` / `localStorage`).

## Authored sections

Panel 10 is populated by the additive `authored[]` payload from
`api/strategyreport/index.php`. It reads the project's `testproject_strategy_docs`
rows (with a lazy-table existence probe), decodes the JSON section blob into the same
nine canonical keys used by `api/strategydoc/index.php`, and resolves author logins in
one batched query. Without the strategy-document read right the array is empty, so the
report never leaks authored text to a viewer who cannot open the document editor;
report access itself is unchanged. A project with no authored documents shows the
localized empty state. The same documents are appended to the Markdown export after
section 9, so HTML export carries them too.

Panel 11 is populated by the additive `chapters[]` array from the same BFF. It reads
`testproject_strategy_chapters` for the addressed project (again with a lazy-table
probe) and returns `code`, `text`, `author` and `updated`; an older database with no
table yields `[]`. Chapter 28 is authored on the existing
`gui/templates/strategy/nfrMaintainability.html` screen through
`api/strategychapter/index.php`, which enforces the same strategy-document read/write
right and stores text per test project. Panel 11 and its Markdown section are printed
by the existing PDF path.

## BFF contract

`GET|HEAD api/strategyreport/index.php?action=init&tproject_id=<id>`

Success (`200`): `{ status, code: "ok", context, scope, types, levels[],
environments[], tooling {issue_trackers[], code_trackers[]}, team[], related
{test_plans[]}, signals {covered_requirements, automation_pct}, authored[], chapters[] }`.
Each `authored[]` entry is `{ id, name, status, version, author, updated, sections:
{objectives, scope, exit_criteria, ...} }`; each `chapters[]` entry is
`{ code, text, author, updated }`.

Error codes: `400 invalid_request` (missing/invalid `tproject_id`, unknown action),
`401 not_authenticated`, `403 no_right` (no `testplan_metrics` on the project),
`404 tproject_not_found`, `405 method_not_allowed`. All ids are strictly validated
positive integers. `action` defaults to `init`.

## Empty & error states

* No `tproject_id` → "no project selected" state card, report hidden.
* Unknown project → "test project not found" state card.
* Anonymous → session-expired state card.
* Missing right → "insufficient rights" state card.
* Tracker not configured → *None configured* text.
* No team rows → DataTable empty message.
* No authored documents → "No authored Test Strategy document for this project yet."
* No chapter notes → localized panel 11 empty state.

## i18n

98 `strat.*` keys and `footers.strategyReport` in **all 10** client bundles
(validated with `ai/verify_i18n_coverage.sh`, 9/9 PASS), plus
`$TLS_link_report_strategy_report` in all 19 server locale bundles. No hardcoded
strings. Panel headings use `strat.sec*` keys while authored-document section labels
reuse `sdoc.sec_*`; the 15 keys added for
#2130 (13 `ts.maint*`, `strat.secChapterNotes`, `strat.chapterNotesEmpty`) are present
in every bundle.

## Wiring

* `cfg/reports.cfg.php` → `reports_list['strategy_report']`
  (`link_report_strategy_report`, `enabled => 'all'`, `format => 'format_html'`).
* `api/aside/index.php` → Reports branch building the screen href with
  `tproject_id` + `tplan_id`.
* `lib/functions/common.php` → `$actions->strategyReport`.

## Fix documentation

Root cause, approach, rejected alternatives and verification details for #2101:
[`Bugfix-Issue-2101-Test-Strategy-Report-Authored-Sections-PDF.md`](Bugfix-Issue-2101-Test-Strategy-Report-Authored-Sections-PDF.md).

Same details for the chapter-note editor and report panel 11 (#2130):
[`Bugfix-Issue-2130-Authored-Maintainability-Chapter.md`](Bugfix-Issue-2130-Authored-Maintainability-Chapter.md).
