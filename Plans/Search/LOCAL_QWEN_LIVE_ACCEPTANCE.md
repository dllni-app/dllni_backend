# Local Qwen Syrian search — actual inference and grounded ranking acceptance

Date: 2026-12-01. Continuation of LOCAL_QWEN_SYRIAN_INTENT_IMPLEMENTATION.md. Experimental local-only provider. Production replacement remains unapproved.

## Verified runtime

Ollama installation completed, exact qwen3:4b-q4_K_M model registered, digest 2bfd38a7daaf4b1037efe517ccb73d1a3bbd4822cf89f1a82be1569050a114e0, model download size 2,620,788,260 bytes. GPU-resident size 2,999,661,362 bytes; size_vram equals full resident model size on RTX 3050. The Ollama API remains loopback-only port 11435, context 2048, one model/one parallel request. Initial standalone smoke: six successful responses, three of six passed the original selective checks. Even some passing outputs invented constraints not covered by those initial assertions; 3/6 is not full-field accuracy. Cold first request 74,785.82 ms, of which 32,006.41 ms model load; later requests 2,351.38–5,864.54 ms, 37.88–45.00 output tokens/sec. Cold startup not acceptable for interactive search; the integrated benchmark explicitly preloaded the model before measuring warm requests. No VPS CPU-only inference tested.
Evidence: local-llm/install-status.txt, reports/local-qwen3-4b-smoke.json, /api/tags and /api/ps.

## Actual V2 smart endpoint comparison

The same frozen 20 Syrian cases through actual Laravel HTTP kernel, local MySQL and Meilisearch; external HTTP blocked. benchmark-local-intent.php supports immutable tagged five-case slices and records every model payload and request timing. All 40 Ollama-backed requests across the two versions returned HTTP 200; 20 inference attempts in each version. Scoped configuration, database rollback, no persistent business data changes.

| Mode | Behavior passed /20 | Behavior + expected provider /20 | Successful model source /20 | Warm P95 |
|---|---:|---:|---:|---:|
| Deterministic fallback (prior verified) | 19 | 19 | n/a | not measured comparably |
| Original Qwen structured intent | 14 | 12 | 18 | 2829.18 ms |
| Guarded Qwen | 19 | 18 | 19 | 2304.16 ms |

Original Qwen failure examples: simple chicken shawarma invented servings=2 and budget=10000; classified named kebab and tawook as find_restaurant; hallucinated ingredient exclusions or contradictory types. Two invalid responses were rejected by schema/consistency guard. Guarded run rejected one invalid unsupported+nonempty response. Remaining failed behavior is still family mixed grill, product 150 servings=null; do not invent reviewed serving metadata. All constrained named-dish improvements are attributable to the deterministic parser/SQL guard, not superior model intelligence.

Implementation hardening:
- SmartSearchIntentService local branch no longer promotes any local-model-generated constraint, goal or exclusion into the authoritative intent. Reuses deterministic fallback and retains only an advisory localRewriteSuggestion after successful schema validation. No hidden Gemini fallback when local is selected.
- RestaurantV2SmartIntent retains original deterministic named/category text and explicit constraints. Only local experimental descriptive requests with no detected category and no negative/ingredient clauses may use a nonempty Arabic text suggestion. Ordinary production behavior and local feature-flag defaults unchanged. The source value ollama indicates a valid model response in the selected provider path, not that the model added useful information. Do not interpret 19/20 as proof of Qwen accuracy.
- Removed unreachable local model-only presentation/protein/serving inference branches. Existing SQL exclusions, eligibility and exact-name recovery retained.
- Current opt-in experiment still invokes model on smart POST requests even when its suggestion is not applied; unnecessary warm latency is an open optimization. Do not enable this mode for production.
- Updated provider schema test to retain direct output-field assertions, added regression asserting hallucinated local fields cannot become hard constraints. New focused suite 17 tests/58 assertions, expanded search regression 116/457, zero failures/errors. git diff --check passed (existing CRLF warnings).
Evidence: reports/syrian-smart-ollama-baseline-{0,5,10,15}.json, guarded-{0,5,10,15}.json; LocalRestaurantIntentTest.php, reports/search-regression.xml.

## Narrow rewrite diagnostic

test-compact-arabic-rewrite.php: Arabic prompt and two-field JSON schema, 14 new engineer-authored cases. 8/14 pattern checks passed, all HTTP 200. Only one of six descriptive pattern checks passed (the output repeated the description rather than resolving a dish name), five of six named cases and both unrelated cases passed. Warm requests roughly 250–668 ms. This is a standalone prompt diagnostic, not an integration replacement or independent customer test. No production prompt change adopted.
Evidence: reports/qwen-arabic-compact-rewrite.json.

## Descriptive actual API test

benchmark-syrian-descriptions.php: six descriptions of present dishes, two absent/unrelated controls, same request contract and real MySQL/Meilisearch. Both deterministic and guarded Qwen paths returned zero relevant top-five results for all six positives, correctly rejected both negatives. All 16 HTTP responses 200. Guarded Qwen P95=2324.95ms versus deterministic P95=114.15ms; no quality improvement. This confirms strict named-token constraints alone cannot satisfy descriptive search.
Evidence: reports/syrian-description-fallback-guarded-0.json, syrian-description-ollama-guarded-0.json.

## Grounded candidate-ranking spike (QA only)

test-grounded-rerank.php: reuse existing hybrid retrieval (.3, vector gate .92), top 10 candidates from actual canonical available MySQL meal documents. Provide Qwen with Arabic request and actual names/descriptions, only temporary candidate positions rather than product IDs. Reject invalid/duplicate/out-of-range positions, max five results. Frozen ten cases: six positive descriptive requests, four missing/unrelated controls. No labels or expected IDs supplied to model. Results are exploratory, reused descriptions from prior diagnostic and name-pattern labels, not independent human judgments. Candidate ranking was not integrated into live API.

| Mode | Positive top five | Positive top one | Negative rejection |
|---|---:|---:|---:|
| Native hybrid retrieval | 5/6 | 4/6 | 2/4 |
| Hybrid + Qwen candidate ranking | 5/6 | 5/6 | 3/4 |

Zero model response errors. Eight reranker calls, model latency 227.03–917.21 ms; retrieval 26.59–1145.82 ms (first slower). Model ranked فتة حمص بالسمن ahead of ordinary فتة حمص; selected matching متبل, ليمون ونعناع, كنافة and grilled chicken. Still selected irrelevant pasta for missing كبة لبنية, and failed to recover falafel because correct dishes were absent from top-ten retrieval. Some positive lists still include irrelevant candidates. Negative rejection inadequate. Reranking improves ordering in this tiny sample but cannot repair missing recall or guarantee inventory grounding beyond the provided candidates.
Evidence: reports/syrian-rerank-cases.json, syrian-rerank-results.json.

## Decision and remaining work

Do not install a larger model or activate the present generative intent path merely because GPU inference works. Fast deterministic named-dish search remains the stronger measured path. Next candidate is a selective, grounded descriptive retrieval/ranking approach: improve candidate recall and test rejection on a new balanced independently reviewed Syrian corpus; do not run an LLM for requests already resolved by deterministic name/category and hard constraints. Measure complete latency including cold starts and CPU-only target VPS, and verify safe behavior under concurrent requests and provider failures before activation. No permanent flags, Git commit/push, production changes or existing search infrastructure removal. Larger-model evaluation, real mobile acceptance and VPS staging still outstanding.
