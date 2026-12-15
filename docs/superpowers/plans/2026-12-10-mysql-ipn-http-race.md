# MySQL QA VNPay IPN HTTP Race Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Prove that concurrent, signed VNPay IPNs issue one paid booking and one capture while retaining the correct gateway reply and refund obligations.

**Architecture:** Use the existing isolated MySQL QA datadir on localhost:3318 and two PHP HTTP servers. Create one valid held-seat attempt with an ephemeral QA signing secret, block its row until two IPNs wait on that exact row, then inspect the real HTTP replies and persisted records. Never use a merchant credential or source database.

**Tech Stack:** Laravel 12, MySQL 8.4, PHP cURL multi, `performance_schema.data_lock_waits`.

**Spec:** `C:/Users/KHANG/.codex/attachments/1f725f14-cabb-4092-838f-4f99c82e23d9/Pasted text.txt`, stage 6; `docs/superpowers/plans/2026-12-07-vnpay-checkout.md`.

## Global Constraints

- No migration or write on source MySQL; use only `tdcinema_qa_*` on the isolated datadir and explicit CLI opt-in.
- Never log or persist the QA signing secret; do not use a real merchant credential.
- Browser return cannot finalize a booking; only verified IPN can issue tickets.
- No push or deploy.

## Review Focus

- Two identical signed IPNs arrive together: one order, one ticket, one paid capture, one linked attempt.
- A signed amount mismatch: no order or capture and the attempt remains pending.
- A bad signature: no order or capture and the attempt remains pending.
- An expired hold after gateway success: a `refund_required` obligation, with no ticket.
- The test runner must refuse source MySQL before any write and stop both HTTP servers on failure.

---

### Task 1: Guarded HTTP concurrency runner

**Files:** Create `tests/qa/mysql_vnpay_ipn_http_race.php`; modify `tests/qa/http_race_support.php` only if needed to inject the ephemeral QA merchant settings into the child servers.

**Interfaces:** Reuse `qaMysqlDatabaseOrRefuse()`, `qaLockWaiters()`, `qaStartServers()`, and `qaWaitForServers()`; inspect `PaymentAttempt`, `Order`, `Ticket`, `Payment` after two real HTTP requests.

- [x] Add CLI opt-in, QA database/host/port/datadir guard, and create a valid held-seat attempt on QA.
- [x] Send malformed-signature and wrong-amount notices; verify no persistence changes.
- [x] Hold the attempt row while two signed success IPNs reach distinct PHP servers; require two exact-row lock waiters before release.
- [x] Verify HTTP replies, single order/ticket/capture, amount, method, provider ID, and attempt link.
- [x] Add a second expired attempt and verify signed success becomes `refund_required` without sale.
- [x] Run runner twice, review, lint, verify opt-in and source config fail closed, and stop QA services.

### Task 2: Repair only observed failures and record evidence

**Files:** Modify the owning payment service/controller and corresponding feature tests if Task 1 reproduces a defect; update `docs/td-cinema-v2/{09-test-matrix,13-final-verification,14-progress,15-handoff}.md`.

- [x] For each failure, identify the persisted state and lock order before changing production code.
- [x] Add a focused regression test, run it red, implement the smallest fix, and run it green.
- [x] Run focused and full SQLite tests if production code changed; rerun the MySQL HTTP race.
- [x] Document what the QA proof covers and what still needs merchant sandbox or production audit.

**Ruling:** `payment_attempts` can be reached through the unique reference index as well as its primary key, so the HTTP waiter check counts distinct transactions on either exact index entry for the same attempt. Requiring only the primary key gave a false negative while one request waited on the unique reference index.

**Result, 10/12/2026:** The initial HTTP race reproduced two `00` responses while still creating one paid booking. The controller's duplicate decision was outside the attempt-row lock. After moving that decision into `PaymentNotificationService::recordWithOutcome()`, five passing MySQL QA HTTP runs returned `00`/`02`, with two exact attempt-index waiters, one paid 80.000 đ order, one seat, one VNPay payment, and a linked finalized attempt. Bad signature returned `97`; signed amount mismatch returned `04`; a captured expired attempt became `refund_required` without an extra ticket or payment. Focused SQLite payment tests: 27/144; full SQLite: 701/6.045. Independent review caught and confirmed fixes to two harness gaps: exact payment/order assertions and child server `DB_URL`/`DB_SOCKET` override. Each child now verifies effective QA datadir through `http_guard_router.php` before handling requests. Existing ticket and food HTTP runners passed again after this change. Missing opt-in and source DB configuration each returned PHP exit 2 before writes. Servers and MySQL QA were stopped; localhost QA ports 3318 and 8783–8788 were closed. Merchant sandbox, checkout opening race, refund opposition and source-data audit remain open.
