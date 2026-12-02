# Meilisearch reliability, scheduled synchronization and load evidence

Date: 2026-12-01. Local-only continuation of MEILISEARCH_RESTAURANT_V2_ACCEPTANCE.md. No production cutover approved.

## Implemented and verified

- MeilisearchCatalogGateway rejects a changing index document count across pagination and pages exceeding the reported total before reconciliation writes.
- MeilisearchCatalogReconciler re-reads changed source rows immediately before writing, rechecks disappearing rows (including newly submitted documents), and retains empty-source deletion safeguards. This reduces stale snapshot writes; it is not atomic coordination of MySQL and the derived index. Updates after the fresh read can still be repaired by the next pass.
- ReconcileMeilisearchCatalog continues independent catalogs after one fails, reports the failed catalog and exception class without provider bodies or credentials, and returns nonzero when any fails.
- Reused the existing five-minute Laravel scheduled command, per-index file lock and meal observer workflow. No persistent environment flags or schedules were enabled.
- Authoritative scheduling behavior reference: Laravel 12 scheduling documentation, https://laravel.com/docs/12.x/scheduling (cache-backed withoutOverlapping and command scheduling).

## Live schedule and recovery

verify-scheduler-recovery.php executed precisely the registered reconciliation event through Laravel's scheduler (child process), not the other application scheduled jobs. Scoped temporary environment variables selected the four disposable reconciliation indexes; the real local MySQL catalog remained read-only.

16/16 checks passed: event registration, five-minute expression and 20-minute overlap timeout, child exit 0, repair of modified and orphan documents in each catalog, provider-rejection nonzero exit and continuation of unaffected catalogs, retry, meal lock contention and release, final ID parity and idempotence for all catalogs. Actual selected event runtime 3,317.30 ms. This is invocation/overlap/failure acceptance, not observation of several automatic clock-driven scheduler cycles. File locks are single-host safeguards, not distributed-worker validation.

Evidence: reports/scheduler-recovery-evidence.json.

## Automated reconciliation reliability

CatalogReconciliationReliabilityTest.php: 5 tests, 17 assertions, all passed. Deterministically simulated source changes during retrieval/submission in SQLite with provider HTTP fakes; latest source value submitted, newly disappeared document removed, malformed/inconsistent pagination refused, empty-source deletion refused, failed upsert prevents stale deletion. No real concurrent MySQL write transactions were executed; that stress case remains outstanding.

Expanded targeted regression: 93 tests, 384 assertions, 0 failures/errors. Existing unrelated working tree changes retained. Source syntax checks passed; git diff --check returned 0 (unrelated CRLF warnings only).
Evidence: reports/search-regression.xml and run-search-regressions.ps1.

## Rust larger-window load comparison

Same 79 exploratory cases, canonical projection, up to 100 candidates, direct Docker networking, 15 rounds, 25 workers, separate runs. The new Rust input selector preserves original requests.tsv and historical benchmark evidence. Existing baseline response format versus Meili ID-only + score details; raw engine measurements, not PHP hydration. Each mode 1,185 requests; successful-request latency percentiles.

| Mode | P50 ms | P95 ms | P99 ms | wall seconds | requests/s | errors | filter violations |
|---|---:|---:|---:|---:|---:|---:|---:|
| Baseline hybrid | 751.93 | 2133.28 | 2244.78 | 44.179 | 26.82 | 0 | 0 |
| Meili hybrid | 297.08 | 376.13 | 441.28 | 14.266 | 83.07 | 0 | 0 |
| Meili keyword | 13.44 | 19.57 | 22.65 | 0.677 | 1750.71 | 0 | 0 |

3,555 requests, all successful. First-round raw top-five acceptance (positive expected ID in first five, negative no hits): baseline 74/79, keyword 72/79, hybrid 74/79. Raw hybrid does not apply Laravel's provisional vector gate. Average returned candidates 83.53, 8.37, 83.54 for baseline, keyword, hybrid respectively. Large-window keyword throughput is not quality-equivalent. Hybrid approximately 3.1x throughput and 5.7x lower p95 than baseline in this test. Short high-load bursts, not multi-hour endurance or production-like catalog size.

Evidence: rust/data/results-window100-*-25.tsv, reports/window100-load-summary.json, build-window-load.ps1, run-window-load.ps1, analyze-window-load.php.

## External loopback HTTP acceptance

Actual guest GET requests via PHP built-in HTTP server at loopback port 18082, real local MySQL, PHP 8.4.28, process-only provider flags and scoped search key. Same 10 V2 query/filter cases, two measured rounds, four concurrent clients. Both modes returned 20/20 valid HTTP responses with stable repeated results and nonoverlapping pages. Scope includes restaurant and dishes, combined, scoped merchant, price order, taxonomy, browse, prefix and negative queries.

| V2 path | P50 ms | P95 ms | wall seconds | requests/s |
|---|---:|---:|---:|---:|
| SQL control | 4954.65 | 4999.83 | 24.729 | 0.81 |
| Meili keyword candidate path | 5044.44 | 5374.54 | 25.535 | 0.78 |

The single-threaded Windows PHP development server serialized four clients; each fresh HTTP request bootstraps Laravel and includes SQL hydration. This is real HTTP acceptance but cannot establish production throughput; no end-to-end speed improvement was observed. Earlier in-process kernel checks had much lower timings because application bootstrap was reused. Do not conflate the faster native engine with faster complete API responses.

Initial 100-request SQL HTTP load timed out at tool boundary; the isolated test client and server were explicitly stopped, incomplete logs preserved. The reduced smoke runs succeeded and the temporary listener was confirmed absent afterward. No paid smart-intent calls, mobile emulator testing, unrelated service shutdowns or persistent configuration changes.
Evidence: reports/v2-http-load-sql.json, v2-http-load-meili.json, v2-http-sql.*.incomplete-attempt1, run-v2-http-load.ps1, verify-v2-http-load.php.

## Larger model / deployment blockers

Local free physical RAM measured 1.63 GiB at beginning, 2.22 GiB later; Docker 5.788 GiB allocation and baseline services still running. Existing isolated Meilisearch remains capped at 2 GiB; previous settings update approached cap. A larger native model has not been installed or benchmarked. VPS read-only SSH recheck reached the host but returned Permission denied (publickey,password) with batch-mode credentials; no VPS resource verification or modifications. Do not increase limits, stop existing baseline services, or install a model on production based on this result.

## Remaining decision and acceptance gates

- Stronger multilingual model comparison in adequately sized isolated staging and independently judged relevance. Earlier broader held-out positive relevance remains 30/46 for current hybrid vs 39/46 legacy. Native V2 text search uses keyword mode; the semantic replacement is not yet justified.
- Full mobile device acceptance and real concurrent MySQL catalog writes, repeated scheduled cycles, larger catalog, sustained multi-minute/hour load, production-style PHP workers and request-level profiling.
- Restore authorized SSH access to inspect spare VPS capacity before staging; no rollout or legacy removal before gates pass.
- Meilisearch running and not OOM killed, restart count 0 at final check. Existing provider and scheduled synchronization defaults unchanged; no Git commit/push, VPS change or legacy retirement. All business data untouched by live reconciliation (only derived test indexes modified). Automated source-change tests use SQLite isolation.

Status: local reliability prototype verified; production migration remains not ready.
