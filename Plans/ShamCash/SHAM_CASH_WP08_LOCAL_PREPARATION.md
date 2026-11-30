# WP-08 — Local preparation, not acceptance

2026-11-30. User approved local tariff publication, APK builds and official sandbox configuration preparation, explicitly excluding emulator startup and real testing.

## Local database and catalog

- Verified existing local MySQL 8.4.7 on 127.0.0.1:3306, database alnadha_worker_test, server identity equal to development host. Guarded preparation scripts refuse non-local and cached configurations.
- Backup completed before any migration: storage/app/private/wp08-preparation/local-before-payment-migrations-20261130-023636.sql (5,405,730 bytes; SHA-256 cd89ea9bb02ff7d3352978251a6881f1fcf7aab79dbc4bebe10434bbb0fafb41). Private storage and .env are Git-ignored. Backup completion marker checked; restoration has not been rehearsed.
- Applied exactly nine pending payment migrations, 2026_11_29_180000 through 180700 and 2026_11_30_040000. Migration batch 2 complete, exit 0. No reset or broad seeding. Existing 93 cleaning bookings and 47 sessions preserved; zero customer payment checkouts and zero cleaning quotes.
- Used the existing local review draft and the existing publication service under the sole active local administrator. Published catalog 1, key a1aad1a0-0000-4000-8000-000000000004, 34 items, verified digest 05e38eeedb01d8fe67de58ebd266460c5d42dfc29573ae2d26406d2641a18ca1. Published hourly.worker references existing full_booked_time policy 1. Test-only tariff 400.00 SYP per worker-hour (existing 200.00 SYP half-hour rate doubled); actual commercial tariff approval remains outside this local preparation.
- Switched this local environment from unused QA fixture mode to normal signed published catalog; verified no QA catalog, quotes or payment history existed before changing mode. Enabled independent daily bookings locally. Existing provider flags remain false.

## Provider preparation

- Seven sandbox configuration keys exist in the local .env; all seven are currently empty. No official credentials available. Do not use mock credentials for provider testing.
- Telescope disabled locally because provider requests otherwise refuse to send to protect sensitive records. All six payment activation flags remain false.
- Provider-authorized public HTTPS addresses required for POST /api/webhooks/shamcash and GET /payments/shamcash/return; local loopback is not a provider callback address.
- The provider's agent key and Base64 32-byte encryption key must be entered directly into local secret configuration, together with the provider-authorized sandbox API BaseUrl/API host/payment host/callback/return. No keys in source, APKs, logs or ledger. No actual provider request made.

## APK builds

- Local endpoint for Android testing: http://10.0.2.2:8000. Existing backend listener on port 8000. Supermarket owner now uses the same API_BASE_URL compile-time override as the other clients (production fallback unchanged).
- Customer build enables SHAM_CASH_CUSTOMER_UI and ENABLE_CLEANING_V3_RENDERER. Delivery driver uses explicit /api/v1 and /api/v1/delivery/driver endpoints. Build-only runner wp08_prepare_builds.ps1 compiles all six Android debug APKs sequentially; does not install, launch or start an emulator. Limited Gradle memory/worker settings are scoped to the build process.
- Initial runner treated a native Gradle warning as terminating in Windows PowerShell; corrected to use a native process and real exit status. Customer APK rebuilt successfully, exit 0, 230,223,335 bytes, SHA-256 A443F0799531463C4922961D3BB0F06C7C28BBB290D91C9A6FC197838A214C81, Android APK signature verified. Source: storage/logs/wp08-builds-20261130-preparation2/manifest.json.
- Other APKs require their own successful build results and fresh artifact evidence. The local build runner records actual progress and hashes in the manifest; a queued or running item is not a verified build.

## Remaining gates

Official sandbox credential issuance, callback/return authorization, all APK build results, then separately authorized local device/browser/provider/MySQL acceptance. Production activation, deployment, commits, pushes and real payment testing excluded. No emulator command executed.
