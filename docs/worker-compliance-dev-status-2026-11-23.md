# Worker Compliance / Anti-Bypass — Dev implementation status

**Date:** 2026-11-23  
**Branch:** `dev` only  
**Scope:** Cleaning worker Flutter app, Laravel backend/Filament, consumer/supervisor integration audit.

## Implementation verified from source

The newest `dev` baseline already contained an Android compliance coordinator and foreground service, encrypted worker location samples, expiring and session-bound ingestion, historical site matching, official-booking exclusions, quality/dwell checks, administrative review cases, reviewer permissions, two-person confirmation, and case overview statistics. None of these pre-existing features should be described as newly built by this round.

This round made these changes:

1. Backend `CleaningBookingResource`: recursively redacts private address/phone/customer/coordinates and related fields inside V2 room and appointment snapshots in worker-facing responses. Added unit regressions.
2. Worker `WorkerComplianceSampleQueue`: limits encrypted local retry samples to the backend's 15-minute acceptance window. Adjusted queue tests.
3. Worker location gate: standardizes the app title and Arabic notice branding to **ع الندهة**. iOS now checks the feature rollout state before declaring an unsupported compliance-tracking platform unavailable, so the server-disabled feature doesn't unconditionally block a supported app.
4. Worker app: removed the obsolete working-hours destination, V2 port contracts, adapters, screen/editor and tests. Then removed legacy working-hours domain use cases, endpoints, BLoC events/state, profile JSON model and unused UI widgets, while preserving the customer's appointment and billed service times. Existing unrelated Windows-generated local edits were not staged.
5. Backend compliance activation: will not enable collection unless an HTTPS privacy policy URL is configured; stops any previously active tracking lease when the approval URL is withdrawn. Added feature tests.
6. Filament: added a **read-only, permission-gated Worker Compliance Settings** page exposing collection rollout, matching, threshold and retention settings without revealing secrets or allowing silent changes. Added Arabic/English copy and access tests.
7. Backend location ingestion quality now honors the configured maximum GPS error (rather than a hard-coded 50 metres); regression tests cover the threshold boundary.
8. Existing consumer app rebooking and preferred-worker selection were inspected. Existing supervisor and customer repositories did not require modifications for the above scoped changes.

## Verified tests

- Combined compliance ingestion, matching, case review, monitoring-settings authorization, visit evaluation and planning-redaction suite: **30 passing tests (121 assertions)**.
- The monitoring-settings authorization cases independently passed **2 tests (6 assertions)** and are included in the combined total.
- Existing V2 worker location/visit privacy and operational task tests: **6 passing tests (81 assertions)**.
- Flutter access/account V2, notifications, location sample queue: **29 passing tests**.
- Flutter analyzer on affected worker modules: **no issues**. A separate global analysis surfaced an existing unrelated `curly_braces_in_flow_control_structures` info in `supervised_worker_navigation_card.dart`; it was deliberately not included in this compliance refactor.

## Release and rollout blockers — do not bypass

**The implementation is not approved or validated as unconditional 24/7 employee surveillance.** As of the later dev-pilot update, collection, matching and dashboard notifications have enabled defaults only in `local`, `development`, or `staging` environments; `production` and `testing` remain off by default. This is *not* proof of a live rollout: actual location collection still requires a published HTTPS notice, an individually enrolled worker, device permission and voluntary acceptance.

1. Independent legal/employment/privacy review of continuous location tracking outside assignments, employee rights, notice, storage/access and retention.
2. **iOS:** the current worker compliance coordinator's background tracking service is Android-specific; iOS needs its own approved design, device tests, permission disclosures and noncoercive flow. Apple's current App Review Guidelines explicitly restrict requiring system functionalities such as location services for access to app features or compensation: https://developer.apple.com/app-store/review/guidelines/. This conflicts with the requested hard gate and requires a product decision.
3. **Android:** Google Play requires background location to be essential to approved core functionality, with prominent disclosure and review; refer to https://support.google.com/googleplay/android-developer/answer/9799150. Android force-stop, OS background limits, batteries and connectivity prevent a guarantee of 24/7 data collection.
4. Real-device Android and iOS cases: permission denial, revoke, precise/approximate, air-plane mode, force-stop, reboot, battery optimization, offline recovery, job lifecycle and SOS.
5. Reviewed server configuration is the sole source of truth for monitoring, thresholds and retention. The read-only Filament settings page described above was subsequently removed on 2026-12-08; it is no longer registered or reachable. Individual voluntary pilot enrollment and authorized case review remain separate from server configuration.
6. Consumer/worker incentive features, mediated communication, and new reward or telecommunications products were intentionally not built; they remain separately scoped.
7. Full E2E acceptance of ordinary cleaning, teams, supervisor arrival, completion and renewal remains necessary before release; passing unit/feature tests does not substitute for it.

**Security rules:** No automated penalty based solely on geographic proximity; preserve worker explanation/independent review. Do not expose customer home locations or raw sample coordinates in staff summaries. Retain default-disabled flags until security, policy, platform and privacy gates are approved.

## Android debug-build verification (2026-11-23)

- Initial `flutter build apk --debug` failed at `:app:checkDebugDuplicateClasses` during `JetifyTransform` with `Java heap space` under the previous 1536 MB Gradle heap.
- Increased `android/gradle.properties` Gradle heap to 3072 MB and MaxMetaspaceSize to 768 MB; rebuilt successfully on the development computer (`assembleDebug` exit code 0).
- Artifact on the development computer: `dllni_cleaning_owner_app/build/app/outputs/flutter-apk/app-debug.apk` (173,611,436 bytes). This verifies buildability, **not** on-device GPS functionality or approval for 24/7 tracking.
- Deleted the 1.7 GB Java OOM heap dump generated by the failed build, leaving the two pre-existing unrelated Windows Flutter generated-file changes untouched.
- The final 12-case ingestion suite passed after adding a privacy notice withdrawal regression; the targeted backend compliance suite previously passed 30 tests, and these tests together establish at least 31 successful targeted backend cases after the updates.

## Latest dev-pilot continuation

- Built per-worker enrollment/revocation actions in Filament with a separate configure permission. Enrollment only offers a notice; it does not start telemetry or override the worker's choice.
- Added an explicit decline-and-continue option for additional background monitoring, a persistent start/stop control in the worker app, and an updated notice version.
- Added a dedicated Arabic public privacy page on `/legal/cleaning-worker-monitoring`. **As checked on 2026-11-23, the route returned 404 on both public project domains, so it cannot be claimed as published there yet.**
- Added rate-limited, non-sensitive operational alerts for stale location health and disabled/downgraded permissions (Filament database notifications, not FCM). The existing purge and matching commands were already scheduled by the Cleaning service provider; the new health alert command runs every 30 minutes without creating duplicate schedules.
- In-scope combined regression suite: **43 tests, 192 assertions passed** before the subsequent degraded-permission regression; then the focused updated test set of **18 tests, 74 assertions passed** with Pint clean.
- The device disconnected from ADB after initial inspection. Initially, Android 13 had background location and notification permissions denied. Do not state real-device telemetry is validated until the device is reconnected and the user grants permissions via the OS prompt.
- Safe activation runbook: `docs/worker-compliance-dev-rollout.md`.
- A clean detached checkout of worker app `dev` at commit `1cc8280` was built with `flutter build apk --debug` successfully. QA artifact on the development laptop: `D:\\my_projects\\dllni_com\\_qa_worker_compliance_dev\\build\\app\\outputs\\flutter-apk\\app-debug.apk`. The APK was **not installed on a phone**, since ADB showed no connected device after the initial inspection.

## Dashboard simplification (2026-12-08)

The read-only Worker Compliance Settings page and its route/template were retired by product decision. Global collection, matching, thresholds, retention, privacy-notice settings and rollout gates remain server-managed, unchanged. The existing per-worker pilot permission is retained because it also authorizes enrollment/revocation; worker choice, privacy safeguards, independent evidence and authorized case review are unchanged. The warnings in the release and rollout section remain applicable. See the focused regression for the retired route and navigation.

## Monitoring flag consolidation (2026-12-08)

The separate matching and reviewer notification flags were removed. Accepted samples in an authorized session trigger matching, the existing reconciliation scheduler retains its recovery role, and eligible new cases trigger authorized reviewer notifications after commit. The single deployment safety interlock, supported-platform/build checks, enrollment, worker choice, HTTPS notice, session revocation and retention rules remain in place. No worker was enrolled and no real-device telemetry was started by this change.

The case-overview widget now renders immediately without a lazy placeholder. A regression verifies its visibility to authorized administrators even when collection is disabled, and its absence for case-only reviewers. The focused compliance, navigation, translation, payment-admission and seed-scope suite passed 41 tests (3,148 assertions).

Read-only local status: collection interlock true; HTTPS notice configured false; enrolled workers 0; active leases 0; review cases 0. Reconciliation/purge are scheduled every minute, and the existing health notification task every 30 minutes; this confirms schedule registration, not a live scheduler/queue worker or production rollout. Android is the only implemented background collector. Actual monitoring remains subject to reviewed rollout and informed consent.

## Worker compliance correctness hardening (2026-12-08)

The worker app is intended for direct distribution; store publication requirements are outside this work. Existing worker consent, OS permissions, secure privacy notice, deployment safety interlock and access restrictions remain unchanged. No real worker was enrolled or monitored.

- Shared collection policy now applies the same secure configuration, supported platform/build and permission requirements to ingestion and delayed matching. Samples reported with unavailable location permission/services are rejected; health-only status updates remain possible. A replacement epoch clears previous fix/permission status. Delayed matching also refuses expired samples, withdrawn notice, unavailable permission and inactive/suspended workers.
- Mobile reporter avoids storing or sending location when permission/services are unavailable, clears pending retry storage in that case, and acknowledges rejected permission-unavailable samples. Tests use mock storage, synthetic data and no real token.
- Dashboard health statistics exclude expired, revoked, unsupported-build/platform, outdated-notice and suspended sessions from healthy contact. Counts use grouped health metadata rather than raw locations. Missing contact or permission is not evidence of misconduct.
- Backend focused regression: 43 passed (3182 assertions), 33.94s. Final targeted widget regression after version/platform aggregation change: 7 passed (39 assertions), 15.81s; overlapping tests are not additive. Flutter location reporter analysis: no issues. Existing queue and booking-location tests: 7 passed. New permission-withdrawal tests: 2 passed.
- Flutter package resolution was restored using cached dependencies; pubspec.lock differs from HEAD and requires dependency review before release. No deliberate dependency upgrade is part of this change.
- Remaining: real-device lifecycle and authenticated visual acceptance, production-like concurrent revocation checks, and verification of actual scheduler execution. The existing local privacy-notice and rollout prerequisites are not overridden. No production activation, deployment, commit or push. The requested unconditional monitoring of all workers has not been implemented.
