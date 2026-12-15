# Verified Payment Finalization

**Goal:** Consume a `verified` payment attempt exactly once through the shared finalizer. If a captured payment cannot produce an order because the hold, seat, price, promotion or stock changed, persist `refund_required` with a reason. Never issue from a browser return.

**Provider reference:** [VNPay payment/IPN documentation](https://sandbox.vnpayment.vn/apis/docs/thanh-toan-pay/pay.html), read 06/12/2026. IPN is GET and returns JSON `RspCode`/`Message`; `00` and `02` stop provider retries, while `01`, `04`, `97`, `99` request retry. The mock route follows these response conventions. Merchant credentials and external HTTPS URL are required for sandbox/production operation.

## Steps

- [x] RED tests for verified success/idempotency, pending rejection, business failure requiring refund and deleted customer.
- [x] Add resolution reason to attempt history; orchestrate finalizer and attempt update under row lock/transaction.
- [x] Add signed IPN HTTP controller and mock tests for success, duplicate, tampering, amount mismatch, late callback and absent merchant configuration. The merchant method is still not visible in checkout.
- [x] Run focused and full SQLite tests and lint. Full: 569 passed/5,183 assertions on 06/12/2026.
- [ ] Run MySQL QA concurrency and sandbox merchant tests when infrastructure/credential are available.
- [ ] Add provider query/retry and reconciliation before enabling the method.
