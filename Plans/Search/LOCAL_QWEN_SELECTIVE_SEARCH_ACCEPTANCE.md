# Selective Syrian Arabic restaurant search — local implementation and acceptance

Date: 2026-12-01. Continuation of LOCAL_QWEN_LIVE_ACCEPTANCE.md. User approved the recommended selective flow. This is a locally guarded experiment, not production activation or a legacy-search retirement approval.

## Implemented architecture

1. RestaurantV2SmartIntent and existing SmartSearchIntentService use deterministic interpretation for the experimental V2 path. Named dishes and reviewed food-category aliases retain strict matching. Regular GET search and other providers/sections remain unchanged. No Gemini or Qwen call for named searches when the experimental local search is selected.
2. RestaurantDescriptiveSearch recognizes conservative descriptive Syrian Arabic constructions, removes conversational introductions, and normalizes a small set of linguistic variants. An unknown named dish followed merely by a cooking adjective does not become a descriptive request. Explicit unsupported negation remains fail closed. Detected reviewed category and other explicit constraints remain enforced.
3. RestaurantV2CatalogService::descriptiveCandidates uses the existing Meilisearch gateway to retrieve original and normalized queries in one hybrid multi-search (ratio .3; up to 40 candidates per query). Deduplicate IDs; rehydrate authoritative eligible MySQL products before sending any menu text to the model. Reuse existing dish filters (restaurant, cuisine, category, current effective price, availability, open-now, offers, explicit constraints). No price, serving count or recipe fact originates in the model. Require at least two meaningful matched menu-text terms and minimum half of the normalized terms; strongest-supported group only. Pure cooking-method requests must match all their descriptors. This is a conservative relevance guard, not an ingredient or allergen certification. Maximum ten candidate names/descriptions.
4. OllamaRestaurantRanker replaces and removes the earlier full-intent interpreter. Send only bounded menu text and temporary positions, not product IDs, through the loopback-only local model API. Non-thinking, structured positions-only schema, max five unique valid positions, strict output/model/finish checks. Invalid response or unavailable model falls back to strict search without raw semantic candidates or cloud requests. Successful empty selection remains empty. Model can abstain even with a single supported candidate. Evidence-empty candidates do not invoke the model.
5. Cache only validated positions for 120 seconds, keyed by a hash of model + query and candidate-text/order snapshot. File-cache lock limits simultaneous duplicate inference locally; tests use isolated array cache. Rehydrate and reapply current SQL constraints on every request, including after ranking/cache. Source is ollama only for a successful ranking (including cached ranking); no-candidate abstention uses fallback. Candidate ordering uses the existing portable CASE rank helper. Combined response retains existing contract and merchant qualification.
6. Reuse existing flags MEILI_CATALOG_ENABLED and LOCAL_RESTAURANT_INTENT_ENABLED (both default false; local/testing guards). No new persistent database, synonym-management system, mobile route or public request contract. Superseded OllamaRestaurantIntentService.php removed, including its obsolete staged new-file addition only. Unrelated staged/worktree changes preserved. No commit/push.

Main files:
- app/Services/Search/OllamaRestaurantRanker.php
- Modules/User/app/Services/RestaurantDescriptiveSearch.php
- Modules/User/app/Services/RestaurantV2SmartIntent.php
- Modules/User/app/Services/SmartSearchIntentService.php
- Modules/User/app/Services/RestaurantV2CatalogService.php
- Modules/User/app/Http/Controllers/API/RestaurantV2SearchController.php
- config/local_restaurant_intent.php
- tests/Feature/Search/LocalRestaurantIntentTest.php

## Actual local API acceptance

Actual Laravel HTTP kernel, current local MySQL, Meilisearch and native Windows Qwen3-4B Q4. Scoped per-process flags, external AI HTTP blocked, business DB transaction rolled back. These are in-process kernel journeys, not production PHP-worker or mobile-network tests. The case sets use engineer-authored name/description-based relevance labels. Top-five presence is not complete precision; no customer judgments or independent reviewer available. Same sets were reused during implementation, except the final confirmation set was frozen after refinement and not tuned against.

| Suite | Raw passed | Review-adjusted | Model calls | P95 ms | HTTP errors |
|---|---:|---:|---:|---:|---:|
| Original named/constrained (final) | 19/20 | 19/20 | 0 | 35.67 | 0 |
| Original descriptive/control (final) | 7/8 | 7/8 | 5 | 1712.57 | 0 |
| Expansion before dialect/evidence refinements | 28/36 | 29/36 | 9 | 651.07 | 0 |
| Expansion after refinements | 34/36 | 36/36 | 7 | 515.68 | 0 |
| Separate post-refinement confirmation | 19/20 | 19/20 | 8 | 489.26 | 0 |

Original named benchmark previously required 20 model attempts and guarded P95 2304.16 ms; selective final has zero model calls, same 19/20 behavioral score, P95 35.67 ms. Not a controlled production load experiment. Original descriptive endpoint before selective flow passed 2/8 (both negatives); now 7/8 (five of six positives, both negatives). Mixed expansion refined contains 12/12 named, 10/12 descriptive under frozen labels, 12/12 negative; named and negative groups made no model calls. Refined expansion had five cached successful rankings; do not infer cold latency from mixed P95. Earlier first selective run included ~6.38s cold/warm-up delay; final original descriptive P95 ~1.71s. Cold loading remains an operational concern.

Label audit: original evidence preserved. D08 expected ساندويش أومليت but actual canonical name سندويش أومليت; current product description explicitly contains eggs, toasted bread and vegetables. D10 expected Pepsi/cola only but request was generic cold carbonated drink; all current available generic مشروب غازي records explicitly describe cold carbonated drink. Post-run read-only MySQL audit verified these corrections, initial 28->29 and refined 34->36. Review-adjusted scores are retrospective, not independently frozen acceptance.

Confirmation: 20 new phrasings frozen before execution after refinements; 7/8 named, 8/8 descriptive (all first-result relevant), 4/4 absent/unrelated, eight actual model calls. Only miss: لو سمحت بدي فتة حمص بالسمنة (suffix spelling variant differs from canonical بالسمن). No tuning after confirmation. No external AI requests or HTTP errors. This confirms improved behavior within a small known catalog, not general Syrian dialect accuracy.

## Remaining known gaps

- Family mixed grill: verified servings null on actual product, so the explicit family constraint cannot be satisfied. Do not fabricate reviewed serving count.
- Chickpea falafel description: seed menu lacks sufficient verified preparation/ingredient detail and prior hybrid recall missed expected falafel; selective flow correctly abstains instead of unrelated hummus. Improve genuine menu descriptions through existing data ownership, not guessed recipe facts.
- Confirmation named spelling variant بالسمنة requires generalized named-text normalization, not per-test answer mapping. It was intentionally left open after frozen confirmation.
- Strongest-evidence filtering and max-five ranked candidates prioritize precision and bounded resource use; can suppress otherwise relevant candidates with incomplete descriptions. Results have bounded totals, cache expiry and catalog changes can alter pagination after TTL. Relevance selection does not guarantee complete ingredient satisfaction or food allergy safety.
- Test routing is conservative and does not understand every Syrian, Arabizi or mixed-language utterance. Explicit unsupported negation can yield no result. Human-reviewed unseen queries, larger catalog and realistic provider failure/load acceptance still necessary.

## Automated regression and safety

128/128 targeted backend tests, 516 assertions, no failures/errors. LocalRestaurantIntentTest updated for approved positions-only replacement (no obsolete full-model intent contract), preserves named constraints and negative behavior; tests invalid positions/shape/model, loopback, zero AI calls for known searches, reviewed ingredient exclusions, price/servings and merchant scope before model, reviewed category, strongest evidence, combined restaurant/dish qualification, successful empty selection, provider failure, cache pagination, actual current-price change simulated during ranking, and ordinary GET. SQLite/provider fakes supplement live evidence. A new category test initially failed because fixture omitted actual reviewed alias مشروب; restored the canonical fixture alias and reran all tests. One routing regression with normalized على/علي was fixed without weakening the test. git diff --check passed with existing CRLF warnings.

Evidence:
- qa/search-meilisearch-poc/reports/syrian-named-selective-ollama-refined-final-0.json
- reports/syrian-description-ollama-selective-final-0.json
- reports/syrian-selective-expansion-cases.json and syrian-selective-expansion-ollama-{first,refined}-0.json
- reports/syrian-selective-expansion-label-review.json (verified label audit)
- reports/syrian-selective-confirmation-cases.json and syrian-selective-confirmation-ollama-frozen-0.json
- reports/search-regression.xml
- QA scripts verify-selective-named.php, benchmark-syrian-descriptions.php, verify-selective-expansion.php, verify-selective-confirmation.php, review-selective-labels.php, run-search-regressions.ps1.

## Release disposition

Implemented and verified locally; production readiness not established. Existing production paths remain active; no permanent flags, persistent business data changes, Git commit/push, VPS changes, or legacy infrastructure removal. Local Ollama runtime remains usable, GPU model may unload after keep-alive. CPU-only target VPS sizing, concurrency/latency and resource verification, real mobile acceptance, larger-scale relevance tests and approved rollout/rollback remain outstanding. Prior SSH blocker not resolved in this iteration. Do not treat local GPU timings as VPS throughput.
