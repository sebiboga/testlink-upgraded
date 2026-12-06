# Feature Gap #1167 — planUpdateTC: compare link (linked vs newest version)

## Gap
Legacy `gui/templates/dashio/plan/planUpdateTC.tpl` (bulk update table) rendered a per-row compare icon (magnifier) linking to
`lib/testcases/tcCompareVersions.php?testcase_id=<id>&version_left=<linked>&version_right=<newest>&compare_selected_versions=1&use_html_comp=1`
to diff the linked vs newest version. The modernized `gui/templates/plans/planUpdateTC.html` (issue #1166) dropped this affordance (no compare link/icon; no `uptc.compare*` key).

## Implementation
- `gui/templates/plans/planUpdateTC.html` (`renderSuiteRows`): for rows where `!it.is_latest && it.newest_version > 0`, render a compare icon link next to the existing design/history actions, opening the modern compare screen:
  `/gui/templates/testcases/tcCompare.html?tproject_id=<p>&testcase_id=<tc>&version_left=<linked_version>&version_right=<newest_version>` (target `_blank`).
  `tcCompare.html` accepts `version_left`/`version_right` (version numbers) and preselects/auto-compares them, so the user lands directly on the diff (legacy "open compare view" intent). Rows already on the newest active version render no compare icon (parity with legacy bulk list, which only listed updatable rows).
- No BFF change: `api/plans/index.php` `/update-linked` already exposes `linked_version`, `newest_version`, `is_latest` per item (used by the row).
- i18n: added `uptc.compareVersions` to all 10 locale bundles (`en,ro,fr,de,es,it,pt,ru,zh,ja`). Validated with `python3 -m json.tool` and `bash ai/verify_i18n_coverage.sh`.

## Verification
- Fixture (fresh DB): project DemoProject (DEMO, id=1), plan DemoPlan (id=2), suite Suite A; DEMO-1 (My TC) v1 linked, v2 newest active (updatable); DEMO-2 (My TC2) v1 only (latest).
- `GET /api/plans/index.php/update-linked?tproject_id=1&tplan_id=2` confirmed item data (`linked_version:1,newest_version:2,is_latest:false`).
- Browser (chrome-devtools MCP): updatable row shows compare icon with correct href/title; clicking opens `tcCompare.html` with v1 left / v2 right preselected and diff auto-rendered. Latest row shows no compare icon. No new Event Viewer errors.
- Test suite: `tmp/TLU_Test_Cases.md` "Task — Issue #1167: planUpdateTC compare link..." 5/5 PASS.

## Notes
- Compare target is the modern `tcCompare.html` (same screen tcView uses), not the legacy `tcCompareVersions.php` endpoint — preserves modernized navigation while matching legacy semantics.
