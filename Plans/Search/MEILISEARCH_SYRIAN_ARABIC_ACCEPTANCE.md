# Syrian Arabic dish and conversational search acceptance

Date: 2026-12-01. Local-only continuation of MEILISEARCH_REQUEST_PROFILE_ACCEPTANCE.md. Focus: Syrian/Levantine dish names, pronunciation/spelling, conversational intent, exclusions, and catalog availability. No production cutover or new AI service approval.

## Actual retrieval experiment

verify-syrian-dishes.php froze 41 engineer-authored cases before retrieval, using 185 available records from the actual canonical local MySQL meal projection. 31 positive cases, 10 absent/unrelated cases. Positive labels are name-pattern relevant IDs; absent labels verified against available dish names, not independently judged ingredients/descriptions. Positive success = any labeled hit in first five; negative success = no hits. All four modes use an available filter and top_k=5. The manual rewrite is a human-specified reference (oracle), not an automatic model or deployable query mapper. Latency excludes manual rewrite/inference; one sequential pass per mode.

| Group | Cases | Existing engine | Meili keyword | Meili hybrid (.3, vector gate .92) | Manual rewrite + keyword |
|---|---:|---:|---:|---:|---:|
| Syrian dialect | 8 | 8 | 5 | 8 | 8 |
| Spelling | 5 | 5 | 3 | 5 | 5 |
| Exact name | 1 | 1 | 1 | 1 | 1 |
| Conversational intent | 6 | 6 | 0 | 6 | 6 |
| Combined constraints | 6 | 6 | 1 | 5 | 6 |
| Prefix | 5 | 5 | 5 | 5 | 5 |
| Absent/unrelated | 10 | 0 | 10 | 3 | 10 |
| Positive total | 31 | 31 | 15 | 30 | 31 |
| Top-one positive | 31 | 27 | 12 | 26 | 31 |
| Mean positive precision (empty=0) | | .490 | .323 | .494 | .685 |
| P95 retrieval ms | | 118.342 | 5.269 | 39.980 | 22.747 |

164 measured requests, zero transport errors or observed availability filter violations. These are narrow exploratory results, not superseding earlier broader held-out tests. No requirement satisfaction implied by top-five relevance alone. Native hybrid misses family shawarma as a top-five hit and returns unrelated results for missing kibbeh laban, yabraq, mujaddara, maqluba, and nonfood requests. Existing engine returns results for every absent query. Manual rewrites performed best but used target knowledge, an optimistic reference for further independent evaluation; not evidence for a local LLM.

Evidence: reports/syrian-dish-cases.json and syrian-dish-results.json.

## Actual restaurant smart endpoint, local-only fallback

Existing RestaurantV2SmartIntent resolves through SmartSearchIntentService (Gemini structured interpretation, then deterministic fallback), reviewed FoodDiscoveryCategory aliases and SQL constraints. RestaurantMealIndexDocument already includes the canonical aliases, Arabic/English names and search tags. No new synonym database needed. The experiment blocked all non-loopback HTTP before transmission; dummy Gemini configuration and actual fallback, live MySQL and Meilisearch. Used actual HTTP kernel for POST /api/v2/user/restaurants/search/smart, perPage=50. All 20 external calls were intentionally blocked, five actual Meilisearch requests, all responses HTTP 200 in the completed run. First attempt encountered expected 15/minute throttle for the last five cases (429); preserved evidence and reran with distinct simulated loopback clients in the in-process harness. No rate-limit implementation change. DB transaction rolled back.

11/20 passed the composite intended-behavior checks (relevant top five or correct empty response, plus current hard constraints when specified). Passing cases include chicken shawarma, beef sandwich, Arabic chicken meal, tawook in top five, fattah, falafel, mutabbal, two-person beef shawarma, numeric and written budget, and single verified exclusion (empty result safe because catalog evidence absent).

Confirmed issues:
- Specific dish intent is lost when a category is detected and searchText is cleared: cherry kebab returns other grilled dishes first; cheese kunafa returns ice cream and unrelated desserts.
- Family mixed grill request returned family lamb chops only under existing reviewed serving/category constraints; inspect actual mixed-grill metadata before changing filters. Do not infer servings from wording alone.
- "شاورما مو لحمة" set requiredAttribute=لحم and returned beef shawarma, reversing the requested negation.
- "بدي وجبة شاورما مو سندويشة" returned no results due to fail-closed excluded item-type path, although meal candidates exist.
- "بدي شاورما بدون بصل وثوم" retained only onion exclusion; no dishes returned in this test, but the parser omitted garlic. Must preserve all explicit exclusions; do not make allergen/ingredient guarantees from generative output or semantic similarity.
- Missing kibbeh laban returned coffee/pasta; missing yabraq returned tea/coffee; refrigerator repair returned double cheeseburger. Semantic similarity alone cannot decide whether a requested product exists.
- A top-five pass can still have irrelevant additional results; examples tawook and mutabbal.

Evidence: reports/syrian-smart-fallback-evidence.json; syrian-smart-fallback-initial-rate-limit.json; verify-syrian-smart-fallback.php, rerun-syrian-smart-fallback.ps1. No model inference or external Gemini quality comparison conducted.

## Recommendation and architecture decision to validate

Distinguish local embedding AI (already native E5-small) from local generative intent parsing. Meilisearch is the retrieval engine; no extra LLM for every keystroke. Preserve fast keyword search for short names, prefixes, exact IDs, and reviewed aliases; benchmark lexical/hybrid candidate retrieval and precise query rewrite separately. For submitted conversational requests, consider reusing the existing SmartSearchIntentService boundary for a local structured-output provider (e.g. Qwen3-1.7B/4B quantized in non-thinking mode; model candidates only, not proven Syrian dialect quality). Output normalized search text, known taxonomy, food/presentation constraints, budget, number of servings, exclusions, or unknown intent. Validate every value against canonical data and existing SQL rules. Keep exact dish specificity; do not silently replace exact names with broad category. Reject unsupported or unavailable requests and never fabricate menu items. Use deterministic guardrails for budget, exclusions, merchant ownership, verified servings and current availability; models can suggest, not authorize.

Before deciding to adopt a local LLM:
1. Correct the observed deterministic intent bugs with regression coverage; preserve explicit filters.
2. Compare existing deterministic fallback, existing Gemini (only if separately authorized/configured), and a local model on frozen and new unseen Syrian utterances. The local candidate must never receive expected IDs, manual rewrites or answer labels. Compare full constraint accuracy, correct no-result behavior, top-one and top-five, end-to-end latency including inference, and peak memory.
3. Use new human-reviewed Syrian queries (Damascus/Aleppo and other dialect variations, spelling/Arabizi, combinations/negations, unavailable dishes) before retuning. Treat this oracle as an optimistic reference, not a production acceptance result.
4. Use bounded structured output and fail-safe parsing; keep the existing smart search API and avoid introducing parallel search infrastructure. Consider reranking only after candidate recall and intent validation are adequate.

References:
- https://huggingface.co/intfloat/multilingual-e5-small : current local embedding model, multilingual, query:/passage: prefixes.
- https://www.meilisearch.com/blog/fixing-hybrid-search : hybrid tuning and local embedding options.
- https://huggingface.co/Qwen/Qwen3-1.7B : small multilingual generative candidate, thinking/non-thinking modes; not benchmarked here.

## Blockers and scope

Available Windows RAM measured 2.00 GiB at start; no installed ollama or llama-cli command found; current baseline and Meilisearch Docker containers active. No new model downloaded, installed or run because isolated resource headroom is not established. Previously verified VPS authentication blocker remains unresolved, not rechecked this run. No local LLM accuracy/latency claim. The actual smart endpoint failures above are documented open defects, not fixed in this testing-focused iteration. Do not activate the experimental provider or remove existing search infrastructure. No permanent flags, business data, production services, commits or pushes changed. Existing work tree preserved.
