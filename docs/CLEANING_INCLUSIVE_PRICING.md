# Cleaning inclusive pricing

## New V3 pricing contract
- Published service/worker tariffs are the gross customer charge. The configured percentage (0-100) is contained in the price, not appended to it.
- Worker commission is calculated on base + special-service labor, excluding materials, using exact minor-unit rounding. The legacy gross-payable/deposit-debit bookkeeping remains separate; worker-facing offer and assignment projections expose the net where the new signed visit policy is present.
- One supervisor is charged at a separately configurable gross hourly tariff for supervised task visits. Compensation is gross less the same percentage. Extensions add only the new supervision time and/or frozen hourly worker time, not a second worker fee.
- New signed snapshots carry inclusiveCommission and the frozen supervisor rate. Earlier signed snapshots keep their old policy, including historical fixed supervisor compensation.
- Customer commercial review displays service (including applicable operational charges), materials, special services and exact final total. Discount is applied to the displayed service subtotal first, then special services if needed. The quote still validates all signed internal amounts and the separate material breakdown.
- Sham Cash payment/admission requirements and existing deposits/worker debt have not been changed.
- Existing transport allowance, minimum, coupon commission cap and fixed additional-worker fee of 150000 SYP remain unchanged. The last amount requires business review against current tariff units; it is not an administration commission.

## Verification evidence (local)
- PHP syntax validation for edited services.
- php tests/inclusive-pricing-standalone.php: 17 direct checks passed, no DB mutation.
- Flutter commercial-price model: 4 passed; cash-quote model: 13 passed.
- Debug Android APK built with API_BASE_URL=http://10.0.2.2:8000, installed with adb install -r and launched on emulator-5554.
- Local admin URL redirects to login; authenticated browser visual verification not completed.
- Full MySQL feature regression, prepaid participant settlement/payout reconciliation, old cash-issuance fixture reconciliation and all legacy order-detail presentations are not yet verified. No production deployment or Git push.
