# Catalog pricing and retired generic-service closure

## Implemented

- Removed the standalone Filament catalog-version resource and its list, create, edit and relation-manager routes. The existing booking-definitions resource exposes price preparation and review through an embedded pricing editor. Existing commercial publication, fingerprint, readiness, permission and immutable snapshot rules remain in use. Pricing review requires access to the existing booking-definitions workspace as well as the dedicated catalog permissions.
- Removed generic CleaningService/ServicePricing models, ServiceCategory, old seeders and remaining runtime relationships. Current special-service definitions and V3 signed price snapshots remain active; they are not retired structures.
- Migration `2026_11_29_000002_retire_generic_cleaning_service_catalog.php` preserves historical booked service lines in booking/event snapshots before removing `cleaning_booking_service`, `event_booking_service`, `service_pricing` and `cleaning_services`. It deliberately refuses to run if a V3 catalog item references the retired generic source. This is a forward-only migration; back up data before deploying elsewhere.
- Applied and verified the migration in local MySQL `alnadha_worker_test`: four tables absent, one existing cleaning service line preserved, zero event service lines, booking counts and booked totals unchanged. No production migration or commercial publication was performed.
- Corrected specialist-service button overflow, gave dirtiness controls stable test keys and placed material requirements before supplier choice. Updated obsolete widget expectations for explicit customer choices, property-only templates, actual dialog labels and service action icons. Added a negative test for advancing without explicit appointment choices. No implicit booking defaults or consent restoration were introduced.

## Evidence

All logs are under `qa/cleaning-v3/evidence/admin-dashboard/`.

| Log | Result |
| --- | --- |
| `integrated-pricing-ui-tests.log` | 8 passed, 59 assertions |
| `retired-service-schema-regression.log` | 11 passed, 104 assertions |
| `retired-service-migration-test.log` | 2 passed, 11 assertions |
| `booking-screen-final-regression.log` | 42 passed, 1 skipped; only the newly added test failed on a hyphen versus em dash expectation |
| `booking-screen-explicit-choice-test.log` | The corrected new test passed (1 passed); all 43 distinct executed Flutter tests now have passing evidence, with one existing skip |

## Remaining verification blocker

Android emulator `Dllni_User_RoomPeriods_QA_API35` exited before ADB registration on normal, software-GPU and reduced-memory headless attempts. Available host RAM was very limited (approximately 1.5 GB after the Flutter runner exited; much less during testing). Even the 1024 MB headless startup exited; the exact emulator process failure was not established. No updated APK was installed and no live emulator interaction was verified. Preserve unrelated applications and existing AVD data; free sufficient host resources and restore emulator connectivity before device-level acceptance. Evidence: `retired-service-emulator-out.log`, `retired-service-emulator-err.log`, `retired-service-emulator-low-memory-out.log`, `retired-service-emulator-low-memory-err.log`.

Changes remain local on `dev`, not committed or pushed. Existing unrelated working changes were preserved. A fresh production deployment and physical/emulated device acceptance are not certified by these tests.
