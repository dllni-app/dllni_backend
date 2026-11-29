# Cleaning admin — catalog, inventory and reports continuation

## Implemented
- Catalog versions: status filters, publication timestamp, readable status labels; existing service list is the default catalog landing page. Publication permissions and gates unchanged.
- Cleaning services: populated the existing empty detail view; special services filter by category.
- Materials: actual low-stock threshold and material-type filters, existing edit and audited stock adjustment actions.
- Material movements: booking number links, recorded booking unit where available, material filter; removed technical reference IDs from the table.
- Material kits: one recipient column with supervisor/worker context and access to existing edit action.
- Equipment reservations: direct booking references and legacy special-service references both resolve, actual custodian, asset-code search and return-review filter. Equipment assets link to the existing reservation list. No changes to handover, lost-equipment recovery or return-confirmation rules.
- Special operations report: concise descriptions, localized equipment statuses, linked return-review queue, legacy non-itemized service charges excluded from itemized reconciliation discrepancy. Removed unused duplicate global financial summary from report payload. Existing financial settlement rules unchanged.
- Removed redundant internal cleaning navigation groups in catalog, materials and finance clusters; direct tabs wrap at narrow widths, existing routes and permissions retained.

## Evidence
- 33 targeted tests passed, 304 assertions, final combined run. Suites: CleaningInventoryCatalogUiTest, CleaningV2AdminResourcesTest, CleaningV3CatalogDraftUiTest, CleaningRoomCatalogDashboardTest, CleaningConsumablesAndGroupEquipmentLifecycleTest, CleaningAdministrativePhase3WorkflowTest, CleaningV2CustodyScopeTest, CleaningPhase5FairnessDurationReportingTest, CleaningSpecialOperationsReportPageTest.
- Three older room-catalog fixtures lacked the existing required descriptions; populated them without weakening validation.
- Vite build and git diff --check passed.
- Local browser verified ten existing pages across 1440, 1280 and 1024 widths, no observed horizontal page overflow or HTTP errors. Verified direct workspace navigation tabs and visually inspected the wrapped catalog tabs. First multi-page run timed out after seven pages; remaining pages verified in a separate run.
- Isolated MySQL cash test schema alnadha_dashboard_cash_qa_20261128_205008_d986 was created and actual connection verified. Test run exceeded tool timeout during setup; owned test process stopped. Nonzero MySQL settlement verification remains incomplete. The active development database was not reset.
- Foundry runtime unavailable; native Filament components and actual browser verification used.

## Remaining
- Complete financial administration parity review (do not change the restored worker financial page), compliance administration and overview audit.
- Complete isolated MySQL cash reconciliation, V3 cancellation policy, supervisor compensation verification, all-role and mobile emulator regression; full application seed and release closure.
- No new routes, migrations, publication, live cash posting, commit or push in this slice.
