# Classic Requirement Search — Modernized Screen

Refs: #2185

## Summary

**Path:** ASIDE menu > Requirements > *Search* / *Classic requirement search*
**URL:** `gui/templates/requirements/reqClassicSearch.html?tproject_id=<id>`
**BFF API:** `api/reqclassicsearch/index.php` (`action=init`, `action=search`; session auth, JSON I/O)
**Replaces:** `lib/requirements/reqSearchForm.php` (criteria form), `lib/requirements/reqSearch.php` (results), `gui/templates/dashio/requirements/reqSearchForm.tpl`, `gui/templates/dashio/requirements/reqSearchResults.tpl`.

The standalone Dashio page reimplements the 1.9.20 classic requirement search
with the same AND-combined criteria and the same UNION over requirement versions
and revisions. No Smarty is used.

## Access and data flow

- Session-authenticated; `bffSameOriginGuard()` + `bffEnforceSession()`.
- `mgt_view_req` or `mgt_modify_req` is checked **on the addressed project before
  it is resolved**, so an unauthorized caller cannot use the endpoint as an
  existence oracle.
- The addressed project is resolved before query building; every SQL branch is
  scoped through `req_specs.testproject_id`.
- Deep links prefill criteria from the query string: `requirement_document_id`,
  `version`, `name`, `scope`, `reqStatus`, `reqType`, `relation_type`, `coverage`,
  `custom_field_id`, `custom_field_value`, `tcid`, the four date bounds and
  `log_message`.
- `action=init` returns context (project name, test-case prefix, user, can-edit)
  plus localized status/type/relation domains, custom fields, maxRows and
  relation/coverage feature flags.
- `action=search` returns rows with requirement id, doc id, name, specification
  path and all matching `vN` / `vNrM` links to `reqView.html`.

## Criteria parity

| Criterion | Behavior |
|-----------|----------|
| Requirement Doc ID / Title / Scope / Log message | Escaped `LIKE` on version and revision branches. |
| Version | Exact match on `req_versions.version` (legacy never applied it to revisions). |
| Status / Type | Domain codes from `req_cfg` labels; empty selection means Any. |
| Expected coverage | Numeric equality on `req_versions.expected_coverage`. |
| Has relation type | Matches either side of the equal/non-equal relation pair, so one-sided relations are found from both requirements. |
| Created / Modified from-to | `YYYY-MM-DD` bounds on version/revision timestamps; the `to` bound includes the end of the day. |
| Linked test case ID | `PREFIX-<id>` against `req_coverage` / `tcversions`, only when a project prefix exists. |
| Custom field + value | Only design-time requirement custom fields of the addressed project are offered; values are matched with an escaped `LIKE` against `cfield_design_values`. |

- All criteria are AND-combined. Invalid or non-scalar values return 400, missing
  session 401, missing right 403, missing project 404 and non-GET 405.
- Results are capped by the project's `maxReqSearch` limit; truncation is
  reported in a localized toast.
- The DataTables table provides sorting, paging, text search and localized
  empty/error states. Version/revision links open `reqView.html` in a new tab.
- Toolbar: Find, Refresh, Reset, Close. Reset clears every criterion and the
  result panel; Close returns to `/index.php` when the page was not opened as a
  popup.

## i18n

Every label, title, placeholder, state, toast and footer uses `TLi18n` with 54
`rcs.*` keys plus `footers.reqClassicSearch`, present in all 10 bundles. The
key-set gate (`bash ai/verify_i18n_coverage.sh`) passes 9/9.

## Verification

- PHP lint clean for the BFF and the action-link change.
- All bundles parse with `python3 -m json.tool`.
- Browser suite `Issue #2185` in `tmp/TLU_Test_Cases.md`: 15/15 PASS, including
  form load, deep links, revision-only match, every criterion via the API,
  reset/empty states, DataTables interactions, locale switching, 400/401/403/404/405
  contracts, role-3 denial and Event Viewer review.
- Post-review regression checks: a no-match search no longer leaves the empty
  banner visible after a later successful search or Reset, and the custom-field
  filter works after restoring the `$objAlias` SQL alias.
- Screenshots: normal form, results, custom-field filtered results and
  access-denied states were captured in `docs/screenshots/issue-2185-rcs-*.png`.
