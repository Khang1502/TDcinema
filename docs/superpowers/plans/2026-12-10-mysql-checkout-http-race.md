# MySQL QA VNPay Checkout HTTP Race Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Prove that two concurrent checkout submissions for one customer hold reuse one pending provider reference and never issue a ticket before verified IPN.

**Architecture:** On isolated MySQL QA, run two PHP HTTP servers with the real VNPay checkout branch enabled only by ephemeral QA credentials and an HTTPS application URL. Log in a QA customer, hold a QA seat through the route, submit the same checkout form to both servers while the customer's row is locked, and require two exact lock waiters before release. Compare provider redirects and persisted attempts, orders, tickets and payments.

**Tech Stack:** Laravel 12, MySQL 8.4, PHP cURL multi, `performance_schema.data_lock_waits`.

**Spec:** `C:/Users/KHANG/.codex/attachments/1f725f14-cabb-4092-838f-4f99c82e23d9/Pasted text.txt`, stage 6; `docs/superpowers/plans/2026-12-07-vnpay-checkout.md`.

## Global Constraints

- No migration/write on source MySQL, no push or deploy.
- Use only localhost:3318, `tdcinema_qa_*`, the isolated QA datadir, CLI opt-in and QA-only signing secret.
- Do not send a request to the provider; inspect redirect URLs locally.
- Browser return never creates a ticket; only verified IPN can finalize.

## Review Focus

- Two simultaneous identical checkout submissions produce the same reference and one pending attempt.
- Each redirect encodes the server-quoted VND amount; neither creates order/ticket/payment before IPN.
- A changed quote or sold seat cannot silently reuse the pending attempt.
- A signed IPN finalizing the attempt while checkout retries cannot leave an HTTP 500 or duplicate sale.
- Child server environment cannot override the QA database guard.
- Failure stops both web servers and MySQL QA remains manually shut down after verification.

---

### Task 1: HTTP duplicate checkout runner

**Files:** Create `tests/qa/mysql_vnpay_checkout_http_race.php`; adjust `tests/qa/http_race_support.php` only to allow a QA HTTPS `APP_URL` while binding HTTP locally.

- [x] Require opt-in and effective QA database/datadir before fixture writes.
- [x] Create an enabled VNPay method, active cinema/movie/showtime/seat and customer on QA.
- [x] Log in, hold seat and load checkout over HTTP; copy the authenticated session into two cURL requests.
- [x] Hold the customer row until two exact row-lock waiters appear; release and inspect both provider redirects.
- [x] Assert one pending attempt with the same reference/amount, and zero orders/tickets/payments.
- [x] Verify wrong amount or sold seat is rejected without another provider attempt and assert each flash message.
- [x] Force signed IPN versus checkout while both hold opposing locks; inspect HTTP and InnoDB deadlock metrics.
- [x] Run twice, review, update QA docs, and stop all QA services.

### Task 2: Fix any reproduced defect

**Files:** Owning service/controller and focused feature tests if the runner fails.

- [x] Trace request/transaction state before editing production logic.
- [x] Capture a red regression, fix it, and run focused plus full SQLite tests.
- [x] Rerun MySQL HTTP race and document remaining merchant sandbox/refund opposition scope.

**Ruling:** A bounded whole-transaction retry is safer than retrying a single SQL statement after InnoDB 1213: MySQL rolls back the entire checkout transaction. The callback's committed attempt status must be checked again on the next attempt. Retry limit is three; persistent lock failures remain operational errors rather than assuming unlimited recovery.

**Result, 10/12/2026:** Duplicate HTTP checkout POSTs from one authenticated session waited on the same user row, redirected twice to the same signed VNPay QA URL for 80.000 đ, and left one pending attempt with no order/ticket/payment. An incorrect quote and a sold seat produced their distinct business error messages without another provider attempt. The forced IPN/checkout collision held attempt→showtime opposite checkout's user→attempt order and reproduced MySQL 1213 plus checkout HTTP 500 before the fix. After `PaymentAttemptService::open()` gained a three-attempt Laravel transaction retry, the same QA test observed one InnoDB deadlock increment, IPN `00`, checkout 302, one paid order/ticket/VNPay payment. Review required stronger payment-status/method and flash-message assertions; those were added and the runner passed again. Full SQLite 701/6.045, focused payment tests 26/143, Pint and lint passed. Missing opt-in and source DB config each returned PHP exit 2. Merchant sandbox, refund opposition and production data audit remain open.
