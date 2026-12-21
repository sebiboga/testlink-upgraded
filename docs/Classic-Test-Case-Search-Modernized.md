# Classic Test Case Search Form — Modernized Screen

Refs: #2189

## Summary

**Path:** ASIDE menu > Test Case Management > *Search* / *Classic search form*
**URL:** `gui/templates/testcases/tcSearchForm.html?tproject_id=<id>`
**BFF API:** `api/tcsearchform/index.php` (`action=init`; session auth, JSON I/O)
**Replaces:** `lib/testcases/tcSearchForm.php` and `lib/search/searchForm.php` (both now guarded 302 shims to the modern screen).

The standalone Dashio page reimplements the 1.9.20 classic test case search
criteria form. Submitting forwards all criteria to the already-modernized
`gui/templates/search/searchView.html?action=search` results screen. No Smarty
is used by the modernized screen.

## Access and data flow

- Session-authenticated; `bffSameOriginGuard()` + `bffEnforceSession()`.
- `mgt_view_tc` (or the legacy test-case creation right) is checked **on the
  addressed project**, before project metadata or helper values are returned.
- Deep links prefill every criterion from the query string: test case ID,
  version, title, created-by, edited-by, summary, preconditions, steps,
  expected results, four date bounds, importance, status, keyword, custom
  field + value and requirement document ID.
- `action=init` returns the project context (name, prefix, user id and the
  availability of keywords/custom fields/requirements/priority), the status
  and importance domains, project keywords, test-case custom fields,
  requirement specifications, the configured default importance and an echo
  of all accepted deep-link criteria.
- The screen applies the configured default importance on first load and on
  Reset, preserving an explicitly supplied importance of `0`.
- The form's native GET submission sends all criteria to `searchView.html`;
  the results screen re-applies deep-link values into its own filter form and
  exposes a localized `Classic search form` toolbar button for the return
  path.

## Criteria parity

| Criterion | Behavior |
|-----------|----------|
| Test Case ID / Version | Prefixed `PREFIX-<id>` and exact version number. |
| Title / Created by / Edited by / Summary / Preconditions / Steps / Expected results | Escaped text criteria passed to the modern search results screen. |
| Created / Modified from-to | `YYYY-MM-DD` bounds forwarded intact; the results screen prefills all four fields. |
| Importance / Status | Domain selects from the BFF; an empty selection means Any. |
| Keyword / Custom field + value / Requirement Doc ID | Groups appear only when the addressed project enables the corresponding feature. |

- Unknown or non-scalar parameters produce opaque 400 state cards; anonymous
  requests produce 401, missing rights 403, missing project 404 and non-GET
  requests 405.
- State cards are keyed by machine code, so the explanation is localized by the
  client even when the BFF message is English.
- The legacy shims preserve a valid requested `tproject_id` instead of
  overwriting it from the session project.

## i18n

Every label, title, placeholder, notice, button, state and toolbar uses
`TLi18n` with `tcsf.*` keys plus `search.classicForm`, present in all 10 client
bundles. The key-set gate (`bash ai/verify_i18n_coverage.sh`) passes 9/9 with
16688 keys.

## Verification

- PHP lint clean for the BFF and both legacy shims; all bundles parse with
  `python3 -m json.tool`.
- Browser suite `Issue #2189` in `tmp/TLU_Test_Cases.md`: 17/17 PASS, including
  form load, deep-link prefill and forwarding, Reset, return navigation,
  EN/RO switching, 400/401/403/404/405 contracts, role-3 denial, shim
  redirects, console and Event Viewer review.
- Two defects found during testing were fixed before completion: deep-link
  criteria were not forwarded to the BFF, and the 403 explanation stayed in
  English under the Romanian UI.
- Screenshots were captured in `docs/screenshots/issue-2189-tcsearchform-*.png`
  for the clean EN and RO forms, the 404 state and the no-right card.
