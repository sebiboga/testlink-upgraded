# JMeter JTL Viewer — Modernized (TestLink 2.0.1, Refs #2145)

Net-new **JMeter JTL viewer with saved runs** for TestLink, added to the
Reports menu (next to *Performance Test Reports*, Refs #1063). TestLink 1.9.20
shipped no JMeter/JTL viewer at all, so this is a 2.0.1 enhancement rather than a
legacy migration.

The #1063 screen is deliberately **stateless**: it parses an uploaded JTL and
answers a report. #2145 is the complementary slice that **keeps** each analysed
run as execution evidence — a small `tc_jmeter_runs` table stores the parsed
summary, the metrics and a capped raw preview, so a performance result can be
listed, revisited and deleted later.

## Why this screen

Performance evidence dies in spreadsheets. Teams need to answer "what did the
last JMeter run look like for this project?" without re-uploading the `.jtl`
file. The viewer accepts the common JMeter JTL formats (XML `testResults` /
`httpSample` and CSV), computes the response-time/throughput/error metrics and
keeps the run associated with an optional test plan, build and test case of the
addressed project.

## Modern stack

| Layer | File |
|---|---|
| Screen | `gui/templates/results/jmeterJtlViewer.html` (Dashio standalone HTML/JS/CSS) |
| BFF | `api/jmeterjtl/index.php` |
| Wiring | `cfg/reports.cfg.php` `jmeter_jtl_viewer`, `api/aside/index.php` `link_report_jmeter_jtl_viewer`, `$actions->jmeterJtlViewer` in `lib/functions/common.php` |
| Storage | lazy `tc_jmeter_runs` table (auto-created on the first write) |
| i18n | `jjv.*` (60 keys) + `footers.jmeterJtlViewer` in **all 10** client bundles |

## BFF contract

| Method / route | Purpose | Notes |
|---|---|---|
| `GET ?action=init[&tproject_id=N]` | context + selectors + rights | returns accessible projects, `context{id,name}`, `options{plans,builds}`, `grants{write}`, `limits` |
| `GET ?action=runs[&tproject_id=N][&tplan_id=N][&build_id=N]` | saved-run list | newest first, capped at 200 |
| `GET ?action=detail&id=N[&tproject_id=N]` | one run | returns `run`, full `summary`, `raw_preview` (6 KB) |
| `POST ?action=upload` multipart `jtlFile` | parse + persist | `tproject_id`, optional `title`/`environment`/`tplan_id`/`build_id`/`tcase_id` |
| `POST ?action=delete` JSON `{id,tproject_id}` | delete a saved run | requires write rights |

Error contract: `400 invalid_request` / `invalid_action` / `invalid_plan` /
`invalid_build` / `invalid_tcase` / `missing_file`, `401 not_authenticated`,
`403 no_right`, `404 project_not_found` / `run_not_found`,
`405 method_not_allowed`, `413 file_too_large`, `422 invalid_jtl`.

Limits: 2 MB upload, 10 000 samples; XML parsed with `LIBXML_NONET` (no network /
external entities); JTL content is only ever returned as escaped text.

## Security

- Session auth + inactivity timeout (`bffEnforceSession`) and `bffSameOriginGuard`
  on the write verbs.
- The addressed project is checked for rights **before** it is resolved: reads
  need `testplan_metrics` or `mgt_view_tc`, writes need `mgt_modify_tc`, so a
  no-right user gets the same `403 no_right` for a real and a bogus project id.
- Optional `tplan_id`/`build_id`/`tcase_id` links are proved to belong to the
  addressed project before they are stored; an unknown run id resolves only
  inside the addressed project (`404 run_not_found`).

## Screen features

- Teal Dashio header with the `TLi18n` locale switcher; dark toolbar with the
  project selector, current plan/build context, Refresh and Close.
- Upload card: JTL file (XML/CSV), run title, environment, optional test plan and
  build; the Analyse button is disabled for read-only users.
- KPI strip: samples, average, p90, p95, p99, error rate, requests/second, bytes.
- "Latest run" panel: 12-bucket samples-over-run-time bars and the top-label
  distribution; now rendered on load from the newest saved run (defect #2146).
- Saved-runs table (title, file, samples, errors, error %, average, created) with
  per-row View and rights-gated Delete; empty-state card.
- Run detail modal: full percentiles, error breakdown by response code and a raw
  JTL preview; Bootstrap modal, Esc/Close.
- State cards for 400/401/403/404/405/413/422 and network errors, all localized.

## Verification

Browser-verified as `admin` against a fresh-DB fixture (`tmp/fixtures_2145.php`:
project `JJV2145`, plan `JJV Plan`, build `JJV Build 1`):

- XML upload: 6 samples / 1 error / 16.67% / avg 273.33 / p90 610 / p95 745 /
  p99 853 / 1.2 req/s; top labels Login, Search, Checkout, Logout.
- CSV upload: 4 samples / 1 error / 25% / avg 225; two saved runs listed.
- Detail modal, Delete + confirm, Refresh, project switch, invalid file (422),
  Română switch, anonymous 401 and `norights` 403 state card.
- API contract matrix (400/401/403/404/405), `ai/verify_i18n_coverage.sh` 9/9 PASS,
  Event Viewer holds only AUDIT rows (0 Error/Warning).

A defect found while testing — the latest saved run's KPIs/charts were not shown
on page load — is filed as **#2146** and fixed in `c45ed419e`.

Test suite: `tmp/TLU_Test_Cases.md`, suite `Issue #2145` (13 cases, PASS).

## Defect #2148 — plan/build deep-link filtering (fixed)

Opening the viewer with `?tproject_id=…&tplan_id=…&build_id=…` showed the
addressed plan/build in the toolbar, but the **Saved runs** table and the
**Latest run** KPIs were computed project-wide: the deep link was used only for
the cosmetic labels and never appended to the data requests.

Root cause: `loadRuns()` called `apiUrl('runs')` with only `tproject_id`, and
`loadLatestSummary()` then opened `STATE.runs[0].id` — the newest run of the
whole project (`ORDER BY id DESC`). The BFF already supported the filter
(`api/jmeterjtl/index.php:392-393`), so no backend change was needed.

Fix (`gui/templates/results/jmeterJtlViewer.html`): the page stores
`planFilter`/`buildFilter` once (ignoring ids that do not belong to the resolved
project or are not in the project's options), appends them to `action=runs`
through `filterExtra()`, preselects and preserves the upload plan/build, adopts
the upload context after a successful upload, keeps the filter on Refresh and
Delete, and clears it when the project selector changes.

Regression matrix (live, `admin`): both filters / plan-only / build-only / none
/ stale ids / negative ids / other project / Refresh / Delete / upload with the
preselected context / upload with a changed plan / project switch — all PASS;
the browser console is empty and the Event Viewer has no new Error/Warning rows.
Test suite: `tmp/TLU_Test_Cases.md`, suite `Regression — Issue #2148` (15 cases).
Fix commit `85e42a24d` on `fix/issue-2148-jmeter-deep-link`.

## Defect #2147 — stale async responses after a project switch (fixed)

Switching the **Test project** selector (or double-clicking **Refresh**) while a
request was still in flight could leave the Saved runs table, the KPI strip and
the "Latest run" panel showing the **previous** project. A late `init`
response even reset the global `tproject_id`, reverting the selector after the
user had already chosen another project.

Root cause (`gui/templates/results/jmeterJtlViewer.html`): `loadInit()`,
`loadRuns()` and `loadLatestSummary()` issued their `init`/`runs`/`detail`
fetch with no request identity, and every callback applied its result
unconditionally (`STATE.context = j.context; tproject_id = j.context.id`,
`STATE.runs = j.runs`, `renderSummary(...)`). With latency, an older project's
response could land after a newer one and overwrite the UI. The BFF was not at
fault — every query is already scoped by `testproject_id`
(`api/jmeterjtl/index.php:390,402`).

Fix: a monotonic `loadSeq` generation is captured at the start of `loadInit()`;
each async callback returns early when its generation is no longer current
(`seq !== loadSeq`) *before* touching state or the global project id.
`loadRuns()`/`loadLatestSummary()` inherit the generation, while standalone
reloads (Delete/Upload) reuse the current generation. The `detail` callbacks additionally
drop a response whose `run.testproject_id` differs from the current
`tproject_id`. The existing `STATE.runs`/`STATE.summary` reset in `loadInit()`
is kept.

Verification: a deterministic latency harness (Alpha `init|runs|detail` delayed
800 ms, Beta 100 ms, switch Alpha→Beta after 150 ms) reproduced the failure
before the fix (selector/context/runs all reverted to Alpha) and is clean after
it (all remain Beta). Normal switching, double Refresh, Delete/Upload reloads
and the run-detail modal still work; no new Event Viewer Error/Warning rows.
Test suite: `tmp/TLU_Test_Cases.md`, suite `Regression — Issue #2147`.
Fix commit `ad6295ab7` on `fix/issue-2147`.

Code-review follow-up: `loadRuns()` no longer starts a new generation on its
own, so a late Delete/Upload reload cannot cancel an in-flight Refresh (which
previously could leave the loading spinner stuck); standalone reloads now reuse
the current `loadSeq`. `upload()` and `deleteRun()` capture the project id and
drop only cross-project responses (same-project late responses still repaint
with fresh data), and `openDetail()` also carries a generation guard. Covered by
suite cases 2147.9–2147.10.
