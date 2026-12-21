# reqLinkFreshness build/platform filter 500 (Issue #2190)

## Symptom
`GET /api/reqlinkfreshness/index.php?action=report&tproject_id=...&tplan_id=...&build_id=<id>`
returned HTTP 500 (empty body) when a concrete Build (or Platform) filter was applied.
Without the filter the report returned 200.

## Root cause
`api/reqlinkfreshness/index.php` built the filter fragments with the OUTER query alias `E`:

- `$buildWhereSql = ' AND E.build_id = ' . intval($build_id);`
- `$platformWhereSql = ' AND E.platform_id = ' . intval($platform_id);`

but injected them into the derived-table subquery that reads from `executions` with **no alias**:

```sql
SELECT tcversion_id, platform_id, MAX(id) AS mid
FROM executions
WHERE testplan_id = <tplan> AND E.build_id = <build>   -- E is undefined here
GROUP BY tcversion_id, platform_id
```

MariaDB rejected this with `ERROR 1054 (42S22): Unknown column 'E.build_id' in 'WHERE'`
(same for `E.platform_id`). The DB layer threw, the BFF surfaced HTTP 500.

The outer query correctly aliases executions as `E` and is unaffected.

## Fix (minimal)
Drop the `E.` qualifier inside the subquery filter (single-table subquery, no alias):

```php
$buildWhereSql = $build_id > 0 ? ' AND build_id = ' . intval($build_id) : '';
$platformWhereSql = $platform_id > 0 ? ' AND platform_id = ' . intval($platform_id) : '';
```

Values remain `intval()`-cast. The outer query keeps its `E.` alias. Alternatives
considered: aliasing the subquery table as `E` (correct but a larger, unnecessary diff).

## Files
- `api/reqlinkfreshness/index.php` (lines 267-268)

## Verification
- Pre-fix: report+build_id=2 -> HTTP 500 / MariaDB 1054 (reproduced).
- Post-fix: report+build_id=2 -> HTTP 200 `status=ok rows=1`; no-filter 200; invalid build 400
  (guard unchanged); init 200; csv+build_id 200 (BOM+row); report+platform_id>0 200; detail bogus 404.
- Event Viewer: only the reproduction 1054 rows (pre-fix) plus routine AUDIT logins; no new
  errors after the fix.
- Regression suite: `tmp/TLU_Test_Cases.md` — "Regression — Issue #2190" (PASS).
