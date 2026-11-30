# WP-04 continuation evidence

2026-11-29. MySQL runs use the disposable, loopback MySQL 8.4.7 instance. The upgrade run copies schema and migration history. Provider traffic in local tests goes to HTTP fakes.

## MySQL and local regressions

The schema-only run applied all eight WP-02 through WP-04 migrations and passed four Cleaning payment tests with 155 assertions. The race runner uses two PHP processes with distinct MySQL connections. For row contention tests it verifies that both workers are waiting in `performance_schema.data_lock_waits` before releasing the held row. C04 also coordinates the fallback provider mock and callback at the provider boundary.

| Scenario | Recorded database result |
| --- | --- |
| C01–C02 | Same intent has one checkout and bill. Different quotes for the same subject leave one active checkout and one owned hold. |
| C03–C05 | Callback deduplication and fallback converge on one verified payment. Concurrent finalizers produce one booking, visit and exact allocation. |
| C06 | Independently committed paid and expiry evidence contend on the checkout. The verified transaction, quote and equipment hold remain intact. Conflicting evidence requires reconciliation. |
| C07–C08 | One checkout acquires the contested equipment or single coupon use. |
| C09–C10 | Cancellation and revision serialize on the original booking. Only one competing revision applies and allocates its exact delta. |
| C11 | One refund reservation consumes the available verified allocation. |
| C12 | Paid callback replay and expiry compensation wait concurrently on the same checkout. The original visit keeps its duration and price revision, the change hold is released, and one refund reservation equals the extension delta. The test also verifies that an unpaid extension cannot finalize. |
| C13 | Concurrent finalization and operational admission leave the unfunded visit held and undispatched. |
| C14 prerequisite | Three existing paid bookings use signed proofs against one isolated test credit. An initial reservation consumes half. Two simultaneous imports compete for the remainder. One succeeds, one reports `V3_TREASURY_INSUFFICIENT_CREDIT` and the active reservations sum to the verified gross credit. |
| C15 | Recovery after interruption preserves the original checkout and bill identity. One fallback lookup restores the mapping and finalization creates one booking. |

`wp04_mysql_races.php` now persists both C06 inbox events before contending on the checkout. The winner helper accepts the result types returned by cancellation, refund reservation and payment initiation. The signed treasury test key exists inside the disposable test process. The successful treasury run finished with `WP04_EXIT_CODE=0` and cleaned up its instance. See `storage/logs/wp04_continuation_treasury_mysql.log`.

The initial affected SQLite run passed 121 tests with 1,718 assertions. The subsequent adapter and JWE test run passed 27 tests with 99 assertions, including two encrypted reconciliation requests with the same date range, cursor advancement and invalid date rejection. PHP syntax checks, Pint and `git diff --check` passed for the changed code at that checkpoint.

The current checkout passed 123 SQLite tests with 1,735 assertions before the work clock fix. The first current MySQL run applied all eight pending migrations and passed the four sequential tests with 155 assertions. It passed C01–C11, C13, the C14 treasury prerequisite and C15, then failed during C12 setup with `INVALID_V3_CLOCK_INTERVAL_HISTORY`. The clock could approve a pause or completion based on fractional seconds and then persist an end time equal to the start time. `CleaningV3WorkClockCommandService` now compares at the precision stored in the database. The C12 harness asserts the visit stays open and keeps its revision on a same-second rejection, then retries the approval at the next second. The event extension feature test also checks that same-second completion preserves the open interval and clock revision.

The final MySQL run applied all eight pending migrations and passed four sequential tests with 173 assertions. It passed C01–C13 and C15 plus the C14 treasury prerequisite, with `WP04_EXIT_CODE=0`, disposable instance cleanup, and no remaining listener on port 33318. See `storage/logs/wp04_final_mysql.log`. The final focused SQLite slice passed six tests with 241 assertions. It verifies that a 100% platform coupon still leaves a positive payable for the recurring fixture under current policy, and that a client-supplied zero amount is rejected before any checkout or provider request.

The final SQLite regression passed 133 tests with 1,827 assertions across shared payment, commerce, Cleaning V3 quotes and work clock coverage. See `storage/logs/wp04_final_regression_sqlite.log`. Syntax checks and `git diff --check` passed. Pint passed for the MySQL race harness and flagged whole-file formatting in the work clock service and Cleaning feature suite. Rider had no PHP inspection integration available in this session.

## Final approved scope

- **Initial zero price.** Booking checkout rejects an initial zero with `PAYMENT_CLEANING_INITIAL_ZERO_UNSUPPORTED`. Existing coupon caps remain in effect. C14 is not applicable to initial zero-price checkout. The signed treasury contention result still applies to existing bookings.
- **Cancellation.** Eligible held cancellation continues to reserve a refund against verified allocations and release held equipment. An active payment change returns `PAYMENT_ALREADY_PENDING`. Admitted, assigned or in-progress work remains restricted. The customer test checks that a rejected cancellation creates no refund, releases no funding and leaves the visit in progress.
- **Revision.** Eligible held single-visit amendments continue to reuse signed pricing and retain the booking identity. The existing extension workflow retains its independent successor funding requirements. Cleaning checkout returns existing V3 conflict codes in the JSON response. General resource or treasury replacement stays outside scope.

## Final local gap audit, 2026-11-30

| Requirement | Disposition |
| --- | --- |
| Initial zero-price checkout | Rejected by `CleaningPaymentDomain`. Existing coupon cap, server price validation and zero-delta revision and extension coverage passed. Initial zero-price portion of C14 is not applicable. |
| Supported cancellation and revisions | Retained. The API regressions verify that a pending payment change blocks cancellation, an admitted and started visit preserves funding and has no refund on rejection, and a stale signed revision has a stable code and creates no checkout. |
| Concurrent ownership and financial state | C01–C13 and C15 passed again after the cancellation response change. Signed treasury credit contention also passed. |
| Syntax, formatting and regressions | Pint passed for all six affected PHP files. The shared payment, commerce and Cleaning V3 SQLite run passed 133 tests and 1,840 assertions. The final targeted run, including the stale revision response assertion, passed six tests and 258 assertions. |
| MySQL migrations and integration | All eight pending migrations applied to disposable MySQL 8.4.7. Four tests passed with 176 assertions, the race harness exited 0 and cleanup completed. |
| Sandbox and production release | External gate for S01–S14, awaiting the authorized sandbox credentials and callback infrastructure. Release activation stays disabled. |

Run logs are `storage/logs/wp04_scope_final_sqlite.log`, `storage/logs/wp04_approved_guards_sqlite.log` and `storage/logs/wp04_approved_mysql.log`.

## Official sandbox and contract

The official [Sham Cash API PDF](https://shamcash.sy/sc-epay-doc.pdf), version 1.0.0, was downloaded and read. SHA-256 `8763addf8ae99b34c3c16656888630e9677fc092a6f377e4919a79fb5d64a9b9`. Section 12 confirms provider-issued testing credentials and the sandbox confirmation code. Section 9 describes terminal callbacks and the ten-second acknowledgment window. Sections 6.4 and 11 describe the date range and cursor contract. `ShamCashClient` now supports and validates the optional dates, which the mock contract test verifies. Provider refund execution and reconciliation workflows remain in WP-07.

No Sham Cash sandbox configuration keys were present in the backend `.env` or inherited process environment when checked. S01–S14 remain blocked on the authorized sandbox BaseUrl, AgentKey and SecretKey plus the sandbox host settings and authorized HTTPS callback and return URLs. No provider callback timing, browser, app resume or settlement evidence was collected. The referenced Terms and Conditions PDF was unavailable among the supplied attachments. Commercial approval remains open.
