# Admin delivery V3 — implementation handoff

## Status and phase boundary

The user asked to implement the supplied V3 plan and keep testing to the final
phase; Foundry is explicitly excluded. All ten page types have source changes.
This is an implementation handoff, not acceptance or a release authorization.
No new automated tests, browser acceptance, migration, business seed execution,
native build, deployment, commit or push was performed during this implementation
pass. Earlier test evidence remains in the existing execution ledger and does not
verify these newer changes.

## Implemented source slices

| Work package | Source implementation | Acceptance |
| --- | --- | --- |
| WP-00 / 00B | Merchant-only creator, removed independent company creation and permission paths, dispatch/pickup checks, model source validation and immutable link, forward persistence migration with historical preflight | Pending; historical data gate |
| WP-01 | Guarded demo entry point, offline checkout harness, business scenario seeder, stable identities, QA isolation, manifest | Pending actual seed and invariant checks |
| WP-02 / P01 | Three KPIs, prioritized unique attention preview, compact company/dispute summaries, authorized contextual destinations | Pending |
| WP-03 / P02–03 | Compact order list, operational tabs and expanded reference search; actual milestones, custody/payment and attention detail, collapsed technical sections | Pending |
| WP-04 / P04–05 | Compact companies list, eligibility tabs, authorized count links; current restriction/profile/account details | Pending |
| WP-05 / P06–07 | Driver list and effective-state tabs, current order, freshness, completion-only display; detail hierarchy | Pending |
| WP-06 / P08–09 | Dispute inbox/history, incident attribution, detail hierarchy and retained authorized review/actions | Pending |
| WP-07 / P10 | Compact admin report with actual daily completion series, data table, filtered drilldowns and delivery-focused finance | Pending |
| WP-08 / 09 | Additional negative test sources, this runbook; consolidated verification and evidence closure not yet executed | Pending |

Preserve unrelated dirty changes in the existing dev working tree.

## Historical source constraint gate

The earlier read-only audit reported eleven unlinked historical deliveries in
the shared local alnadha_worker_test schema, including a picked-up record.
Do not automatically attach records to arbitrary merchants, delete ledger or
support evidence, cancel custody, or reset that schema.

The forward merchant-source migration first checks malformed pairs, orphan
targets and owner/restaurant-fulfillment mismatches. It refuses to apply if
any violations remain. The existing unique source pair is retained.
MySQL/MariaDB use a check constraint; SQLite uses pair-validation triggers.
Polymorphic target existence is checked by the application model/service;
no misleading conventional foreign key is added.

The migration is intentionally not applied to the shared historical schema.
User-approved historical disposition and actual MySQL migration rehearsal are
still required before release. Re-audit current counts at the final phase.

## Business demo

The ordinary delivery seed entry point remains DeliveryModuleDataSeeder, called
from DatabaseSeeder only for the isolated local business target after merchant
catalogues and price normalization. It delegates to DeliveryBusinessDemoSeeder.
DeliverySeedTarget checks the actual connection driver, loopback host, configured
schema and SELECT DATABASE(). It also refuses to regenerate any populated or
partially seeded delivery dataset. Mandoub QA seeders remain explicitly separate.

Target schema: alnadha_delivery_demo, local MySQL only. Verify the schema does
not exist or is already explicitly approved disposable before provisioning.
No shared-schema reset is permitted. Use a separate local server configuration,
not a modification of the existing shared .env. Keep workers, scheduler, push,
SMS, external mail, real payment credentials and reconciliation traffic disabled
for the demo process. Do not start provider-facing jobs against demo records.

The seeder defines five companies, twenty-five drivers, twenty-five fictional
customers and one hundred paid/authorized merchant-linked journeys (alternating
restaurant and supermarket). Catalog prerequisites require five eligible
restaurants and five stores. A missing prerequisite fails closed. Product and
ledger prices derive from existing canonical services. DeliveryDemoCheckout
temporarily installs an isolated fake HTTP transport and fake notifications,
mail and queues, calls the actual quote and checkout/finalizer services, and
restores configuration and facade roots. Synthetic payment and settlement
evidence is not a real provider receipt or real movement of money.

The intended distribution merges transient new/dispatching into waiting/search,
delivered into completed (normal delivery automatically completes), and
unsupported direct rejection into legitimate pre-custody cancellation:
57 completed, 11 cancelled, 4 returned, 5 stopped, 5 waiting, 5 searching,
3 offered, 3 accepted, 3 in progress, 3 picked up, 1 returning.
The manifest is written to storage/app/delivery-demo/manifest.json only after
the scenario run succeeds. It records actual status, source and company
counts and business references. Do not display it as dashboard data.

The seeder uses a bounded retrospective clock. Existing catalogue records are
reused rather than rewritten. It is a synthetic reconstruction, not an import
of actual historical customer activity. The code includes local-only legal
restaurant readiness transitions where the existing implementation lives
inside a controller. Restrictions and collection use the existing ledger and
governance services. Actual catalogue suitability, final state distribution,
date windows, support mirrors, settlement, duplicate prevention, dispatch
eligibility and absence of external effects still need execution evidence.

## Final testing and closure (execute after source implementation)

1. Refresh the working tree and identify all changed files; run PHP syntax
   validation, targeted formatting and git diff --check. Inspect every
   untracked new migration, schema, view and test source.
2. Run isolated SQLite feature/unit suites in the supplied plan: delivery,
   commerce payment, admin/company panels, reports, permissions, disputes,
   support, production seed guards, Mandoub QA, new source persistence and
   demo seed isolation tests. Keep malformed fixtures explicitly negative.
3. Rehearse the source migration on an explicitly approved disposable local
   MySQL schema. Prove existing malformed history blocks activation without
   mutation, then prove the fresh schema constraint, actual row locks and
   duplicate merchant-link prevention. Never migrate the shared test schema
   past an unresolved historical source gate.
4. Provision/verify the approved dedicated demo target and run normal
   migrations and DatabaseSeeder with external services disabled. Verify
   manifest, actual source/owner/assignment/custody/timestamp integrity,
   ledger continuity and payment projections, derived alerts/support,
   target counts, date ranges, repeat refusal and no QA provenance.
   Any partial seed failure requires preservation of evidence and an
   explicitly authorized isolated refresh, not a broad deletion.
5. Authenticated Playwright acceptance at 1440x900, 1280x800, 1024x768 and
   390x844, RTL light/dark, keyboard/accessibility, search/filter and link
   scopes, permission revocation, direct-action denial, overflow and labels.
   Capture the actual ten pages and selected scenario records.
6. Run isolated MySQL concurrency/performance suites, targeted client
   source/build/linked-journey checks where affected, and the prior release
   gates. Update the existing execution ledger with actual A00–A16 and
   UX-01–UX-13 results, not presumed passes.
7. Document unresolved issues, approve historical disposition, and only
   then consider release closure. No commit, push or deployment authorized
   by this implementation request.

## 2026-12-06 — Recovered business demo and acceptance evidence

- Demo target: local MySQL alnadha_delivery_demo; isolated runtime storage. Existing shared and older QA databases preserved.
- Resolved fifth-supermarket prerequisite with a distinct fictional Bustan Market and 72 products through existing catalogue seeders. Scoped catalogue seeding and demo-only guard verified. Recovered interrupted business seed without deleting or duplicating the first merchant checkout. Fixed CarbonInterface compatibility and canonical settlement reference. Normal fresh seeder path after all fixes still requires an independent clean-run check; this populated database was recovered in stages.
- Manifest: storage/app/delivery-demo-v3-runtime/app/delivery-demo/manifest.json. Actual 100 merchant-linked orders, 100 payment checkouts (offline synthetic evidence), 50 restaurant and 50 supermarket sources across five catalogues each, five companies, 25 drivers, 25 customers, ten disputes. States: 57 completed, 11 cancelled, four returned, five stopped, five waiting, five searching, three offered, three accepted, three in progress, three picked up, one returning.
- Integrity audit: storage/app/delivery-demo-v3-runtime/app/delivery-demo/integrity-audit.json. Zero reported errors in source identity, ownership, items, accepted assignment, custody, handover, chronology, completion, unique active assignment and exact ledger balances. 85 paid projections, 15 refund-review cases, 711 order events, 79 assignment attempts, five financial accounts, 58 ledger entries (57 fee debits and one collection credit). One financially restricted company, one administratively paused company, two completion-only drivers. Ten disputes / 21 messages; one separate emergency support case via the existing support service and 20 delivery alerts. Repeat seeding refuses a populated dataset.
- Browser: authenticated local admin, all ten populated delivery pages loaded; order 96, company 3, driver 17 and dispute 5 used for detail views. All ten at 390 x 844 light Arabic RTL had document width <= viewport width. Earlier 1440 x 900 list/overview checks passed before complete population. Full populated desktop visual comparison, intermediate breakpoints, dark mode, accessibility, and native application acceptance remain outstanding. Combined browser matrix command was unavailable; individual browser checks used instead.
- Prior consolidated SQLite regression: 182 tests / 1484 assertions; additional 21 / 273 (overlapping coverage). Fresh dedicated MySQL concurrency and 10,000-order performance: 11 / 186. Latest seed isolation, production seeder and multi-domain support tests: 9 / 53. Counts are separate runs, not additive unique tests. Latest PHP lint: 103 changed PHP files, zero errors; git diff --check exit 0 (line-ending warnings only).
- Release gates: shared database has 11 historical unlinked deliveries, older QA has 16; no destructive remediation or production migration performed. Independent fresh seed reproducibility, remaining visual/interaction matrix and native acceptance must be verified. No commit, push or deployment performed.