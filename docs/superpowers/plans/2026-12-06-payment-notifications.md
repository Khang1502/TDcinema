# Verified Gateway Notification State

**Goal:** Compare a provider-signed notification to a persisted pending attempt, with idempotent state transitions. The browser return is never accepted as payment proof.

**Increment:** Service accepts only `VerifiedGatewayNotification` from the adapter. It does not expose an HTTP route or issue tickets. A success within the hold deadline becomes `verified` awaiting shared finalization. A success after expiry/supersession becomes `refund_required` and cannot issue tickets. Failed callbacks become `failed`. Duplicate same transaction/status is idempotent; conflicting callbacks are rejected for manual reconciliation.

## Steps

- [x] RED tests: valid success, duplicate, amount/currency mismatch, late success, failed callback, conflicting transaction, reused provider transaction and unknown reference.
- [x] Implement locked, idempotent notification transition.
- [x] Run focused/full SQLite tests and lint. Full: 556 passed/5,129 assertions, 06/12/2026.
- [ ] Add authenticated/public HTTPS IPN route, shared finalizer, provider query/retry, MySQL race and sandbox merchant tests in later increments before live enablement.
