# Promotion Stacking and Priority Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let admins rank vouchers and explicitly allow selected vouchers to stack with member-tier discounts, with the same final amount online and at the counter.

**Architecture:** Promotion has `priority` (default 0) and `stack_with_membership` (default false). Membership discount applies to tickets plus accompanying combo in both channels; when stack is enabled, the promo calculates its discount on the remaining value, otherwise it replaces the member benefit. One voucher maximum per order. The invoice records the actual member and promotion discounts separately for new transactions; older rows remain unknown (`NULL`) rather than reconstructed. Recheck current prices, tier, promotion, budget and limits inside the final sale transaction.

**Tech Stack:** Laravel PHP, Blade, vanilla JS, PHPUnit SQLite in memory.

**Spec:** `C:/Users/KHANG/.codex/attachments/1f725f14-cabb-4092-838f-4f99c82e23d9/Pasted text.txt`, promotion rules and shared pricing requirement.

## Global Constraints

- No source MySQL migration/write before a consistent backup and independent QA clone.
- Existing vouchers default to no stacking and priority zero; historic invoice values do not change.
- Only the actual voucher discount consumes campaign budget; member discount does not.
- One voucher per booking; no multiple-voucher stacking.

## Review Focus

- Online preview, final invoice and payment agree after member plus voucher stacking.
- Cashier gross, component payments, invoice and cash/transfer due agree.
- A non-stack voucher still replaces the tier discount.
- Budget can be sufficient for the stacked voucher discount even if insufficient for its discount on gross.
- Priority ordering does not label a smaller-priority discount as “largest saving.”

### Task 1: Persist policy and invoice snapshot

**Files:** new migration, `Promotion`, `Invoice`, `PromotionController`, admin form, tests.

- [x] Write failing model/admin/snapshot migration tests.
- [x] Confirm red and implement fields with safe defaults and rollback guards.
- [x] Confirm green.

### Task 2: Share quote calculation across channels

**Files:** `PromotionService` or focused quote service, customer payment/promo/fake payment controllers, cashier ticket controller, tests.

- [x] Write failing online and cashier stacking tests, including budget on actual voucher amount.
- [x] Confirm red.
- [x] Implement one quote function and use it in preview and sale transactions.
- [x] Confirm green.

### Task 3: Show accurate preview and priority

**Files:** customer payment Blade/JS, cashier JS, member promotion endpoint, tests.

- [x] Write failing priority and preview tests.
- [x] Confirm red.
- [x] Wire priority ordering, stack labels and accurate discount totals.
- [x] Run relevant/full SQLite regression, lint, Blade cache, JS syntax and diff check.

### Task 4: Record limits

**Files:** `docs/td-cinema-v2/13-final-verification.md`, `14-progress.md`, `15-handoff.md`.

- [x] Record evidence and remaining MySQL QA and broader pricing-engine work after independent review.
