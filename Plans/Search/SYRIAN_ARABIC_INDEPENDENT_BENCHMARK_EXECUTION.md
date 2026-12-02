# Syrian Arabic independent benchmark — execution ledger

Date: 2026-12-02. Status: PARTIALLY DELIVERED; independent release verdict BLOCKED. The implemented evidence is local, engineering-only. Existing public production search remains flag-off; no deployment or infrastructure retirement.

## Evidence

Workspace `C:\laragon\www\Dllni`; backend dev branch, existing staged and unstaged changes preserved. PHP 8.4.27, local MySQL, Meilisearch available on 17700, local Qwen3-4B Q4_K_M on 11435, digest 2bfd38a7daaf4b1037efe517ccb73d1a3bbd4822cf89f1a82be1569050a114e0. Read-only scoped Meili credential provisioned for QA; no persistent application flags changed.

Snapshots smoke-v1 and smoke-v2 contain 8 restaurants and 241 canonical meals; index ID and field parity verified. Same frozen clock, catalog hash 4fdb27c29d3f59a2f6820f5ef3a1907d056c2088ef8eb81462099482cb2a0238, settings/document hashes and model digest across both. Source hash changes because of intentional local experimental fixes. Source files are dirty, so commit alone is not used as provenance.

QA path `qa/search-meilisearch-poc/independent-syrian`. Four complete immutable runs in reports: historical-v1 (80 requests), challenge-v1 (136), historical-v2 (80), challenge-v2 (136). All 432 primary actual kernel requests returned HTTP 200, no candidate hash mismatch between C and D. Thirty actual local model requests across those runs. No external HTTP succeeded. A blocks Gemini and Python external providers by design and must not be cited as their live quality.

## Scores (proxy labels; not independently judged)

| Run | Answerable | Expected empty | A top5 | B top5 | C top5 | D top5 | C/D negative correct |
|---|---:|---:|---:|---:|---:|---:|---:|
| historical-v1 | 16 | 4 | 0/16 | 7/16 | 15/16 | 15/16 | 4/4 |
| challenge-v1 | 26 | 8 | 12/26 | 13/26 | 20/26 | 20/26 | 8/8 |
| historical-v2 | 16 | 4 | 0/16 | 8/16 | 16/16 | 16/16 | 4/4 |
| challenge-v2 | 26 | 8 | 12/26 | 16/26 | 23/26 | 23/26 | 8/8 |

Latest v2 combined diagnostic: C and D 39/42 top-five, C 37/42 first, D 38/42 first, both 12/12 negative, zero detected violations for implemented checks. This aggregation is descriptive only; not a representative or independently scored corpus. Challenge-v2 dialect 4/4, prefix/mixed 6/8, descriptive 7/8, constraints 6/6 in C and D. Challenge-v2 P95 in-process C 88.989ms, D 502.451ms. Historical-v2 C 96.589ms, D 440.262ms. These first-pass mixed timings are not warmed repetition, production HTTP, CPU-only VPS or load acceptance.

Incremental Qwen descriptive nDCG@5, historical 8 cases: +0.0164006, 95% cluster bootstrap [0,0.0492019]. Challenge 8 cases: +0.0461338, interval [0,0.1384013]. Both include zero; neither meets the combined practical/statistical gate. Qwen changes ranking in some cases but does not recover additional top-five success. Prefer C as the next evaluation candidate, not a production architecture change or approval to remove Qwen.

## Implementation and decisions

- QA-only observer bound in local/testing console, shares descriptive retrieval, SQL eligibility, evidence candidates and final hydration. C selects the first five existing evidence-ranked candidates, D uses the actual ranker. No public parameter or persistent feature flag. C/D candidate hashes matched in all cases.
- Existing confirmation cases imported as historical proxy labels; 34 engineer-authored diagnostics built from public catalog facts before running. No synthetic case is counted as independently contributed; no locked data seen or modified.
- Generalized named-token spelling corrections (rice, vermicelli, ghee). Explicit spoken person counts and attached prefixes, with existing strict local flow only; do not equate food-piece counts with servings, do not assume unknown serving metadata. Flag-off behavior and GET unchanged. No per-query product-ID mapping.
- Existing regression runner gains optional new evidence directory, avoiding overwrite of historical results. Baseline 128 tests / 516 assertions passed. First expanded regression failed one new rice test (131 tests, 528 assertions); fixed spelling, preserved test. Final regression-v3: 132 tests / 539 assertions, zero failures/errors. New tests cover word variants, spoken count with unknown/insufficient servings, piece count and QA ablation. Metric unit tests passed. git diff --check passed with existing CRLF warnings. Scoring generated a PHP 8.4 CSV escape deprecation initially; fixed for later runs. Historical-v2 scoring completed; a redundant scoring retry correctly refused to overwrite files.
- Runner resumption verified separately: resume-proof-v1 paused after the first C/D case, then resumed without rerunning that case, completed the second case, and produced four immutable predictions, zero errors and zero candidate mismatches. One additional real model call. Resume verifies identical inputs, code and manifests, per-case/arm identity, candidate hashes and exclusive run lock. This diagnostic is not added to the 432 comparative requests.

## Remaining defects and ownership

- challenge-06: `shish tawook`, typed, empty; challenge-08: `kabab 7alabi`, typed, empty. Both C/D, no AI invocation. Investigate systematic transliteration and reviewed aliases; avoid per-case answer mapping. Engineering search ownership.
- challenge-17: `شي من لحم غنم وصلصة كرز`; actual interpretation is strict text `شي غنم وصلصه كرز`, no descriptive trace and no results in C/D. Conservative routing misses this construction. Broader routing may cause absent-dish substitutions; require varied development evidence and negative regressions before expanding.
- Verified family mixed grill servings remain unknown in catalog, and falafel preparation evidence remains limited. No data changes authorized merely to make tests pass.
- Current scorer checks selected eligibility/price/merchant/item type/servings/reviewed exclusions; not all hard-constraint types, merchant open-now/promotion parity, or combined scope. No independent safety verdict. Stage traces after vector gate, no full before-gate or typed route coverage. Unknown values are not guessed.

## Work package disposition

| WP | State | Evidence / remaining |
|---|---|---|
| B01 | Partial, local snapshot verified | Source/config fingerprint and local scoped key working; complete runtime configuration/resource and eligibility/snapshot coverage remains |
| B02 | Blocked | Actual human contributors not recruited; 0 independent queries |
| B03 | Blocked | Two blind human reviewers/adjudicator not available; Arabic guide created; 0 independent qrels |
| B04 | Partial, functioning core | Schema artifacts, query validator, immutable snapshot, actual runner, verified resume, scorer, bootstrap and ledger. Custody, full trace and constraints, coverage/manifest validation still needed |
| B05 | Partial | Four recovered answerable probes from general fixes; three shared misses; full independent development set unavailable |
| B06 | Partial diagnostics | 34 challenge probes + targeted regression; no independent validation or candidate freeze, full transport/fault/timing coverage pending |
| B07 | Blocked | Locked 300 with authentic human judgments not supplied; runner refuses locked split |
| B08 | Partial | Preliminary C preference, no release decision or deployment |

Keep independent thresholds as stated in the plan; do not claim independent approval or accept unresolved risk. Next safe work: finish non-destructive harness validation/custody and stage trace, collect actual contributors and labels, then run development/validation before opening the locked set. No Git commit/push or server changes in this slice.

## Continuation — 2026-12-02: preferred deterministic candidate

User explicitly approved continued evaluation of grounded hybrid search without Qwen (C), retaining D for controlled comparison, leaving production behavior unchanged until independent acceptance. This supersedes the preliminary preference as an evaluation decision only, not a production activation decision.

### Changes

- Local experimental GET dish search only: bounded food-word transliteration (Latin and Arabizi spelling variants, plus mixed Arabic tokens). Every Latin token must be recognized before translation; unknown qualifiers are not silently discarded. Translated terms reuse existing SQL required-name-term guards, index retrieval and final hydration. No product IDs, catalog changes, merchant-name rewriting, general transliteration claim or production flag change.
- Conservative descriptive routing for generic protein composition requests beginning with `شي من` and a supported protein plus conjunction. Require all normalized menu terms for this construction; do not weaken the existing evidence gate for unknown named dishes. Prior exclusions remain fail closed. Both arms share this retrieval and filtering.
- C now runs with `local_restaurant_intent.enabled=false` using the existing console-only QA observation seam. No new API input or persistent mode. Bind the observer for C and D only; D continues to use actual Qwen. Model health/digest probe is required only when D is requested, and the later harness revision permits model HTTP exclusively for D. C-only runs cannot connect to Ollama through the lab HTTP middleware.
- Added targeted tests for transliteration with competing names, mixed language, unknown qualifiers, unchanged merchant scope and flag-off behavior; complete protein composition evidence and negative controls; C with AI disabled. Regression-v4: 135 tests / 563 assertions, zero failures or errors.

### Verified comparative evidence

Snapshot smoke-v3: same frozen clock, catalog hash, 8 restaurants / 241 indexed meals, index settings/document hashes and Qwen digest as v2; revised backend source fingerprint. Both original historical and challenge corpora rebuilt against the identical catalog without changing expected targets.

| Run | Answerable | Expected empty | C top5 | D top5 | C top1 | D top1 | C/D correct empty | C P95 ms | D P95 ms |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| historical-v3 | 16 | 4 | 16/16 | 16/16 | 16/16 | 16/16 | 4/4 | 83.864 | 420.152 |
| challenge-v3 | 26 | 8 | 26/26 | 26/26 | 24/26 | 25/26 | 8/8 | 130.631 | 476.207 |
| postfix-v1 | 13 | 5 | 11/13 | 11/13 | 11/13 | 11/13 | 5/5 | 119.057 | 495.658 |

Historical/challenge v3 are tuned engineering probes, not independent validation. They recover all three previously reported misses, reaching 42/42 answerable and 12/12 negatives for both arms. New 18-case post-fix corpus was frozen before executing it; seven Latin/Arabizi/mixed typed probes all passed, four of six descriptive probes passed, and all five negatives passed. No tuning against this post-fix corpus was performed in this slice. Across 72 cases for each arm (55 answerable / 17 negatives), top-five 53/55 both, top-one 51/55 C and 52/55 D, correct empty 17/17. Zero observed violations for implemented checks. This aggregation is diagnostic, not a representative relevance estimate. Comparative requests this continuation: 144; Qwen calls 20, all D. All returned HTTP 200 with identical candidate hashes between paired arms. Qwen descriptive incremental nDCG@5 remained +0.0164006 historical and +0.0461338 challenge, both 95% intervals include zero. New post-fix six descriptive cases: delta 0, interval [0,0]. Challenge-v3 includes a cold/load-related D outlier of 7019.382ms; do not infer production or VPS latency from first-pass in-process measurements.

### Standalone deterministic proof

Run deterministic-only-v1: 18 post-fix cases with no AI flag and no model health probe, model_digest null in manifest, model HTTP explicitly blocked by the lab allowlist. Zero model calls, zero blocked attempts, zero HTTP errors. Paired-vs-C-only result IDs and candidate hashes compared across all 18 queries: zero differences. C-only P95 94.920ms. This proves no Ollama request dependency in this lab path; the actual Ollama process was not stopped. Additional 18 requests are a dependency test, excluded from comparative totals. All evidence remains under the ignored QA reports folder.

### Remaining gaps / disposition

- Prior challenge-06, challenge-08, challenge-17 resolved on frozen rerun. Two fresh shared misses: postfix-09 `شي من لحم غنم و صلصة كرز` (separated conjunction), postfix-10 `شي من دجاج وصوص برتقال` (no intermediate descriptor). Both route to strict named search, not the grounded descriptive branch. Preserve original evidence; future grammar/evidence-token work must include diverse unseen positives and negatives. No claim of full Syrian dialect or Arabizi support.
- No changes to human acceptance: zero independent contributors or qrels, no locked run or release acceptance. B01/B04/B05/B06 remain partially delivered; complete custody, constraint, trace and resource/transport verification outstanding. Neither production nor VPS tested or activated. No Git commit/push, seed changes or persistent feature-flag changes.
- Decision remains C preferred for local evaluation, D retained for comparisons. No statistically established Qwen relevance benefit across the tested engineering cohorts. Continue with genuine Syrian contributor and blinded reviewer data; do not use these generated corpora as independent acceptance.

## Continuation — Syrian dialect engineering coverage

User requested completion of Syrian dialect coverage. The prior approval remains in force: C is preferred, D is retained for comparison, production remains unchanged until independent acceptance. Full linguistic or population coverage is not established by engineering cases.

### Regional scope and implementation

Public linguistic reference: Nayouf et al., Nâbra: Syrian Arabic Dialects with Morphological Annotations (ArabicNLP 2023), https://aclanthology.org/2023.arabicnlp-1.2/ ; Birzeit Currasat portal, https://sina.birzeit.edu/currasat/about-en.html . This resource documents ten Syrian dialect varieties, is useful for defining collection strata, and is not a restaurant-search relevance benchmark. No corpus text was imported or treated as customer judgments.

Created `build-dialect-matrix.php`: 42 engineering cases (31 answerable, 11 expected empty), frozen against smoke-v3 before changes, with region-target and feature tags. Nine regional collection targets have four probes each, and six cross-regional probes: Damascus/Rif, Aleppo/Idlib, Homs/Hama, coast, Huran, Suwayda, Raqqa, Deir Ezzur, northeast/Mardin. These tags are collection targets, not native attribution or independent regional accuracy.

Changes are confined to existing experimental search paths:

- Anchored polite/request-prefix and suffix handling, including colloquial and eastern request forms; recognized attached desire preposition without generic first-letter stripping.
- Whole-word Arabic and mixed-script dish-name normalization; all recognized translated name terms still need SQL name evidence, and unknown qualifiers are not discarded.
- Generic short/separated-conjunction protein descriptions, interior/ingredient constructions and "معمول من" descriptions. Require complete normalized menu evidence for these new patterns; preserve strict routing for named unknown dishes. Added bounded culinary preposition forms (e.g. بصوص), keeping lexical ب in بصل and برتقال.
- Strict-mode written/numeric price ceilings, common number words, Eastern/Persian digits and currency suffixes; reuse existing maxPrice enforcement and stricter of multiple limits. Recognize person-count variants including نفرين and نفر. No assumption of portion count from food-piece quantity or unknown catalog values.
- Equivalent exclusion markers من غير, مافيها, ما يكون فيها normalized into existing fail-closed reviewed-metadata constraint path.

No product-ID answers, taxonomy or seed changes, persistent flags, deployment or server modifications. Explicitly scoped typed lexical change to experimental dish search. No general merchant-name transliteration, exhaustive regional lexicon, arbitrary spelled-number or currency conversion, voice recognition or guaranteed allergen handling is claimed.

### Evidence

All snapshot revisions smoke-v3/v4/v5 have identical catalog/document/settings hashes, fixed clock, 8 restaurants and 241 indexed meals; revised source fingerprints. The dialect queries and proxy targets did not change between revisions.

| Dialect matrix run | Answerable | C top5 | D top5 | C/D correct empty | C P95 ms | D P95 ms |
|---|---:|---:|---:|---:|---:|---:|
| dialect-baseline-v1 | 31 | 9/31 | 9/31 | 11/11 | 45.387 | 41.679 |
| dialect-refined-v1 | 31 | 30/31 | 30/31 | 11/11 | 72.165 | 305.757 |
| dialect-refined-v2 | 31 | 31/31 | 31/31 | 11/11 | 63.546 | 302.470 |

Final same-source frozen regression cohorts:

| Run | Answerable | Expected empty | C top5 | D top5 | C top1 | D top1 | C/D correct empty |
|---|---:|---:|---:|---:|---:|---:|---:|
| historical-v5 | 16 | 4 | 16/16 | 16/16 | 16/16 | 16/16 | 4/4 |
| challenge-v5 | 26 | 8 | 26/26 | 26/26 | 25/26 | 25/26 | 8/8 |
| postfix-v5 | 13 | 5 | 13/13 | 13/13 | 13/13 | 13/13 | 5/5 |
| dialect-refined-v2 | 31 | 11 | 31/31 | 31/31 | 31/31 | 31/31 | 11/11 |

Final aggregate 114 case instances per arm (some overlapping queries across cohorts), 86/86 top-five, 85/86 first, 28/28 negatives, both C/D. Zero detected violations for implemented checks. 228 final-revision requests, zero HTTP errors and candidate hash mismatches. Across all six runs this continuation, 396 comparative requests, zero HTTP errors and candidate hash mismatches. Final revision: C zero model calls; D 28 local model calls. D adds no top-five or top-one success; dialect matrix paired descriptive nDCG delta 0, challenge/postfix delta 0, historical delta +0.0164006 with interval including zero. These are tuned engineering cohorts and are not an independent relevance estimate. Timings are local in-process first pass, not VPS/load acceptance.

Regression-v5: 140 tests / 627 assertions, zero failures. Regression-v6: 141 tests / 630 assertions, one incorrect new expectation for an existing feminine stem (طحينة); corrected the test to check canonical term equivalence and preserve lexical initial letters. Regression-v7: 141 tests / 631 assertions, zero failures/errors. git diff --check passed (existing CRLF warnings). Previous postfix-09 and postfix-10 recovered. No known top-five failures remain in the current regression corpora.

### Disposition

Engineering dialect matrix and existing regression cases passed; full Syrian regional acceptance remains BLOCKED. No human contributors or blind reviewers were provided. Coverage of real dialect variation, unrepresented menus and unseen customer intent requires the previously approved independent corpus and adjudication. Do not convert regional target tags to claimed geographic accuracy or generated examples to human provenance. Retain Qwen for controlled evaluation and maintain production flags as-is. No commits or pushes.

## Continuation — real HTTP, failure recovery and capacity (2026-12-02)

User reaffirmed C as preferred and asked to complete remaining execution. Preserve D for controlled comparisons; production activation, destructive migrations, changing VPS configuration and accepting independent risk are not authorized. Backend is still a dirty local dev worktree, not a deployable release.

### Local HTTP isolation and candidate verification

The preceding continuation added a dedicated QA-only CLI-server router and shared benchmark observer, available only through explicit local harness binding. No public request parameter or ordinary production service binding enables this path. The router is outside the Laravel public directory. It binds only loopback and allows only GET restaurant V2 search and POST smart search; database transactions are read-only and rolled back. Meilisearch uses the existing read-only QA key and local indexes. Qwen and external provider traffic are forbidden. All preflight/postflight checks verify snapshot smoke-v6 and source/catalog/index parity: 8 restaurants, 241 meals, unchanged catalog, document and settings hashes.

Resolved the preceding route isolation failure: the PHP router contained a UTF-8 BOM after editing, which caused output before the 404 header. Removed the BOM and added an opening-tag check. Every worker must reject the probe path, root, router and lab source paths, GET smart/voice and POST on the typed search endpoint. Direct clients bypass proxies. Verified isolation before both normal and fault runs. No bypass of the denial gate. Opcode caching is now verified working via process-only flags (not php.ini or application settings). Initial non-opcache recovery: 8/8, p50 1144.977 ms. Opcode-cache recovery: 8/8, p50 324.496 ms; first request 1582.916 ms. Cold initialization remains material.

### Verified HTTP outcomes

Reports are in `qa/search-meilisearch-poc/independent-syrian/reports/`. Normal rows require exact reference IDs, selected hydrated item fields, interpretation and candidate hash, not only relevance. Four serial cohorts:

| Run | Cases | Passed | Client P95 ms |
|---|---:|---:|---:|
| http-historical-v3 | 20 | 20 | 476.345 |
| http-challenge-v3 | 34 | 34 | 412.714 |
| http-postfix-v3 | 18 | 18 | 1536.753 |
| http-dialect-v3 | 42 | 42 | 906.418 |

Total 114/114 exact-reference parity; zero model calls and blocked external attempts. These remain engineering probes.

Fault suite: http-fault-unavailable-v3, http-fault-malformed-v3, http-fault-disconnect-v3 and http-fault-empty-v3 each passed 10/10. Seven provider-dependent cases per scenario exercise the fault, while three SQL-only constraint probes require unchanged results and no provider call. Provider faults are injected at the Laravel HTTP client boundary, not actual server shutdown. Tests require relevant named SQL fallback, descriptive abstention, absent-dish abstention and selected constraint preservation. The initial unavailable-v2 probe produced 5/6 passes: the harness incorrectly required a provider call for dialect-37, a category-only SQL query. Preserved that run; the final expanded suite checks SQL-only parity explicitly rather than weakening any provider-dependent assertion. Across the four final modes, 28 fault-exercising case instances plus 12 SQL-only case instances passed; 37 injected calls. No new backend search behavior was necessary.

Rate limiter http-throttle-v3: 15 expected HTTP 200 responses and one expected HTTP 429 on the sixteenth smart request; 16/16 passed with dedicated file cache. Final post-fault http-final-recovery-v4: 8/8 exact-reference parity, zero errors/model calls. All temporary processes stopped and catalog/index parity rechecked.

### Capacity and resource diagnostics

VPS access attempted read-only with batch SSH and strict host-key checking; connection to configured VPS SSH port timed out. No remote commands succeeded and no VPS changes made. Actual VPS CPU/RAM, Linux/PHP-FPM behavior, shared resource contention and production throughput are not verified.

Existing local Docker Linux VM has 4 vCPU and about 5.79 GiB memory. Existing Meilisearch container already has 2 vCPU and 2 GiB limits, verified by Docker inspection. Post-test Meilisearch point sample: 638.3 MiB / 2 GiB, 0.04% CPU (idle sample, not peak load). Windows host has 16 logical processors and ~19.7 GiB physical memory.

| Dialect HTTP run | PHP workers | Client concurrency | Valid | Client P50 ms | Client P95 ms | Server P95 ms | RPS |
|---|---:|---:|---:|---:|---:|---:|---:|
| http-dialect-v3 | 1 | 1 | 42/42 | 423.951 | 906.418 | 826.041 | 2.11 |
| http-dialect-concurrency4-v3 | 1 | 4 | 42/42 | 1422.502 | 1877.313 | 434.994 | 2.61 |
| http-dialect-2workers-v1 | 2 | 4 | 42/42 | 992.313 | 2415.091 | 600.459 | 3.77 |

Two-worker test launched isolated loopback PHP processes on ports 18083/18084, verified both on the same two logical CPU affinity mask (3), 21 requests per worker. Each worker used isolated opcode cache ID and read-only transactions. After-first-per-worker client P95 was 1358.963 ms (not a fully warmed steady-state run). Peak PHP allocated bytes per request 56,623,104; maximum observed per-worker opcode cache used 88,923,936 bytes. Worker peak working sets 166,240,256 and 165,773,312 bytes (~158.5/158.1 MiB); accumulated CPU 9.078125 and 9.09375 seconds. Do not sum these memory measures as if they were disjoint. Two-worker throughput rose ~44% relative to one worker with four queued clients, but overall P95 increased due to cold/queue effects. Local constrained approximation only, not an equivalent VPS workload: PHP CPU affinity and Meilisearch CPU quotas are separate, MySQL is not constrained, no full stack shared memory cap, no production-sized index, no sustained load or real Linux multi-worker release test.

Final accepted operational runs total 262 requests: 114 serial parity, 40 fault cases, 16 rate-limit checks, 42 single-worker queued requests, 42 two-worker requests, 8 post-fault recovery. Zero unexpected HTTP errors, zero model calls, zero blocked external attempts, unchanged frozen catalog. Additional initial recovery/diagnostic attempts are retained separately. Regression-v8: 141 tests / 631 assertions, zero failures or errors. Git diff --check passed with existing CRLF warnings. No commit or push.

### Remaining dispositions

| Item | Disposition |
|---|---|
| Loopback router isolation | Passed; BOM root cause removed, denial checks required per worker |
| Actual HTTP parity | Passed for all 114 reference cases |
| Injected failure and recovery | Passed for stated fault matrix; live service outage not tested |
| Local queued and multi-worker concurrency | Passed correctness; performance is diagnostic only |
| Local CPU/memory measurements | Captured; not full-stack peak capacity |
| VPS-equivalent / real VPS acceptance | BLOCKED: SSH timeout and local environment differs from production |
| Independent Syrian acceptance | BLOCKED: no authentic contributors, blind judgments or locked corpus |
| Production activation | NOT AUTHORIZED; unchanged |

Decision remains C preferred, D retained for controlled comparisons. No production readiness declaration. Real VPS capacity testing requires restored access, an isolated deployment, confirmed resource envelope and agreed load/latency criteria; full independent validation still requires the authentic 600-query collection, two blinded reviewers, adjudication and locked evaluation. Do not generate synthetic evidence to clear either gate.
