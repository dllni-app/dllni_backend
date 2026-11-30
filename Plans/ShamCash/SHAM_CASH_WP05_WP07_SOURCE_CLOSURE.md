# WP-05 through WP-07 — remaining source implementation

Date: 2026-11-30. Scope: finish remaining local source work before WP-08 real-device/browser/provider testing. Preserve D-00..11, disabled provider/cutover flags, existing historical data and financial authorities.

## WP-05 — compatible cleaning entry and exact receipt navigation

- Payment-enabled property/service schedule and older forced-V2 booking entry routes use the existing V3 catalog, signed commercial quote and shared checkout. Compatible template identifiers/room inputs can be restored through the existing V3 review; legacy incompatible fields must be reviewed again rather than trusted as signed pricing.
- The legacy occasion description and schedule routes use the same V3 event scheduling contract. A matching published event source ID preselects the event in the existing event schedule card. The current server catalog controls the available properties, event duration and pricing; no legacy estimate is used as payment authority.
- Reuse the independent daily booking receipt parser with explicit paid-checkout identity. Validate payment method, checkout link, confirmation quote identity, distinct booking/execution/occurrence/appointment identifiers, singular first aliases, and exact allocated total. A grouped event remains one booking with its own execution intervals. No change to the signed initial amount or provider collection state.
- Completed initial cleaning payments (including restart recovery) return a selected booking/execution identity, with a booking picker for recurring receipts. Initial checkout and Orders recovery navigate directly to the selected booking details. Reject malformed receipts, mismatched identities, and cross-account navigation. Delta receipts remain separate.
- **Pivotal unresolved scope:** legacy open-time hourly booking is a variable final-price contract (expected maximum minutes, actual billable minutes and final charge at completion). Current V3 initial payment requires an exact positive reviewed charge and existing independent funding. There is no approved open-time advance authorization, maximum prepaid amount, unused-time refund or overrun policy. Do not convert an hourly service into an event, add a deposit scheme, or pretend its legacy quote is final. Its existing cutover guard remains. This is a business contract decision, not emulator testing. Compatible scheduled services are not blocked by it.

## WP-06 — cash retirement hardening

- Remove the eight specific unused parsing helpers identified by earlier restaurant/supermarket analysis; preserve all referenced parsing behavior.
- Existing customer cash reporting/recording/verification endpoints remain guarded, and historical reads preserved. Add guards on legacy worker acceptance, all/selected session acceptance, price-adjustment request/approval, legacy extension request and acceptance, and V3 cash-only extension quote/application at cutover. Rejection and historical completion remain available under existing rules; no new customer collection authority.
- Protect central legacy automatic booking/session commission debit against electronic checkout links, including stale model instances. Existing real debts, penalties, historical commission obligations, independent provider compensation, delivery fees and signed funding proofs remain unchanged.
- Legacy already-running jobs and outstanding historical balances must be disposed before activation. Do not infer settlement from completion or erase historical liabilities. Final cash-route acceptance and old-client/device behavior remain part of WP-08; no claim of production retirement while flags are off.

## WP-07 — permitted exceptional reconciliation review

- Existing platform finance page exposes a bounded recheck of recorded transaction/refund cases with a finance case reference. Requires existing platform_finance.view + platform_finance.update or the established administrator role at both page and service boundaries. Record actor, reference, case identity, prior/result state and exception in the existing activity log.
- Reuse PaymentReconciliationService::match for a persisted provider observation or already-bound refund transaction. Only exact immutable evidence may match. The action performs no provider HTTP call, creates no payment/refund, releases no reserved amount by manual declaration, and never binds an unknown transfer by amount. Conflicting/unknown cases remain open for authorized provider clarification. No new payout authority.
- Review can be performed while outbound payments/refunds are paused. A completed historical receipt remains immutable. Provider-specific recovery beyond exact recorded evidence still requires the official authorized sandbox and commercial/finance procedure.

## Verification

- Customer scoped Flutter analysis (26 changed source/test files): exit 0, no errors or warnings; informational style lints remain. Feature-flag-enabled payment suite: 26 passed, including exact recurring receipt validation and recovered second-booking selection without another POST. Evidence: storage/logs/wp050607_closure_flutter.log.
- Merchant scoped Flutter analyses: restaurant (4 files) and supermarket (6 files) both exit 0, with no reported errors or warnings. All eight previously reported unused-helper warnings removed. Evidence: storage/logs/wp050607_closure_flutter.log.
- Focused SQLite suite (finance editor access/audit, legacy session acceptance, recurring booking payments and commission-debit prevention, authorized matching of already-bound refund evidence): 6 passed, 179 assertions. Evidence: storage/logs/wp050607_closure_focused2.log. An earlier broader regression was interrupted after partial progress because multiple independent long-running PHP test processes saturated the development host. Those processes were not stopped. First focused invocation had Windows filter quoting error; corrected invocation passed.
- PHP syntax passed for scoped changed PHP source/tests; scoped Pint completed; Rider build returned success with limited diagnostics. Git diff checks passed (line-ending notices only).
- Real sandbox calls, emulator/device and browser acceptance explicitly excluded from this source pass. No configured database migration or reset, activation, commit, push or deployment. No new APK build performed in this pass; the next device test should build from this working tree.

## D-12 continuation — fixed prepaid hourly worker

The user approved fixed prepaid hourly work and separately approved/verified extension payments. The previously unresolved open-time decision is superseded by D-12. See SHAM_CASH_WP05_FIXED_HOURLY.md for the implementation and verification record.
