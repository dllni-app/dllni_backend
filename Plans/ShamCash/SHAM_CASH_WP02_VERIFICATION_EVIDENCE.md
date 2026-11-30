# WP-02 verification evidence — 2026-11-29

Status: IMPLEMENTED shared lifecycle, verified in test isolation; real domain integration and production release not authorized.
Baseline backend dev 3799d392; prior WP-00/WP-01 work and unrelated untracked environment('local') preserved.

## Implementation

- Additive migration 2026_11_29_180000_create_customer_payment_lifecycle.php (five tables, unique quote/key/active subject/bill/account-transaction/event/allocation/refund identity; exact DECIMAL(18,2); restrict history deletion).
- app/Services/Payments: CustomerPaymentService, PaymentCheckoutDomain, PaymentCheckoutDomains, ShamCashAccount, ShamCashBillEvidence, PaidCheckoutFinalizer, PaymentRefundService, CustomerPaymentRecovery; exact minor-unit and binary JWE byte-length fixes.
- CustomerPaymentController, ShamCashWebhookController, FinalizePaidCheckoutJob, customer routes, provider webhook and static browser return, scheduled payments:recover.
- Config: SHAM_CASH_CHECKOUT_ENABLED=false by default, separate from disabled-by-default sandbox; no live provider implementation, no actual domain bindings. No real order creation or cash retirement in this phase.
- One reviewed quote = one checkout/attempt. After definitive unpaid expiry, newly reviewed quote required. Owner row + unique active subject protect concurrent new keys/quotes. Existing quote/receipt/domain pricing services will be used by real adapters in WP-03/04. No separate business price/inventory model.
- Paid/expired callback inbox and scheduled fallback, durable recovery of missing job/worker, receipt and allocations atomic. Provider evidence state separate from checkout and settlement. Refund reservation only, actual refund execution and reconciliation WP-07.
- Provisional API contract: SHAM_CASH_WP02_PAYMENT_CONTRACT.md.

## Actual commands and results

1. Targeted final isolated SQLite run (APP_ENV=testing, DB_CONNECTION=sqlite, DB_DATABASE=:memory:, DB_URL empty, QUEUE_CONNECTION=sync; refused cached config):
   php -d xdebug.mode=off vendor/bin/pest --configuration=phpunit.xml tests/Feature/Payments/CustomerPaymentLifecycleTest.php tests/Feature/Payments/ShamCashClientTest.php tests/Unit/Payments/ShamCashProtocolTest.php --compact
   EXIT 0: 46 passed (210 assertions), 37.26s. 21 lifecycle tests and 25 protocol/client tests. All provider calls faked. No real order models written. Final test covers stale paid notification after partially refunded provider lookup; no downgrade or finalization.

2. Real MySQL 8.4.7 isolated run using Plans/ShamCash/wp02_mysql_verify.ps1. Local configured database was unavailable in WP-00. Runner creates temporary independent datadir, generated test-only password, bind 127.0.0.1 port 33317, dedicated shamcash_wp02_test schema, explicit database/server identity and test guards. Existing alnadha_worker_test not accessed. First two runner attempts failed because PowerShell lost process ExitCode despite completed MySQL initialization. Each cleaned up. Corrected initialization evidence/handle check and verified server identity; final run succeeded. No Docker, no production or existing DB reset. RefreshDatabase migrated only disposable schema.

Actual output:
```
Initializing isolated MySQL datadir
Verified disposable MySQL server identity; running migration and lifecycle tests
Tests:    20 passed (120 assertions)
Duration: 176.36s
PASS MySQL concurrent same-key initiation: one bill, one provider call
PASS MySQL concurrent duplicate callbacks: one inbox event, paid once
PASS MySQL concurrent finalization: one test order, allocation and receipt
PASS MySQL concurrent refund reservations: one accepted, one ceiling conflict
PASS MySQL concurrent different-key/different-quote initiation: one active subject
MySQL 8.4.7: 5 races passed.
Disposable MySQL verification cleanup finished
WP02_EXIT_CODE=0
temporary directories=0
test-port listeners=0
```

Real races used two independent PHP processes, actual row locks and unique constraints, fake provider HTTP, test-only domain writes. The final narrow stale-refunded-state hardening and retry fairness change were made after this MySQL run and covered by final SQLite suite; no repeat MySQL run of that final change. No full E01-E36 acceptance claim.

3. PHP syntax checks routes/api.php, routes/web.php, routes/console.php, Modules/User/routes/api.php all passed. Final Pint --test across payment classes, job, controllers, migration, config, tests and race harness: 23 files PASS. git diff --check exit 0. Corrected Pint automatic mb_strlen conversion on binary crypto material by specifying 8bit; added high-bit key/random nonce+tag regression. Independent security review remains required.

## Limitations and next phase

WP-00 original QA database/history inventory still blocked; disposable DB evidence does not prove real historical balances. Full provider sandbox connectivity, written collection approval, SYP denomination, legitimate treasury and payout authority, G-01..06 still unverified. No real payment, actual order placement, stock/schedule hold, group order, app UI, live queue worker or release observed. Domain guard for existing order writers deferred to WP-03/04 as planned; existing legacy cash remains active until coordinated cutover. Provider refund execution, unfulfilled paid checkout compensation, reconciliation ledger cursor and actual refunds WP-07. Return landing is static; app link/resume WP-05. No arbitrary public refund endpoint. Payment inbox retries bounded per scan; operations escalation and long-term monitoring remain WP-07/08. No independent second engineer available.

Next safe action: WP-03 restaurant/supermarket placement conversion, reusing existing CommerceCheckoutQuoteService, CommerceCheckoutReceiptService, pricing pipelines, SmInventoryService, merchant financial snapshots, group freezing and cancellation policy. Do not enable new checkout until actual domain adapters and no-bypass tests pass. No commits/push/deployment in WP-02.
