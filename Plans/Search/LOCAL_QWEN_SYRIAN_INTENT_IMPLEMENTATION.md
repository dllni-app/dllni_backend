# Local Qwen restaurant intent integration — implementation evidence

Date: 2026-12-01. Local-only continuation of MEILISEARCH_SYRIAN_ARABIC_ACCEPTANCE.md.

## Implementation

- App/Services/Search/OllamaRestaurantIntentService.php: read-only loopback Ollama /api/chat adapter; exact supported Qwen3 quantized model name, no redirects, bounded input/context/output/timeouts, non-thinking JSON schema, strict application-side validation. Rejects missing/extra fields, invalid types, wrong model and incomplete output. Does not accept product IDs or inventory claims.
- config/local_restaurant_intent.php: LOCAL_RESTAURANT_INTENT_ENABLED defaults false; additionally restricted to local/testing application environments. URL defaults http://127.0.0.1:11435; model qwen3:4b-q4_K_M; timeout 20 seconds. Existing Gemini behavior remains the default. No permanent environment flags changed.
- SmartSearchIntentService reuses the existing normalized intent contract. Only Restaurant V2 smart search opts into the experimental provider. A local-provider error selects deterministic fallback, never an implicit external Gemini request. GET text search and legacy/supermarket intent paths are unchanged.
- RestaurantV2SmartIntent distinguishes explicit negative protein/presentation preferences from positives; preserves all explicit ingredient exclusions; intersects explicit type/price/serving constraints rather than allowing the model to replace them. Unsupported negative requirements are conservative. Existing verified recipe exclusions are still required; name/description protein exclusion is not an allergen guarantee.
- In the local experiment, keep specific dish text rather than clear it upon category detection. Reviewed category aliases (not specific dish detection aliases) can still select category browsing. Reuse the existing Arabic normalization and SQL name-term guards; exact normalized name recovery is permitted when the native keyword result is empty only for these constrained smart queries. Ordinary text-search empty results remain empty. This conservative approach can lose recall for broad conversational intents; future unseen-query evaluation is necessary. Existing production category/semantic retrieval remains the default until local acceptance.
- RestaurantV2CatalogService applies these internal constraints to both product results and qualifying merchants. No schema, public request or mobile application change.

Official API references: https://docs.ollama.com/api/chat ; https://docs.ollama.com/capabilities/structured-outputs .

## Verified without live model inference

Frozen twenty-query Syrian smart search fixture with actual local Laravel HTTP kernel, MySQL and Meilisearch; external Gemini calls intentionally blocked. Original 11/20, first repair 18/20, final 19/20. HTTP 200 for all 20. Fixed named cherry kebab, cheese kunafa, tawook specificity, explicit negative meat and sandwich, both onion and garlic exclusions, missing kibbeh/yabraq and unrelated refrigerator repair. No business records modified (transaction rollback).
Remaining failure: mixed family grill, product 150, reviewed family_meal, servings=null. Existing explicit family serving minimum 3 prevents its return. Do not fabricate the missing metadata or relax verified-serving rule. Cheese kunafa diagnostics also established canonical surface spelling returns four native hits but normalized ta-marbuta-to-ha spelling returns none; scoped SQL exact-name recovery fixes this case.
Evidence: reports/syrian-smart-fallback-before-local-intent.json, syrian-smart-fallback-first-fix.json, syrian-smart-fallback-evidence.json, syrian-specific-dish-diagnostics.json.

Automated: LocalRestaurantIntentTest.php 16/16, 47 assertions; expanded targeted backend regression 115/115, 446 assertions, zero failures/errors. Tests use SQLite isolation and provider fakes. No claims about Qwen accuracy from these tests.
Evidence: reports/search-regression.xml and run-search-regressions.ps1. Source syntax validated, git diff --check passed (existing CRLF warnings).

## Live local AI verification

Ollama v0.40.19 native Windows runtime verified against official release SHA256. Loopback-only port 11435; installer downloads qwen3:4b-q4_K_M, single loaded model, one parallel request, 2048 context, cloud disabled. Installer runs six independent structured-output smoke cases after model pull. The actual GPU/offload and output quality must be checked using those results, not presumed.
verify-syrian-smart-fallback.php accepts fallback or ollama argument and uses the same frozen 20 cases. The ollama mode checks model installation and installer smoke completion first, enables provider only in that PHP process, permits actual local model and Meilisearch HTTP, blocks external providers, records source, model calls, latency and all constraint checks. It writes reports/syrian-smart-ollama-evidence.json, retaining fallback evidence. Existing fixed dataset is not an independent human-labeled acceptance corpus.

Reproduction after installation:
- Check local-llm/install-status.txt and /api/tags.
- php verify-syrian-smart-fallback.php ollama
- php verify-syrian-smart-fallback.php fallback
- Run run-search-regressions.ps1.

## Remaining gates

Live inference acceptance, independent Syrian dialect corpus, latency and memory sizing on target CPU-only VPS, production approval, real mobile acceptance. Current provider remains experimental and disabled by default. No production deployment, Git commit/push, paid AI call, persistent business-data change, or existing search-service shutdown.
