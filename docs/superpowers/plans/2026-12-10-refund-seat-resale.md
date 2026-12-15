# Refund Seat Resale Verification Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Verify that refund approval releases one seat for a new paid booking without altering the original ticket, capture or refund evidence.

**Architecture:** Add a focused SQLite feature scenario using the actual refund approval and customer hold routes plus the shared online order finalizer. First prove a pending refund does not permit a second active ticket, even with a synthetic stale hold; after approval prove the customer hold route and finalizer create a separate order/ticket/capture while the old ledger stays intact. A concurrent MySQL HTTP race remains a separate gate.

**Tech Stack:** Laravel 12, PHPUnit, SQLite `:memory:`, MySQL QA only if necessary.

**Spec:** `C:/Users/KHANG/.codex/attachments/1f725f14-cabb-4092-838f-4f99c82e23d9/Pasted text.txt`, booking engine and refund sections; `docs/td-cinema-v2/14-progress.md` BK-01/REF-01.

## Global Constraints

- No writes or migration to source MySQL. Preserve the original transaction and ticket history.
- Do not treat refund approval as payment settlement.
- Do not push or deploy.

## Review Focus

- Customer hold must be blocked while the old ticket has an active claim, and the finalizer must also reject a synthetic stale hold.
- After approval, new booking must have a distinct order, ticket and capture for the same showtime/seat.
- The old capture remains paid, refund remains approved but unsettled, and old ticket stays cancelled.
- The new capture must point to the new order/ticket and have no old refund; QR and public receipt codes must differ.

### Task 1: Focused regression scenario

**Files:** `tests/Feature/SeatResaleAfterCancellationTest.php`.

- [x] Build paid order/ticket/payment and pending refund; customer hold route rejects while old ticket is active.
- [x] Assert finalization is rejected before refund approval with no second capture.
- [x] Approve through actual admin HTTP route; customer hold route then accepts and finalizer creates a fresh paid order.
- [x] Assert separate order/ticket/payment/refund links, QR/public codes and preserved old evidence; run focused tests.

### Task 2: Investigate and document

**Files:** Owning service/test only if a defect reproduces; progress and verification docs.

- [x] Diagnose the initial test failure: SQLite returned numeric `80000`, while the assertion expected a formatted decimal string. Compare exact cents; no production defect or edit.
- [x] Run regression (44/350 focused), review twice and record the exact validation scope and remaining MySQL concurrent resale gap. No production code changed.
