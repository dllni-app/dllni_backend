# Direct special-service catalog and retired service cleanup continuation

## Implemented
- Confirmed previous Flutter verification completed: 11 tests passed.
- New sole discovery route GET /api/v1/cleaning/special-services reads CleaningSpecialService directly. Removed the generic cleaning-services CRUD and nested pricing CRUD routes, fourteen exclusively associated PHP classes/traits, and filter traits from the surviving models. No alias or compatibility route.
- Migrated both active customer booking screens to the direct route. Removed unused ClMainBloc event, state, handler and injection dependency. Updated all affected test constructors and transport fixture, and verified direct mobile transport request without category discriminator.
- Removed ignored serviceIds argument from pricing/size estimation and snapshot input, adjusted known callers, and prohibited the retired parameter in both estimate requests consistently with store/update. Existing regular/deep pricing and financial calculations unchanged.
- Updated current API documents. Customer app and backend must be deployed together.
- No destructive database operations. Existing CleaningService and ServicePricing records/models not fully retired; CleaningService is referenced by booking history and V3 source validation. The hidden V3 catalog version UI remains the only existing administrative tariff authoring/publication path. V3 quote/archive/admission snapshots are live dependencies, not dead code. Do not delete these until the current canonical catalog replaces the active publication pathway with equivalent authorization and immutable pricing guarantees.

## Verification
- Direct catalog backend regression: 14 passed / 97 assertions.
- Expanded estimation/pricing regression: 26 passed, 4 failed (370 assertions across run). Both retired service selection rejection and unchanged regular/deep pricing tests passed. All 11 admin pricing regression tests passed.
- Reproduced all four failures with the HEAD estimation class loaded via auto_prepend_file, using the same current test environment: same null distance vs 11.119, null distance vs 0, provisional boolean, 6000 vs 6600 event total. This isolates the failures from the removed estimation argument. Temporary baseline PHP file removed.
- Expanded Flutter: 18 passed, 24 failed, 1 skipped. New direct special-service transport test passed. Most failures concern existing booking step/layout expectations; causal baseline not established. Further UI verification is required, not a completed release.
- Route list confirms one direct special-services route and zero former cleaning-services routes. Backend and customer git diff --check passed. No commit, push, deployment, database reset or publication.
