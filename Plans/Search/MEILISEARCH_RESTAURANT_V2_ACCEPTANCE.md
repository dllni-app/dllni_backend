# Meilisearch Restaurant V2 local integration and lexical relevance verification

Date: 2026-12-01. Local development only. Continuation of MEILISEARCH_EXTENDED_ACCEPTANCE.md. Production cutover remains unapproved.

## Implemented

- RestaurantV2CatalogService uses the existing locally guarded MeilisearchCatalogGateway for nonempty V2 text searches when the experimental adapter is enabled. The current Flutter Restaurant V2 search API now has a working native candidate path.
- Text lookup explicitly requests native keyword matching (semanticRatio 0.0). Existing smart-intent interpretation, taxonomy-only browsing, and existing smart candidate constraints remain unchanged. Smart text that remains after interpretation can use the same candidate lookup. Existing SQL text search remains the fallback on provider failure; a successful empty candidate set does not broaden into all products.
- A single page-independent window of up to 1,000 validated IDs per index is used, bounded by the gateway limit. Restaurants can match their own fields or eligible matching meals. The existing SQL eligibility, food taxonomy, merchant ownership/scope, effective prices, offers, availability, area, cuisine and explicit sorts remain authoritative. Relevance preserves normalized exact/prefix priority, then indexed direct-candidate rank, then existing stable tie breakers. Merchant matches through meals retain existing SQL tie breakers. SQL totals reflect the eligible bounded candidate window, not an unlimited engine result set. Production-scale paging still requires validation.
- RestaurantV2CatalogService price comparison explicitly coerces bound numeric inputs in SQL (parameter + 0); retains the existing effective price expression and avoids SQLite text/numeric comparison artifacts. Test harness registers the existing MySQL GREATEST/LEAST functions for SQLite only.
- MeilisearchCatalogGateway now accepts an internal optional semantic-ratio override. Other callers retain existing configured behavior.
- Restaurant district added to the canonical restaurant projection and the lab import/settings preparation scripts. This closes a field-coverage gap in SQL-to-index text search. No embedding model or threshold changed.

## Live integration evidence

verify-v2-live.php, reports/v2-live-evidence.json: 10/10 checks passed using the real Laravel HTTP kernel, local MySQL, and native Meilisearch. Actual outgoing HTTP restricted to loopback lab. All tested endpoint responses were HTTP 200. Checks: real keyword provider call, stable paging and no overlap, current merchant and meal eligibility, effective-price bounds, explicit price order, combined merchant/dish response, active/unsuspended merchants, successful empty response, unchanged browsing/taxonomy, and disabled-provider SQL control. No persistent business data modified. These are backend journey checks, not mobile emulator or external HTTP transport E2E.

verify-v2-district.php, reports/v2-district-evidence.json: 4/4 checks passed. Existing restaurant index settings task 70 eventually succeeded in 59.7769 seconds; initial 30-second polling deadline was exceeded. Eight existing restaurant documents updated, none deleted, second reconciliation no changes. All eight district fields match MySQL; a real district search matched the intended restaurant at both index and V2 API levels. Meilisearch reached 1.984 GiB of its 2 GiB allocation during the settings change.

## Automated verification

tests/Feature/Search/RestaurantV2IndexedTextSearchTest.php: five tests, 25 assertions, all pass. Covers rejecting other-merchant, unavailable and expensive candidates, combined scope, inactive restaurant exclusion, stable pagination, explicit price sorting, successful empty result, failure fallback, no engine call for browse or disabled adapter. Provider responses are simulated; live checks above independently exercise real provider HTTP and MySQL.
Expanded search regression: 88 tests, 367 assertions, zero failures/errors. The runner includes the new V2 tests. Earlier regression evidence remains in the preceding documentation. See reports/search-regression.xml and run-search-regressions.ps1.

## Arabic lexical query-strategy diagnostics

On the previously frozen 62-case exploratory dataset (46 positives, 16 negatives), evaluate keyword-only search:
| Strategy | Positive /46 | Negative /16 |
|---|---:|---:|
| Native default | 19 | 16 |
| All terms | 14 | 16 |
| Frequency | 26 | 16 |
| Existing query normalizer only | 18 | 16 |
| Arabic locale | 21 | 16 |
| Normalizer + Arabic locale | 21 | 16 |
| Normalizer + all terms | 14 | 16 |
| Frequency + Arabic locale | 26 | 16 |
| Frequency + normalizer + Arabic locale | 26 | 16 |

All 558 diagnostic requests succeeded. The frequency strategy is documented by Meilisearch as retaining rarer terms when relaxing query matches (https://www.meilisearch.com/blog/matching-strategy). Arabic query locale improved some prefix matches, but no variant demonstrated full semantic parity.

Separate confirmation: 40 candidate labels authored before execution, one excluded because the expected catalog label was absent; 39 cases evaluated (32 positives, 7 negatives).
| Strategy | Positive /32 | Negative /7 |
|---|---:|---:|
| Native default | 19 | 7 |
| Frequency | 21 | 6 |
| Frequency + Arabic locale | 21 | 6 |

All 117 confirmation requests succeeded. Frequency recovered two positive cases but introduced one irrelevant match. Retain native default in the experimental V2 path, rather than adopting a strategy with weaker observed negative rejection. Labels are engineer-authored name-pattern judgments, not independent customer relevance labels. Tests use top-five retrieval, while V2 integration uses a larger candidate window; these results do not establish V2 end-to-end relevance. No synonyms generated from the observed test set or global ranking changes applied.
Evidence: reports/native-lexical-variants.json, native-lexical-combined.json, lexical-confirmation-cases.json, lexical-confirmation-results.json; corresponding QA scripts.

## Model evaluation and resource blocker

The official multilingual-E5 model card reports Arabic Mr. TyDi MRR@10 of 71.5 (small), 72.3 (base), and 77.5 (large). These are external benchmark results, not evidence for the Dllni dataset. E5-base has 768-dimensional embeddings and 12 layers (https://huggingface.co/intfloat/multilingual-e5-base). The larger models warrant a controlled comparison with matching query/passage preparation, but have not been installed/tested here.
Measured local resources: Windows RAM 19.71 GiB total, 0.56 GiB free at measurement, C drive 37.03 GiB free, Docker 5.788 GiB allocated and multiple baseline containers active. Meilisearch currently capped at 2 GiB; the restaurant settings update nearly exhausted this cap. Do not add a larger model or raise the limit without an isolated sizing environment and measured available RAM. No existing baseline services stopped to make room.

## Remaining gates and decision

- Improved multilingual model and Arabic/dialect relevance remain unresolved. Earlier held-out positive relevance of the new hybrid provider was 30/46 versus legacy 39/46; do not claim parity or replace the existing system yet.
- Evaluate stronger model on adequately sized isolated staging, reuse existing taxonomy/approved aliases, and require independently judged unseen queries before changing ranking/threshold defaults.
- Validate V2 retrieval completeness, district/search-field coverage and larger candidate windows against production-like catalog and sorts. Existing legacy restaurant discovery path is still SQL; the V2 integration is experimental, not universal retirement of LIKE.
- Run scheduler/failure/concurrent-change acceptance, sustained end-to-end load including SQL hydration, mobile emulator journeys, and staging deployment/rollback tests.
- The provider and scheduled synchronization remain disabled by default. No production VPS changes, Git commit/push, permanent activation, or legacy removal. Existing unrelated repository changes preserved.

The local experiment is functionally integrated into Restaurant V2; production readiness is not established.
