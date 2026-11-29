# Booking definitions consolidation — implementation evidence

## Implemented
- Retired access to the legacy CleaningService Filament administration UI and removed it from catalog navigation. Preserved historical/service records and runtime dependencies. Removed the V3 catalog versions entry from ordinary navigation; the existing authorized technical publication route and immutable snapshot contract remain available.
- One booking-definitions navigation entry with existing resource routes as three contextual tabs: properties, rooms/hourly rates, occasions. Existing per-resource permissions retained, with narrow-access navigation fallback.
- Removed technical identifiers from room/event forms and tables; generate stable identifiers on create. Reordering uses existing Filament drag-and-drop for properties, rooms, events and event questions. Event list shows question labels and related service names.
- Canonical event definition owns its presentation, status, ordering, questions and services. Additive migration transfers matching old occasion card metadata to existing event records, preserves old rows/IDs and retains legacy unmatched-card compatibility. Migration rollback drops added metadata columns but does not undo transferred names/order/status or inserted event records.
- 22 SVGs exported from the existing Flutter Material icon glyphs, with the upstream license. Backend registry and icon picker expose exact assets through iconUrl; Flutter property/occasion and room cards consume server SVGs and neutral placeholders. Removed hardcoded property/occasion lists and title/image-based occasion icon selection. Existing booking values and legacy response keys retained.
- Local migration applied to confirmed local MySQL alnadha_worker_test without reset.

## Verification
- Backend: 13 tests / 100 assertions (home content, room administration and V2 resources) plus 4 tests / 46 assertions (all three reorder scopes, API order and inventory regression including disabled legacy service UI). Total 17 tests / 146 assertions.
- Flutter targeted log: 7 passed, 1 skipped. The terminal timed out but the completed test log confirms the result. Full analyzer/emulator acceptance not completed.
- Local browser: property, room and occasion lists returned HTTP 200 at 1440, 1280, 1024 widths; no horizontal page overflow. Checked definition navigation tabs and absence of redundant entries; inspected rendered occasion screenshot showing actual icons and questions. Browser runs exceeded timeout during teardown but the page results were captured.
- Foundry unavailable; native Filament reused.
- Existing working changes preserved; no commit, push, deployment, or destructive data reset. The old underlying service/version records and technical publication pathway are intentionally not deleted.

## Remaining acceptance
- Physical emulator confirmation of server SVG HTTP loading, icon changes and booking flow. Broader regression and release readiness remain open.
