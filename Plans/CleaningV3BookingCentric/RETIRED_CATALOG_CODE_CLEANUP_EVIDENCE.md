# Retired catalog code cleanup

## Changes
- Deleted all ten files of the retired CleaningService Filament resource, including CRUD pages, pricing relation manager, schemas, table and stats widget. No route remains under admin/cleaning-catalog/cleaning-services.
- Removed old occasion-card reads/fallback from home content: CleaningEventType is the sole authoritative runtime source. Removed obsolete contentCode/imageUrl fields in the property/occasion API and mobile model, old image handling from the home-type model/seeder, and old occasion seeder entries.
- Excluded former occasion records from the V3 property-source chooser and draft validation. Historical DB data and applied migrations were not destructively removed.
- Removed unused bundled category/room icon helpers, obsolete property/occasion widget arguments, old image route argument and duplicated suite-config request in the mobile landing screen. Backend iconUrl and event fields are the only rendering inputs there.
- Active dependencies intentionally not removed: CleaningService API remains used by service schedule and V2 booking screens for special-service retrieval; V3 catalog version data/validation/publication are live dependencies of quote, booking creation and tariff/operational admission. The hidden authorized catalog publication UI is not yet replaced. These are not verified dead code. Removing them requires migration of active consumers, not deletion alone.

## Evidence
- 12 backend tests / 95 assertions passed in final targeted suite. Additional source rejection regression passed (1 test / 3 assertions). Total 13 tests / 98 assertions.
- Route list confirms removed legacy admin service routes. Backend and mobile git diff --check passed. Dart format succeeded.
- Targeted Flutter run timed out after loading tests; final acceptance remains unverified. No full application or emulator regression.
- Changes local on dev; no commit, push, deploy or database reset.
