# Set Test Urgency (planUrgency) — Wiki mirror

The modernized **Set Test Urgency** screen replaces the legacy
`lib/plan/planUrgency.php` + `planUrgency.tpl` page. It assigns urgency to the
test cases linked to a test plan: per test suite with one click or per test
case version with radio buttons, computing the same execution priority as
TestLink 1.9.20 (`priority = importance × urgency`, thresholds from the
`urgencyImportance` config via `priority_to_level()`).

**Path:** Test Plan Management > Set Test Urgency (visible when a test plan is active in context)
**URL:** `gui/templates/plans/planUrgency.html?tproject_id=<id>&tplan_id=<id>`
**BFF API:** `api/planurgency/index.php` (thin session/same-origin/rights-guarded alias delegating to `api/plans/index.php` routes `/urgency`, `/urgency/suite`, `/urgency/tcases`)
**Legacy controller:** `lib/plan/planUrgency.php` is a non-mutating 302 shim into the modern screen (other verbs 405 JSON, anonymous -> login).
**Prerequisite:** `testplan_planning` right enforced server-side on every route; menu visibility gated by `testplan_set_urgent_testcases` (legacy parity).

## 1. Screen layout

* **Toolbar** — test project name, test plan selector (accessible plans),
  build selector, platform selector (only when the plan links platforms), a
  **Help** button that opens the legacy `test_urgency` instructions in a modal,
  and a reload button. Bare deep links recover the first accessible project.
* **Suites pane** — every suite of the plan holding directly linked test cases,
  with TC count and a coloured urgency badge (`High` / `Medium` / `Low` /
  `mixed`). Click a suite to load its table; the selection is kept in `?id=`
  across saves and reloads (bug #2171).
* **Suite urgency buttons** — `High` / `Medium` / `Low` apply the chosen
  urgency to all test case versions directly under the selected suite
  (`setSuiteUrgency()` semantics) and refresh both badges and table.
* **Test case table** — external id + name, assigned testers, importance,
  High/Medium/Low radios preselected with the current urgency and a coloured
  priority tag showing the level and numeric value (e.g. `High (9)`).
* **Row links** — pen icon opens the modern Test Case viewer
  (`tcView.html`), clock icon opens Execution History (`execHistory.html`).
* **Save button** — “Set Urgency for Test Cases” posts every radio value
  (legacy form parity); an unsaved-changes hint appears on edits.
* **Help button** — fetches the legacy instructions from
  `api/staticpage/index.php?action=show&key=test_urgency` in the active locale,
  with an “Open full page” link to `documentation/staticPage.html?key=test_urgency`.
  The modal does not navigate, so unsaved radio changes are preserved.

## 2. Urgency model

| Value | Constant | Meaning |
|---|---|---|
| 1 | LOW | low urgency |
| 2 | MEDIUM | medium urgency |
| 3 | HIGH | high urgency |

Priority = `importance × urgency`; levels via legacy thresholds
(`>= 6` HIGH, `< 3` LOW, otherwise MEDIUM). Suite badges show `mixed`
whenever the linked test case versions of that suite carry different
urgencies.

## 3. Rights model

Legacy `planUrgency.php` used `rightsAnd = ["testplan_planning"]` for the
page and all mutations — the BFF enforces exactly that on every route
(401 unauthenticated, 403 without the right, AUDIT denial). The aside menu
entry keeps the legacy `testplan_set_urgent_testcases` grant gate.

## 4. REST API reference

All routes are reachable under both `/api/planurgency/index.php/...` and the
shared `/api/plans/index.php/...` namespace, with session auth and the
same-origin guard:

| Route | Method | Purpose |
|---|---|---|
| `/urgency?tproject_id=&tplan_id=[&build_id=][&platform_id=]` | GET | context: accessible plans, active plan, suites with TC counts + urgency summary, builds + default/current build, platforms + default/current platform |
| `/urgency/suite?tplan_id=&tsuite_id=[&platform_id=][&build_id=]` | GET | test cases under one suite: ids, names, importance, urgency, computed priority, assigned testers for the selected build |
| `/urgency/suite` | POST | `{tplan_id, tsuite_id, urgency}` -> `setSuiteUrgency()` |
| `/urgency/tcases` | POST | `{tplan_id, items:{tcversion_id:urgency}}` -> `setTestUrgency()` loop |

Stable machine codes: `invalid_request`, `no_right`, `no_suite`,
`no_testcase`, `bad_urgency`, `no_selection`, `not_authenticated`,
`session_expired`, `tplan_not_found`, `project_mismatch`, `method_not_allowed`.

### Build selector (Assigned To column) — issue #1140

The Assigned To column is resolved from `user_assignments` for a particular
build. All builds of the plan are listed (closed ones labelled `(closed)`);
choosing one re-fetches the current suite with `&build_id=` and persists the
choice in the URL. The server default is the navigator-stored
`<tplan_id>_stored_setting_build` session value, then the first active+open
build, then the first build. A plan with no builds shows `-` and an empty
Assigned To column.

### Platform selector (urgency grid scope) — issue #1141

The legacy urgency grid was scoped by the navigator's platform setting. The
platform selector lists the plan's linked platforms plus **All platforms**
(`0`), re-fetches the current suite with `&platform_id=` and hides when the
plan links no platforms. The default is the navigator-stored
`<tplan_id>_stored_setting_platform` session value, then `0`. As in legacy,
write paths are NOT platform-scoped: saving a per-TC urgency updates that
tcversion's rows on every platform.

## 5. i18n

All labels live under the `purg.*` namespace in all nine client bundles
(en, ro, de, es, fr, it, ja, pt, ru, zh): header, column headers, urgency,
importance and priority labels, feedback messages, description text, state
cards, and the Build / Platform selector labels. The mandatory gate reports
9/9 bundles passing (16069 keys).

## 6. Legacy divergences

* The ExtJS execution-tree navigation is replaced by the suites pane; the
  tree-session build/platform filters are reproduced as dedicated selectors.
* Exec-history / design popups became links to the modern standalone screens.
* Per-platform rows are merged into one row per test case version when *All
  platforms* is selected; the write path always updated all platform rows of a
  tcversion, exactly like legacy.
* The legacy controller no longer renders Smarty; it only redirects.

## 7. Bug fixes

### Issue #2171 — selected suite lost after an urgency write

`selectSuite(id)` updated the grid and URL but did not update
`requestedSuiteId`, so the automatic post-save reload fell back to the first
suite. The next suite-button press could therefore write to the wrong suite.
Fixed by assigning `requestedSuiteId = id` in `selectSuite()` (commit
`4897d7b66`). Re-verified: the selected suite and `?id=` survive both the
write-triggered reload and the manual Refresh button.

Historical fixes carried over from the shared BFF/screen: #1884 (legacy
controller PHP 8 warnings on invalid `tplan_id`), #1143 (Help modal), #1141
(platform filter), #1144 (suite tree `node_order`).

## 8. Verification

Suite `Issue #2170` = 15/15 PASS in `tmp/TLU_Test_Cases.md`
(`TLU_REQUIRE_SUITE="Issue #2170" bash ai/verify_test_suites.sh` gate PASS).
Verified with fixture `tmp/fixtures_2170.sql` (project 9000, plan 9001, two
suites, four cases, two builds, one assignment): suite-wide writes, per-case
writes, suite switching after the #2171 fix, build switch, Help modal, RO
locale, role-3 no-right card, empty-plan card, anonymous/wrong-verb/bad-input/
foreign-id/project-mismatch paths. Console clean after final navigation and
Event Viewer contains only the AUDIT login row (0 new Error/Warning). Screenshots
for the wiki: normal, updated, help, RO and no-right states.
