# Restaurant admin dashboard — execution ledger

Date: 2026-12-07. Scope: simplify the existing platform restaurant administration UI; preserve merchant and customer workflows, current payment decisions, permission boundaries and unrelated delivery work.

## Delivered

- Six primary navigation destinations: overview, restaurants, orders, disputes, food catalog and reports. Owners and global food categories are contextual entry points; inventory, offers and coupons are read-only contextual inspection. Commission settings stay in financial administration.
- Shared attention criteria for overview and order table, status tabs, verified deep links, and permission checks before querying overview data. Removed optional promotions and stock maintenance from readiness criteria.
- Grouped restaurant profile relations, simplified record pages, stable category identifiers, authorized whole-list category reordering, and paginated promotion usage and dispute messages.
- Reports support restaurant/day/month grouping, server pagination and whole-period totals. Completed order value is not represented as platform revenue. Arabic and English report labels match the new grouping.
- Replaced the generic dispute edit route/form with authorized, audited review, note and no-adjustment closure actions. Row locking and state checks reject duplicate or unauthorized transitions. Existing recorded financial decisions remain visible and cannot be bypassed by the no-adjustment action. No refund, deduction or transfer is created.

## Verification evidence

- Expanded regression: 61 passed, 628 assertions, covering restaurant admin, permissions, readiness, catalog, linked delivery tracking, merchant governance and existing commerce payment integration. Subsequent focused run after URL and report-label corrections: 11 passed, 104 assertions (overlapping tests, not additive).
- Authenticated local Playwright smoke: 28 distinct route checks returned HTTP 200, RTL, no horizontal viewport overflow and no recorded page/server errors. Dispute detail skipped in browser because no existing record link was available; covered using an isolated feature-test fixture. Five repeated catalog/inventory checks also passed. Reports were saved despite terminal connector timeout. Screenshots are collected, not a substitute for manual visual acceptance.
- Browser evidence: storage/app/qa/restaurant-dashboard/report-overview.json and report-resources.json; supplementary report-food-categories,inventory.json. Script: tests/browser/restaurant-dashboard-smoke.cjs. Credentials are supplied through the local environment.
- Git diff --check passed (existing line-ending warnings only).

## Deliberately excluded / release gates

1. Financial dispute execution: the approved Sham Cash decision register and WP07 reconciliation scope do not authorize arbitrary dispute refunds, merchant deductions, payout authority or new funding rules. Existing cancellation and reduction flows are unchanged. The existing dispute hold field is recorded metadata, not a verified settlement ledger. Define authorized financial decisions and their ledger/settlement consequences before introducing money-moving actions.
2. Legacy restaurant dispute and document API authorization: authenticated generic CRUD routes and permissive dispute policy require a separate ownership/participant and lifecycle security review. No mobile API contract or API authorization scope was silently changed. Treat this as a release gate before depending on the admin workflow as the only allowed transition path.
3. Document viewing: raw file references are no longer shown as actionable paths. No trusted storage ownership/path contract was established; do not expose arbitrary stored paths. Existing permitted document review remains available.
4. Final manual visual review and any needed real-data seed cleanup remain outside the completed automated checks. Local browser session used the existing seed administrator; no reseed was performed and no live payment provider or financial transaction was invoked.

Changes remain in the working tree. No commit, push, deployment, or unrelated delivery changes were performed as part of this continuation.
