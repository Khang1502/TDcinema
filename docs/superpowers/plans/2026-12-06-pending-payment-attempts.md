# Pending Online Payment Attempts

**Goal:** Persist an immutable checkout quote and seat hold before a real gateway redirect, so an IPN can compare provider data to server data without relying on browser session state.

**Safety boundary:** This increment creates the table and domain service only. It does not expose VNPay in checkout or accept an IPN. The existing demo remains local/testing only.

## Invariants

- Reference and idempotency key are unique; amount is integer VND and currency is VND.
- Snapshot includes authenticated customer, showtime, hold token, seats, combo quantities/prices and promotion code. A retry with the same snapshot returns the same attempt.
- A changed quote under the same hold supersedes the earlier pending attempt. An IPN for that earlier attempt must be handled as a late/exception case by the future handler, never finalized silently.
- Expired holds cannot open new attempts. The gateway expiry must be no later than the hold deadline.
- Rollback refuses to remove nonempty payment history.

## Steps

- [x] Write failing feature tests for same-quote retry, changed quote, expiry, seat limit and rollback guard.
- [x] Add migration, model and transaction service with locked customer row.
- [x] Add explicit gateway checkout expiry and test it.
- [x] Run focused/full SQLite tests, PHP lint and diff check. Full suite: 549 passed/5,112 assertions on 06/12/2026.
- [ ] Build IPN and shared finalizer in a separate increment, then MySQL QA race and sandbox tests before live enablement.
