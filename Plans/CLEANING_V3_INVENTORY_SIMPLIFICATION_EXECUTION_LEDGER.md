# Cleaning V3 inventory simplification - execution ledger

## Approved decisions
- Customer chooses cleaning services, never independent equipment. The server determines equipment pools and reserves one available asset per required visit.
- Consumable quantities are derived from room and special-service requirements; the customer can provide all, request all, or request selected missing types.
- Reuse current inventory, custody, settlement, permissions and signed catalog infrastructure; no parallel workflow.
- The user does not require historical booking compatibility. Fresh migration and seeding are deferred until implementation is complete; no destructive reset has been executed.

## Implemented
- Internal service-to-equipment pools, validation, catalog serialization, per-visit allocation and locked booking/payment reservation.
- Per-special-service material requirements, typed quantities, aggregate package rounding, published material snapshots.
- Consolidated materials/equipment and preparation/custody navigation; current stock, maintenance, and returns indicators; hidden old report navigation; V3 report totals and schedule-change fairness accounting.
- Customer independent equipment selection removed. Supervisor API no longer exposes material price fields.
- Local QA demo catalog: 4 properties, 24 room size rows, 6 special services, 10 material types, 14 products, 12 assets in 4 pools, 5 event items, 1 hourly item, 54 catalog items total. Seed maintenance/broken assets.
- Guarded local publication and four signed-price paid booking scenarios through real payment/booking services with offline Sham Cash transport. Fake transport and credentials are local to the seeder, not provider evidence. Main DatabaseSeeder calls both seeders only on the designated local MySQL QA target.
- Old independent-equipment regression fixtures adapted to linked service contract.

## Verified
- php tests/manual/cleaning_v3_inventory_seed_smoke.php on existing local MySQL, rollback-only, no replacement database. Publication validation, service-only 0.400 L / 7200 SYP, scheduled equipment 18000 SYP, unrelated visit zero equipment fee, unavailable pool rejection, 4 finalized demo bookings, 3 confirmed reservations, 3 preparing kits, V3 report inclusion. Transaction rolled back.
- PHP syntax 33/33, git diff --check with existing line-ending warnings only.
- Route discovery verified consolidated dashboard pages. Actual browser walkthrough not completed.

## Open / not release-ready
- Operational admission remains blocked by WORKER_APK_MANIFEST_UNAVAILABLE, VISIT_PAYMENT_POLICY_REVIEW_REQUIRED, CLEARED_FUNDING_SOURCE_INTEGRATION_REQUIRED, V3_COMMERCIAL_RELEASE_NOT_READY, SIGNED_APK_ROLLOUT_AND_VISIT_EXECUTION_QA_REQUIRED. Do not synthesize custody/ready/approved rows to hide these blockers.
- Dart analysis and Gradle build exceeded tool timeout; ADB reported no connected emulator. No successful mobile rebuild or runtime acceptance verified.
- Full regression suite, full fresh seed, browser acceptance, actual worker/supervisor custody, cancellation and concurrent reservation acceptance are outstanding.
- Retained existing underlying legacy endpoints and report route where still consumed by other cleaning features/tests; no new legacy compatibility branch for equipment selection. Commercial rates are sample values for local demo only.
- No commit, push, deployment, or fresh database reset.
