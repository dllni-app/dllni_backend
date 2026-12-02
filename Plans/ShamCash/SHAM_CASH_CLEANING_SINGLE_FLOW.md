# Cleaning single-flow consolidation

## Decision D-13

The user requires one cleaning flow without environment-driven selection between legacy and V3. New cleaning work uses the published V3 catalog, signed price, verified Sham Cash collection, booking creation, and the existing operational admission workflow. Recurring days remain independent bookings and hourly work remains fixed prepaid duration. Provider unavailability must not reopen cash checkout.

## Implementation

- All deployed cleaning version and rollout values are fixed in config/cleaning_v3_catalog.php; the old environment keys cannot select a contract. Cleaning mandatory collection is fixed in config/shamcash.php. Historical contract config keys are still available for explicitly constructed isolated test fixtures; they are not external deployment switches. QA fixture signing and environment-driven publication digest are disabled in the deployment configuration. The database publication pointer, immutable published digest, permissions and published pricing validation remain authoritative.
- Keep treasury provider identity and public key as environment-specific trust configuration. Do not remove APP_KEY, provider authentication, provider availability, checkout/refund/reconciliation controls, or real readiness/funding requirements. Commerce rollout remains outside this decision.
- Every existing customer property, schedule, occasion, hourly, template and older V2 route uses the same V3 screen. Route compatibility adapters preserve the existing navigation identifiers but contain no separate booking implementation. The old direct cleaning POST methods reject locally irrespective of the commerce build flag. The active V3 screen accepts only electronic quotes, uses shared PendingPaymentsScreen review and recovers the exact paid receipt. The historical confirmation journal can still resolve already accepted records by read-only status lookup; it cannot retry an unpaid placement.
- Customer V3 revisions and live extensions use the existing verified electronic-payment route, without compile-time cleaning feature switches. Historical server data, completed booking reads, prior financial records and worker/supervisor operational history remain unchanged.
- Property-only template inputs retain compatible property/room values, not old notes or worker/time choices, consistent with the existing CATALOG_PRICING_AND_SERVICE_RETIREMENT_CLOSURE.md decision.
- The local preparation/build scripts no longer emit retired cleaning environment flags or the old ENABLE_CLEANING_V3_RENDERER define. Retired values have been removed from the local .env without printing credentials. The actual deployment environment and database are unchanged.

## Deployment

Remove obsolete CLEANING_V3_* rollout flags, CLEANING_V3_APPROVED_PUBLICATION_DIGEST, CLEANING_V3_QA_SIGNING_KEY and SHAM_CASH_CLEANING_REQUIRED. Keep CLEANING_V3_TREASURY_PROVIDER and CLEANING_V3_TREASURY_PUBLIC_KEY. Existing obsolete env lines are ignored once new code and fresh configuration cache are loaded. Run the standard migration/deployment procedure and rebuild Laravel configuration cache. Publish a valid reviewed catalog in the target database. Build the customer client without ENABLE_CLEANING_V3_RENDERER; cleaning always enters V3 regardless of SHAM_CASH_CUSTOMER_UI (the latter still controls commerce behavior).

Important: New cleaning bookings fail closed while sandbox credentials/host/checkout are unavailable. This change does not implement live provider transport or certify financial release readiness. Do not bypass the existing commercial-readiness, independent treasury clearance, or operational funding checks. Provider activation and device/browser acceptance remain separate.

## Verification

- Isolated SQLite focused backend regression: 9 passed, 368 assertions, including conflicting old environment values, checkout pause with payment mandatory, recurring receipt creation and prepaid hourly extension/compensation. Evidence: storage/logs/cleaning_single_flow_backend.log.
- Scoped PHP lint, Git whitespace checks, targeted Rider build passed; Rider has limited build diagnostics.
- Final Flutter scoped analysis: exit 0, no errors/warnings. Without any cleaning or payment build flag the focused suite passed 47 tests, one existing commerce-only skip (storage/logs/cleaning_single_flow_flutter3.log). With the separate commerce payment flag enabled, all 18 neighboring cutover, material, property and workload tests passed (storage/logs/cleaning_single_flow_neighbors3.log). Six cleaning guard/route tests overlap the two suites. Initial failures were obsolete fallback constructor calls, property-only template expectations and workload fixtures that failed to explicitly select and echo the worker count; updated tests retain the documented validation and stale-response safeguards.
- Scope limitation: the older backend fixture branches and historical-operation code remain for compatibility and legacy test data. They cannot be selected through deployed environment settings. The full legacy regression suite has not been migrated/reexecuted. No emulator, real provider request, configured database mutation, production deployment, commit or push.
