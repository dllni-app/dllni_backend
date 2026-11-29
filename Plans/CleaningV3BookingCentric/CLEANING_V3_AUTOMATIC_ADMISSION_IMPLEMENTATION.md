# Automatic admission and parallel preparation

## Implemented behavior

- A newly confirmed V3 booking is admitted automatically through the existing operational approval service when its signed quote, funding and release checks pass. System decisions have a null approving user, not a fabricated admin actor. Existing administrative approval remains available for exceptions.
- Admission opens the existing visit-scoped worker search and queues eligible-worker notifications after commit. Supervisor assignment and material preparation are not admission prerequisites. A confirmed unpaid booking is not a cash receipt.
- Existing material kits are created in preparing state from signed requirements. Inventory is reserved through the existing service when administration prepares the kit. Shortages do not block worker discovery or acceptance. Preparation is repeat-safe and preserves signed pricing.
- Execution requires the appropriate supervisor and actual custody of required materials/equipment. Existing equipment reservations are handed to the supervisor or an accepted worker, without creating a second allocation.
- The existing booking workspace supports a preparation-review filter and includes incomplete preparation in attention results. Administrative admission actions are framed as exception review/retry.

## Verification

- Integrated booking, worker notification/acceptance, supervisor, material stock, and equipment scenario: 1 passed, 48 assertions.
- Regression suites: CleaningV3AdminCashPublicationTest, CleaningInventoryCatalogUiTest, CleaningV3VisitDispatchBoardTest: 21 passed, 644 assertions (includes the integrated scenario).
- Applied 2026_11_29_000003_allow_system_operational_admission only to the guarded local MySQL QA database; verified approved_by is nullable.
- git diff --check passed.

## Boundaries

- No change to existing pricing, financial/funding policy, rollout configuration or signed equipment availability checks. Genuine failed validation still prevents dispatch. Existing held bookings are not silently admitted in bulk.
- Admitted-booking cancellation/revision still follows the existing review restriction; automatic admission does not introduce a new cancellation policy.
- Notification dispatch was verified with a test fake and worker discovery/acceptance through the backend API. Live FCM delivery and emulator end-to-end behavior were not verified. Regression tests used the configured test database, not a full nonzero MySQL settlement run.
- Local dev changes only; no commit, push or deployment performed in this slice.
