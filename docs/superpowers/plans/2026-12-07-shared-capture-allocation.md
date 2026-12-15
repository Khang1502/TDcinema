# Shared Capture Allocation Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Allocate an old paid capture across its actual seats and undelivered food, then allow each proven portion to follow the existing request, approval, and documented settlement workflow without over-refunding the capture.

**Architecture:** Record an immutable, evidence-backed allocation for the entire capture in integer cents. A payment row remains the source of the cash receipt; allocation rows identify beneficiaries without changing historical payment, ticket, food, or invoice rows. Refund eligibility reads the allocation only after all lines pass validation, and reports use those same lines to separate ticket and food revenue.

**Tech Stack:** Laravel 12, MySQL InnoDB, SQLite PHPUnit, Blade; `MoneyAmount` for exact cents.

**Spec:** `C:\Users\KHANG\.codex\attachments\1f725f14-cabb-4092-838f-4f99c82e23d9\Pasted text.txt`, sections 9, 12, and refund test cases in section 25.

## Global Constraints

- Never infer a split from `payment.ticket_id`, `order.total_amount`, or item prices alone. A manager must provide a reference and an explanation tied to evidence.
- Only a paid capture anchored to an order and cinema can be allocated. The sum of all positive lines must equal its exact amount; each line is within the recorded ticket or food price.
- A line belongs to one target in that order and cinema. Reject duplicate targets, another paid capture of the same target, prior refund activity on the capture or its targets, and a capture already allocated.
- Keep original payment and order rows immutable. Store actor, time, reference, and note. Never treat approval as money paid out.
- All refund paths lock the capture before calculating the target allocation and reserved refund amount. Approved plus settled refunds cannot exceed either the target allocation or the capture.
- Do not migrate or mutate source MySQL. Validate on isolated QA clone after a consistent backup; keep the existing fail-closed behavior until the full refund and report integration is ready.

## Review Focus

- A shared capture with one ticket and one food order must permit only the documented ticket share to be refunded when food is still delivered; test in Task 2.
- Two seats refunded separately must never exceed the original capture or refund one seat twice; test in Task 2.
- A food order partially delivered after request must still block approval; test in Task 2.
- A capture spanning different movies or cinemas must not leak revenue or access between those scopes; test in Tasks 1 and 3.
- Two simultaneous allocation or refund requests for the same capture must serialize safely on MySQL QA; test in Task 4.

---

### Task 1: Immutable allocation ledger

**Files:** Create `database/migrations/2026_12_07_000004_create_payment_allocations.php`, `app/Models/PaymentAllocation.php`, `app/Services/PaymentAllocationService.php`, `tests/Feature/PaymentAllocationTest.php`; modify `app/Models/Payment.php`.

**Interfaces:** `PaymentAllocationService::allocate(int $paymentId, array $lines, User $actor, string $reference, string $note): Collection`. Each line has `kind` (`ticket` or `food`), `target_id`, and decimal `amount`. `Payment::allocations()` returns ledger lines.

- [x] Write tests for exact one-ticket/one-food split; mismatch, zero, negative, over-target, duplicate, cross-order/cinema, another paid capture, refunded capture, and missing evidence.
- [x] Run `php artisan test tests/Feature/PaymentAllocationTest.php` and observe the missing-ledger failure.
- [x] Add an InnoDB table with payment, nullable ticket/food target, amount, actor, reference, note, timestamps, foreign keys and indexes; rollback refuses once allocations exist.
- [x] Lock payment first, then targets by kind/ID; validate the entire partition in integer cents inside one transaction; insert only after every check succeeds. Do not expose refund controls yet.
- [x] Run the targeted tests and confirm all pass.

### Task 2: Refund eligibility by target share

**Files:** Modify `app/Http/Controllers/Admin/RefundController.php`, `app/Http/Controllers/Admin/TicketController.php`, `app/Http/Controllers/Admin/FoodRefundController.php`, `app/Services/ShowtimeCancellationService.php`; test `RefundWorkflowTest.php`, `FoodRefundWorkflowTest.php`, `ShowtimeCancellationTest.php`.

**Interfaces:** `PaymentAllocationService::refundableCents(Payment $payment, string $kind, int $targetId): ?int` returns the explicit share, or `null` when no complete allocation exists. Existing dedicated captures retain current checks.

- [x] Write failing tests for ticket-only, food-only, two-seat and mixed shared captures, preserving the current rejection tests when no allocation exists.
- [x] Verify a cancelled showtime creates separate ticket/food obligations from each proved share and leaves ambiguous captures in the manual queue.
- [x] Read capture and allocation under locks when creating, approving, or settling; enforce target share and capture ceilings; require food to be entirely undelivered. MySQL QA two-worker races passed twice.
- [x] Verify targeted tests pass; no status or cash changes occur on rejected requests.

### Task 3: Accounting and admin evidence view

**Files:** Modify `RevenueReportService.php`, `DashboardController.php`, `RevenueReportController.php`, payment/ticket/food detail Blade pages and relevant feature tests; add an allocation form only after financial queries understand the new ledger.

**Interfaces:** Reports classify each allocated cent once as ticket or food; settled refunds subtract only their target share. Allocation UI posts the full partition with evidence and displays it read-only afterward.

- [ ] Write failing totals tests for mixed capture by date, cinema, movie, method, dashboard and XLSX, both before and after a partial settlement.
- [x] Update report queries to consume allocation lines and avoid counting the original shared capture a second time; keep detectable legacy unallocated captures visible under an explicit reconciliation bucket. Report, dashboard and XLSX now separate the pending amount from movie/food attribution; MySQL QA probe passed.
- [x] Add manager-only allocation form and history on the payment page; enforce assigned cinema server-side and test staff/remote denial and escaped evidence text.
- [x] Run report/UI tests and confirm a mixed capture has received = ticket share + food share and net = received minus settled shares. QA browser: 80,000 ticket + 40,000 food, then both settled, net zero.

### Task 4: Isolated QA and handoff

**Files:** Update `docs/td-cinema-v2/{09-test-matrix,10-bug-report,12-migration-and-rollback,13-final-verification,14-progress,15-handoff}.md`.

- [x] Run targeted and full SQLite suites, PHP lint, Blade cache, frontend build, route list, and `git diff --check`: latest full run 667 tests/5,893 assertions; 359 PHP files linted with no failures.
- [x] Back up and migrate only the MySQL QA clone, then race two allocation/refund workers and compare reconciliation totals before/after migration. Do not touch source MySQL. QA port 3318, six migrations, two race runs; pre-fixture reconciliation unchanged.
- [x] Exercise desktop/mobile manager allocation, partial ticket refund, food refund, and cancellation queue in a QA browser; record exact remaining limits. The cancellation queue showed two unresolved obligations for an unallocated capture on mobile without horizontal overflow.
- [x] Obtain one independent code review, repair concrete findings, rerun affected tests, and update the requirement ledger. Fixed misattribution of unallocated captures and movie-filtered payment history; SQLite and MySQL QA probe passed.
