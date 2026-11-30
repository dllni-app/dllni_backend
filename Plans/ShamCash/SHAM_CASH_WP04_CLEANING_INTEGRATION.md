# WP-04 Cleaning V3 payment integration

Date: 2026-11-29. Continuation of the retained WP-00/03 decisions. Local implementation and mocked verification only; no production or provider activation.

**Status on 2026-11-30:** WP-04 closed against the approved local technical scope in the [decision register](SHAM_CASH_DECISION_REGISTER.md). The [verification evidence](SHAM_CASH_WP04_REMAINING_VERIFICATION.md) records the release gates and final checks.

## Implemented

- Independent disabled-by-default SHAM_CASH_CLEANING_REQUIRED cutover. Reuse the existing Cleaning V3 pricing, publication, signed quote, booking admission and operational services; electronic quote confirmation records terms acceptance and the server-validated draft. Direct customer booking creation is blocked when electronic payment is required.
- CleaningPaymentDomain integrates the shared checkout, verified event, finalizer, allocation, refund and recovery services. No booking/session before verified payment; recurring payment creates independent daily bookings with one allocation per daily booking. Quote, coupon capacity and equipment holds are acquired before charging; confirmed expiry releases intact holds.
- Preserve booking identity and original payment anchor across eligible pending single-booking revisions. Positive delta charges only the difference; zero delta creates a no-charge receipt; negative delta reserves exact refund across prior allocations. An active revision hold prevents competing cancellation or approval. Existing unsupported revision shapes (including recurring/event revisions, coupon/equipment changes and revisions with independently reserved funding) remain gated.
- Live extensions preserve existing customer signature, crew approval, clock and frozen pricing. Fixed task extensions use no-charge delta receipts; event extensions collect exact frozen hourly difference. Customer collection is not treasury evidence. Revised visit duration and pricing change only after verified delta plus independently verified replacement funding. Paid but unapplied expired extension reserves its exact refund; exhausted verified unfulfilled checkout compensation releases resources and reserves its full refund.
- Eligible existing held cancellation uses remaining collected allocations without a second cancellation charge. No provider refund or payout is executed in this WP.
- Customer collection summary derives from actual allocation/refund evidence; separate worker settlement remains unchanged. Paid linked visits cannot enter the cash movement/supervisor cash account path. Retain historical cash records and original separate funding approval and operational admission gates.
- 180600 and 180700 introduce linked payment references, restrictive foreign keys and scoped mutation guards for paid cleaning bookings/sessions, signed quotes/extensions and equipment. Existing commerce protections remain present. SQLite uses nullable inline references on the checkout table rather than rebuilding a table referenced by commerce triggers.
- Normalize recurring-rule and exception object keys before hashing; JSON object member order must not alter quote identity after MySQL persistence. Previously issued but unconsumed quotes with the old order-sensitive fingerprint can require a fresh review; accepted historical quote signatures are not rewritten.
- `CleaningV3WorkClockCommandService.php` uses stored timestamp precision when approving a pause or closing the interval for completion. A same-second attempt returns `CLOCK_INTERVAL_NOT_READY` and can be retried with the same command revision. The MySQL extension race and feature tests verify the interval and clock revision stay intact.

## Verification evidence

- Isolated SQLite regression: 95 passed / 1627 assertions (WP-04 admin publication/quote/archive/signature and WP-02/03 shared payment/commerce integration suites). Log: storage/logs/wp04_sqlite_regression_20261129.log. Later simulated MySQL JSON order focused regression: 3 passed / 114 assertions.
- Positive paid event extension and expired-unapplied compensation verified using isolated test-custodian signatures and an explicitly test-only admitted execution fixture; combined focused suite 6 passed / 215 assertions before final recurring fingerprint normalization.
- Schema-only MySQL 8.4.7 upgrade from 252 empty tables and 376 migration records: all eight pending migrations applied. Original database business rows never imported. Empty publication registry singleton recreated on disposable instance from original migration semantics. Initial 409 reproduced by SQLite JSON key permutation; normalized recurring fingerprint fixed it. Earlier run classified tests risky due to the Laravel bootstrap; replaced it with guarded PDO-only bootstrap. Final strict rerun with fail-on-risky: 4 passed / 155 assertions, WP04_EXIT_CODE=0, disposable database cleanup finished and no remaining port 33318 listener. See storage/logs/wp04_mysql_strict2_20261129.log.
- New PHP services/migrations/bootstrap Pint check passed (5 files); Rider targeted build successful with limited diagnostics; unstaged git diff --check passed.

## Approved scope and release gates

- Real MySQL verification covers C01–C13 and C15. The initial zero-price part of C14 is not applicable. The successful signed treasury contention test remains evidence for existing booking-scoped reservations.
- Initial zero-price checkout is outside the approved scope and returns `PAYMENT_CLEANING_INITIAL_ZERO_UNSUPPORTED`. Existing coupon caps and approved no-charge deltas remain in effect.
- Eligible held cancellation, booking revisions and live extensions retain their existing rules. Admitted, assigned and in-progress cancellation and generalized resource or funding replacement stay outside the approved scope. The customer APIs return structured conflict codes for these rejected actions.
- Official sandbox verification remains an external release gate pending provider-issued credentials and authorized callback infrastructure.
- WP-05 mobile payment/resume UX, WP-06 operational projections/cash retirement, WP-07 provider refund execution and reconciliation plus treasury/payout authority, WP-08 integrated acceptance/cutover remain separate. Commercial G-01..06 and E01..E36 not closed. Independent security/finance review, actual provider sandbox, historical populated migration/restore evidence outstanding. Original final plan Markdown unavailable for direct cross-check.
- No commit, push, live payment, configured database migration, reset or deployment.
