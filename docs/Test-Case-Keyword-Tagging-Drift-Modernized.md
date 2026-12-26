# Test Case Keyword Tagging Drift (tcKeywordDrift) — Modernized

**Issue:** #2202 · **Area:** Test Case Design · **Kind:** net-new read-only project report

## What it answers

TestLink 1.9.20 stores keyword links per design version in `testcase_keywords`,
but every keyword screen looks at one object at a time. When a test case is
redesigned, its keyword tags can silently disappear, grow or stay stable, and
nothing surfaces the pattern. `tcKeywordDrift` reconstructs the keyword tag set
of **every design version of every test case** of the addressed project and
compares the latest design version with the union of all earlier versions.

It complements **Test Case Keyword Coverage** (#2099), which only inspects the
latest version's tags.

## Evaluated fields

| Field | Source | Meaning |
|---|---|---|
| Design versions | `nodes_hierarchy` (`node_type_id = 4`) joined to `tcversions`, ordered by `version, id` | every design revision of a test case, active and retired |
| Latest design | highest `tcversions.version`, then highest `tcversion_id` | the current design unit |
| Tag set per version | `testcase_keywords` joined to `keywords` on `k.testproject_id = addressed project` | keyword ids and names for that version |
| Lost tags | tags in the union of older versions but not in the latest | tags dropped after redesign |
| Added tags | tags in the latest version but not in any older version (only for cases with ≥2 versions) | tags introduced on the latest design |
| Retained tags | tags present in both the latest and older versions | tag continuity |
| Suite path | recursive `nodes_hierarchy` CTE (2 = suite, 3 = case, depth cap 32) | suite hierarchy |

## Drift bands

Each test case is assigned to exactly one band:

| Band | Rule |
|---|---|
| `lost_all` | older versions had tags but the latest has none |
| `lost_some` | at least one older tag is missing from the latest |
| `added` | ≥2 versions, no lost tags, at least one new tag on the latest |
| `stable` | ≥2 versions, no lost or added tags, latest has tags |
| `single` | one version with tags (no history, therefore no drift) |
| `untagged` | no tags on any version |

## Project verdicts

| Verdict | Rule |
|---|---|
| `no_data` | no test cases in scope |
| `lost` | at least one case lost tags |
| `growing` | no losses, at least one case gained tags |
| `watch` | no drift, but at least one case is untagged on its latest design |
| `stable` | all cases are tagged with no drift |

## Screen

- Teal Dashio header, dark toolbar and TLi18n locale switcher.
- Toolbar filters: Suite, Drift band, Keyword, Search (deep-linkable), Refresh,
  Apply, Export CSV, Close.
- Report context panel, 20 KPI cards, verdict banner and 15-column searchable /
  sortable DataTable with lost / added tag chips.
- Accessible per-case detail modal (`inert` background, focus trap, Escape,
  focus restore): continuity metrics, lost / added / retained tag lists and a
  version-by-version tag history table.
- Guarded UTF-8 CSV export (BOM, `;` separator, `fputcsv()`-style quoting and
  formula-injection guard).
- Localized 400 / 401 / 403 / 404 / 405 state cards.

## BFF contract

`api/tckeyworddrift/index.php` — `GET|HEAD` only:

| Action | Parameters | Response |
|---|---|---|
| `init` | `tproject_id=P` | context, suite/band/keyword catalogues, current filter |
| `report` | `tproject_id=P[&suite_id=S][&band=B][&keyword_id=K][&q=TEXT]` | context, filters, summary, rows |
| `detail` | `tproject_id=P&tcase_id=C[&suite_id=S]` | full case with per-version keyword history |
| `csv` | `tproject_id=P[&suite_id=S][&band=B][&keyword_id=K][&q=TEXT]` | `text/csv; charset=utf-8` attachment |

Security: `bffSameOriginGuard()` + `bffEnforceSession()`; `mgt_view_tc` checked
on the **addressed** project before project resolution (no existence oracle);
denials logged as `AUDIT`; machine codes `no_right`, `tproject_not_found`,
`tcase_not_found`, `invalid_request`, `invalid_parameter`,
`method_not_allowed`, `not_authenticated`, `session_expired`.

## Wiring and i18n

- ASIDE `Test Case Design` entry via `$TLS_href_tc_keyword_drift` (19 server locales).
- `$actions->tcKeywordDrift` in `lib/functions/common.php`.
- `tkd.*` (111 keys) + `footers.tcKeywordDrift` in all 10 client locale bundles
  (`ai/verify_i18n_coverage.sh`: 9/9 PASS, 17480 keys, 0 missing).

## Verification

Fixture `tmp/fixtures_2202.php` (2 suites, 6 cases, 10 design versions,
5 keywords, one no-rights user). Suite `Issue #2202` 19/19 PASS; browser-verified
EN/RO normal, filters, detail modal, Escape/focus restore, CSV download,
Refresh, 404 and 403 states; console clean; Event Viewer 0 new Error/Warning
after fixes. Screenshots: normal, filtered, detail, RO, no-rights.

**Refs #2202**
