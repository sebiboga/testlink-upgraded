# Test Case Keyword Tagging Drift (tcKeywordDrift)

**Issue:** #2202  
**Screen:** `gui/templates/testcases/tcKeywordDrift.html`  
**BFF:** `api/tckeyworddrift/index.php`  
**Wiring:** `api/aside/index.php` (Test Design), `lib/functions/common.php` (`$actions->tcKeywordDrift`)

## Purpose
Read-only project report that compares keyword tags on the latest design version of each test case against the union of tags present on all older design versions. It surfaces tag loss/growth after redesign.

## Bands
- `lost_all` — latest version has no tags but older versions did.
- `lost_some` — some older tags are missing on latest.
- `added` — latest has tags not present on older versions (only for cases with >=2 versions).
- `stable` — no lost/added differences.
- `single` — only one design version exists (no drift history).
- `untagged` — no tags on any version.

## Verdict
Project verdict: `lost` (any lost_all/lost_some), else `drift` (added), else `clean` (stable/single only), else `no_data`.

## BFF contract
`GET|HEAD` only. Session + same-origin guard + `bffEnforceSession()`. Right `mgt_view_tc` checked on the addressed `tproject_id` before project resolution (no-oracle), denials AUDIT.

- `?action=init&tproject_id=P` — context + filter options (suites, bands, keywords).
- `?action=report&tproject_id=P[&suite_id=S][&band=B][&keyword_id=K][&q=TEXT]` — summary + rows.
- `?action=detail&tproject_id=P&tcase_id=C[&suite_id=S]` — per-version keyword history for one case.
- `?action=csv&tproject_id=P[...]` — UTF-8 BOM CSV (`;` separated, formula-guarded).

Errors: 400 invalid_request, 401 not_authenticated, 403 forbidden, 404 tproject_not_found/not_found, 405 method_not_allowed.

## UI
Dashio teal header, suite/band/keyword/search filters, KPI cards, verdict banner, DataTable rows (external id, name, suite, latest version, versions, latest/lost/added tags, band, history action), per-case detail modal showing each version's tag set, CSV export. State cards for loading/empty/error.

## i18n
`tkd.*` and `footers.tcKeywordDrift` keys in all 10 locale bundles; `$TLS_href_tc_keyword_drift` in 19 server locale strings. Validated with `bash ai/verify_i18n_coverage.sh`.

## Test evidence
Suite `Issue #2202` in `tmp/TLU_Test_Cases.md` (API contract, band logic, filters, auth/validation, i18n/wiring checks). Screenshots: `docs/screenshots/issue-2202-tckeyworddrift-normal.png`, `docs/screenshots/issue-2202-tckeyworddrift-detail.png`.
