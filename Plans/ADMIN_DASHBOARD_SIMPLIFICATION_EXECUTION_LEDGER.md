# Platform admin dashboard simplification - execution ledger

Status: implemented in the dev working tree; partial verification, not release closure.
Date: 2026-12-07

## Implemented
- Permission-aware platform operations home with restaurant, supermarket, cleaning and delivery entry points, full attention counts, three-record previews, open alerts and urgent support counts.
- Shared canonical attention queries and links to matching filtered operational lists; routine ready pickups excluded from the home attention queue.
- Compact cleaning overview with authorized booking summaries, links to canonical alert handling, and removal of the obsolete direct-resolution template. Cleaning sidebar overview is hidden from alert-only users.
- Eight navigation groups; home stays open, operational and administrative groups initially collapsed. Existing permissions and resource routes retained.
- Financial workspace: payments/refunds, merchant finances and delivery accounts use separate focused views. Only selected domain data is loaded; old delivery-filter links remain compatible. Merchant aggregates consolidated while preserving financial values and snapshots.
- Reduced default table density; optional fields remain accessible. Delivery operational tabs intersect with explicit filters; attention reason remains visible.
- Supermarket attention queue matches the order list, and catalog-only users receive a useful authorized catalog shortcut.
- Catalog metadata detail keeps its linked-products count/drill-down instead of embedding an expanded table. Regression verifies that only linked products appear at destination.

## Verification
- Final focused run: 23 passed, 567 assertions (platform operations, platform finance, navigation localization, supermarket workflows).
- Additional suite: 49 passed, one catalog detail assertion failed because it expected the previous expanded layout. Updated the assertion to verify the replacement drill-down; catalog/alert suite then passed both tests, 34 assertions.
- Cleaning worker finance and booking financial exposure: 5 passed, 5 failed during fixture creation with PAYMENT_REQUIRED. Existing payment admission guard is preserved; these historical fixtures require separate reconciliation with mandatory prepaid workflows.
- Earlier separate hub checks exposed three neighborhood tests expecting create/edit behavior on the existing disabled resource. Not changed.
- PHP syntax and targeted diff checks passed. Authenticated browser / responsive / RTL visual validation and live cross-app acceptance are outstanding.

## Scope and decisions
- No new payment, dispatch, support, settlement or permission workflows. No new services or packages.
- Changes are applied alongside pre-existing local modifications, not committed or pushed.
- Do not treat the test fixture issues as evidence of successful financial acceptance. No production configuration or database reset was performed.
- Further simplification should be driven by authenticated visual review, not removing operational controls without evidence.

## Acceptance continuation — 2026-12-08

Closure status: PARTIALLY DELIVERED; final browser and full-seed smoke gates remain open.

### Verified implementation and test repairs
- Historical cleaning UI fixtures use Tests\Support\HistoricalCleaningBookingFixture, which reuses the guarded non-production demo-seed scope and never supplies a fabricated payment checkout. Ordinary customer booking admission still requires Sham Cash. New booking admission, retired cash collection visibility and the demo-scope restriction are covered by regression tests.
- Neighborhood index/create/edit remain forbidden, and tests verify that historical geography data is unchanged.
- Role labels use the adopted navigation groups, and permission-isolation tests verify the additional order attention count. Supermarket order detail tests verify the authorized drill-down to the canonical delivery detail rather than duplicated tracking coordinates.
- Home attention-first layout, compact mobile metric cards and initial collapsed sidebar preferences were implemented in the preceding acceptance phase; actual authenticated desktop/mobile screenshots were inspected before that change and the frontend build succeeded. The revised layout has not completed authenticated browser acceptance.
- Added missing Arabic pagination translations. Seeded smoke tests isolate external restaurant meal indexing only in their test configuration, without changing production integration behavior.

### Final regression evidence
- Complete tests/Feature/Filament suite, final combined run on SQLite in memory: 288 passed, 2,401 assertions, 93.11 seconds (2 parallel processes). All 56 failures observed across initial batches were resolved and the final combined run was green.
- Additional dashboard/navigation and payment/configuration tests: 69 passed out of 72 on the initial expanded run. Translation failure was repaired; independent Arabic/English translation test: 1 passed, 2,671 assertions, 4.47 seconds. The other two tests (FilamentDashboardSmokeTest and FilamentRegisteredPagesSmokeTest) originally failed due to an external meal-index request; the follow-up seeded run timed out with no final result. They remain unresolved, not counted as passing.
- Previously verified consolidated focused regression: 50 passed, 750 assertions, 30.46 seconds. Counts overlap with the combined suite and must not be added as unique tests.
- Evidence directory: storage/app/qa/admin-dashboard-acceptance. Final suite log: regression-admin-final.log; JUnit: regression-admin-final.xml. Initial and targeted rerun logs are retained for traceability.

### MySQL benchmark
Existing dedicated local test database dllni_admin_delivery_qa_v3_20261205; 10,000 linked delivery orders and 5,000 financial transactions, transaction rollback, no external provider calls. AdminDeliveryPerformanceTest: 1 passed, 10 assertions, 11.49 seconds.

| Benchmark | Elapsed ms | SQL queries | SQL ms |
|---|---:|---:|---:|
| Reconciliation | 2609.5 | 329 | 1515.2 |
| Operations hub | 305.3 | 30 | 260.1 |
| Attention page | 37.4 | 2 | 32.6 |
| Period report | 131.8 | 18 | 125.2 |
| Financial statement | 50.1 | 19 | 39.3 |

Existing reconciliation query budget (<350) was met; reconciliation remains the most expensive measured operation. These measurements are not production performance claims.

### Outstanding acceptance and scope
- The final authenticated Playwright desktop/tablet/mobile sweep is not verified. The original server was unresponsive on port 8000, and authenticated launch was blocked by the execution environment. The existing tests/browser/admin-dashboard-acceptance.cjs is syntax-checked, but its full execution has not passed. Earlier inspection found that the current local database lacks supermarket orders, cleaning bookings and support cases, so those detail pages also need representative data for browser acceptance.
- Two full-seed smoke tests need a successful completion rather than a terminal timeout. No valid tests were skipped or counted as green to hide these gaps.
- No production payment checks, authorization policy, database schema, external search configuration, or live data were changed for this verification. Existing working-tree changes are preserved. No commit, push or deployment performed.

## Remove read-only worker compliance settings (2026-12-08)

User decision: infrastructure-level monitoring settings are backend-only; do not display or edit them in Filament. Removed the WorkerComplianceSettings page and Blade view, and retired their unused Arabic/English labels. No monitoring configuration, rollout flags, privacy gates, retention, review, or enrollment behavior changed. The individual pilot permission is retained for its existing enrollment/revocation consumers, not for global configuration. The old URL returns 404, including for admin and an authorized pilot-enrollment actor; the page is absent from panel registration and navigation. The six matching tests now use the existing testing-only historical-booking fixture for persisted prepayment-era records; all original matching assertions and mandatory customer-payment admission remain intact. Focused compliance, Arabic/English localization, and payment/seed-scope regression: 40 passed (3140 assertions), 16.30s. No commit, deployment, or authenticated browser claim in this change.

## Worker compliance flag consolidation (2026-12-08)

Removed the independent matching/notification flags and rendered the case overview statistics eagerly. Preserved the global collection safety interlock, existing legal/rollout gate, individual consent, privacy notice, platform/build, revocation, evidence review and permissions. No real worker enrollment or production rollout performed. Local configuration reports collection enabled but no valid HTTPS notice, 0 enrolled workers, 0 active leases, 0 cases. Schedule registration verified; live scheduler execution and actual browser/device telemetry not verified. Tests: 41 passed, 3148 assertions (20.22s). Full unconditional monitoring/flag removal is not delivered.

## Worker compliance correctness hardening (2026-12-08)

The worker app is intended for direct distribution; store publication requirements are outside this work. Existing worker consent, OS permissions, secure privacy notice, deployment safety interlock and access restrictions remain unchanged. No real worker was enrolled or monitored.

- Shared collection policy now applies the same secure configuration, supported platform/build and permission requirements to ingestion and delayed matching. Samples reported with unavailable location permission/services are rejected; health-only status updates remain possible. A replacement epoch clears previous fix/permission status. Delayed matching also refuses expired samples, withdrawn notice, unavailable permission and inactive/suspended workers.
- Mobile reporter avoids storing or sending location when permission/services are unavailable, clears pending retry storage in that case, and acknowledges rejected permission-unavailable samples. Tests use mock storage, synthetic data and no real token.
- Dashboard health statistics exclude expired, revoked, unsupported-build/platform, outdated-notice and suspended sessions from healthy contact. Counts use grouped health metadata rather than raw locations. Missing contact or permission is not evidence of misconduct.
- Backend focused regression: 43 passed (3182 assertions), 33.94s. Final targeted widget regression after version/platform aggregation change: 7 passed (39 assertions), 15.81s; overlapping tests are not additive. Flutter location reporter analysis: no issues. Existing queue and booking-location tests: 7 passed. New permission-withdrawal tests: 2 passed.
- Flutter package resolution was restored using cached dependencies; pubspec.lock differs from HEAD and requires dependency review before release. No deliberate dependency upgrade is part of this change.
- Remaining: real-device lifecycle and authenticated visual acceptance, production-like concurrent revocation checks, and verification of actual scheduler execution. The existing local privacy-notice and rollout prerequisites are not overridden. No production activation, deployment, commit or push. The requested unconditional monitoring of all workers has not been implemented.
