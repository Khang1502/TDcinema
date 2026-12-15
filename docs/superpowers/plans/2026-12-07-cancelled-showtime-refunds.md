# Cancelled Showtime Refunds Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A cancelled showtime cannot be checked in or mislabelled as a customer no-show, and every affected paid ticket has an explicit, reviewable refund obligation.

**Architecture:** Use one transactional cancellation service for admin status changes, deletion with booked tickets, and automatic schedule closure. Keep paid tickets and their payment history intact until a refund is approved and settled through the existing two-step workflow; do not report a refund as paid merely because a showtime closed. Retain an actionable exception queue for ambiguous legacy captures and partially delivered food.

**Tech Stack:** Laravel 12, Eloquent/MySQL transactions, Blade, PHPUnit SQLite, isolated MySQL QA.

**Spec:** `C:\Users\KHANG\.codex\attachments\1f725f14-cabb-4092-838f-4f99c82e23d9\Pasted text.txt`, sections 9, 12, 25. Current implementation: `ShowtimeController::update/destroy`, `MovieScheduleService::removeUpcoming`, `TicketController::checkinBooking`, `TicketExpiryService`, `RefundController`.

## Global Constraints

- Preserve existing tickets, orders, payment rows, codes, QR, and valid legacy shared captures.
- Do not migrate or mutate the MySQL source; use SQLite test and isolated MySQL QA only.
- Refund approval and actual disbursement remain separate and require actor, time, reason, and evidence.
- Do not infer that food has been refunded or inventory restored when neither action occurred.
- Do not push, deploy, or enable live payment as part of this plan.

## Review Focus

- Two concurrent administrators cancelling the same showtime must not create duplicate refund requests.
- A payment with two paid captures or no reliable ticket allocation must enter manual review, not receive a fabricated amount.
- Cancelling a showtime after its start must preserve used seats and present a deliberate exception path.
- A paid ticket on a cancelled showtime must never become `no_show` when its end time passes.
- An attached food order partly delivered before cancellation needs its own explicit refund decision and must not silently reverse stock.

---

### Task 1: Fail closed at check-in and expiry

**Files:** Modify `app/Http/Controllers/Admin/TicketController.php`, `app/Services/TicketExpiryService.php`, `resources/views/admin/tickets/{index,show}.blade.php`, `resources/views/customer/tickets/index.blade.php`; test `tests/Feature/AdminTicketCheckinTest.php`.

**Interfaces:** Existing `TicketController::checkinBooking()` and `TicketExpiryService::expireOverdue()`; no schema change.

- [x] Write tests proving cancelled showtime refuses check-in, hides the ready action, and never marks the paid ticket as a customer `no_show` after end time.
- [x] Run focused tests and confirm they fail on current code.
- [x] Check `showtime.status === active` for check-in readiness and expiry eligibility; show a clear cancellation state in admin/customer views.
- [x] Run focused tests and confirm they pass.

### Task 2: One idempotent cancellation service

**Files:** Create `app/Services/ShowtimeCancellationService.php`; modify `app/Http/Controllers/Admin/ShowtimeController.php`, `app/Services/MovieScheduleService.php`; test `tests/Feature/ShowtimeCancellationTest.php`.

**Interfaces:** `ShowtimeCancellationService::cancel(int $showtimeId, ?int $actorId, string $reason): array{pending_refunds:int,issues:int,unpaid_cancelled:int,already_cancelled:bool}`. Caller receives counts of pending refunds and manual exceptions, never a claim that money was sent.

- [x] Write tests for update/destroy/automatic schedule paths, repeat calls, a paid ticket, an unpaid ticket, and a used ticket.
- [x] Run tests and confirm the existing paths fail.
- [x] Lock showtime and affected tickets in a stable order; mark the showtime cancelled once; create a pending `RefundRequest` only for one unambiguous paid ticket capture; cancel unpaid tickets and record exceptions for ambiguous legacy captures or used seats.
- [x] Run focused tests, then inspect the result against ticket/payment/food history and verify idempotency.

### Task 3: Approve refunds caused by cancellation and surface open obligations

**Files:** Modify `app/Http/Controllers/Admin/RefundController.php`, admin showtime/ticket views, and relevant refund tests; add narrowly scoped schema only if exception records cannot fit existing audit structures.

- [x] Write tests that a cancellation refund remains approvable after the scheduled start, but an ordinary late customer cancellation does not.
- [x] Write tests that pending and ambiguous obligations are visible in paginated queues scoped to the authorized cinema and never labelled paid before settlement.
- [x] Run red tests, implement the policy and UI, run green tests.

### Task 4: Food decision, race and handoff

**Files:** Food refund workflow and tests to be selected after inventory/payment allocation review; update `docs/td-cinema-v2/{09-test-matrix,13-final-verification,14-progress,15-handoff}.md`.

- [ ] Define and implement explicit refund eligibility for undelivered food; partially delivered food requires item-level evidence and a separate decision.
- [ ] Verify no inventory is restored for prepared/delivered items and no membership or campaign adjustment is duplicated.
- [ ] Run SQLite regression, MySQL QA concurrent cancellation/refund checks, frontend build, Blade cache, and browser QA where available.
- [ ] Document production gates, source migration status, and any legacy records needing human evidence.
