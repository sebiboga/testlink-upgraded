# Issue #2220 — Login destination rejects report shim return URLs

## Symptom
After session expiry, legacy report shim redirects (`lib/results/neverRunByPP.php`, `lib/results/testCasesWithoutTester.php`) sent anonymous users to `login.php?note=expired&destination=<urlencoded absolute modern screen URL>`. After successful login the destination was rejected: legacy `login.php` returned `Security Check Failure` (it only accepted `<baseFolder>linkto.php...`), and the modern BFF login used by `gui/templates/auth/login.html` silently dropped the destination and fell back to `/index.php?caller=login&viewer=web`.

## Root cause
- The two report shims (modernized in #2219/#2218) built `$dest` as an absolute URL (`TL_BASE_HREF . 'gui/templates/results/...html?...'`) and passed it as `destination`.
- `api/auth/index.php::safeDestination()` rejects any non-root-relative value and any value containing `:` (anti-open-redirect contract), so the absolute URL was discarded -> fallback to index.
- `login.php::authorizePostProcessing()` allowed only destinations starting with `$baseFolder . 'linkto.php'`; anything else produced `Security Check Failure`.

## Fix (minimal, preserves open-redirect protection)
1. `lib/results/neverRunByPP.php`, `lib/results/testCasesWithoutTester.php`: emit a root-relative destination built from `parse_url(TL_BASE_HREF, PHP_URL_PATH)` plus the report HTML path and query. Root-relative satisfies both login gates.
2. `login.php::authorizePostProcessing()`: also accept same-app root-relative destinations under `$baseFolder` that do not start with `//` and contain no `:` / control chars / `\` / `@` (same contract as `safeDestination()`). The existing `linkto.php` path keeps its `cleanInput()` query-string handling. Absolute URLs, protocol-relative URLs, and host-injection characters remain rejected.

## Alternatives rejected
- Allow absolute same-origin URLs by host comparison: more parsing surface, easier to mis-handle ports/userinfo; root-relative is simpler and matches the existing BFF contract.
- Store destination in session / route through linkto.php: larger change; linkto.php resolves item types, not arbitrary report screens.

## Files changed
- `lib/results/neverRunByPP.php`
- `lib/results/testCasesWithoutTester.php`
- `login.php`

## Verification
- Unauthenticated shim -> login redirect carries root-relative destination.
- BFF `/api/auth/login` returns the root-relative report destination on success.
- Legacy `login.php` POST redirects to the report destination (no Security Check Failure).
- Open-redirect probes (`//evil.com`, `https://evil.com`, `/foo@evil.com`, `/\evil.com`) rejected.
- Existing `linkto.php` destination still accepted.
- Regression suite: `tmp/TLU_Test_Cases.md` — "Regression — Issue #2220".
