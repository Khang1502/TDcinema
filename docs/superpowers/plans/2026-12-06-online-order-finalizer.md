# Shared Online Order Finalizer

**Goal:** Move the database transaction that creates an online order, tickets, food order, payments, invoice, promotion use, membership points and inventory consumption out of the demo browser return controller. A real gateway IPN can then invoke the same operation after verifying a persisted payment attempt.

**Safety constraints:** No browser query is payment proof. The finalizer requires a server-side amount, authenticated/persisted customer, valid seat hold token and unexpired deadline, active showtime, current quote equality, free seats and available stock. A duplicate idempotency key returns the original order. A callback that cannot finalize needs an explicit exception/refund state in the later IPN orchestration; it must not silently issue tickets or lose a captured payment.

## Steps

- [x] Add failing tests for a direct finalizer without browser session, duplicate request, stale quote, changed combo unit price and lost hold.
- [x] Add hold-token verification independent of the request session.
- [x] Extract the current demo transaction into `OnlineOrderFinalizer` and make demo return call it. Focused checkout tests: 53 passed/466 assertions.
- [x] Run focused checkout/price/promotion/inventory tests, full SQLite suite and lint. Full suite: 569 passed/5,183 assertions on 06/12/2026.
- [ ] Run MySQL QA checkout/IPN race when the QA database service is available.
- [ ] Wire verified VNPay attempt through IPN orchestration, return status page and provider reconciliation only after finalizer is proven.
