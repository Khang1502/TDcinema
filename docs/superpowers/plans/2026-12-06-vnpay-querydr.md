# VNPay QueryDr Reconciliation Adapter

**Goal:** Query VNPay for the authoritative transaction status when an IPN is missing or uncertain, without treating an HTTP response or browser return as proof of payment.

**Provider reference:** [VNPay QueryDr/Refund API](https://sandbox.vnpayment.vn/apis/docs/truy-van-hoan-tien/querydr%26refund.html), read 06/12/2026. QueryDr uses JSON POST, a `|`-joined HMAC-SHA512 request, and a separately signed response. `vnp_ResponseCode=00` means the query itself succeeded; `vnp_TransactionStatus` determines payment outcome.

**Increment:** Implement a query adapter and verified result with fake-HTTP tests. Validate merchant, reference, amount, transaction type/status and response checksum before returning a result. Do not mutate payment attempts in the adapter. Later orchestration must bound retries, compare the stored amount, and treat pending/unknown results as unresolved.

## Steps

- [x] RED tests for request fields/signature, signed success, tampering, wrong merchant/reference/amount/type, pending status and missing credentials.
- [x] Implement adapter with HTTPS endpoint, timeout and no redirects; no merchant secrets in source.
- [x] Add blank environment configuration and mock tests. Keep online checkout disabled.
- [x] Build bounded reconciliation service and `cinema:reconcile-vnpay` command: read-only by default, explicit `--run`, at most 3 queries per attempt with 2/5/15 minute spacing, manual-review/refund counts, scheduled only when `VNPAY_RECONCILE_ENABLED=true`. Mock signed pending/success/unknown/invalid/transport tests pass; full SQLite 580 tests/5,236 assertions.
- [ ] Validate QueryDr checksum and provider behavior on a merchant sandbox; run MySQL QA concurrency when available.
- [ ] Connect real checkout only after merchant sandbox and reconciliation evidence are complete.
