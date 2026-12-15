# VNPay Gateway Adapter Plan

**Goal:** Prepare a real gateway boundary for online checkout without treating a browser return URL as proof of payment.

**Reference:** [VNPay payment and IPN API v2.1.0](https://sandbox.vnpayment.vn/apis/docs/thanh-toan-pay/pay.html), accessed 06/12/2026. The merchant must verify HMAC-SHA512, merchant code, reference, amount, currency and transaction status; the application must compare signed data to its own persisted pending attempt before finalizing any order.

**Scope of this increment:** Add a provider interface, immutable verified-notification result and VNPay adapter. The adapter signs a sandbox/production URL from integer VND and verifies signed IPN fields. Configuration is read from environment with no merchant secrets in source. Mock tests cover valid, tampered and malformed responses. No online method is advertised as real yet; existing demo stays local/testing only.

**Follow-up for a working live flow:** Persist pending payment attempts before redirect; reserve seats and snapshot the quote; add public HTTPS IPN with a unique provider reference/transaction ID and row lock; compare amount/currency/order/hold, handle duplicate and late callbacks, provider query/retry, then invoke a shared order finalizer exactly once. Test full sandbox and MySQL concurrent callbacks before production switch. Do not issue tickets from Return URL.

## Steps

- [x] RED tests for canonical URL signature, amount scaling, merchant/currency checks, failure result, tampering and missing credentials.
- [x] Implement contract, result object and VNPay adapter with integer money and constant-time signature comparison.
- [x] Add blank environment configuration and keep real method unavailable until pending-attempt/IPN flow is complete.
- [x] Run focused and full SQLite tests, PHP lint and review security boundaries. Focused: 7 tests/22 assertions; full: 543 tests/5,095 assertions on 06/12/2026. The adapter does not create a payment or issue a ticket.
