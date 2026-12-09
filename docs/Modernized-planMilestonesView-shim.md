# Plan Milestones View (planMilestonesView) — modernized (Refs #1970)

## What changed
- Legacy `lib/plan/planMilestonesView.php` is a session-guarded, non-mutating GET/HEAD 302 shim.
- Authenticated requests redirect to `gui/templates/plans/planMilestones.html` preserving `tplan_id` and `tproject_id`.
- Anonymous requests redirect to login with destination; non-GET/XHR requests return JSON 405.
- The modern screen is backed by `api/milestones/index.php` (session auth + same-origin guard).

## Verification (2026-12-09)
- Shim: GET as admin returned `302 Location: /gui/templates/plans/planMilestones.html?tplan_id=2&tproject_id=1`.
- Modern screen loaded for DemoPlan and listed existing milestone.
- BFF: list OK (200), unauthenticated list 401, POST without Origin/Referer 403, create with Origin+Referer 200.
- Event Viewer: only AUDIT login/milestone rows; no new Error/Warning.
- i18n keys present in all locale bundles; ASIDE/actions point to modern HTML.

## Evidence
- Screenshot: `docs/screenshots/issue-1970-planmilestones.png`
- Test suite: `tmp/TLU_Test_Cases.md` — `## Issue #1970`.
