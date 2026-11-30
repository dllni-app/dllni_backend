# Sham Cash WP-00 — Repository baseline and dependency audit

**Date:** 2026-11-29
**Scope:** approved SHAM_CASH_FINAL_IMPLEMENTATION_PLAN.md sections 10 (WP-00), 11, 12, 16 and 17.
**Status:** LOCAL BASELINE, ROUTE/DEPENDENCY AUDIT, HISTORICAL INVENTORY AND BASELINE REGRESSION VERIFIED. External release gates remain open. Not a production authorization.

## 1. Repository evidence

| Repository | Branch | HEAD | Start state |
|---|---|---|---|
| Dllni_backend | dev | 3799d392 | WP-01 adapter/tests/config and ledger already uncommitted; unrelated untracked environment('local') |
| dllni-user-app | dev | 40d17cf3 | clean |
| dllni_cleaning_owner_app | dev | 99aa88f | clean |
| dllni_supervisor_app | dev | 24d3478 | clean |
| dllni_resturant_owner_app | dev | d9ee7fe | clean |
| dllni_supermarket_owner_app | dev | adc875c | clean |
| delievery_app_new | dev | 0d3e34b | clean |

alnadha-ai-main is outside this feature scope, clean main. No pull, branch switch, commit or push. Existing source edits preserved. PHP 8.4.27, Laravel 12.58+, Filament 5.10+, database-backed local queue configuration, existing central schedule. PHPUnit uses SQLite :memory: by default; isolated tests explicitly set testing and memory DB, no production migration/reset.

## 2. Provider and decision evidence

Public provider PDF https://shamcash.sy/sc-epay-doc.pdf fetched directly from development machine (HTTP 200). pypdf extraction verified version 1.0.0 dated 2026-06-01, 28 physical pages, SHA256 8763addf8ae99b34c3c16656888630e9677fc092a6f377e4919a79fb5d64a9b9. HTTP Last-Modified 2026-09-09. Web retrieval was unavailable; extraction is text verification, not rendered review. No private or live provider endpoint invoked.

| Source | Evidence and engineering constraint |
|---|---|
| PDF pp 5-6, 25-26 | Bill created just before checkout. Callback is primary. Resolve ambiguous create with original bill identity; 1704 indicates previously used number. No continuous getBillInfo polling. |
| PDF pp 9-10; RFC 7516/7518 | Narrow direct A256GCM JWE profile, authenticated header and claims. Maintain WP-01 tests; independent security review pending. |
| PDF pp 11-14 | createBill/getBillInfo share bill structure; new bill pending status 1, null transaction ID, paymentUrl. Bind amount, currency, owner and bill identity, not HTTP status. |
| PDF pp 15-16 | refundBill returns distinct refund transaction ID; success-only idempotency; full/partly refunded statuses 2/5. |
| PDF pp 17-19, 27 | getTransactions list, cursor afterTranId, lastReturnedTranId, hasMore; limit 10-2500; separate payment/refund entries. |
| PDF pp 20-24 | result 2500; callback paid 4 / expired 3, billNo/tranId/iat/exp; callback lacks amount and currency. Persist verified immutable create mapping before admitting orders. |

No change to approved decisions: D-00 sole collection, D-01 one bill recurring cleaning with daily allocation, D-02 organizer pays, D-03 exact deltas/reductions/no-charge and no merchant increase, D-04 separate administration settlement, D-05 archive history, D-06 written commercial approval. No new product workshop. Terms/contract evidence from prior approved plan not independently reacquired; commercial permission, SYP denomination, fee and actual treasury/payout authority still unverified. The provider document does not substitute for these facts.

## 3. Runtime route and order-writer inventory

Generated WP00_ROUTE_EVIDENCE.json from Laravel router: **118 matched relevant routes** with methods, action names and actual middleware. This is a broad mutation/checkout/cash route inventory, not 118 creation paths. All writer paths must be checked again as code changes. Route filters supplement source search; generic admin/Livewire model writes and scheduled/background commands are mapped separately.

| Writer / entry | Current evidence | Disposition / owner |
|---|---|---|
| POST api/v1/user/restaurants/carts/{cartId}/orders | UserRestaurantOrderStoreController -> UserRestaurantCheckoutPipelineService::place (optional quote and idempotency); RestaurantCheckoutService::create / Order::create at 103 | REFACTOR WP-03, mandatory server verified grant at writer boundary; preserve receipt, promo, delivery and price authority |
| POST api/v1/user/supermarket/carts/{cartId}/orders | UserSupermarketOrderStoreController -> UserSupermarketCheckoutPipelineService::place at 81, SmOrder::query()->create at 180 | REFACTOR WP-03, reserve/consume inventory only once |
| RestaurantCheckoutController and UserRestaurantCheckoutController | Source references existing RestaurantCheckoutService/pipeline; confirm actual registration on each release, do not assume every controller is exposed | REFACTOR or REMOVE only if unused, WP-03 |
| RestaurantGroupOrderService | attemptPlacement at 607, direct Order::query()->create at 670; group submit/place routes, finalizeIfExpired at 349, processExpiredActiveOrders at 378, scheduled ProcessExpiredRestaurantGroupOrdersJob (routes/console.php:197) | REFACTOR WP-03: freeze selections, organizer reviewed payment only; remove automatic unpaid creation |
| UserOrderHubService::reorder / schedule | Existing reorder/cancel/schedule methods and routes; inspect concrete cart vs order and amount change contracts before implementing | KEEP cart-only reuse, REFACTOR any new order or financial mutation WP-03 |
| OrderService::store (Order::create) | Generic restaurant API OrderController::store source path, plus merchant/admin consumers; active exposure must be checked with full route/role audit | REFACTOR/KEEP legitimate noncustomer origin, protect customer-originated writer WP-03 |
| SmOrderService::store (SmOrder::create) | Generic SmOrderController::store and store-owner service callers; do not remove shared status service | REFACTOR/KEEP noncustomer origin and status WP-03 |
| SmRecurringOrderService::store | Writes recurring template, not by itself an operational SmOrder. DispatchDueSmartListSchedulesJob dispatches ProcessSmartListScheduleJob, source scan did not prove automatic paid order creation | KEEP scheduling/list semantics, verify downstream job and forbid customer auto-placement WP-03 |
| POST api/v1/user/cleaning/orders | UserCleaningOrderStoreController:56 V2 CleaningTimePeriodBookingService::create; UserCleaningOrderService::create (CleaningBooking::create at 133) legacy branch | REMOVE unpaid admission/redirect to V3 paid writer, retain valid policy and historical read, WP-04 |
| POST api/v1/cleaning/v3/bookings | CleaningV3CreateBookingController creates daily booking at 250; quote signed cash-specific, confirmation recovery | REFACTOR WP-04, trusted finalization and atomic daily allocation |
| POST api/v1/cleaning-bookings | CleaningBookingController@store -> CleaningBookingService::store (CleaningBooking::create at 80); route auth:sanctum; authorization inside controller/policy must also be traced | REFACTOR WP-04: verify customer-origin and reject unpaid creation; preserve legitimate internal operation only |
| Filament CleaningBookings/Pages/CreateCleaningBooking.php | Extends CreateRecord; default model writer candidate, not proof a Create UI route is exposed | REFACTOR/REMOVE creation path depending on actual authorization and origin; WP-04 |
| Cleaning booking/order seeders | Explicit demo/test fixtures create models, including CleaningBookingSeeder, CleaningWorkerArabicDataSeeder, CleaningWorkerExtensionScenarioSeeder, CleaningWorkerRealDataSeeder, GeographicCoverageTestSeeder, RestaurantSeeder, SmOrderSeeder | REFACTOR WP-04/08 to explicit simulated/no-charge records only; never fake live evidence |
| DeliveryOrderService::create and MerchantOrderDeliveryService / DeliveryOrderCreationService | Linked delivery order downstream of merchant order; DeliveryOrder::query()->create at 72 | KEEP delivery execution, REFACTOR verified upstream admission and cash receipt assumptions WP-03/06 |

Observer fan-out: restaurant OrderObserver, supermarket SmOrderObserver; CleaningBookingObserver, WorkerComplianceBookingObserver, CleaningCustomerPricingObserver, CleaningAgentBOperationalObserver, CleaningBookingPreferredWorkerEligibilityObserver and CleaningBookingCancellationAuditObserver, plus assignment observers. KEEP legitimate operational/financial behavior, ensure publication/notifications only after finalization commit. Do not rely on auth middleware alone: the customer routes have Sanctum + EnsureCustomerAccount; V3/general cleaning are Sanctum routes, supervisor routes have EnsureSupervisor. Controller/policy-specific authorization and direct-domain negative tests remain required. Generic order-controller source is a candidate even if currently unreachable; do not claim every candidate is an exposed bypass.

## 4. Backend dependency disposition register

KEEP = preserve semantics; REFACTOR = retain legitimate function, replace collection/payment assumptions; REMOVE = retire active behavior after replacement, not immediately; ARCHIVE = keep original historical evidence read-only after disposal. Files below are relative to Dllni_backend.

| Area / concrete paths | Disposition and downstream phase |
|---|---|
| Modules/User/app/Services/CommerceCheckoutQuoteService.php, CommerceCheckoutReceiptService.php; database/migrations/2026_11_05_080000_create_commerce_checkout_receipts.php, 080200_create_commerce_checkout_quotes.php | KEEP existing idempotency, REFACTOR frozen quote/hold and receipt identity; current quote TTL and float comparison reviewed, exact boundary in WP-02/03 |
| UserRestaurantCheckoutPipelineService, UserSupermarketCheckoutPipelineService, UserCommerceCheckoutQuoteStoreController, UserRestaurantOrderStoreRequest, UserSupermarketOrderStoreRequest | REFACTOR quote, placement, source actor and receipt; WP-03 |
| Modules/Supermarket/app/Services/SmInventoryService.php; restaurant order inventory consumption migration | KEEP single reservation/consume authority; extend hold only if needed WP-03 |
| App/Services/MerchantOrderFinancialSnapshotService, SmCommissionCalculator, RestaurantOwnerOrderItemService, supermarket owner status/rejection/substitution writers; UserOrderHubService and UserOrderCancelController | REFACTOR price immutability and refunds; preserve existing merchant/discount/stock/rejection policies WP-03/07 |
| CleaningV3CashQuoteController, CleaningV3CatalogController, CleaningV3CatalogPublicSerializer, CleaningV3CreateBookingController, CleaningV3QuoteBookingAdmissionService, CleaningV3SignedQuoteEnvelope, CleaningV3AcceptedQuoteResolver, CleaningV3QuoteArchiveService, CleaningV3CommercialQuoteSnapshot, CleaningV3DailyQuoteScope | REFACTOR signed quote contract and booking writer, ARCHIVE historical signatures WP-04 |
| CleaningV3OperationalAdmissionReview, CleaningV3OperationalAdmissionService, CleaningV3OperationalApprovalService, CleaningV3OperationalFundingService, CleaningBookingSessionAcceptanceService, CleaningV3SupervisorAttendanceProofService | REFACTOR: remove cashPricePayable and supervisor_manual bypass; genuine safety/funding controls stay WP-04 |
| CleaningV3TreasuryAllocationVerifier, CleaningV3VerifiedTreasuryReservationService, CleaningSessionFundingConservationService; cleaning_platform_funding_sources, cleaning_visit_funding_reservations | KEEP proof verification and conservation; REFACTOR evidence-backed source only; no fabricated cleared funds WP-04/07 |
| CleaningV3CashSettlementBasis, CleaningV3CashSettlementCalculator, CleaningV3CashSettlementService | REFACTOR neutral calculation/legitimate settlement and authorization; REMOVE active physical collection/mark-paid; historical evidence ARCHIVE WP-04/07 |
| DepositService::recordSessionAdminFeeDebit, CleaningWorkerSolvency/WorkerOrderSolvencyService, independent deposits/debts and financial penalties | KEEP actual obligations, REFACTOR only duplicate commission debit when platform retains customer payment WP-04/07 |
| CleaningV3SupervisorCashPolicy, CleaningV3SupervisorCashAccountingService, SupervisorCashAccountingController | REMOVE live customer cash roles and report; preserve appropriate historical earnings/evidence projections WP-04/06 |
| GET api/v1/supervisor/cash-accounting; GET/POST api/v1/supervisor/bookings/{booking}/visits/{visit}/cash-accounting | REMOVE live endpoints; POST report currently validates collectedAmountSyp, reference/evidence and cashReceivedAndPayablesPaid; retire only after replacement and historical disposition WP-06 |
| CleaningV3LiveExtensionService, CleaningV3PendingRevisionService, CleaningV3WorkClockCommandService, UserCleaningOrderCancelController | REFACTOR exact paid delta/refund before mutations, preserve time, approved revision, attendance and existing cancellation policy WP-04/07 |
| CleaningV3DailyBookingProjection, CleaningOperationsReportingService, CleaningV3ReleaseReadinessAuditService, CleaningBookingSessionLifecycleService, config/cleaning_v3_catalog.php, routes/console.php | REFACTOR active cash flags, reports and readiness; neutral collection, funding, payout projections; retain genuine financial gates WP-04/06 |
| Modules/Cleaning/database/migrations/2026_11_25_100000_create_cleaning_v3_cash_movements.php and 2026_11_25_100600_create_v3_supervisor_cash_accounts.php | ARCHIVE cash movements, accounts and supervisor cash earnings; migrations explicitly refuse deleting history when records exist. Do not edit applied migrations or drop tables. |
| app/Filament/Pages/CleaningFinancialReport.php, CleaningSupervisorCashReport.php, Resources/CleaningBookings/Pages/ViewCleaningBooking.php, Schemas/CleaningBookingInfolist.php, Resources/CleaningHomeTypes/RelationManagers/CatalogPricingEditor.php; cleaning-admin financial-report/supervisor-cash-report/partials/supervisor-cash/special-operations-report Blade files | REMOVE active collection controls and obsolete copy, REFACTOR neutral reports; preserve historical read where needed WP-06 |
| app/Filament/Pages/PlatformFinancialOperations.php and platform-financial-operations.blade.php | KEEP existing finance owner surface (permission platform_finance.view), add minimal verified payment/refund/reconciliation projection; view permission must not authorize refund mutation WP-06/07 |
| Delivery FinancialLedgerService, delivery_financial_accounts/transactions, lang/ar/delivery_admin.php, delivery_company.php, delivery financial views | KEEP genuine independent accounts; inspect source of each cash receipt before removing or relabeling; ARCHIVE history; no duplicate debit WP-06/07 |
| config/notification_types.php, lang/ar/cleaning_admin.php, lang/en/cleaning_admin.php, resources/views/merchant-app.blade.php and user-app-terms.blade.php | REFACTOR only superseded active payment labels/notifications/terms; commercial/legal text requires approved wording WP-06/08 |
| Existing cash and funding tests | KEEP assertions of authorization/conservation/history; replace old active cash behavior expectations only as superseded by D-00; no suppressed test coverage WP-04/06/08 |

Source scan is based on current tracked tree, route inventory, and selected source reads. Backend WP-01 untracked files were reviewed as existing changes; mobile repos had no untracked files. Remaining candidate semantics, generated client contracts, full authorization, actual SQL data and runtime paths must be checked at relevant WPs; do not infer absence of a dependency from a keyword scan.

## 5. Mobile dependency register

| Repository / file | Evidence / disposition |
|---|---|
| dllni-user-app: lib/features/restaurant_v2/presentation/screens/restaurant_v2_checkout.dart, state/restaurant_v2_commerce_controller.dart; supermarket_v2 checkout/submission cubits | REFACTOR direct submit into shared payment status, no cash choice WP-05 |
| user app: cl_main/data/models/cleaning_v3_cash_quote.dart, cleaning_v3_catalog_model.dart, cl_main_remote_data_source.dart; cleaning_v3_catalog_preview_screen.dart, cl_hourly_worker_screen.dart, cl_main_service_schedule_screen.dart, cl_booking_confirmation_sheet.dart | REFACTOR active cash DTO restrictions and explicit cash-at-completion copy; archive old read compatibility only |
| user app: orders/data/models/cleaning_booking_schedule_model.dart, screens/cleaning_v3_pending_revision_screen.dart, multi_day_cleaning_order_details_content.dart, widgets/v3_live_extension_dialog.dart | REFACTOR revision/extension and customer status, remove misleading awaiting_collection/settlement labels for electronic collection |
| user app: group_order_followup_screen.dart / group_order_footer_bar.dart and profile data/state; deep_link_service.dart / pubspec.yaml / confirmation journal | REFACTOR organizer-only checkout and recovery; preserve existing routing and session recovery |
| dllni_cleaning_owner_app: lib/core/realtime/cleaning_worker_global_prompt_coordinator.dart:866; lib/features/orders/view/widgets/extension_request_action_sheet.dart:67-68, order_details/mission/mission_payment_summary_card.dart:71, order_details/v3_live_extension_dialog.dart:215; lib/core/widgets/order_card.dart | REFACTOR default cash method, cash-at-receipt and extension text; keep earnings, operational feasibility and clock |
| dllni_supervisor_app: lib/src/screens_cash_accounting.dart, api.dart:222-238, screens.dart:25, screens_profile.dart:120, v3_execution_card.dart:199, v3_live_extension_dialog.dart:215; test/supervisor_cash_accounting_test.dart | REMOVE active collection screen, navigation/report/API and obsolete tests; REFACTOR extension/execution/earnings; actual report says customer money collected and workers/supervisor paid |
| dllni_resturant_owner_app: lib/core/order_card.dart:102, lib/features/orders/view/widgets/order_details_summary_card.dart:83 | **New confirmed** hard-coded Arabic cash indicators; REMOVE/replace truthful read-only payment projection, preserve operation |
| dllni_supermarket_owner_app: lib/features/home/view/widgets/new_orders_section.dart:183,353; lib/features/orders/view/screens/order_details_screen.dart:663; lib/features/orders/view/widgets/order_card.dart:221 | **New confirmed** hard-coded Arabic cash indicators; REMOVE/replace truthful read-only projection |
| delievery_app_new: assets/translations/ar.json:197,363, en.json:364, lib/common/helper/src/locale_keys.dart:475, lib/features/financial/data/models/financial_transaction_model.dart:42-43 | **New confirmed** cash on delivery and cash collection labels. Trace usages and backend transaction kinds; REMOVE stale customer collection label/actions; KEEP historical ledger descriptions and legitimate independent financial operations. |

Foundry not exposed by connector; no UI design/mutation in WP-00. Actual emulator/build and role-negative tests deferred to app work packages.

## 6. Database and configuration preflight

Verified .env metadata only (no secret values): local, mysql, loopback, database alnadha_worker_test, database queue, no DB_URL and no populated Sham Cash sandbox/live agent or encryption keys. Initial script refused unknown schema (expected dllni); verified configured local test schema before narrowing guard to exact alnadha_worker_test. DB connection attempt SELECT DATABASE() on 127.0.0.1:3306 returned SQLSTATE HY000 2002 connection refused. No MySQL/MariaDB process/service matched local query. No service started and no data modified.

**Historical inventory, migration row counts, live queue/failed jobs, unsettled balances and cash receipt status remain NOT MEASURED; never interpret unavailable evidence as zero.** The CLI-only wp00_readonly_audit.php limits database queries to local MySQL and exact test schema, with aggregate reads only, no identifiers, secrets or provider calls. --routes-only writes the separate route evidence even when DB offline. When local MySQL restored, run from backend: php Plans/ShamCash/wp00_readonly_audit.php --write-evidence. It must never be used for production inventory without separately approved safe procedure. Production G-04 needs actual real-data disposition and restore evidence.

## 7. Baseline verification

| Check | Actual outcome |
|---|---|
| Rider git status / rev-parse | PASS (seven affected repos, clean mobile, existing backend changes preserved) |
| Laravel route:list --path=api/v1/user --method=POST --except-vendor | PASS, 69 routes |
| Laravel route:list --path=cleaning --method=POST --except-vendor | PASS, 95 routes |
| php Plans/ShamCash/wp00_readonly_audit.php --routes-only --write-evidence | PASS, 118 matched routes; JSON persisted |
| php -l wp00_readonly_audit.php before route-only addition | PASS; route-only invocation then succeeded |
| CommerceCheckoutQuoteTest.php (isolated SQLite) | PASS: 6 tests / 37 assertions, 19.36s |
| UserRestaurantCheckoutTest.php (isolated SQLite) | FAIL: 2 tests / 0 assertions; StrayRequestException for local meal indexing /meals/upsert without matching HTTP fake; not a Sham Cash failure; 17.17s. Fix fixture or correct test isolation in WP-03; do not disable stray-request guard. |
| Combined commerce quote/idempotency, restaurant, supermarket, cleaning publication test command | TIMEOUT, observed partial progress and failures; no aggregate PASS claimed. Individual unreported suites require rerun. |
| WP-01 prior tests | 24 passed / 50 assertions as prior ledger evidence, not rerun by WP-00. |
| Local MySQL inventory | BLOCKED: 2002 connection refused. |
| E01-E36 end-to-end | NOT RUN; source audit and baseline tests are not acceptance evidence. |

## 8. Gate and risk status

| Gate | Current evidence / status |
|---|---|
| G-01 commercial marketplace collection, fee and currency | BLOCKED: no written approval/contract verification |
| G-02 sandbox/live configuration and protocol | BLOCKED: PDF verified; no populated credentials or actual sandbox transaction/callback evidence |
| G-03 independent funding and payout authority | BLOCKED: source proof registry exists, actual cleared funds/disbursement authority not evidenced |
| G-04 historical cash inventory and disposition | BLOCKED: local MySQL down; production archive/restore not authorized or verified |
| G-05 security and financial review + critical tests | BLOCKED: independent review, MySQL races and sandbox tests absent; baseline restaurant test fixture fails |
| G-06 queue/scheduler, callbacks, compatible clients, support/rollback | BLOCKED: queue config known, live runtime and release evidence not established |

New confirmed risks: previously missed Arabic owner/courier cash copy; default generic writer candidates; meal indexing fake missing in baseline; local MySQL unavailable. Decisions taken without new product approval: route evidence filter broadened to include generic order routes; audit scope explicitly limited to configured local test DB; no automatic service start; no mutation to product behavior. No new feature or approval gate imposed. No production release, provider charge, destructive migration, or Git operation writing remote history.

## 9. Closure / safe next action

WP-00 source/route classification, decision ledger refresh, provider technical source verification and partial automated baseline delivered. WP-00 not fully closed until actual local DB/migration/history counts and outstanding focused baseline are captured. External release gates intentionally remain blocked rather than blocking safe mock-driven WP-02. Reuse existing quote/receipt, queue, scheduler, funding proof and inventory; define verified finalizer before modifying domain admission. Verify all candidate paths, permissions, jobs and generated contracts at their owning work package. Do not deploy, enable provider collection or remove historical cash until verified cutover.

## 10. Local baseline completion — 2026-11-29

This section supersedes the earlier unavailable-database and baseline-test dispositions. Rider reconnected; the backend remains on dev, with staged/unstaged/untracked work preserved, no conflicts. All six affected mobile repositories remain clean on dev; the unrelated AI repository remains clean on main.

The existing Laragon datadir C:/laragon/data/mysql-8.4 contains the configured alnadha_worker_test schema. Starting the local server with the installed 8.4.7 binary during the preceding continuation caused MySQL's automatic server upgrade from 8.4.3 to 8.4.7; server logs report upgrade completed and ready on loopback port 3306. Logs also report missing unrelated telescope tablespaces and a missing old binlog file. No repair, forced recovery, data reset, seed, historical-row update, application migration or queue processing was performed against this schema. These startup findings must not be interpreted as full database-health or backup/restore certification.

The guarded CLI wp00_readonly_audit.php --write-evidence exited 0. It validates the configured local connection and actual schema/port, runs aggregate reads in a database read-only transaction, and persists WP00_READONLY_EVIDENCE.json. The refreshed route-only inventory contains 120 matched routes. Migration inventory: 376 applied of 382 source migrations, six pending Sham Cash migrations, zero applied migrations missing from source.

Measured local test data: 45 restaurant orders, 46 supermarket orders, 93 cleaning bookings, 47 cleaning sessions (42 pending payment, five settled), nine delivery orders, ten delivery financial accounts, five delivery financial transactions and seven cleaning deposit transactions. There are zero current V3 cash movement/account/earning rows, zero funding source/reservation rows, zero commerce receipts/quotes and zero platform coupon redemptions. Sham Cash payment tables are not yet installed in the original local schema; absence is recorded as absent, not a zero-row live payment history.

Existing delivery balances grouped by owner type and recorded currency: company SYP 227000.00, driver SYP 197500.00. Recorded collection credits total SYP 20500.00; order-fee and manual-adjustment debits total SYP 25000.00 and 8000.00 respectively. Cleaning deposit ledger records deposits 1800000.00, refunds 500000.00 and debt 100000.00 in stored units. No conversion, classification as collected customer funds, or financial disposition inferred. Supervisor company receipt pending count and amount are both zero in this local database. Historical financial amounts/statuses and independent deposits remain preserved. Queue inventory: 1162 available/unreserved jobs (691 default, 471 restaurant-meal-index), zero failed jobs. No queue drain, retry, deletion or worker start.

Expanded isolated SQLite regression exited 0: 153 passed / 1793 assertions. Includes payment unit/feature, commerce quote/idempotency, restaurant and group checkout, supermarket hardening, both promotion lifecycles, coupon funding settlement, linked delivery and CleaningV3AdminCashPublicationTest. Previously failing meal-index fixture was corrected in earlier WP-03 work; the affected tests now pass. No external provider request; HTTP fakes remain enforced. Fresh source tests include scheduling/substitution, raw resource protection, coupon/markdown reductions and zero-charge reductions.

WP-00 local deliverables are complete against the retained audit and decision register. The original final plan Markdown could not be recovered from the workspace or project/library search, so exact original-document completeness cannot be independently certified. Commercial approval, real sandbox credentials/transactions, treasury authority, production historical disposition/restore evidence, independent security/finance review, queue operations and compatible app acceptance remain separate G-01..06 release blockers. Do not enable collection or reset any existing database.
