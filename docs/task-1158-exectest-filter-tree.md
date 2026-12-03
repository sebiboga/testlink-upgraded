# Execute Tests — legacy filter/tree navigation panel (Gap #1158)

**Legacy behaviour:** `lib/execute/execNavigator.php` built the left navigator
with `tlTestCaseFilterControl($db, 'execution_mode')`, `initGui()`,
`build_tree_menu()` and the `execNavigator.tpl` filter form: result status,
result method/build, TC external id, test-case name, top-level suite, advanced
keyword (Or/And), priority, execution type, assigned user + include-unassigned,
bug id and custom fields, plus a collapsible suite tree. The 2.0.1
`gui/templates/execute/execTest.html` rewrite kept only build, platform, a
result-status select and free-text search over a flat list; the
`api/execnavigator/index.php` BFF already had the legacy filter engine but
`execTest` never used it, and the BFF omitted suite/assigned/bug/custom-field
option data from `init`.

**Implementation:**
- `api/execnavigator/index.php` `init` now mirrors
  `filter_assigned_user_include_unassigned` and every legacy `custom_*` input
  into `$_POST`, returns `filter_toplevel_testsuite`, `filter_assigned_user`,
  `filter_bugs`, the legacy custom-field HTML/collapsed state,
  `controls.option_strings`, `context.form_token` and
  `settings.advanced_filter_mode`.
- `api/_guard.php` allows the navigator's legacy array filters
  (`filter_result_result`, `filter_keywords`, `filter_assigned_user`,
  `filter_custom_fields`); previously they returned HTTP 400
  `invalid_parameter`.
- `gui/templates/execute/execTest.html` adds the `Filters & tree` toolbar
  toggle and a Dashio panel with simple + advanced filters, Apply/Reset,
  Expand all/Collapse all and a recursive status-coloured suite tree. The tree
  supplies a `tcase_id` whitelist used by `visibleItems()`, so the grid,
  export, save-and-move and bulk view all follow the same visible set.
- The request always sends `setting_testplan=<tplan>`; without it the legacy
  filter control treated the plan as changed and set `reset_filters=true`,
  silently discarding every filter value.
- New i18n keys `exe.navToggle`, `exe.navExpandAll`, `exe.navCollapseAll`,
  `exe.navName`, `exe.navSuite`, `exe.navAssigned`,
  `exe.navIncludeUnassigned`, `exe.navBugs`, `exe.navBugsPh`,
  `exe.navCustomFields`, `exe.navAdvanced` in all ten bundles.

**Verification (suite `Task — Issue #1158`, PASS):** fixture `ENAV1562`
(project 1 / plan 2 / open build 1 / platform 1) with one passed and one
not-executed case. Before the change the screen had no panel, 0 tree nodes and
0 filter inputs. After: 4 tree nodes, 14 filter controls, no raw i18n keys.
Name `Logout` → exactly the Logout case in grid + tree; Reset restored both;
result `Passed` → exactly the passed case; assigned admin + include-unassigned
held both rows; Collapse all → 0 branches, Expand all → 1; clicking the Logout
leaf opened its execution form and selected its grid row. Console clean;
`events` only had `log_level=16` AUDIT rows. `php -l`,
`bash ai/verify_i18n_coverage.sh` (9/9 PASS) and
`TLU_REQUIRE_SUITE="Issue #1158" bash ai/verify_test_suites.sh` all passed.

**Commits:** `c6ef22a0f` (BFF), `7913a2334` (screen + i18n), branch
`task/issue-1158`.
