# Queue dependency audit — 2026-12-05

## Scope and decisions

Reviewed Laravel job classes, dispatch call sites (including untracked PHP sources), scheduled commands, queued notifications, broadcast events, and the affected application-facing flows. The requirement is not to set QUEUE_CONNECTION=sync globally: external fanout, search indexing, delayed compliance matching and intentionally delayed work must retain appropriate background execution. Persisted domain state is the authority.

## Delivered

- Prior Sham Cash fix: persisted authenticated event processing and checkout finalization inline; scheduler recovery invokes the finalizer directly; old job class remains compatible. Missing/invalid payment evidence never grants an order.
- OTP: existing MTN action directly sends the stored SMS for new registration, resend, unverified login and password reset. Registration commits the user before provider I/O. Provider failure returns a sanitized OTP_DELIVERY_UNAVAILABLE response; the unverified user may resend. Previously queued messages already sent or older than the five-minute OTP lifetime are not sent. No provider policy or credentials changed.
- Restaurant group deadlines: scheduled command calls RestaurantGroupOrderService directly; no queued expiration job is required.
- Delivery driver availability: scheduled command executes the existing stale-driver transition directly; active/busy drivers are preserved.
- Delivery dispatch: every-minute delivery:recover-dispatch scans persisted open expired offers and searching/dispatching orders. It uses the existing locked dispatch and expiry services without enqueuing further dispatch/expiry jobs. The queued fast path remains for precise offer timing. Retry-not-before epoch seconds are persisted in existing order-event payloads; older retry events derive the deadline from the existing event timestamp and configured delay. Both paths respect the same deadline under order lock. No new tables or statuses.
- Queue compatibility: legacy OTP, group-expiry and driver-offline job classes remain for old serialized work. No queue is globally disabled.

## Intentionally retained background work

- Cleaning worker notification fanout, dispute/extension notifications, action reminders, and geographic expansion notifications: delivery of notifications, not creation/acceptance of bookings; worker feed eligibility is queried from persisted booking state.
- Preferred-worker fallback conversion: existing intentional delayed workflow; recurring requests have special protections. No retroactive fallback scan was introduced because historical records do not prove the original delay intent. Automatic legacy conversion still needs the delayed-job runner.
- Cleaning compliance matching: reordering buffer and sample processing intentionally delayed; not an immediate confirmation.
- Restaurant search index sync: asynchronous derived external index.
- Supermarket smart-list reminders: scheduled reminder processing, never customer order/payment authorization.
- Coupon, administrator and lifecycle notification fanout: asynchronous.
- Delivery financial restrictions: account/company eligibility is enforced at the authoritative write/acceptance boundary; bulk stopping of unassigned orders is deferred after commit. Dispatch recovery handles due searching/offered work; no changes to custody or financial policy.
- Daily driver trust recovery: intentionally scheduled batch; unchanged.

## Evidence

- OTP/auth/account and coupon integration: 25 tests passed (132 assertions); one additional test verified sent/expired legacy OTP suppression.
- Commerce payment integration and queue-independent driver availability: 33 passed (410 assertions).
- Queue-independent delivery recovery, dispatch flow and early merchant dispatch: 25 passed (112 assertions).
- Driver APIs, financial ledger, supermarket merchant statuses and company panel: 39 passed (277 assertions).
- Smart-list schedule processing: 3 passed. Both historical cleaning preferred-worker fallback tests now pass (2 tests, 10 assertions). Their setup uses the established test-only historical fixture pattern, leaving the production payment-admission guard intact.
- schedule:list confirmed every-minute payment recovery, stale-driver transition, dispatch recovery and group deadline commands. git diff --check passed.

All evidence is local automated test evidence; no live MTN/Sham Cash transmission, production scheduler or real MySQL concurrency acceptance claimed. A working scheduler remains required for timed transitions/recovery, and queue workers remain necessary for intentionally retained background features. No deployment or Git commit performed.
