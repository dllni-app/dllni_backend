# WP-06 Operational applications and cash retirement

Date: 2026-11-30. Status: main source integration implemented; final operational acceptance and cutover remain open.

## Scope and decisions

- Preserve D-00 (sole customer collection), D-04 (separate administrator settlement), D-05 (historical archive), D-06 (commercial approval) and D-07..11. No new settlement authority, payout policy, provider transaction, destructive migration or deployment.
- Reuse the existing backend cleaning-required cutover setting for legacy cleaning cash-write retirement. When disabled, existing historical workflows remain compatible. Retain authorized read-only historical accounting endpoints and UI; never delete cash movements, balances or worker/supervisor earnings. Resolve outstanding historical liabilities before activation.
- Customer collection is not worker/supervisor earnings, merchant payout, or an independent delivery-company financial transaction.

## Implemented

- Shared OperationalCustomerPayment projection exposes only method, status, requiresCustomerCollection and labelAr. Restaurant and supermarket projections require the completed receipt, matching owner/section/order allocation and amount/currency, and mapped paid provider attempt. Authorized zero-charge completion is not a paid provider transaction. Pending refund reservations and confirmed refunds remain distinct. Missing/inconsistent evidence is review-required; legacy orders do not acquire a fabricated paid status.
- Cleaning projection reuses CleaningCustomerPayment summary under the booking lock, rather than using visit settlement as customer collection. Cancelled bookings retain signed historical totals but their collection summary now requires fully reserved/refunded outstanding balance, allowing the correct refund-pending status.
- Existing restaurant, supermarket, cleaning booking and supervised-team resources expose customerPayment. Linked delivery inherits the merchant payment projection; standalone delivery is not applicable. DriverUiOrderResource exposes customer_payment.
- Server-side supervisor cash report/receive and mixed legacy cash record/verify paths reject writes with CUSTOMER_CASH_COLLECTION_RETIRED at cutover. The HTTP report rejects with 409. Historical supervisor statistics remain available; the retired flag disables pending collection UI and new legacy admission is blocked. Filament hides legacy write actions for electronic or retired bookings. Electronic attendance evidence retains independent verification without requiring the cash feature flag.
- Cleaning worker: models preserve the payment projection through parsing/serialization/copy, payment summary separates worker entitlements from customer collection, prompt enrichment no longer assumes cash, extension text avoids implying physical collection or approval from payment alone.
- Supervisor: booking payment status, read-only archive at retirement, neutral extension and execution copy; suppress report controls even if stale cash candidates arrive.
- Restaurant and supermarket owners: order/new-order/details models carry the server projection, cards and summaries replace hard-coded cash labels with the server status or unknown fallback.
- Delivery app: parse both payment resource forms and show customer payment independently of delivery fees. Correct order_fee_debit terminology (independent delivery fee debit, not customer cash collection). Preserve FinancialLedgerService and existing delivery-account semantics.
- Filament: existing cleaning booking finance infolist shows customer collection status. Platform financial operations page adds read-only counts of completed receipts, pending/review/finalization states and reserved/confirmed refunds; retain platform_finance.view permission and report unavailable when payment tables are not installed. No mutation controls added.

## Verification

- Isolated in-memory SQLite regression: 71 passed, 1,580 assertions (commerce integration, cleaning admin publication/cash and supervisor API). Evidence: storage/logs/wp06_sqlite_20261130.log.
- Later focused recurring-payment projection checks: 3 passed, 145 assertions. Later cash-reconciliation and pending-revision checks: 8 passed, 517 assertions. Counts overlap the earlier suite; do not sum.
- New assertions cover paid merchant and linked-delivery projections, safe fields, legacy and missing-source handling, no-charge receipts, cash-report rejection, historical balance retention, disabled new legacy admission and cancelled recurring booking refund status without claiming worker settlement.
- PHP syntax, scoped Pint and Git diff checks passed. Flutter source formatting applied. Worker, supervisor and delivery changed-file analysis passed (informational lints remain). Supervisor cash-accounting widget suite: 5 passed, including retired UI hiding stale cash candidates. Restaurant changed-file analysis reported three unused-helper warnings and no errors; supermarket changed-file analysis reported five unused-helper warnings and no errors. Offline dependency restoration succeeded for restaurant, supermarket and delivery. See storage/logs/wp06_mobile_20261130.log and .err for the completed multi-app verification transcript.

## Open acceptance and release gates

- Resolve merchant unused-helper analyzer warnings, complete final app regression tests and builds, installed-device journeys, visual layout acceptance, and authorized/unauthorized dashboard verification. Verify payment/reversal projections in the provider sandbox and against the eventual WP-07 reconciliation states.
- Recheck all active customer collection paths at final cutover, including old clients and supervisor/cleaning routes. Resolve historical outstanding balances with existing financial controls before retiring their mutation paths. Read-only historical endpoints intentionally retained; no live cash instruction for new paid bookings.
- Independent financial/security review, production migration and rollback rehearsal, performance of operational projections in list endpoints and cross-application acceptance remain open. Existing worker, supervisor, merchant and delivery compensation/payout obligations must not be treated as customer-paid receipts.
- WP-05 final verification remains open. WP-07 provider refund execution and reconciliation, and WP-08 integrated release acceptance, remain separate. No configured database change, activation, actual provider request, device install, commit, push or deployment performed.

## Remaining-source continuation

See [WP-05–07 source closure](SHAM_CASH_WP05_WP07_SOURCE_CLOSURE.md). The eight previously reported unused merchant model helpers are removed. Additional cash-retirement guards cover new legacy assignments and pricing/extension mutations; electronic customer collections cannot create duplicate automatic worker commission debits. Focused in-memory tests passed; historical outstanding balances and in-progress legacy jobs require pre-cutover disposition. Real app/browser acceptance remains WP-08.
