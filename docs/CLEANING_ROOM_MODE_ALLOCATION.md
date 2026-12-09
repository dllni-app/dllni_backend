# Cleaning V3 room-mode allocation

## Current contract

The existing published V3 catalog remains authoritative for room counts, prices,
effort and permitted deep scopes. The optional roomModeCounts map is keyed by
the exact published room item (including size).

Example request fragment for three identical rooms:

    "answers": {"room.bedroom.medium": 3},
    "cleaningMode": "regular",
    "roomModeCounts": {
      "room.bedroom.medium": {
        "regular": 1,
        "deep": 2,
        "deepScopes": [["floor", "walls"], ["whole"]]
      }
    }

The regular/deep counts must add up to the selected room quantity. Optional
deepScopes contains one nonempty scope list per deep-cleaned room. Scope keys
must exist in the published tariff, are unique within each unit, and whole
cannot be combined with any component for the same room. Scope lists and
room keys are canonicalized before fingerprinting. All-whole deepScopes is
normalized to the original two-count representation. Legacy scopeSelections
cannot override roomModeCounts.

Existing tariff evaluation, appointment capacity, signed draft fingerprints
and work-requirement digests remain the source of truth. Task groups distinguish
room type/size, cleaning mode and scope; partial scope labels come from the
published catalog. A mixed booking retains regular as the default for independent
non-room items, as implemented in the previous whole-room slice.

## Materials and UI

Whole-room allocations use the published per-room material quantity rules and
round across modes once. Existing material rules have no component-level mapping.
For any partial scope, automatic material supply is unavailable; the existing
customer_all choice is required when the catalog contains cost-only materials.
Never extrapolate whole-room material consumption or charge guessed quantities.

The Flutter guided booking renders independent room modes, whole/partial
choices only where published, and retains the selection when navigating back.
Changes invalidate workload estimates and the payment quote. The review renders
the chosen scopes. The local seeded catalog may require administrator-approved
component tariffs before partial selections become visible.

## Verification and release status

- Focused backend allocation, workload, visit-plan and identity suite:
  27 passed, 324 assertions.
- Existing paid mixed whole-room allocation sandbox simulation:
  1 passed, 83 assertions.
- Flutter V3 suite: 73 passed, including partial room selection and canonical
  response matching.
- The previous 18 failures reproduced against the original changed services.
  Six fixture/contract mismatches have been repaired without changing deployed
  payment policy; 12 legacy cash/revision cases remain unresolved.
- Partial-scope payment finalization is not yet independently verified.
- No partial material tariffs or quantities were invented. No deployment,
  Git push, or new emulator APK was verified for this partial-scope slice.

Status: partially delivered; keep release acceptance open.