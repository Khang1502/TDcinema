# Membership Paid Booking Count Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Show a member how many paid ticket booking occasions they have made, without counting multiple seats in one order twice.

**Architecture:** Compute the lifetime count from paid ticket captures, grouping tickets with an order by `order_id` and counting orderless legacy paid tickets individually. Include a valid paid payment allocation, but exclude failed-only and food-only payments. Render the metric in the existing membership account section with a short explanation that later refunds do not erase purchase history.

**Tech Stack:** Laravel 12, Eloquent, Blade, PHPUnit, existing membership CSS.

**Spec:** `C:/Users/KHANG/.codex/attachments/1f725f14-cabb-4092-838f-4f99c82e23d9/Pasted text.txt`, stage 10 “Số lượt mua vé”.

## Global Constraints

- Keep legacy tickets and payment history; no source MySQL writes, push or deploy.
- Count only evidence of a paid ticket, not an unpaid/failed attempt or food payment.
- Keep the page responsive and use the existing typography/colors; show an explicit label and unit.

## Review Focus

- Two paid seats in one order count as one occasion.
- Two separate orders count as two, and a paid orderless legacy ticket counts as one.
- Failed-only and food-only captures cannot inflate the count.
- Paid allocation to a ticket counts even if the capture is anchored to another item.
- Later refund/cancellation preserves the lifetime purchase count.

### Task 1: Backend count and regression

**Files:** `app/Services/MembershipService.php`, `tests/Feature/MembershipProgramTest.php`.

- [x] Add failing test fixtures for grouped paid tickets, legacy ticket, failed-only and food-only captures.
- [x] Implement one query-based count using paid capture evidence, with optional allocation table compatibility.
- [x] Run focused membership tests and review query behavior.

### Task 2: Customer display and verification

**Files:** `resources/views/frontend/membership.blade.php`, `public/assets/css/frontend/membership.css`, progress/verification docs.

- [x] Add metric to existing member card with a clear lifetime-history caption.
- [x] Test rendered value and guest page, inspect responsive CSS.
- [x] Run relevant tests, Blade/build/lint, review and document remaining membership gaps.
