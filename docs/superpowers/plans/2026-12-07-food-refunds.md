# Food Order Refunds Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A fully undelivered paid food order can be requested, approved, and settled as a refund with a traceable amount and evidence. Partially delivered or ambiguously paid orders remain in a visible manual review queue.

**Architecture:** Extend `refund_requests` with a nullable food target and preserve the existing payment and settlement ledger. Lock the payment, refund request, food order, and items before every state transition. Use only a dedicated paid food capture as an automatic amount. Adjust membership and financial reports on approval/actual settlement respectively. Never restore inventory merely because a refund was approved.

**Tech Stack:** Laravel 12, Eloquent, MySQL transactions, Blade, PHPUnit SQLite, isolated MySQL QA.

**Spec:** `C:\Users\KHANG\.codex\attachments\1f725f14-cabb-4092-838f-4f99c82e23d9\Pasted text.txt`, sections 12 and 25; `docs/superpowers/plans/2026-12-07-cancelled-showtime-refunds.md`, Task 4.

## Invariants

- Exactly one target: ticket or food order. A food refund cannot borrow a ticket capture, another food capture, or a payment from another cinema/order.
- Refund amount is the dedicated paid capture (after discount), no more than the food order paid allocation. Approved plus settled refunds cannot exceed the capture.
- Fully undelivered means no order/item fulfillment timestamp, no positive item fulfilled quantity, no component fulfilled quantity, and no fulfillment ledger row. Check this under locks again when approving.
- Request, approval, and settlement are separate; only settlement with actor/time/reference changes revenue and cash drawer.
- Do not automatically restore inventory, promotion usage, or prepared items. Reverse membership once using the order invoice snapshot.
- Fail closed for legacy mixed captures, multiple paid attempts, partial delivery, missing order/cinema anchor, and inconsistent amounts; retain an actionable review issue.
- Do not migrate or mutate the MySQL source. Apply migration and race tests only to an isolated QA clone after backup.

## Task 1: Schema and eligibility

**Files:** New migration; `app/Models/RefundRequest.php`, `app/Models/FoodOrder.php`; new food refund tests.

- [ ] Write failing tests for a paid fully undelivered food order, partially delivered order, and ambiguous legacy capture.
- [ ] Add nullable `food_order_id` to refund requests and make ticket nullable; protect rollback once food refunds exist.
- [ ] Implement exact payment and delivery eligibility under transaction locks, including no positive component delivery.
- [ ] Verify repeated requests cannot create a duplicate obligation.

## Task 2: Approval, settlement, rights, and membership

**Files:** Food refund controller or service, routes, `MembershipService`, food order detail view.

- [ ] Write failing tests for manager approval, staff rejection, another cinema, race with delivery, and cash/bank settlement evidence.
- [ ] Approve with a locked recheck, cancel food order, keep original payment `paid`, reverse membership once.
- [ ] Settle once with reference and cash shift when needed; include current status and history on the food order page.

## Task 3: Financial views and cancelled-showtime queue

**Files:** `RevenueReportService`, `DashboardController`, `PaymentController`, `ShowtimeCancellationService`, admin views and tests.

- [ ] Test food revenue, daily/method/cinema, dashboard, CSV, and payment history before and after settlement.
- [ ] Subtract only settled food refunds in all aggregates without double counting ticket refunds; preserve movie attribution for food ordered with a ticket.
- [ ] Mark the cancellation food issue resolved only when a matching food refund has actually been settled or a documented manual decision is recorded.

## Task 4: QA and handoff

- [ ] Run targeted and full SQLite tests, Blade cache, frontend build, PHP lint, and diff check.
- [ ] Review read-only for P0/P1 financial and concurrency gaps, then fix findings.
- [ ] Exercise two concurrent fulfillment/refund actions on MySQL QA, verify source remains untouched; if QA is unavailable, record the exact gate.
- [ ] Update test matrix, bug report, verification, progress, migration/rollback, and handoff docs with limits and evidence.

## Progress 07/12/2026

- Schema, dedicated capture eligibility, three-step workflow, member reversal, basic food detail UI and settled financial summary/dashboard/XLSX are implemented with focused tests.
- Full SQLite suite: 634 passed, 5.641 assertions; Blade cache, Vite build, PHP lint and diff check pass. MySQL QA port 3308 is unavailable.
- Remaining: legacy mixed/partial food review queue, cancelled-showtime obligation closure, food breakdown across every report view, comprehensive role/payment history tests, MySQL QA race and browser QA, final documentation/review. Task checkboxes stay open until their complete acceptance conditions are met.
- Ruling: `executing-plans` references `subagent-driven-development/scripts` helpers, but that directory is absent in this checkout; this plan and `docs/td-cinema-v2/14-progress.md` hold the ledger. No completion is inferred from missing helpers.
- Financial report now has food day/method/cinema breakdown, including legacy `refunded` and unanchored food, with three Excel sheets. Full SQLite 638/5.689. Task 3 remains open because cancelled-showtime issue resolution and manual mixed-capture review are unfinished.
- Cancellation issues now map each affected food order and resolve only after all linked captures are fully settled; manual no-refund/duplicate decisions require actor/time/reason/reference and reject pending payouts. Full SQLite 641/5.725. Task 3 stays open for allocation of mixed captures and MySQL QA race evidence.
