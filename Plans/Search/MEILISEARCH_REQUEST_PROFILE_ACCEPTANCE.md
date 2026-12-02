# Meilisearch request profiling, multi-catalog optimization and Flutter acceptance

Date: 2026-12-01. Local-only continuation of MEILISEARCH_RELIABILITY_ACCEPTANCE.md. Production migration remains unapproved.

## Request profiling

profile-v2-requests.php uses the actual Laravel HTTP kernel, real local MySQL and live Meilisearch; one console bootstrap, warm-up of each case/mode, then three measured rounds over eight scenarios per mode (48 requests). Alternates provider order, measures SQL query events and outgoing provider HTTP middleware timing separately, blocks non-lab HTTP, rolls back the local database transaction. Remaining wall time includes framework, hydration, model/resource serialization and other overhead. No bindings, keys or complete response bodies stored.

Initial profile: 48/48 responses HTTP 200. Combined restaurant and dish search median wall 34.91 ms SQL versus 57.83 ms indexed; SQL execution 15.23 ms versus 9.37 ms; two indexed-provider calls totaling 22.74 ms. The small catalog SQL path is already fast; HTTP overhead exceeds SQL saving. Bootstrap 1955.85 ms for the initial CLI process, not included in measured request medians.

## Implemented

- Generalized the existing keyed supermarket multi-search implementation in MeilisearchCatalogGateway into searchMany; existing batchSearch delegates to it.
- Cross-index requests keep independent ranking lists (no federated merging); validates keyed inputs, response count, index order and hit shape; returns null on failure so caller preserves existing fallback behavior.
- RestaurantV2CatalogService uses one multi-search request for restaurant-only or combined search; dish-only search retains one direct request. Existing keyword mode, candidate window, filter semantics, smart intent, eligibility, current prices, explicit sorts, pagination and public resource contract preserved. No model, synonym, relevance threshold or provider activation change.
- Six new automated tests in MeilisearchMultiCatalogTest.php, plus updated V2 test asserting the one-request contract. Preserved all existing assertions about SQL eligibility and ranking.

## Live verification

verify-v2-live-multi.php: 10/10 existing V2 live checks passed with actual native Meilisearch and MySQL, including one /multi-search call for combined and negative cases. verify-multi-product-batch.php: 6/6 real checks passed, keyed result order, individual-search parity including empty input, positive hits and duplicate key rejection.

Repeated request profile: 48/48 HTTP 200. All 48 matching before/after rows retained exactly the same ordered result IDs. Median timings (ms):

| Case | SQL before | Meili before | SQL after | Meili after |
|---|---:|---:|---:|---:|
| dish page 1 | 22.47 | 36.67 | 17.04 | 35.93 |
| dish page 2 | 18.85 | 21.11 | 17.29 | 19.70 |
| combined | 34.91 | 57.83 | 31.34 | 47.99 |
| restaurant only | 15.39 | 30.35 | 16.19 | 16.27 |
| merchant scope | 24.53 | 42.69 | 15.00 | 19.98 |
| negative | 11.48 | 26.53 | 9.26 | 13.08 |
| taxonomy-only | 16.68 | 22.44 | 15.45 | 15.75 |
| browse | 17.48 | 18.97 | 16.74 | 16.99 |

Combined provider requests 2 -> 1; restaurant-only provider requests 2 -> 1; dish-only unchanged. Combined median wall improved by ~17%, but still slower than SQL in the new profile. Restaurant-only was approximately at SQL parity in the new run. Only three rounds per case, timing variability also affects controls, so differences cannot all be attributed to the refactor. Initial and repeat CLI bootstrap differed substantially (1955.85 vs 915.01 ms). Not production throughput or full external HTTP load.

Evidence: reports/v2-request-profile-before-multi.json, v2-request-profile.json, v2-live-multi-evidence.json, multi-product-batch-evidence.json; scripts profile-v2-requests.php, verify-v2-live-multi.php, verify-multi-product-batch.php.

## Backend and Flutter regression

Targeted backend suite: 99 tests, 399 assertions, zero failures/errors; runner updated to include multi-catalog tests. 11 focused tests (40 assertions) passed covering V2 and multi-catalog behavior. Provider unit/feature fakes are supplemented with live evidence above.

Existing Flutter search tests executed with flutter test --no-pub --concurrency=1 --reporter expanded:
- restaurant_v2_search_filter_test.dart: 2
- restaurant_v2_search_race_test.dart: 8
- restaurant_ai_search_ui_test.dart: 3
- supermarket_v2_search_test.dart: 2
15/15 passed, including stale responses, pagination and retry, food category, filter sheet, reduced motion and AI search UI. No Flutter application source changes needed. These are automated Flutter tests, not a device or real-network app acceptance run. adb devices -l returned no connected devices; no emulator started because available memory is limited.

## Current blockers and release decision

SSH root@93.127.214.233 using batch mode again rejected authentication (publickey,password). No server resource verification or writes. Local free physical RAM was 2.13 GiB at the start; existing services retained. Larger model still untested. Catalog canonical meal projection already includes reviewed food-category aliases, name_ar/name_en, slug and product tags; do not invent a parallel synonym store based on observed tests. Earlier broader relevance findings still apply: hybrid positive acceptance 30/46 vs existing 39/46. Do not cut over based on the fast raw-engine tests.

Remaining gates: appropriately sized isolated larger-model evaluation, independently judged relevance corpus, real mobile device acceptance, concurrent MySQL catalog writes and longer scheduled cycles, production-like catalog scale and PHP workers, VPS staging and rollback verification. Native Rust engine remains promising but no end-to-end speed benefit demonstrated for combined V2 on this small catalog.

No production changes, commit/push, permanent flags or scheduler activation, legacy service removal, or persistent business-data mutation. Unrelated backend and Flutter changes preserved. Meilisearch healthy and not OOM killed at final check.
