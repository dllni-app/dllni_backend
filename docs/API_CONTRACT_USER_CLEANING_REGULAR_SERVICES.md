# API contract: regular cleaning and optional special services

## Catalog discovery

`GET /api/v1/cleaning/special-services` lists current special services, including
their IDs, pricing units, dirtiness configuration, and associated equipment.
The default result contains only active definitions. Optional filters are
`filter[isActive]`, `filter[search]` and `perPage` (1–100).

The property and room catalog determines ordinary cleaning scope and price.
The former general cleaning service and nested pricing routes are removed.

## Regular booking

Use the existing authenticated endpoints under `/api/v1/user/cleaning/orders`
for size and price estimation, creation and updates. The property details and
room pricing configuration determine the regular/deep workload. Optional
additional work uses the current `specialServices` request contract, not
general service identifiers.

The size and price estimate, create and update endpoints reject the retired
`serviceIds` field with a validation error (HTTP 422). It is not required for
event assistance size estimation. Existing price and financial rules are not
changed by removal of this input.

Use the existing signed quote and current booking contract for final customer
confirmation. See the active event and time-period booking contract documents
for their respective scheduling and service payloads.

## Deployment

Deploy the customer app and backend contract change together. The retired
endpoint intentionally has no alias or fallback.
