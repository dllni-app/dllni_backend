# Cleaning V3 dual payment — staging rollout (2026-12-24)
Scope: customer app + Laravel backend dev. No agents/extensions, Remote Desktop Commander only.

## Contract
- Customer can choose Sham Cash or cash_on_delivery at price review.
- Quote request: optional paymentMethod = sham_cash | cash_on_delivery; omitted means Sham Cash while dual mode is on, supporting older app versions.
- Both methods use existing server-priced, signed quote and separate idempotency identities.
- Sham Cash still finalizes only from verified provider evidence. COD goes through direct signed quote confirmation and is recorded UNPAID, pending operational review. It must never bypass signed price, obligations and finance checks.
- Property booking UI separately offers saved property and new property. Existing saved-template restoration is used.
- COD is **not** manual electronic remittance / receipt upload.
- The customer's amount is due upon service completion. Authorized supervisor/admin cash settlement records evidence; a different authorized person verifies receipt. Do not treat quote issuance, booking creation or job completion as collected cash.
- New V3 COD orders are tagged server-side (v3_payment_method = cash_on_delivery). Legacy bookings remain retired. Never change method after quote signature.
- COD remains blocked if any of the independent gates are off.

## Environment flags (staging only, NOT automatic)
CLEANING_V3_DUAL_PAYMENT_ENABLED=true
CLEANING_V3_CASH_QUOTE_ENABLED=true
CLEANING_V3_CASH_SETTLEMENT_ENABLED=true
SHAM_CASH_CHECKOUT_ENABLED=true

Before enabling: independently verify approved V3 publication, signed price flow, treasury funding/public key and operational admission, cash collector roles, worker APK and test on a REAL phone; all money movement evidence and refunds must be reconciled. Do NOT set flags on production purely to expose the UI. Do not change SHAM_CASH_CLEANING_REQUIRED in .env: current config has cleaning_required=true regardless.
**Critical**: App\\Services\\Payments\\CustomerPaymentService::initiate() currently only accepts local/testing/staging; Sham Cash production checkout is not enabled by this feature.

## Tests
- php -l of changed backend files: passed.
- git diff --check: passed.
- PHP test dual choice: 1 passed, 13 assertions (valid COD/Sham quotes, method rejection).
- PHP cash booking compatibility: 4 passed, 204 assertions (including dual mode).
- PHP cash reconciliation: 5 passed, 195 assertions.
- PHP Sham Cash recurring booking: 3 passed, 156 assertions.
- Flutter quote model tests: 13 passed.
- Dart analyzer: no errors or warnings after fixing const widget; 41 existing/info lints (exit 1 due lint infos).
- Flutter debug APK build: check final recorded result before release.
- Live sandbox checkout/COD in-app phone E2E requires staging configured with both flags and test user, not production.
- Do not alter database or migrate on production without separate release review.

## Rollback and risk
- Disable dual flag only AFTER all active COD bookings are fully accounted for; disabling while COD orders are in progress can block worker acceptance and settlement.
- Keep first-party transaction records and separate paid/checkouts from COD.
- Never push to main / deploy without explicit instruction; dev branch only.
- A test server pull/restart/config cache refresh is necessary after merged code; publishing code alone with flags false will preserve Sham Cash-only behavior.
