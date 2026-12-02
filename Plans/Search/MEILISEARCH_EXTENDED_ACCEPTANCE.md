# Meilisearch extended local acceptance and decision evidence

Date: 2026-12-01. Scope: local development experiment only. Production cutover is not approved. See MEILISEARCH_LOCAL_INTEGRATION.md / INTEGRATION_PROGRESS.md for prior evidence.

## 1. Held-out exploratory relevance

Frozen before executing this suite: 62 new queries, 46 positive and 16 negative, all four catalogs. Labels were authored from the catalog names before retrieval, not independently judged by customers. No skipped labels. Positive acceptance = expected ID in top five; negative acceptance = no hits; active/available filter must be respected. Negatives were checked against product/business names, not independently verified across every description. The current threshold was not retuned for this evaluation.

| Group | Cases | Existing hybrid | Meili keyword | Meili hybrid .3 + .92 vector gate |
|---|---:|---:|---:|---:|
| Prefix | 6 | 6 | 3 | 4 |
| Typo | 7 | 7 | 5 | 7 |
| Normalization | 5 | 5 | 5 | 5 |
| Dialect | 7 | 6 | 1 | 5 |
| Cross-language | 8 | 8 | 5 | 4 |
| Semantic | 13 | 7 | 0 | 5 |
| Negative | 16 | 0 | 16 | 6 |
| Total | 62 | 39 | 35 | 36 |
| Positive only | 46 | 39 | 19 | 30 |

Sequential warmed service timings (PHP service + local network, one pass, excludes warmup): legacy P50 84.793 / P95 125.573 ms; keyword P50 3.332 / P95 16.726 ms; hybrid P50 25.559 / P95 47.327 ms. 186/186 requests successful, zero filter violations.

This contradicts the early 79-case suggestion of parity on broader relevance. Native hybrid E5-small is not yet a demonstrated semantic replacement. Keyword is fast and rejects negative cases, but misses many intended results. Do not approve production cutover or remove legacy search on these numbers. Some negative false positives concern unrelated product categories; exact store query also returned all four stores in a live endpoint check.

Evidence: reports/heldout-cases.json, heldout-results.json; build-heldout-cases.php, verify-heldout.php.

## 2. E5 query-prefix and ranking diagnostics

Model card: https://huggingface.co/intfloat/multilingual-e5-small (asymmetric retrieval expects query: and passage: prefixes; cosine similarity often concentrates at high values).
Engine explanation: https://www.meilisearch.com/blog/fixing-hybrid-search (lexical and vector scores need calibration; distribution transformations are supported).
The current native document projection uses passage: prefixes. Direct semantic-only diagnostic used q with and without query: prefix, semanticRatio=1, 20 retrieved candidates, same 62 diagnostic queries. Compared raw native vector similarity and offline lexical-first/merge strategies using recorded keyword hits. This is exploratory follow-up, not independent validation; no provider or threshold change was applied.

| Semantic-only setting | Positive /46 | Negative /16 |
|---|---:|---:|
| Unprefixed, no gate | 34 | 0 |
| Query prefix, no gate | 35 | 0 |
| Unprefixed, .92 gate | 26 | 6 |
| Query prefix, .92 gate | 20 | 11 |
| Query prefix, .94 gate | 5 | 16 |

Raising a universal threshold trades relevance for rejection, and prefix alone does not close the gap. Query-prefix and keyword-first combinations were not sufficient to match baseline positive acceptance. Current local search settings have prefix indexing enabled, default typo tolerance, no configured synonyms or stopwords. Raw lexical prefix inspection showed actual misses or partial word matches for some Arabic prefixes. Keep original configuration until independent test evidence supports a replacement. Larger model not cached: local Docker cache contains E5-small only (471 MB); experiment 2 GiB cap, Docker Desktop 5.788 GiB shared with existing search services. Do not infer larger-model viability from these measurements.

Evidence: reports/e5-prefix-diagnostics.json and lexical-prefix-diagnostics.json; test-e5-prefix.php, inspect-lexical-prefix.ps1.

## 3. Actual Laravel HTTP kernel verification and repair

In-process HTTP kernel with real local MySQL and live Meilisearch; outgoing HTTP restricted to loopback lab. Customer search analytics writes wrapped in transaction and rolled back. This is real controller/validation/hydration integration, not external mobile or HTTP-transport E2E.

Initial 12/14 acceptance: supermarket products and restaurant meal pagination reported total=2 on page 1 and total=4 on page 2 (perPage=2), incorrectly indicating no next page. Cause: candidate query top_k grew with page number.

Fixed the common bounded candidate-window behavior across five semantic pagination entry points:
- Modules/Resturants/app/Http/Controllers/API/RestaurantSearchController.php
- Modules/Supermarket/app/Http/Controllers/API/SmProductController.php
- Modules/User/app/Http/Controllers/API/SmProductsSearchController.php
- Modules/User/app/Http/Controllers/API/SmStoresIndexController.php
- Modules/User/app/Services/UserRestaurantProductsSearchService.php
- Shared default: App/Services/Search/CatalogSearchWindow.php, DEFAULT_LIMIT=100.

This applies to both providers. Explicit top_k requests retain existing behavior. The resulting paginator total represents the hydrated bounded candidate set, not an unlimited count of all possible results. Fetching up to 100 candidates increases potential work per request relative to old defaults; sustained end-to-end performance and higher-rank relevance need checking. No public endpoint or schema change.

Retest 14/14: real product, meal and store provider calls; stable page metadata and no overlap; filtered product and meal scope SQL invariants; two no-result checks; popular-search contract; SQL restaurant discovery and rolled-back analytics. All tested endpoints returned 200, including V2 route. First failed evidence preserved.

Important scope gap: GET /api/v1/user/restaurants/discover and GET /api/v2/user/restaurants/search use SQL, with zero Meilisearch provider calls. The Flutter restaurant_v2_remote_data_source.dart explicitly calls /api/v2/user/restaurants/search. Therefore the current mobile V2 restaurant search journey has not migrated. Future integration must retain canonical eligibility, food taxonomy, restaurant and dish scopes, explicit filters, sorting and pagination; do not indiscriminately replace SQL logic. Live smart-search paid intent provider and actual mobile journey not executed.

Evidence: reports/live-api-kernel-before-pagination-fix.json, live-api-kernel-evidence.json; verify-live-api-kernel.php.

## 4. Regression evidence

New CatalogPaginationWindowTest.php: 6/6 tests, 60 assertions, provider fakes respect candidate limits, verify product and meal pagination for both engines and explicit top_k behavior. Expanded targeted suite: 83 tests, 342 assertions, no failures/errors. Tests use SQLite :memory: and disable external indexing. All five changed PHP files passed syntax checks.
Evidence: reports/search-regression.xml; run-search-regressions.ps1.

## 5. Canonical warmed Rust and cold restart

Same original 79 queries and current canonical projection, direct Docker network, three rounds per engine, one worker, 237 requests each. Raw prior evidence preserved.

| Engine | P50 ms | P95 ms | Requests / errors |
|---|---:|---:|---:|
| Existing hybrid | 66.72 | 84.54 | 237 / 0 |
| Meili keyword | 1.38 | 2.22 | 237 / 0 |
| Meili hybrid | 17.88 | 21.51 | 237 / 0 |

711 requests successful, zero observed filter violations. This measures raw engine requests (top 5), not the new 100-candidate Laravel pagination.
Evidence: rust/data/results-canonical-warm-*-1.tsv and reports/results-canonical-warm-*-1-summary.csv; run-canonical-benchmark.ps1.

Controlled restart of only dllni-search-poc-meilisearch-1 verified Compose project ownership. Health available after 642.78 ms; first hybrid request 1471.89 ms wall, 1465 ms reported processing. Three repeated same supermarket queries 1.95-2.51 ms; other catalog queries 15.47-22.28 ms, 16 successful requests in total. Container running, OOMKilled=false. This is one restart sample, not production cold-start distribution. Consider readiness warm-up if migration proceeds.
Evidence: reports/canonical-cold-start.json; test-canonical-cold-start.ps1.

## 6. Decision / remaining gates

The migration prototype continues to be technically attractive for speed and simplicity, but broader positive relevance falls below legacy. Continue research, not production replacement:
- Compare E5-base/large or another suitable multilingual model on an appropriately sized isolated environment; use model-appropriate query preparation and independent held-out judgments.
- Evaluate native Arabic lexical configuration and approved existing taxonomy/aliases; avoid hand-tuning to this now-observed evaluation set.
- Design and verify V2 restaurant candidate retrieval while retaining existing eligibility and pagination contracts; current integration is incomplete for the real mobile journey.
- Verify scheduler under concurrent changes, failure/retry, sustained production-like load and full mobile/API acceptance; resolve actual barcode coverage and larger dataset validation.
- VPS staging and production rollout/legacy retirement remain deferred.

No VPS modifications, Git push, permanent provider activation, persistent MySQL business data or analytics mutation, or legacy infrastructure removal. Local isolated Meilisearch was restarted once. Preserve unrelated working tree changes. Earlier provider flags remain disabled by default.
