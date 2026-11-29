# Cleaning administration continuation — 2026-11-28

## Implemented

- Worker profile performance reads recorded booking decisions, not historical mutable percentages. Counts unique accepted bookings, separately recorded rejections, accepted bookings later cancelled, and related open disputes (including relevant session identities only). An empty denominator is unavailable, not zero percent. A cancellation is not attributed as worker fault. Completed history excludes superseded sessions and legacy assignments cancelled before completion.
- Commission capacity now uses the existing WorkerOrderSolvencyService for both booking and session consumers. Linked parent aggregates are excluded; active session reservations and unrelated legacy reservations are counted once. Completed and superseded sessions do not reserve commission. Existing deposit/allowance rules remain unchanged.
- Booking view actions are grouped into operational and financial actions; applicability uses existing permissions, flags and eligible non-superseded executions. Completed and supervised execution choices are filtered, and a sole eligible execution is selected by default. No payment or admission policy was relaxed.
- Attendance reports, customer incident records and schedule-change requests show meaningful booking references, participants, dates and decisions. Links retain permission checks. No manual incident-resolution or financial workflow was invented.
- Cash report tests assert that unverified collections are excluded, independently verified treasury collections are counted once, and verified supervisor company receipts are separate.

## Verification

- WorkerDashboardDataAccuracyTest: 7 passed, 90 assertions (including a cancelled legacy assignment not counted as completed).
- WorkerDepositEligibilityTest, WorkerDispatchEligibilityUxTest, WorkerDebtLedgerTest, CleaningWorkerFinancialFiltersTest, CleaningWorkerProfileUiTest: 30 passed, 245 assertions. Three failing historical fixtures corrected for retired working-hours data and future appointment timezone/date; eligibility policy unchanged.
- CleaningBookingDashboardUiTest, CleaningBookingSupervisorAssignmentActionTest, CleaningBookingFinancialExposureUiTest: 21 passed, 220 assertions across targeted runs.
- CleaningSupportQueuesUiTest: 3 passed, 25 assertions.
- CleaningV3AdminCashPublicationTest (cash reconciliation filter): 5 passed, 179 assertions, including direct and supervisor collection scenarios.
- Total: 66 distinct targeted tests, 759 assertions (not a full-suite run).
- Real local browser: worker profile (five tabs), financial report (both sections), daily booking detail, attendance reports, customer incidents, and schedule changes verified at widths 1440, 1280 and 1024. No observed page errors, local HTTP 5xx, or horizontal overflow.
- A new isolated MySQL schema was migrated from scratch. The full application seed was stopped during lengthy restaurant menu seeding; the cleaning-related seed sequence was then run separately on that already migrated schema and succeeded. 88 cleaning bookings, zero invalid generated booking numbers, 17 review fixtures, 7 booking-level reviews and 8 personal reviews. No operational approvals or cash movements manufactured for demo records. The active QA database was not reset.
- git diff --check passed. Browser screenshots and local verification scripts are in qa/cleaning-v3/evidence/admin-dashboard/.

## Remaining

- Approved V3 execution-to-worker settlement and actual report verification on MySQL with nonzero receipts; current cash reconciliation tests use the regular isolated automated test database.
- Review V3 cancellation policy without bypassing financial or authorization requirements. Commercial operational approval remains an independent release gate.
- Complete catalog/material/compliance administration audit, full seed of unrelated modules, all-role/full-suite and real-device three-app regression.
- Foundry runtime was unavailable; native Filament and real browser verification were used instead. Changes are local on dev; no deployment or push. Existing working-tree changes preserved.
