# Delivery company dashboard execution ledger

Updated: 2026-12-05. Branch: dev. Baseline backend HEAD: fe88e2e89020867890c89561c37034a681217abd.

## Execution boundary

Continue the approved dashboard implementation plan. User requested implementation first and testing after implementation. Source changes in this ledger are not acceptance evidence. No commit, push, deployment, schema migration, role-grant change or destructive database operation was performed. Preserve the pre-existing unrelated untracked file.

## Work-package state

| Package | Status | Implemented source slices | Outstanding |
| --- | --- | --- | --- |
| WP-00 | Partial | Prior local PHP backend on port 8010; company login route reachable | Authenticated synthetic tenant/browser baseline and MySQL/queue readiness |
| WP-01A | Partial | DriverOrderAccess, actor-aware resources, scoped current offers/history, locked driver actions, customer historical GPS redaction, scoped company actions, financial/export permission, Flutter privacy handling | Full serializer and direct-action audit, related selectors, staff account-link creation and revocation tests, independent security review |
| WP-01B | Blocked by D07 | Existing financial suspension preserved; new acceptance checks reject restricted companies/drivers | Separate financial restriction from active-job custody, independent restriction provenance, reconnect/access policy and real concurrency evidence |
| WP-01C | Partial | Order-first offer mutation, fresh locked driver row on acceptance, locking active assignment lookup, current offer checks, conditional availability release, after-commit dispatch, guarded driver availability and suspend/deactivate | Shared lock-order proof across account/company paths; deadlock/rollback and MySQL concurrency evidence; stale heartbeat/job policy verification |
| WP-02 | Partial | Scoped attention diagnostics, retry source/payment/company guards, existing retry audit, idempotent merchant acceptance | Approved recovery and reoffer policy, complete platform-action convergence and escalation, queue recovery evidence |
| WP-03 | Partial | OperationalCustomerPayment projection in order detail, separated fee/payment visibility, scoped account/export, safe CSV, duplicate order-fee/dispute posting check inside account lock | Read-only reconciliation, accounting owner confirmation, refund/settlement exception handling and exact financial chain verification |
| WP-04 | Partial | Shared operational order buckets, actionable KPI links, attention widget, order filters, localized detail/attempt/payment/tracking sections | Browser visual review, all filter/action paths and manual order disposition |
| WP-05 | Partial | Driver profile fields edited under existing update permission, current tenant and permission rechecked for driver actions, availability filter, immutable staff edit identity, driver account eligibility recheck, future suspension expiry validation | Audit actor for profile edits, active-order list projection, staff creation link security, role/session verification, company settings and scheduler policy |
| WP-06 | Partial | Scoped notification pagination/count/read, explicit companyId, permission filtering, scoped links, report period/zero-day/dispute corrections and finance visibility | Complete operational alert projection, duration and outcome metrics, legacy payload coverage, alert resolution and queue evidence |
| WP-07 | Partial | Driver/customer nullable privacy handling, request generation, backend readiness/ETA/actor changes | Full driver state refresh, restaurant/supermarket client contracts, platform integration, four-app lifecycle compatibility |
| WP-08 | Deferred | Prior baseline focused tests only | E01-E44, MySQL concurrency, queue/scheduler, Playwright authenticated UI, mobile analyzers/builds and real journeys, provider/refund simulation, independent review |

## Source changes

Backend: Modules/Delivery controllers DriverAvailabilityController and DriverUiController; DeliveryDriverResource, DeliveryOrderResource, DriverUiOrderResource; DeliveryOrder model; DeliveryNotificationService, DeliveryOrderService, DeliveryReportService, DeliverySourceOrderSyncService, DriverDispatchService, DriverManagementService, FinancialLedgerService, MerchantDeliveryLifecycleService; DeliveryPresentation and DriverOrderAccess. Company panel: dashboard, attention widget, KPI widget, OperationalOrders, financial/report/notification pages, order resource/list/view/table/infolist, driver resource/create/view/table/infolist, staff edit page, Arabic/English translations and Blade templates. Earlier focused tests were added/updated in PhaseSixWorkflowTest and UserDeliveryApiTest.

Driver app: delivery_order_model.dart and delivery_order_details_page.dart. Customer app: delivery_tracking_cubit.dart. Restaurant/supermarket application source has not been modified in this execution; source-side merchant lifecycle changes are backend only.

## Decisions and release blockers

D01: manual creation retained; no retirement until confirmed.
D02: no new manual unassignment, reassignment or custody handover.
D03: existing delivery fee/settlement economics preserved; no ledger repair or customer collection.
D04: existing role grants retained; no permission migration or broader role assignment.
D05: current automatic exclusion of rejected/timed-out attempts preserved; contradictory test expectation unresolved, do not weaken tests.
D06: no cross-company transfer.
D07: safety-critical financial suspension and active custody policy still requires approval. Do not ship a partial middleware exemption or override independent holds.

Order/offer/driver lock order has been improved, but driver-first availability and release/terminal/account restriction paths may still encounter lock inversion; actual MySQL isolation and bounded retries must be verified. No claim of race safety until that evidence exists. Livewire, policy, serializer and mobile compatibility remain unverified. Foundry rendering capability unavailable; no authenticated dashboard visual acceptance captured. Use existing Filament components; do not claim a Foundry visual result.

## Evidence

Prior run: PHP 8.4.28, local backend 127.0.0.1:8010, HTTP 302 company redirect and 200 login, browser login page observed. Isolated SQLite focused baseline after the earlier reporting fix: 13 tests, 82 assertions passed. This predates the current larger implementation and does not verify it. Current execution: git diff whitespace check only; no Pest, Flutter, emulator, authenticated Playwright, real MySQL concurrency, provider or scheduler tests executed, in accordance with user's requested sequencing. No test or release acceptance marked passed for current changes.

## Next implementation and QA

Close independent outstanding slices above; resolve policy decisions explicitly; add regressions without changing intended expectations. Then run the plan's acceptance matrix E01-E44 using isolated data, actual MySQL competing processes, queue worker/scheduler, authenticated company/platform browser sessions, all affected Flutter builds/analyzers and relevant real-device flows. Preserve unrelated source changes and financial safeguards. Record actual commands, fixture IDs (non-sensitive), outcomes and evidence in this ledger. Release readiness requires verified D07 custody safety and all critical privacy/assignment invariants, not source completion alone.

## Continuation — 2026-12-05

This section supersedes the earlier source-work status, not the release-acceptance gates. The user requested implementation of WP-01B, WP-02, WP-03, WP-05, WP-06 and WP-07, then continued the work.

| Package | Current evidence-backed disposition |
| --- | --- |
| WP-01B | Implemented completion-only authorization, financial restriction and independent hold separation, offer invalidation, active custody continuation, re-login projection and token revocation after custody ends. Focused SQLite regressions passed. MySQL concurrency and physical-device acceptance outstanding. |
| WP-02 | Implemented authorized pre-custody recovery, retained audit and offer history, former-driver exclusion, stale-assignment checks, same-company redispatch, and custody escalation. Supermarket-confirmed physical handover blocks cancellation/recovery. No cross-company or post-custody reassignment. |
| WP-03 | Implemented scoped read-only fee, quote, balance-chain and refund review reconciliation. Existing posting economics and refund authorization unchanged. Provider evidence and production-volume acceptance outstanding. |
| WP-05 | Implemented atomic new driver/staff accounts, email-required staff login, driver login-length validation, account-link protection, audit model mapping, staff role/token revocation and settings whitelist. Synthetic Livewire staff creation/duplicate/revocation and tenant tests passed. |
| WP-06 | Implemented additional derived alerts, resolution/deduplication, stale-driver job scheduling, period metrics and event-based driver summary dates. Alert deduplication/resolution regression passed. Actual scheduler/worker and performance acceptance outstanding. |
| WP-07 | Implemented canonical merchant delivery summary, supermarket handover eligibility and separate in-store pickup, driver active-state polling/foreground refresh, stale-response invalidation and privacy clearing, customer tracking redaction. Changed Dart files analyzed; app builds and live journeys outstanding. |

### Decisions and exclusions

The requested financial-custody and pre-pickup recovery implementation is scoped to existing authorized owners/platform roles; no permission grants or financial posting changes. Preserve existing exclusion of previously rejected/timed-out drivers and the existing supermarket final-order cancellation policy. No cross-company transfers or invented custody handover. Existing merchant handover remains a separate confirmation command and is not a new driver-arrival requirement. The server projects command eligibility; in-store pickup does not use the courier handover command. Legacy driver financial holds require authorized review rather than blind removal. Existing ledger economics and refund evidence controls preserved. No production migration, commit, push or deployment in these continuation runs.

### Verification evidence

All PHP regression runs below used APP_ENV=testing, DB_CONNECTION=sqlite, DB_DATABASE=:memory:, CACHE_STORE=array and QUEUE_CONNECTION=sync. Counts describe separate runs and overlap; they are not additive coverage.

- Previous continuation: FinancialLedgerTest, RecoveryReconciliationTest, EarlyMerchantDispatchTest, SupermarketDeliverySummaryRegressionTest and PhaseSixWorkflowTest: 27 passed / 138 assertions.
- Reconnected run: DispatchFlowTest, DriverUiApiTest, UserDeliveryApiTest and UserLinkedDeliveryOrderReadApiTest: 28 passed / 226 assertions; verifies the CarbonInterface timestamp correction.
- Updated custody/merchant run: FinancialLedgerTest, RecoveryReconciliationTest, SmOrderStatusTest and SupermarketDeliverySummaryRegressionTest: 27 passed / 148 assertions.
- CompanyPanelAccessTest initially exposed a notifications Blade parsing failure. Replaced ambiguous inline PHP directive with a block; rerun: 13 passed / 49 assertions.
- Added actual restricted-driver re-login, logout-after-custody, alert resolution and staff creation/duplicate-account/revocation/audit regressions. Fixed verified-self login serialization and registered staff morph alias. Final RecoveryReconciliationTest + CompanyPanelAccessTest: 19 passed / 94 assertions.
- Restored all four Flutter package configurations using the local package cache; no dependency lockfile changes observed. Changed Dart file analysis returned no errors in the restaurant, supermarket, driver or customer apps. Customer file reported no issues; other apps have lint/deprecation findings, including unnecessary non-null assertions in the supermarket app bar. No Flutter build or emulator acceptance claimed.
- git diff --check reported no whitespace errors across the five repositories (Windows LF/CRLF notices only). Preserve the unrelated pre-existing untracked environment file and other dirty changes.

### Remaining release gates

Verify the final source set with the complete planned E01-E44 matrix, actual MySQL concurrency and rollback/deadlock cases, worker/scheduler, authenticated Playwright/real dashboard views, four Flutter builds and device journeys, provider/refund evidence and independent authorization review. No release-readiness claim based solely on the SQLite and static-analysis results. Keep production unchanged.

## Focused company dashboard consolidation — 2026-12-05

Scope: UI-01 through UI-05 only. Existing Filament components, company-scoped delivery services, permission grants, dispatch/custody policies, financial posting rules and database schema are retained. No mobile application changes, new dependency, new business workflow or production deployment.

| Package | Disposition |
| --- | --- |
| UI-01 | Company banner, four KPI cards, priority attention queue and ordered navigation groups implemented. Dashboard and attention links verified against actual browser rows. |
| UI-02 | Four primary order tabs, legacy deep links, shared list/detail actions, operational details and secondary diagnostics implemented. Manual-source label and missing-location map affordance fixed. Picked-up order action menu verified to omit cancel/recovery. |
| UI-03 | Effective driver status and filtered availability, active-order navigation, shared administrative actions and report counts implemented. Available-driver KPI and active-order navigation verified in the browser. |
| UI-04 | Balance/limit/capacity before transactions; reconciliation collapsed; primary report metrics and secondary statistics; direct authorized company settings. Report period change and reconciliation section expansion verified. Browser completion of the reconciliation scan remains unverified. |
| UI-05 | Scoped attention projection eliminates additional reason queries per displayed order. Combined regression suite passed; authenticated Arabic RTL desktop and narrow-width checks performed. Foundry runtime unavailable; existing Alnadha Filament theme reused. |

### Reconnected verification and repairs

- Local backend: 127.0.0.1:8012; isolated synthetic SQLite fixture at storage/framework/testing/company-dashboard-ui-20261205.sqlite. No production database or real account used.
- Initial browser inspection identified ignored KPI query-string parameters. Installed Filament ListRecords uses URL aliases tab and filters, not activeTab and tableFilters. Updated all company KPI/attention URLs; validated legacy bookmark compatibility without overriding canonical query parameters. Added real HTTP regression coverage, including foreign-tenant exclusion.
- Browser KPI row counts: active 3 (UI-DEMO-002/003/004), attention 3 (UI-DEMO-001/002/003), available 1 (Available Courier), completed today 2 (UI-DEMO-005/007). Legacy attention and driver links returned the same expected rows.
- Explicit navigation group ordering verified: Dashboard, Operations, Financial, Support, Company management.
- Authenticated desktop 1440px overview and detail screenshots inspected; Arabic RTL confirmed. At 390px, overview, orders, order detail, drivers, driver detail, finance, reports, settings and notifications returned HTTP 200, with document scroll width not exceeding viewport width. Table content can scroll inside its container. Browser screenshots include company-overview-rtl-desktop-final.png and company-order-detail-rtl-narrow.png.
- Driver list active-order link opened the matching order detail. Picked-up order menu exposed dispute action only. Report period changed from 2026-11-06–2026-12-05 to 2026-11-29–2026-12-05. Finance reconciliation section expanded; scan-result interaction could not be confirmed (browser response timeout; further diagnostic attempt blocked by tool safety checks). Existing read-only reconciliation service regression remains green; do not claim full browser scan acceptance.
- Final isolated combined Pest run: CompanyDashboardWorkspaceTest, CompanyPanelAccessTest, PhaseSixWorkflowTest and RecoveryReconciliationTest: 32 passed / 220 assertions. Environment APP_ENV=testing, DB_CONNECTION=sqlite, DB_DATABASE=:memory:, CACHE_STORE=array, QUEUE_CONNECTION=sync.
- Preserve the unrelated untracked backend file. No Git commit, push, production schema migration or deployment authorized/performed for this focused phase.

Closure: focused source implementation and principal browser journeys verified; reconciliation scan browser confirmation and previously outstanding broader delivery release gates remain open. No new business decisions or permission changes.

### Financial reconciliation recheck — 2026-12-05

- Authenticated company financial page on the isolated port 8012 fixture: expanded the reconciliation section and clicked its existing scan button. The completed browser result showed two missing completed-order fee postings (synthetic order IDs 5 and 7), as expected from the fixture; account balance remained 0.00 SYP. The earlier browser scan timeout is no longer an outstanding UI acceptance blocker.
- Added a dedicated Livewire regression to CompanyDashboardWorkspaceTest covering the initial null result, zero findings, a scoped missing-fee finding, exclusion of a foreign company's finding, rendered result label, and unchanged account attributes, transaction count and order statuses.
- CompanyDashboardWorkspaceTest plus RecoveryReconciliationTest: 10 passed / 131 assertions on isolated in-memory SQLite (APP_ENV=testing, CACHE_STORE=array, QUEUE_CONNECTION=sync).
- No production financial data, application behavior, ledger entries, permissions, refund policies or database schema changed during this recheck. The wider production-volume, MySQL concurrency, provider evidence and release acceptance gates remain open.
