# Meilisearch local integration — synchronization and regression evidence

Date: 2026-12-01. Local development only. Production deployment remains prohibited by the experimental environment guard.

## Implemented

- Shared MeilisearchCatalogGateway, MeilisearchCatalogProjection and MeilisearchCatalogReconciler; existing Laravel service entry points and restaurant meal index job reused.
- Command: search:catalog-reconcile [kind] [--apply] [--allow-empty]. Dry run by default; explicit isolated poc_ indexes, local database guard, complete source snapshot, file-backed per-index lock, idempotent replacement, stale-ID recheck and confirmed asynchronous task completion.
- Schedule: every five minutes, only when both the local adapter and synchronization are explicitly enabled. No scheduler was started or permanent environment flag changed during this experiment.
- Canonical projection: restaurants (cuisine slugs as arrays), restaurant meals (existing RestaurantMealIndexDocument, effective preparation time), supermarket stores and supermarket products.
- Reapply store ownership, category, price, availability, rating and featured constraints when hydrating relevant supermarket search results from MySQL; protects both providers against stale index data.
- Store detail: fixed Support Collection modelKeys exception by using pluck('id')->all(). Existing public customer resource intentionally omits merchant-only relations (commit c44cf482); regression now asserts the public fields and absence of merchant-only fields. No private response fields added.

## Verified

### Isolated reconciliation

20/20 live integration checks passed on 686 actual local MySQL-derived records:
8 restaurants, 241 meals, 4 stores, 433 products. Exact ID parity, idempotence, dry-run protection, update repair, stale-record removal, restaurant job compatibility, cuisine and preparation-time filters, and non-POC write guard.
Evidence: reports/reconcile-evidence.json. Four isolated reconciliation indexes were used. No SQL business data was mutated.

### Canonical hybrid integration

The four original POC indexes were updated to use the canonical projection after preserving the previous Rust benchmark evidence. Added effective_preparation_time to meal filter settings, and adjusted the restaurant embedding template to use cuisine names. Native E5-small remained enabled. Local search and write keys are scoped to these four indexes; credentials are not part of this report.

Live canonical reconciliation: 8 restaurants and 241 meals updated; 4 stores and 433 products unchanged; no stale deletions. All four ID parity checks and second dry-run idempotence checks passed.
Search acceptance: 76/79, all 79 returned successfully, no filter violations and both original negative cases passed. Groups: exact 52/52, prefix 4/4, typo 4/4, normalization 3/3, synonyms 3/3, cross-language 2/3, semantic 3/5, filters 3/3, negatives 2/2.
Observed P95 391.082 ms for this single sequential verification pass immediately following reconciliation. This is not directly comparable to the warmed Rust engine benchmark; investigate the latency difference and repeat warm/cold end-to-end measurements.
Evidence: reports/canonical-hybrid-evidence.json.

### Direct-network Rust benchmark

Before changing the original POC projection, five rounds x 79 cases per engine, 25 concurrent workers:
- Existing hybrid: 395/395 requests, P50 1044.55 ms, P95 4067.10 ms.
- Meilisearch keyword: 395/395 requests, P50 11.48 ms, P95 31.93 ms.
- Meilisearch hybrid: 395/395 requests, P50 307.58 ms, P95 369.74 ms.
- 1,185 total measured requests, zero errors. Raw files results-direct-{baseline,keyword,hybrid}-25.tsv; matching CSV summaries.
- The previous host-network failures did not recur in this run. Root cause is not proven; small catalog, local Docker resource limits and one short load test are not production-scale acceptance.

### Laravel regression

77 tests passed, 282 assertions, zero failures/errors. Executed ten search/product/store/indexing test files with SQLite :memory: and explicit flags preventing external search indexing. Includes eight new integration/contract regression tests (22 assertions) exercised against simulated provider responses, not live provider HTTP. Legacy behavior remains the default.
The first broader run exposed local meal-index configuration leaking into tests and the pre-existing store-detail crash. Fixed the regression runner configuration and controller; corrected the outdated test according to git history, not by re-exposing private data.
Evidence: reports/search-regression.xml and reports/search-regression.log; run-search-regressions.ps1.

## Safe local reproduction

From qa/search-meilisearch-poc:
1. Ensure the existing local backend/catalog, Docker and native E5 model cache are ready per README.
2. For isolated keyword synchronization tests, run provision-reconcile.ps1, then php verify-reconcile.php. This creates four disposable derived test indexes and scoped keys.
3. For canonical hybrid verification, run prepare-canonical-hybrid.ps1, then php verify-canonical-hybrid.php. This updates only the four original poc_ indexes; raw historical benchmark evidence is retained. Do not reimport the old POC snapshots unless intentionally repeating the original benchmark.
4. Run run-search-regressions.ps1.
5. The credentials in reports/.reconcile-keys.json and reports/.canonical-hybrid-keys.json are local, expiring, scoped; do not print or commit them.

Manual local reconciliation requires explicit MEILI_CATALOG_ENABLED=true, the loopback Meilisearch URL, scoped search and write keys, and the intended poc_ index UIDs. MEILI_CATALOG_SYNC_ENABLED defaults to false; only enable it when a local scheduler is intentionally running. Existing restaurant meal indexing still uses its existing DALLELNI_MEAL_INDEX_ENABLED setting. The new provider stays disabled by default.

## Remaining acceptance gates

- Independent relevance corpus with judged semantic and negative queries; current 0.92 vector gate tuned on exploratory data only. Actual catalog has no verified standard-format barcode; isolated barcode checks passed previously.
- Full live customer API and mobile journeys with real engine, including pagination and popular-search behavior; current live checks are service/index level, while API regressions use provider fakes.
- Repeated warm/cold and sustained load on a production-like dataset; compare the new canonical projection, including Laravel hydration latency and peak resources. Evaluate E5-large (or approve E5-small).
- Verify scheduler execution and reconciliation behavior under concurrent real catalog mutations, failure/retry, and larger catalogs. The current complete snapshot is local prototype logic, not a proven large-scale production synchronizer.
- VPS staging, resource/security readiness, rollback and cutover approval; remove legacy provider only after these gates pass.

No production VPS changes, repository push, permanent provider activation, MySQL business-data changes, or legacy service removal. Unrelated working-tree changes remain untouched. Current local implementation is a verified integration prototype, not production-ready.
