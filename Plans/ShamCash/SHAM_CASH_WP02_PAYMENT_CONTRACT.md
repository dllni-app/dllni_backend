# Sham Cash WP-02 — Provisional shared payment contract

Status: implemented foundation; sandbox-only, no real domain adapters registered, not approved for release. This is a verified implementation description with explicit downstream gaps, not a replacement implementation plan. Approved D-00..06 unchanged.

## Routes

| Method | Route | Authority |
|---|---|---|
| POST | /api/v1/user/payments | Sanctum + EnsureCustomerAccount, throttled; customer selects an existing reviewed server quote |
| GET | /api/v1/user/payments/pending | Sanctum + customer owner; up to 100 unresolved checkouts |
| GET | /api/v1/user/payments/{id} | Sanctum + customer owner, UUID checkout ID, 404 for another user |
| POST | /api/webhooks/shamcash | Sandbox account JWE authentication; no mobile bearer token |
| GET | /payments/shamcash/return | Navigation-only, static Arabic landing; no state change or redirect from query parameters |

POST body: section (restaurant/supermarket/cleaning), quoteId UUID, idempotencyKey 16–80 ASCII alphanumeric/dash/underscore. Amount, currencyId, paid, paymentUrl, callbackUrl are prohibited as client authority. Additional unknown fields are not used. HTTP 202 for an accepted/replayed initiation. Missing domain binding or disabled checkout -> 503 PAYMENT_UNAVAILABLE; changed quote under same key -> 409 PAYMENT_IDEMPOTENCY_CONFLICT; already-used quote under different key -> 409 PAYMENT_QUOTE_ALREADY_USED; unresolved subject -> 409 PAYMENT_ALREADY_PENDING. Validation -> 422; unauthenticated -> 401; noncustomer -> 403. Known PAYMENT_/QUOTE_ HTTP exceptions have code and message, no-store. Pending/detail return 200, data envelope. Read routes never call provider; owner status keeps recoverable receipt and refund projection even if initiation paused.

Response data:
- checkoutId, attemptId (null for zero-total), section, purpose (initial or cleaning delta)
- state (see below), amount as exact fixed two-decimal string, currencyId (1/2), paymentUrl only when verified pending and link/active account valid
- expiresAt ISO timestamp, nullable; conservative local ten-minute estimate, not proof of expiry; separate server fallback_due_at not exposed
- receipt (null until atomic finalization), refundState (none/refund_pending/partially_refunded/refunded), refundPendingAmount and refundedAmount exact strings, exceptionCode nullable

Never use browser return, HTTP 202 or local countdown as payment proof. A user may reopen the same safe URL while pending. No new bill on unknown outcome; one attempt per reviewed quote, one unresolved logical subject. Definitive unpaid expiry releases the hold; retry requires a newly reviewed quote. A completed receipt is replayed by checkout ID. Zero total comes only from the trusted, funded domain prepare contract, has no attempt/bill/tranId and is separately identified by null attemptId plus exact 0.00; a receipt still required.

Webhook accepts exactly JSON encData; authenticated paid/expired events persist dedup key from account+bill+status+transaction. HTTP 200 only after insert/readback; malformed authentication/shape -> 400, unavailable sandbox -> 503. Unknown bill/contradiction -> durable quarantine. Pending event arriving before verified create mapping waits. No remote calls, domain order work or raw token persistence on webhook path.

## Persistence and state

Migration: 2026_11_29_180000_create_customer_payment_lifecycle.php. Five tables: checkouts, attempts, events, allocations, refunds. Restrict user/financial FK deletes, unique quote/key/active subject/bill, unique account transaction ID, unique event and allocation identity, exact DECIMAL(18,2), encrypted-at-rest payment URL. Uses DB query builder consistent with existing CommerceCheckoutQuoteService/CommerceCheckoutReceiptService. No duplicated full quote payload: store immutable quote reference/fingerprint and domain reservation references. Rollback refuses any payment history.

Local states: awaiting_payment, payment_unknown, paid_pending_finalization, no_charge_pending_finalization, completed, expired_unpaid, requires_reconciliation. Provider attempt states creating, pending, unknown, paid, expired, refunded and partially_refunded are separate from checkout; provider status 1–5 mapping remains separate. Refunded/partial provider lookup preserves observed attempt status, quarantines checkout pending WP-07 and rejects stale paid/expired callbacks; never treated as a new paid checkout. Refund reservation state reserved is not provider refund success. Existing order/settlement states are not modified.

Owner row lock serializes new initiations. Checkout/attempt row locks protect terminal processing, finalizer, and refund ceiling. External create and fallback calls only after the owned transaction (and any outer transaction) commits. Strict provider response mapping requires exact billNo/amount/currency/status/tranId/refunds and approved HTTPS pending URL. Ambiguous create including 1704 persists original identity; no automated create retry. Only one due fallback claim >=10 minutes, only if needed; crash between claim and response becomes reconciliation after 2 minutes, never another fallback loop. Late authoritative paid event can resolve recoverable unknown, but contradictory evidence blocks finalization and retains evidence. Existing valid mapped terminal callback suppresses external fallback. Local expiry never releases holds.

## Domain integration boundary

PaymentCheckoutDomain::prepare(userId, quoteId, checkoutId) runs under transaction and owner lock. It must use existing commerce quote and receipt services, cleaning signed archive/admission, exact source pricing, stock/coupon/schedule holds. Returns subject, purpose (initial/delta; delta cleaning only), fingerprint, amount string, currencyId and reservation references. Real adapters register via customer-payment.domain.{section}. No bindings exist in WP-02 outside tests. The logical subject must be stable across changing quote IDs and revisions. Domain must reject stale, cross-owner, already-consumed or unfunded zero-total quote. Do not introduce a shadow inventory or pricing service.

PaidCheckoutFinalizer locks checkout+attempt, validates verified money/no-charge state, rejects pending contradictory evidence, and calls the domain's finalize inside the transaction. Adapter must re-read holds and use existing domain writer with explicit owner, preserve existing receipt and after-commit notifications. It must not perform provider HTTP. Return existing receipt plus exact typed allocation rows; sum must equal collectible total, otherwise transaction rolls back all domain writes and allocations. Duplicate finalizer returns stored receipt. Lock order at integration: owner (when needed), checkout, attempt, domain rows; avoid acquiring owner after checkout lock in adapter. Domain release only on definitive unpaid expiry and must be transaction-safe/idempotent.

Refund foundation: PaymentRefundService::reserve is internal only. Domain cancellation/reduction policy must authorize amount and call within transaction; reserves per-allocation and whole-bill ceiling, stable provider key, replay same intent or reject change. All unresolved reservations count against balance until reconciled. WP-07 must implement provider execution, refund confirmation/transactions, unfulfilled-paid checkout refund policy and reconciliation; no public arbitrary refund amount or automatic mark refunded.

## Durable recovery

payments:recover scheduled once per minute with withoutOverlapping. Scans persisted inbox and due fallback attempts, handles interrupted fallback, dispatches FinalizePaidCheckoutJob after commit. Checkout is durable work source if job dispatch lost. Finalizer failure rolls back domain writes, retries with backoff; after eight failed attempts requires reconciliation. No automatic charge again. No real queue/scheduler deployment claimed. Only local/testing/staging; disabled when Telescope enabled. Both SHAM_CASH_SANDBOX_ENABLED and SHAM_CASH_CHECKOUT_ENABLED default false; live API unsupported. Pause checkout independently of processing outstanding sandbox work.

## Remaining gates and consumers

WP-03/04: real reviewed quote resolution, holds, customer-origin admission guard on existing writers/routes, daily allocation and legitimate funding, group/delta handling, no-charge verification; WP-05: app link/resume and checkout UI; WP-06: operational cash retirement; WP-07: full refunds/reconciliation/authorized treasury and payout evidence; WP-08: cross-app/sandbox/cutover. Existing cash/direct order paths are unchanged, not a safe live mandatory payment release. G-01..06 remain unverified. No user-facing workflow changed.
