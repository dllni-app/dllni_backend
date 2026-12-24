# Security dependency updates — 2026-12-24 (dev)

Scope: backend dependency manifests only. No migrations, no production/main deployment, no optional extensions or agents. Remote Desktop Commander used.

## Original five GitHub Dependabot alerts
- ws — GHSA-37g9-w4hg-h9qr; updated to 8.23.0 (npm override).
- nesbot/carbon — two alerts, updated from 3.15.1 to 3.16.1.
- npm-check-updates — two alerts in package.json / package-lock.json, updated to 23.1.1.

## Additional findings repaired
- Filament actions issues (hidden pivot attributes, mounted action authorization, formula injection) — upgraded to 5.12.7.
- Vite RCE vulnerability — upgraded to 8.3.7.
- Laravel MCP SSRF — upgraded to 1.4.0.
- Laravel Pint arbitrary file write — upgraded to 1.33.0.
- Spatie Laravel Medialibrary arbitrary file read/deletion — upgraded to 11.25.3.

## Remaining known security problem — NOT FIXED
- openspout/openspout (high, PKSA-fzw3-cjhk-3239): crafted ODS/XLSX may consume unbounded memory. Current Composer dependencies `filament/actions ^4.23` and `rap2hpoutre/fast-excel ^4.24` **require OpenSpout 4.x**; advisory affects these versions. Composer itself refused an attempted update to tagged v4.33.1 due to advisory blocking. Do not bypass advisory policy or claim all vulnerabilities resolved. Review upstream upgrade / replacing dependent import/export features or safe input bounding before production use. Existing resolved lock uses openspout 4.x-dev.

## Additional compatibility note
- Local PHP is 8.4.26, while composer.json requires ^8.4.28. Composer update ran with --ignore-platform-req=php; local `composer check-platform-reqs --no-dev` fails on PHP. Deploy on a server satisfying PHP requirements and confirm Composer install without overrides. No server changes made.
- symplify/rule-doc-generator-contracts is marked abandoned (non-vulnerability warning).
- Composer dependency update pulled a wider transitive set, including Laravel 12.78.0. Validate all admin/panel workflows in staging before production.

## Verified
- npm audit --package-lock-only: 0 vulnerabilities.
- composer audit --locked: 1 known high vulnerability (OpenSpout), above.
- npm ci --ignore-scripts: succeeded.
- npm run build: succeeded (vite 8.3.7).
- php artisan test tests/Feature/Cleaning/CleaningV3AdminCashPublicationTest.php: 33 passed, 1534 assertions.
- composer validate: valid.
- git diff --check: passed.

## Rollout
- Target only dev; no push to main. Review Dependabot alerts after GitHub ingests the new lockfiles.
- Do not enable exposed spreadsheet uploads until OpenSpout is addressed or imports are restricted.
- Preserve all current payments flags and release processes.
